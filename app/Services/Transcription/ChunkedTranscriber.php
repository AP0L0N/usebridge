<?php

namespace App\Services\Transcription;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * A recording to text: ffmpeg normalizes it into mono 16 kHz mp3 chunks of bridge.voice.chunk_seconds, each chunk is
 * transcribed in order (the prompt carries the tail of the previous chunk's text for continuity) and the texts are
 * joined with a space. Temp files are always removed.
 * Without ffmpeg the original file goes out as one request, but only when OpenRouter takes its format and it is no
 * longer than one chunk (or its length is unknown); anything else fails with a clear error.
 */
class ChunkedTranscriber
{
    /** Characters of the previous chunk's text carried into the next prompt. */
    public const CONTEXT_CHARS = 200;

    public function __construct(
        private readonly AudioProcessor $audio,
        private readonly OpenRouterTranscriber $transcriber,
    ) {}

    public function model(): string
    {
        return $this->transcriber->model();
    }

    public function transcribe(string $path, string $extension, ?float $duration, string $vocabulary): string
    {
        $chunkSeconds = max(1, (int) config('bridge.voice.chunk_seconds'));
        if (! $this->audio->ffmpegAvailable()) {
            $format = self::openRouterFormat($extension);
            if ($format === null || ($duration !== null && $duration > $chunkSeconds)) {
                throw TranscriptionFailed::because('ffmpeg is not available on the server, so this recording can\'t be prepared for transcription.');
            }

            return $this->transcriber->transcribe($path, $format, VocabularyPrompt::withContext($vocabulary, ''));
        }

        $dir = storage_path('app/voice-tmp/'.Str::uuid());
        File::ensureDirectoryExists($dir);
        try {
            $texts = [];
            foreach ($this->audio->split($path, $dir, $chunkSeconds) as $chunk) {
                $tail = mb_substr(implode(' ', $texts), -self::CONTEXT_CHARS);
                $text = $this->transcriber->transcribe($chunk, 'mp3', VocabularyPrompt::withContext($vocabulary, $tail));
                if ($text !== '') {
                    $texts[] = $text;
                }
            }
        } finally {
            File::deleteDirectory($dir);
        }

        return implode(' ', $texts);
    }

    /** OpenRouter's input_audio.format for a file extension, null when it takes none. */
    public static function openRouterFormat(string $extension): ?string
    {
        $extension = strtolower($extension);

        return match ($extension) {
            'mp4' => 'm4a',
            'oga', 'opus' => 'ogg',
            default => in_array($extension, OpenRouterTranscriber::FORMATS, true) ? $extension : null,
        };
    }
}
