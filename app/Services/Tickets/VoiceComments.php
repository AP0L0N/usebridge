<?php

namespace App\Services\Tickets;

use App\Jobs\TranscribeVoiceComment;
use App\Models\Ticket;
use App\Models\TicketCommentAudio;
use App\Services\Transcription\AudioProcessor;
use App\Services\Transcription\ChunkedTranscriber;
use App\Services\Transcription\TranscriptionFailed;
use App\Services\Transcription\VocabularyPrompt;
use App\Support\Workspaces\CurrentWorkspace;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Voice comments: a recording (field `audio`) posted to the same comment endpoints as typed comments, with the same
 * "to the PM" flag (is_owner_input / is_tilen_input; web only). The file is checked (type, size, length via ffprobe),
 * stored on the private disk and transcribed by the queued TranscribeVoiceComment job. Only then is the ticket comment
 * written, through TicketService::comment with the transcript as its body, so the 'commented' event, owner input pickup,
 * supersede and the answers relay cursor all behave exactly like a typed comment posted at that moment.
 */
final class VoiceComments
{
    /** Extensions a recording may have (OpenRouter formats plus containers ffmpeg turns into them). */
    public const EXTENSIONS = ['m4a', 'mp4', 'mp3', 'wav', 'webm', 'ogg', 'oga', 'opus', 'aac', 'flac'];

    /** Sniffed MIME type => extension used when the file name has none we know. */
    public const MIMES = [
        'audio/mp4' => 'm4a', 'audio/x-m4a' => 'm4a', 'audio/m4a' => 'm4a', 'video/mp4' => 'm4a',
        'audio/mpeg' => 'mp3', 'audio/mp3' => 'mp3',
        'audio/wav' => 'wav', 'audio/x-wav' => 'wav', 'audio/wave' => 'wav', 'audio/vnd.wave' => 'wav',
        'audio/webm' => 'webm', 'video/webm' => 'webm',
        'audio/ogg' => 'ogg', 'application/ogg' => 'ogg', 'audio/opus' => 'ogg',
        'audio/aac' => 'aac', 'audio/x-aac' => 'aac', 'audio/aacp' => 'aac', 'audio/x-hx-aac-adts' => 'aac',
        'audio/flac' => 'flac', 'audio/x-flac' => 'flac',
    ];

    /** Content-Type the stored file is served with (Safari needs audio/mp4 for m4a byte ranges). */
    public const CONTENT_TYPES = [
        'm4a' => 'audio/mp4', 'mp4' => 'audio/mp4', 'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'webm' => 'audio/webm',
        'ogg' => 'audio/ogg', 'oga' => 'audio/ogg', 'opus' => 'audio/ogg', 'aac' => 'audio/aac', 'flac' => 'audio/flac',
    ];

    /** Seconds over bridge.voice.max_seconds still accepted (the browser stops at 5:00, containers round up). */
    public const GRACE_SECONDS = 5;

    public function __construct(
        private readonly TicketService $tickets,
        private readonly AudioProcessor $audio,
    ) {}

    /** Validation of the `audio` field: an audio file within the size cap whose type we know. */
    public static function rules(): array
    {
        return [
            'audio' => ['file', 'max:'.(int) config('bridge.voice.max_upload_kb'), function (string $attribute, mixed $file, Closure $fail) {
                if ($file instanceof UploadedFile && self::extensionFor($file) === null) {
                    $fail('Upload an audio file (m4a, mp3, wav, webm, ogg or aac).');
                }
            }],
        ];
    }

    /** The extension the recording is stored with, null when it is not an audio type we take. */
    public static function extensionFor(UploadedFile $file): ?string
    {
        $mime = strtolower((string) $file->getMimeType());
        $extension = strtolower($file->getClientOriginalExtension());
        $audioLike = isset(self::MIMES[$mime]) || str_starts_with($mime, 'audio/');
        if (! $audioLike) {
            return null;
        }
        if (in_array($extension, self::EXTENSIONS, true)) {
            return $extension;
        }

        return self::MIMES[$mime] ?? null;
    }

