<?php

namespace Tests\Feature;

use App\Models\TicketComment;
use App\Models\TicketCommentAudio;
use App\Services\Transcription\AudioProcessor;
use App\Services\Transcription\OpenRouterTranscriber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\TicketHelpers;
use Tests\TestCase;

/** Voice comments with the real ffmpeg / ffprobe (skipped where they are not installed); OpenRouter is faked. */
class VoiceTranscriptionFfmpegTest extends TestCase
{
    use RefreshDatabase, TicketHelpers;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $audio = new AudioProcessor;
        if (! $audio->ffmpegAvailable() || ! $audio->ffprobeAvailable()) {
            $this->markTestSkipped('ffmpeg / ffprobe are not installed.');
        }
        $this->bootTickets();
        Storage::fake('local');
        config(['services.openrouter.key' => 'test-key']);
        $this->dir = sys_get_temp_dir().'/bridge-voice-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->beforeApplicationDestroyed(fn () => Process::run(['rm', '-rf', $this->dir]));
    }

    private function tone(int $seconds, string $file): string
    {
        $path = $this->dir.'/'.$file;
        Process::run(['ffmpeg', '-nostdin', '-loglevel', 'error', '-y', '-f', 'lavfi', '-i', "sine=frequency=440:duration=$seconds", $path])->throw();

        return $path;
    }

    #[Test]
    public function a_100_second_recording_goes_out_as_three_mp3_chunks_in_order(): void
    {
        $wav = $this->tone(100, 'tone.wav');
        Http::fake([OpenRouterTranscriber::ENDPOINT => Http::sequence()->push(['text' => 'One.'])->push(['text' => 'Two.'])->push(['text' => 'Three.'])]);

        $this->asOwner()->postJson('/projects/blue-harbor/tickets', ['title' => 'Listen'])->assertCreated();
        $this->post('/projects/blue-harbor/tickets/BH-1/comments', ['audio' => new UploadedFile($wav, 'tone.wav', 'audio/wav', null, true)], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.body', 'One. Two. Three.')->assertJsonPath('data.audio_duration_seconds', 100);

        $this->assertSame('One. Two. Three.', TicketComment::query()->sole()->body);
        $this->assertEqualsWithDelta(100.0, TicketCommentAudio::query()->sole()->duration_seconds, 0.5);
        $sent = Http::recorded()->map(fn ($pair) => $pair[0]->data())->values();
        $this->assertCount(3, $sent);
        foreach ($sent as $body) {
            $this->assertSame('mp3', $body['input_audio']['format']);
            $mp3 = base64_decode($body['input_audio']['data'], true);
            $this->assertNotFalse($mp3);
            $this->assertTrue(str_starts_with($mp3, 'ID3') || str_starts_with(bin2hex(substr($mp3, 0, 2)), 'fff'), 'chunk is mp3');
        }
        $this->assertSame([], glob(storage_path('app/voice-tmp/*')) ?: []);
    }

    #[Test]
    public function ffprobe_measures_the_length_and_a_recording_over_five_minutes_is_refused(): void
    {
        $long = $this->tone(311, 'long.ogg');
        $this->assertEqualsWithDelta(311.0, (new AudioProcessor)->duration($long), 0.5);

        $this->asOwner()->postJson('/projects/blue-harbor/tickets', ['title' => 'Listen'])->assertCreated();
        $this->post('/projects/blue-harbor/tickets/BH-1/comments', ['audio' => new UploadedFile($long, 'long.ogg', 'audio/ogg', null, true)], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['audio' => 'at most 5:00']);
        $this->assertSame(0, TicketCommentAudio::query()->count());
    }

    #[Test]
    public function a_webm_without_a_duration_header_is_timed_by_decoding(): void
    {
        // Like a MediaRecorder blob: streamed webm/opus, so the container has no duration.
        $webm = $this->dir.'/rec.webm';
        Process::run(['sh', '-c', 'ffmpeg -nostdin -loglevel error -f lavfi -i sine=duration=7 -c:a libopus -f webm -live 1 - | cat > '.escapeshellarg($webm)])->throw();
        $this->assertEqualsWithDelta(7.0, (new AudioProcessor)->duration($webm), 0.5);
    }
}
