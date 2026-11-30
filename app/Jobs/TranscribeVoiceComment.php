<?php

namespace App\Jobs;

use App\Models\TicketCommentAudio;
use App\Services\Tickets\VoiceComments;
use App\Services\Transcription\ChunkedTranscriber;
use App\Services\Transcription\VocabularyPrompt;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Transcribe one voice comment (VoiceComments::transcribe). One attempt: a failure is recorded on the recording
 * (status failed + a short reason) and "Retry transcription" queues it again. On production the queue runs from the
 * scheduler (routes/console.php, bridge.queue_via_scheduler).
 */
class TranscribeVoiceComment implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Up to 7 chunks of a 5:00 recording at 90 s per request, plus ffmpeg. */
    public int $timeout = 900;

    /** The model is restored by id without the workspace scope (the worker has no workspace); a deleted one is dropped. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly TicketCommentAudio $audio) {}

    public function handle(VoiceComments $voice, ChunkedTranscriber $transcriber, VocabularyPrompt $prompt): void
    {
        $audio = $this->audio->fresh();
        if ($audio === null || $audio->ticket_comment_id !== null) {
            return;
        }
        try {
            $voice->transcribe($audio, $transcriber, $prompt);
        } catch (Throwable $e) {
            $voice->fail($audio, 'Transcription failed unexpectedly. Try again.');
            report($e);
        }
    }

    /** The worker gave up on the job (timeout, crash): the voice comment shows as failed, ready to retry. */
    public function failed(?Throwable $e): void
    {
        app(VoiceComments::class)->fail($this->audio, 'Transcription was interrupted. Try again.');
    }
}