    /** Checks the length, stores the file and queues the transcription. */
    public function store(Ticket $ticket, Actor $actor, UploadedFile $file, bool $isInput): TicketCommentAudio
    {
        $this->tickets->ensureWritable($ticket);
        if ($isInput && ! $actor->isHuman()) {
            throw ValidationException::withMessages(['is_tilen_input' => Actor::TILEN_ONLY_UI.'.']);
        }
        $extension = self::extensionFor($file) ?? throw ValidationException::withMessages(['audio' => 'Upload an audio file (m4a, mp3, wav, webm, ogg or aac).']);
        $local = (string) $file->getRealPath();
        if (! $this->audio->isReadableAudio($local)) {
            throw ValidationException::withMessages(['audio' => 'This file has no audio we can read.']);
        }
        $duration = $this->audio->duration($local);
        $max = (int) config('bridge.voice.max_seconds');
        if ($duration !== null && $duration > $max + self::GRACE_SECONDS) {
            throw ValidationException::withMessages(['audio' => 'Voice comments can be at most '.self::clock($max).' long (this one is '.self::clock((int) ceil($duration)).').']);
        }

        $path = $file->storeAs('voice-comments/'.$ticket->id, Str::uuid().'.'.$extension, TicketCommentAudio::DISK);
        if ($path === false) {
            throw ValidationException::withMessages(['audio' => 'Couldn\'t save the recording. Try again.']);
        }
        $audio = TicketCommentAudio::query()->create([
            'ticket_id' => $ticket->id,
            'author_type' => $actor->type === 'agent' ? 'agent' : 'human',
            'author_id' => $actor->id,
            'author_source' => $actor->source,
            'is_input' => $isInput,
            'path' => $path,
            'mime' => mb_substr((string) ($file->getClientMimeType() ?: $file->getMimeType()), 0, 100),
            'size_bytes' => (int) $file->getSize(),
            'duration_seconds' => $duration,
            'transcription_status' => TicketCommentAudio::PENDING,
        ]);
        TranscribeVoiceComment::dispatch($audio);

        return $audio->fresh();
    }

    /** Queue a failed transcription again (the recording is kept, so nothing has to be uploaded twice). */
    public function retry(TicketCommentAudio $audio): TicketCommentAudio
    {
        if (! $audio->hasFailed()) {
            throw ValidationException::withMessages(['audio' => 'Only a failed transcription can be retried.']);
        }
        $this->tickets->ensureWritable($audio->ticket);
        $audio->forceFill(['transcription_status' => TicketCommentAudio::PENDING, 'transcription_error' => null])->save();
        TranscribeVoiceComment::dispatch($audio);

        return $audio->fresh();
    }

    /**
     * Run one transcription (the job's body), acting in the recording's workspace. Done: the comment is written with the
     * transcript, as the recording's author at this moment. Any failure is stored on the row (short, no secrets).
     */
    public function transcribe(TicketCommentAudio $audio, ChunkedTranscriber $transcriber, VocabularyPrompt $prompt): void
    {
        app(CurrentWorkspace::class)->runAs($audio->workspace, function () use ($audio, $transcriber, $prompt) {
            $claimed = TicketCommentAudio::query()->whereKey($audio->id)->whereIn('transcription_status', [TicketCommentAudio::PENDING, TicketCommentAudio::PROCESSING])
                ->whereNull('ticket_comment_id')->update(['transcription_status' => TicketCommentAudio::PROCESSING, 'updated_at' => Carbon::now()]);
            if ($claimed === 0) {
                return;
            }
            $ticket = $audio->ticket;
            $disk = Storage::disk(TicketCommentAudio::DISK);
            if (! $disk->exists($audio->path)) {
                $this->fail($audio, 'The recording file is missing.');

                return;
            }
            try {
                $text = $transcriber->transcribe($disk->path($audio->path), pathinfo($audio->path, PATHINFO_EXTENSION), $audio->duration_seconds, $prompt->forTicket($ticket));
                if (trim($text) === '') {
                    throw TranscriptionFailed::because('No speech was recognized in the recording.');
                }
                DB::transaction(function () use ($audio, $ticket, $text, $transcriber) {
                    $actor = new Actor($audio->author_id, $audio->author_type, $audio->author_source);
                    $comment = $this->tickets->comment($ticket, $actor, $text, $audio->is_input, supersede: $audio->is_input);
                    $audio->forceFill([
                        'ticket_comment_id' => $comment->id,
                        'transcription_status' => TicketCommentAudio::DONE,
                        'transcription_error' => null,
                        'transcript_model' => mb_substr($transcriber->model(), 0, 120),
                        'transcribed_at' => Carbon::now(),
                    ])->save();
                });
            } catch (TranscriptionFailed $e) {
                $this->fail($audio, $e->getMessage());
            } catch (HttpExceptionInterface $e) {
                // TicketService::ensureWritable: archived ticket or project since the upload.
                $this->fail($audio, $e->getMessage() ?: 'The ticket can no longer take comments.');
            }
        });
    }

    /** Mark the recording failed (unless its comment got written after all). Works without a current workspace. */
    public function fail(TicketCommentAudio $audio, string $reason): void
    {
        $audio->refresh();
        if ($audio->ticket_comment_id !== null) {
            return;
        }
        $audio->forceFill([
            'transcription_status' => TicketCommentAudio::FAILED,
            'transcription_error' => mb_strimwidth($reason, 0, 250, '…'),
        ])->save();
    }

    /** Seconds as m:ss ("5:00"). */
    public static function clock(int $seconds): string
    {
        return intdiv($seconds, 60).':'.str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT);
    }
}
