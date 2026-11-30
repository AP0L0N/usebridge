<?php

namespace App\Services\Transcription;

use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * The ffmpeg / ffprobe calls of voice comments (BRIDGE_FFMPEG_PATH / BRIDGE_FFPROBE_PATH), behind one injectable class
 * so tests can swap it. A missing binary is "not available", never an exception.
 */
class AudioProcessor
{
    /** A last chunk shorter than this is dropped: a sliver of audio only makes speech-to-text guess. */
    public const MIN_CHUNK_SECONDS = 0.5;

    /** Normalised chunk audio: mono, 16 kHz, mp3 at this bitrate. */
    public const CHUNK_BITRATE = '40k';

    /** @var array<string, bool> binary => runs */
    private array $available = [];

    public function ffmpegAvailable(): bool
    {
        return $this->runs((string) config('bridge.voice.ffmpeg_path'));
    }

    public function ffprobeAvailable(): bool
    {
        return $this->runs((string) config('bridge.voice.ffprobe_path'));
    }

    /**
     * Length in seconds; null when it can't be measured (no ffprobe, or not readable audio). Browser recordings
     * (MediaRecorder webm) often carry no duration in the header: then the audio is decoded with ffmpeg to time it.
     */
    public function duration(string $path): ?float
    {
        if (! $this->ffprobeAvailable()) {
            return null;
        }
        $probe = Process::timeout(60)->run([(string) config('bridge.voice.ffprobe_path'), '-v', 'error', '-select_streams', 'a:0',
            '-show_entries', 'format=duration:stream=codec_type', '-of', 'default=noprint_wrappers=1', $path]);
        if (! $probe->successful() || ! str_contains($probe->output(), 'codec_type=audio')) {
            return null;
        }
        if (preg_match('/^duration=([0-9.]+)\s*$/m', $probe->output(), $m) && (float) $m[1] > 0) {
            return (float) $m[1];
        }
        if (! $this->ffmpegAvailable()) {
            return null;
        }
        $decode = Process::timeout(120)->run([(string) config('bridge.voice.ffmpeg_path'), '-nostdin', '-hide_banner', '-i', $path, '-map', '0:a:0', '-f', 'null', '-']);
        if (! $decode->successful() || ! preg_match_all('/time=(\d+):(\d{2}):(\d{2}(?:\.\d+)?)/', $decode->errorOutput(), $all, PREG_SET_ORDER)) {
            return null;
        }
        $last = end($all);

        return (int) $last[1] * 3600 + (int) $last[2] * 60 + (float) $last[3];
    }

    /** The file has an audio stream ffprobe can read (true when ffprobe is unavailable: nothing to check with). */
    public function isReadableAudio(string $path): bool
    {
        if (! $this->ffprobeAvailable()) {
            return true;
        }
        $probe = Process::timeout(60)->run([(string) config('bridge.voice.ffprobe_path'), '-v', 'error', '-select_streams', 'a:0',
            '-show_entries', 'stream=codec_type', '-of', 'default=noprint_wrappers=1', $path]);

        return $probe->successful() && str_contains($probe->output(), 'codec_type=audio');
    }

    /**
     * Mono 16 kHz mp3 chunks of $seconds each in $dir, in order (chunk-000.mp3, chunk-001.mp3, …).
     *
     * @return list<string> absolute paths
     *
     * @throws TranscriptionFailed when ffmpeg can't convert the file
     */
    public function split(string $path, string $dir, int $seconds): array
    {
        $result = Process::timeout(300)->run([(string) config('bridge.voice.ffmpeg_path'), '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-i', $path, '-vn', '-ac', '1', '-ar', '16000', '-c:a', 'libmp3lame', '-b:a', self::CHUNK_BITRATE,
            '-f', 'segment', '-segment_time', (string) max(1, $seconds), '-reset_timestamps', '1', $dir.'/chunk-%03d.mp3']);
        if (! $result->successful()) {
            throw TranscriptionFailed::because("Couldn't convert the recording (ffmpeg exit ".$result->exitCode().').');
        }
        $chunks = glob($dir.'/chunk-*.mp3') ?: [];
        sort($chunks, SORT_STRING);
        if (count($chunks) > 1) {
            $last = end($chunks);
            $length = $this->duration($last);
            if (filesize($last) === 0 || ($length !== null && $length < self::MIN_CHUNK_SECONDS)) {
                array_pop($chunks);
            }
        }
        if ($chunks === []) {
            throw TranscriptionFailed::because('The recording has no audio to transcribe.');
        }

        return array_values($chunks);
    }

    private function runs(string $binary): bool
    {
        if ($binary === '') {
            return false;
        }
        try {
            return $this->available[$binary] ??= Process::timeout(15)->run([$binary, '-version'])->successful();
        } catch (Throwable) {
            return $this->available[$binary] = false;
        }
    }
}
