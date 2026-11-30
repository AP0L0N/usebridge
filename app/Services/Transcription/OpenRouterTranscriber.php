<?php

namespace App\Services\Transcription;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * One speech-to-text request to OpenRouter (POST /audio/transcriptions): JSON with the audio as raw base64, its format,
 * the vocabulary prompt and the language when one is set (null = auto-detect). Non-2xx or no text = TranscriptionFailed.
 */
class OpenRouterTranscriber
{
    public const ENDPOINT = 'https://openrouter.ai/api/v1/audio/transcriptions';

    /** Formats OpenRouter accepts for input_audio.format. */
    public const FORMATS = ['wav', 'mp3', 'flac', 'm4a', 'ogg', 'webm', 'aac'];

    public const TIMEOUT_SECONDS = 90;

    public function model(): string
    {
        return (string) config('bridge.voice.stt_model');
    }

    public function transcribe(string $path, string $format, string $prompt = ''): string
    {
        $key = (string) config('services.openrouter.key');
        if ($key === '') {
            throw TranscriptionFailed::because('Transcription is not set up (OPENROUTER_API_KEY is empty).');
        }
        if (! in_array($format, self::FORMATS, true)) {
            throw TranscriptionFailed::because("Audio format '$format' can't be transcribed.");
        }
        $audio = @file_get_contents($path);
        if ($audio === false || $audio === '') {
            throw TranscriptionFailed::because('The audio file is missing or empty.');
        }

        $payload = array_filter([
            'model' => $this->model(),
            'input_audio' => ['data' => base64_encode($audio), 'format' => $format],
            'prompt' => $prompt,
            'language' => config('bridge.voice.stt_language'),
        ], fn ($value) => $value !== null && $value !== '');

        try {
            $response = Http::withToken($key)->acceptJson()->timeout(self::TIMEOUT_SECONDS)
                ->post(self::ENDPOINT, $payload);
        } catch (ConnectionException) {
            throw TranscriptionFailed::because('The transcription service did not answer in time.');
        }
        if (! $response->successful()) {
            $message = $response->json('error.message');

            throw TranscriptionFailed::because('Transcription failed (HTTP '.$response->status().')'
                .(is_string($message) && $message !== '' ? ': '.$this->redact($message) : '.'));
        }
        $text = $response->json('text');
        if (! is_string($text)) {
            throw TranscriptionFailed::because('The transcription service returned no text.');
        }

        return trim($text);
    }

    /** The provider's own error text, minus anything that looks like a key. */
    private function redact(string $message): string
    {
        $key = (string) config('services.openrouter.key');
        if ($key !== '') {
            $message = str_replace($key, '[key]', $message);
        }

        return (string) preg_replace('/\b(sk-[A-Za-z0-9_-]{8,}|Bearer\s+\S+)/', '[key]', $message);
    }
}
