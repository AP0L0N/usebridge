<?php

namespace Tests\Feature;

use App\Jobs\TranscribeVoiceComment;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\TicketCommentAudio;
use App\Models\TicketEvent;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Transcription\AudioProcessor;
use App\Services\Transcription\OpenRouterTranscriber;
use App\Support\Workspaces\CurrentWorkspace;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\McpHelpers;
use Tests\Concerns\TicketHelpers;
use Tests\TestCase;

/** Voice comments: upload (web + API), checks, transcription job, side effects, audio access and the output fields. */
class VoiceCommentsTest extends TestCase
{
    use McpHelpers, RefreshDatabase, TicketHelpers;

    private const SECRET = 'fake-openrouter-key-for-tests';

    private FakeAudioProcessor $audio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTickets();
        Storage::fake('local');
        config(['services.openrouter.key' => self::SECRET, 'bridge.voice.keyterms' => 'Zorbex, Quillmate']);
        $this->audio = new FakeAudioProcessor;
        $this->app->instance(AudioProcessor::class, $this->audio);
        $this->api();
        $this->newTicket();
    }

    private function recording(string $name = 'voice.m4a', string $mime = 'audio/mp4', int $kb = 40): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, str_repeat("\0", $kb * 1024))->mimeType($mime);
    }

    private function postVoice(array $data = [], ?UploadedFile $file = null): TestResponse
    {
        return $this->asOwner()->post('/projects/blue-harbor/tickets/BH-1/comments', ['audio' => $file ?? $this->recording(), ...$data], ['Accept' => 'application/json']);
    }

    private function fakeText(string ...$texts): void
    {
        $sequence = Http::sequence();
        foreach ($texts as $text) {
            $sequence->push(['text' => $text, 'usage' => ['seconds' => 10]]);
        }
        Http::fake([OpenRouterTranscriber::ENDPOINT => $sequence]);
    }

    private function runJob(int $id): void
    {
        $this->app->call([new TranscribeVoiceComment(TicketCommentAudio::acrossWorkspaces()->findOrFail($id)), 'handle']);
    }

    private function onlyAudio(): TicketCommentAudio
    {
        return TicketCommentAudio::acrossWorkspaces()->sole();
    }

    #[Test]
    public function a_web_voice_comment_is_stored_privately_and_queued_without_a_comment_yet(): void
    {
        Queue::fake();
        $res = $this->postVoice(['is_owner_input' => '1'])->assertStatus(202);

        $audio = $this->onlyAudio();
        $ticket = Ticket::findByRef('BH-1');
        $this->assertMatchesRegularExpression('#^voice-comments/'.$ticket->id.'/[0-9a-f-]{36}\.m4a$#', $audio->path);
        Storage::disk('local')->assertExists($audio->path);
        Storage::disk('public')->assertMissing($audio->path);
        $this->assertSame([TicketCommentAudio::PENDING, true, 'human', 'ui'], [$audio->transcription_status, $audio->is_input, $audio->author_type, $audio->author_source]);
        $this->assertSame(12.0, $audio->duration_seconds);
        Queue::assertPushed(TranscribeVoiceComment::class, fn ($job) => $job->audio->is($audio));

        $res->assertJsonPath('data.id', null)->assertJsonPath('data.voice_id', $audio->id)->assertJsonPath('data.is_voice', true)
            ->assertJsonPath('data.transcription_status', 'pending')->assertJsonPath('data.transcript', null)->assertJsonPath('data.is_owner_input', true);
        // Nothing a typed comment triggers has happened yet: no comment, no event, no pickup flag, nothing in the relay.
        $this->assertSame(0, TicketComment::count());
        $this->assertSame(0, TicketEvent::query()->where('type', 'commented')->count());
        $this->assertNull($ticket->fresh()->tilen_input_at);
        $this->getJson('/api/ticket-comments/feed?author=all')->assertJsonCount(0, 'data');
        // The open ticket shows the stand-in (polling continues while it is there).
        $this->asOwner()->get('/projects/blue-harbor/tickets/BH-1')->assertInertia(fn ($page) => $page
            ->where('ticket.comments.0.transcription_status', 'pending')->where('ticket.comments.0.voice_id', $audio->id));
    }

    #[Test]
    public function side_effects_fire_with_the_transcript_once_transcription_is_done(): void
    {
        Queue::fake();
        $this->travelMinutes(1);
        $typed = $this->tilenSays('BH-1', ['body' => 'Typed answer', 'is_owner_input' => true])->assertCreated()->json('data.id');
        $this->travelMinutes(1);
        $this->postVoice(['is_owner_input' => '1'])->assertStatus(202);
        $this->travelMinutes(1);
        $this->fakeText('Go with the blue one.');
        $this->runJob($this->onlyAudio()->id);

        $audio = $this->onlyAudio();
        $comment = TicketComment::query()->findOrFail($audio->ticket_comment_id);
        $this->assertSame([TicketCommentAudio::DONE, null, 'openai/whisper-1'], [$audio->transcription_status, $audio->transcription_error, $audio->transcript_model]);
        $this->assertNotNull($audio->transcribed_at);
        $this->assertSame(['Go with the blue one.', true, $this->workspaceOwnerActorId()], [$comment->body, $comment->is_tilen_input, $comment->author_id]);

        $event = TicketEvent::query()->where('type', 'commented')->latest('id')->firstOrFail();
        $this->assertSame([$comment->id, true, 'ui'], [$event->to['comment_id'], $event->to['is_tilen_input'], $event->source]);
        $ticket = Ticket::findByRef('BH-1');
        $this->assertTrue($ticket->tilen_input_at->equalTo($comment->created_at));
        $this->assertTrue($ticket->needsPmPickup());
        // The voice input supersedes the earlier pending typed one, like a typed "Change answer".
        $this->assertSame($comment->id, TicketComment::query()->find($typed)->superseded_by_comment_id);
        $feed = $this->getJson('/api/ticket-comments/feed?inputs_only=1')->assertOk()->json('data');
        $this->assertSame([['Go with the blue one.', true, [$typed]]], array_map(fn ($c) => [$c['body'], $c['is_voice'], $c['supersedes_comment_ids']], $feed));
    }

    private function workspaceOwnerActorId(): string
    {
        return TicketComment::query()->where('body', 'Typed answer')->value('author_id');
    }

    #[Test]
    public function without_the_flag_a_voice_comment_is_a_plain_comment(): void
    {
        $this->fakeText('Just a note.');
        $this->postVoice()->assertCreated()->assertJsonPath('data.is_voice', true)->assertJsonPath('data.is_owner_input', false)
            ->assertJsonPath('data.body', 'Just a note.')->assertJsonPath('data.transcript', 'Just a note.');
        $this->assertNull(Ticket::findByRef('BH-1')->tilen_input_at);
    }

    #[Test]
    public function the_api_takes_a_multipart_recording_from_an_agent(): void
    {
        $this->fakeText('Draft is ready for review.');
        $res = $this->post('/api/tickets/BH-1/comments', ['audio' => $this->recording('memo.mp3', 'audio/mpeg'), 'actor' => self::JANICE], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.author_id', self::JANICE)->assertJsonPath('data.source', 'api')
            ->assertJsonPath('data.body', 'Draft is ready for review.')->assertJsonPath('data.transcription_status', 'done');
        $audio = $this->onlyAudio();
        $this->assertStringEndsWith('.mp3', $audio->path);
        $res->assertJsonPath('data.audio_url', 'https://bridge.example.test/api/voice-comments/'.$audio->id.'/audio')->assertJsonPath('data.audio_duration_seconds', 12);

        // Owner input stays UI-only, and a body next to the audio is refused.
        $this->post('/api/tickets/BH-1/comments', ['audio' => $this->recording(), 'actor' => self::JANICE, 'is_owner_input' => '1'], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('is_owner_input');
        $this->post('/api/tickets/BH-1/comments', ['audio' => $this->recording(), 'actor' => self::JANICE, 'body' => 'and text'], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('audio');
        $this->assertSame(1, TicketCommentAudio::acrossWorkspaces()->count());
    }

    #[Test]
    public function uploads_that_are_too_long_too_big_or_not_audio_are_refused(): void
    {
        Queue::fake();
        $this->audio->duration = 306.0;
        $this->postVoice()->assertUnprocessable()->assertJsonValidationErrors(['audio' => 'at most 5:00']);
        $this->audio->duration = 304.0;
        $this->postVoice()->assertStatus(202);

        $this->postVoice([], $this->recording('long.m4a', 'audio/mp4', 25601))->assertUnprocessable()->assertJsonValidationErrors('audio');
        $this->postVoice([], $this->recording('notes.txt', 'text/plain'))->assertUnprocessable()->assertJsonValidationErrors('audio');
        $this->postVoice([], $this->recording('clip.png', 'image/png'))->assertUnprocessable()->assertJsonValidationErrors('audio');
        $this->audio->readable = false;
        $this->postVoice()->assertUnprocessable()->assertJsonValidationErrors(['audio' => 'no audio']);

        $this->assertSame(1, TicketCommentAudio::acrossWorkspaces()->count());
        $this->assertCount(1, Storage::disk('local')->allFiles('voice-comments'));
    }

    #[Test]
    public function chunks_are_transcribed_in_order_with_context_and_joined_with_a_space(): void
    {
        Queue::fake();
        $this->audio->chunks = 3;
        $this->postVoice()->assertStatus(202);
        $this->fakeText(' First part. ', 'Second part.', 'Third part.');
        $this->runJob($this->onlyAudio()->id);

        $this->assertSame('First part. Second part. Third part.', TicketComment::query()->sole()->body);
        $sent = Http::recorded()->map(fn ($pair) => $pair[0]->data())->values();
        $this->assertCount(3, $sent);
        $this->assertSame(['chunk-000', 'chunk-001', 'chunk-002'], $sent->map(fn ($d) => base64_decode($d['input_audio']['data']))->all());
        $this->assertSame(['mp3'], $sent->pluck('input_audio.format')->unique()->values()->all());
        $this->assertStringNotContainsString('First part', $sent[0]['prompt']);
        $this->assertStringEndsWith('First part.', $sent[1]['prompt']);
        $this->assertStringEndsWith('First part. Second part.', $sent[2]['prompt']);
        $this->assertSame([], glob(storage_path('app/voice-tmp/*')) ?: []);
    }

    #[Test]
    public function the_prompt_names_the_vocabulary_the_roster_and_the_keyterms(): void
    {
        config(['bridge.voice.stt_language' => 'sl']);
        $this->fakeText('Hvala.');
        $this->postVoice()->assertCreated();

        Http::assertSent(function (HttpRequest $request) {
            $prompt = $request['prompt'];

            return $request->url() === OpenRouterTranscriber::ENDPOINT && $request->hasHeader('Authorization', 'Bearer '.self::SECRET)
                && $request['model'] === 'openai/whisper-1' && $request['language'] === 'sl'
                && str_contains($prompt, 'SI-PASS') && str_contains($prompt, 'Merkwell')
                && str_contains($prompt, 'Dr. Janice Polito') && str_contains($prompt, 'Shodan')
                && str_contains($prompt, 'Zorbex') && str_contains($prompt, 'Quillmate')
                && mb_strlen($prompt) <= 800 && ! str_starts_with($request['input_audio']['data'], 'data:');
        });
    }

    #[Test]
    public function a_failed_transcription_is_recorded_without_secrets_and_can_be_retried(): void
    {
        Http::fake([OpenRouterTranscriber::ENDPOINT => Http::sequence()
            ->push(['error' => ['message' => 'Invalid key '.self::SECRET]], 401)
            ->push(['text' => 'Second time lucky.'])]);
        $res = $this->postVoice()->assertStatus(202)->assertJsonPath('data.transcription_status', 'failed');
        $audio = $this->onlyAudio();
        $this->assertStringContainsString('HTTP 401', $audio->transcription_error);
        $this->assertStringNotContainsString(self::SECRET, $audio->transcription_error);
        $this->assertStringNotContainsString(self::SECRET, (string) $res->getContent());
        $this->assertSame(0, TicketComment::count());

        // Retry (web), now succeeding through the (sync) queue.
        $this->asOwner()->postJson("/projects/blue-harbor/tickets/BH-1/voice/{$audio->id}/retry")->assertOk()
            ->assertJsonPath('data.transcription_status', 'done')->assertJsonPath('data.body', 'Second time lucky.');
        $this->assertSame('Second time lucky.', TicketComment::query()->sole()->body);
        // Only a failed one can be retried.
        $this->asOwner()->postJson("/projects/blue-harbor/tickets/BH-1/voice/{$audio->id}/retry")->assertUnprocessable();
    }

    #[Test]
    public function the_api_retries_a_failed_transcription(): void
    {
        Http::fake([OpenRouterTranscriber::ENDPOINT => Http::response(['usage' => []], 200)]);
        $this->postVoice()->assertStatus(202);
        $audio = $this->onlyAudio();
        $this->assertSame([TicketCommentAudio::FAILED, 'The transcription service returned no text.'], [$audio->transcription_status, $audio->transcription_error]);
        $this->getJson('/api/tickets/BH-1')->assertJsonPath('data.comments.0.transcription_status', 'failed')
            ->assertJsonPath('data.comments.0.transcription_error', 'The transcription service returned no text.');

        Queue::fake();
        $this->postJson("/api/voice-comments/{$audio->id}/retry")->assertOk()->assertJsonPath('data.transcription_status', 'pending');
        Queue::assertPushed(TranscribeVoiceComment::class);
        $this->assertNull($audio->fresh()->transcription_error);
    }

    #[Test]
    public function the_database_queue_worker_runs_it_without_a_current_workspace(): void
    {
        config(['queue.default' => 'database']);
        $this->postVoice(['is_owner_input' => '1'])->assertStatus(202);
        $this->assertSame(1, DB::table('jobs')->count());

        // Like `queue:work` started by the scheduler: a console process with no workspace.
        app(CurrentWorkspace::class)->set(null);
        $this->fakeText('From the worker.');
        $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--tries' => 1, '--memory' => 4096])->assertSuccessful();

        $this->assertSame([0, 0], [DB::table('jobs')->count(), DB::table('failed_jobs')->count()]);
        $comment = TicketComment::acrossWorkspaces()->sole();
        $this->assertSame(['From the worker.', true, app(CurrentWorkspace::class)->default()->id], [$comment->body, $comment->is_tilen_input, $comment->workspace_id]);
        $this->assertSame(TicketCommentAudio::DONE, $this->onlyAudio()->transcription_status);
    }

    #[Test]
    public function the_scheduler_works_the_queue_every_minute_unless_switched_off(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'queue:work'));
        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertStringContainsString('--stop-when-empty --max-time=55', $event->command);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->filtersPass($this->app));
        config(['bridge.queue_via_scheduler' => false]);
        $this->assertFalse($event->filtersPass($this->app));
    }

    #[Test]
    public function a_job_the_worker_gives_up_on_shows_as_failed(): void
    {
        Queue::fake();
        $this->postVoice()->assertStatus(202);
        (new TranscribeVoiceComment($this->onlyAudio()))->failed(null);
        $this->assertSame(TicketCommentAudio::FAILED, $this->onlyAudio()->transcription_status);
    }

    #[Test]
    public function without_ffmpeg_a_short_recording_goes_out_as_is_and_a_long_one_fails(): void
    {
        Queue::fake();
        $this->audio->ffmpeg = false;
        $this->audio->duration = 30.0;
        $this->postVoice()->assertStatus(202);
        $this->fakeText('Short one.');
        $this->runJob($this->onlyAudio()->id);
        $this->assertSame([null, 'Short one.'], [$this->onlyAudio()->transcription_error, TicketComment::query()->sole()->body]);
        Http::assertSent(fn (HttpRequest $r) => $r['input_audio']['format'] === 'm4a');

        $this->audio->duration = 100.0;
        $this->postVoice()->assertStatus(202);
        $long = TicketCommentAudio::acrossWorkspaces()->latest('id')->first();
        $this->runJob($long->id);
        $this->assertSame(TicketCommentAudio::FAILED, $long->fresh()->transcription_status);
        $this->assertStringContainsString('ffmpeg is not available', $long->fresh()->transcription_error);
        Http::assertSentCount(1);
    }

    #[Test]
    public function the_recording_is_served_with_byte_ranges_to_people_who_can_see_the_ticket(): void
    {
        $this->fakeText('Hello.');
        $this->postVoice()->assertCreated();
        $audio = $this->onlyAudio();
        Storage::disk('local')->put($audio->path, str_repeat('a', 1000));
        $url = "/projects/blue-harbor/tickets/BH-1/voice/{$audio->id}/audio";

        $full = $this->asOwner()->get($url)->assertOk();
        $this->assertSame('audio/mp4', $full->headers->get('Content-Type'));
        $range = $this->asOwner()->get($url, ['Range' => 'bytes=0-99'])->assertStatus(206);
        $this->assertSame('bytes 0-99/1000', $range->headers->get('Content-Range'));
        $this->assertSame(100, strlen($range->streamedContent()));

        // API: the same file at audio_url, token auth.
        $this->get("/api/voice-comments/{$audio->id}/audio", ['Range' => 'bytes=10-19'])->assertStatus(206);
        // Wrong project in the URL, unknown id.
        $this->asOwner()->get("/projects/northwind/tickets/BH-1/voice/{$audio->id}/audio")->assertNotFound();
        $this->asOwner()->get('/projects/blue-harbor/tickets/BH-1/voice/999/audio')->assertNotFound();
    }

    #[Test]
    public function other_workspaces_and_guests_never_get_the_recording(): void
    {
        $this->fakeText('Private.');
        $this->postVoice()->assertCreated();
        $audio = $this->onlyAudio();
        $url = "/projects/blue-harbor/tickets/BH-1/voice/{$audio->id}/audio";

        $stranger = User::factory()->create();
        $other = Workspace::query()->create(['slug' => 'other', 'name' => 'Other', 'owner_user_id' => $stranger->id]);
        $this->actingAs($stranger, 'web')->get($url)->assertNotFound();
        $this->actingAs($stranger, 'web')->postJson("/projects/blue-harbor/tickets/BH-1/voice/{$audio->id}/retry")->assertNotFound();

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($stranger, ['*']);
        app(CurrentWorkspace::class)->set(null);
        $this->getJson("/api/voice-comments/{$audio->id}/audio")->assertNotFound();
        $this->assertSame($other->id, $stranger->homeWorkspace()->id);

        $this->app['auth']->forgetGuards();
        $this->get($url)->assertRedirect(route('login'));
        $this->getJson("/api/voice-comments/{$audio->id}/audio")->assertUnauthorized();
    }

    #[Test]
    public function ticket_api_and_mcp_reads_carry_the_voice_fields(): void
    {
        $this->tilenSays('BH-1', ['body' => 'Typed first'])->assertCreated();
        $this->fakeText('Spoken second.');
        $this->postVoice()->assertCreated();
        Queue::fake();
        $this->postVoice()->assertStatus(202);
        [$done, $pending] = TicketCommentAudio::acrossWorkspaces()->orderBy('id')->get()->all();

        $expected = [
            ['Typed first', false, null, null, null, null],
            ['Spoken second.', true, 'Spoken second.', 'done', 'https://bridge.example.test/api/voice-comments/'.$done->id.'/audio', 12],
            [null, true, null, 'pending', 'https://bridge.example.test/api/voice-comments/'.$pending->id.'/audio', 12],
        ];
        $shape = fn (array $comments) => array_map(fn ($c) => [$c['body'], $c['is_voice'], $c['transcript'], $c['transcription_status'], $c['audio_url'], $c['audio_duration_seconds']], $comments);
        $this->assertSame($expected, $shape($this->getJson('/api/tickets/BH-1')->assertOk()->json('data.comments')));
        $this->assertSame($expected, $shape($this->getJson('/api/tickets/BH-1/comments')->assertOk()->json('data')));

        $workspace = app(CurrentWorkspace::class)->default();
        $token = $this->scopedToken($workspace->owner, $workspace, 'read', 'reader');
        $this->assertSame($expected, $shape($this->tool($token, 'get_ticket', ['key' => 'BH-1'])['data']['comments']));
    }

    #[Test]
    public function a_retracted_voice_comment_hides_its_recording(): void
    {
        $this->fakeText('Oops.');
        $this->post('/api/tickets/BH-1/comments', ['audio' => $this->recording(), 'actor' => self::JANICE], ['Accept' => 'application/json'])->assertCreated();
        $id = TicketComment::query()->sole()->id;
        $this->postJson("/api/comments/$id/retract", ['actor' => self::JANICE])->assertOk()
            ->assertJsonPath('data.is_voice', true)->assertJsonPath('data.audio_url', null)->assertJsonPath('data.transcript', null);
    }
}

/** ffmpeg / ffprobe stand-in: a fixed length, and split() writes `chunks` files whose content is their name. */
class FakeAudioProcessor extends AudioProcessor
{
    public ?float $duration = 12.0;

    public int $chunks = 1;

    public bool $ffmpeg = true;

    public bool $readable = true;

    public function ffmpegAvailable(): bool
    {
        return $this->ffmpeg;
    }

    public function ffprobeAvailable(): bool
    {
        return true;
    }

    public function duration(string $path): ?float
    {
        return $this->duration;
    }

    public function isReadableAudio(string $path): bool
    {
        return $this->readable;
    }

    public function split(string $path, string $dir, int $seconds): array
    {
        $out = [];
        for ($i = 0; $i < $this->chunks; $i++) {
            $file = sprintf('%s/chunk-%03d.mp3', $dir, $i);
            file_put_contents($file, sprintf('chunk-%03d', $i));
            $out[] = $file;
        }

        return $out;
    }
}
