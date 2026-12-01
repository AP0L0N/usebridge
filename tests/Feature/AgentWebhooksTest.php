<?php

namespace Tests\Feature;

use App\Jobs\SendWebhookDelivery;
use App\Models\AgentProfile;
use App\Models\AgentWebhook;
use App\Models\AgentWebhookDelivery;
use App\Models\Project;
use App\Models\Question;
use App\Models\TicketCommentAudio;
use App\Services\Tickets\Actor;
use App\Services\Tickets\TicketService;
use App\Services\Tickets\VoiceComments;
use App\Services\Transcription\AudioProcessor;
use App\Services\Transcription\ChunkedTranscriber;
use App\Services\Transcription\OpenRouterTranscriber;
use App\Services\Transcription\VocabularyPrompt;
use App\Services\Webhooks\WebhookDispatcher;
use App\Services\Webhooks\WebhookSender;
use App\Services\Webhooks\WebhookSigner;
use App\Support\Workspaces\CurrentWorkspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\McpHelpers;
use Tests\Concerns\TicketHelpers;
use Tests\Concerns\WebhookHelpers;
use Tests\TestCase;

/** Outgoing agent webhooks: which change pings whom, the payload and signature, and the delivery / retry rules. */
class AgentWebhooksTest extends TestCase
{
    use McpHelpers, RefreshDatabase, TicketHelpers, WebhookHelpers;

    private const TOMMY = 'agent-tommy';

    private const SHODAN = 'agent-shodan';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTickets();
        $this->fakeWebhooks();
        foreach ([self::JANICE, self::TOMMY, self::SHODAN, self::CAPTAIN] as $agent) {
            $this->hook($agent);
        }
        $this->api();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function a_new_ticket_pings_the_pm_and_the_assignee_with_a_signed_payload(): void
    {
        $ticket = $this->newTicket(['actor' => self::CAPTAIN, 'assignee' => self::TOMMY, 'title' => 'Ship the brief', 'description' => "**Bold** start\n\nthen more"]);

        $this->assertSame([self::JANICE => ['pm'], self::TOMMY => ['assignee']], $this->recipientsOf(WebhookDispatcher::TICKET_CREATED));
        $janice = $this->received(WebhookDispatcher::TICKET_CREATED)[0];
        $this->assertSame(self::JANICE, $janice['agent']);
        $request = $janice['request'];
        $payload = $janice['payload'];
        $delivery = AgentWebhookDelivery::query()->where('agent_id', self::JANICE)->sole();

        // Headers: event, idempotency key, user agent, JSON, and a Stripe-style signature over the exact body sent.
        $this->assertSame('POST', $request->method());
        $this->assertSame(self::urlFor(self::JANICE), $request->url());
        $this->assertSame(WebhookDispatcher::TICKET_CREATED, $request->header('Bridge-Event')[0]);
        $this->assertSame($delivery->uuid, $request->header('Bridge-Delivery')[0]);
        $this->assertSame('Bridge-Webhooks/1', $request->header('User-Agent')[0]);
        $this->assertStringStartsWith('application/json', $request->header('Content-Type')[0]);
        $signature = $request->header('Bridge-Signature')[0];
        $now = Carbon::now()->getTimestamp();
        $this->assertSame('t='.$now.',v1='.hash_hmac('sha256', $now.'.'.$request->body(), self::secretFor(self::JANICE)), $signature);
        $this->assertTrue(WebhookSigner::verify(self::secretFor(self::JANICE), $signature, $request->body(), $now));
        $this->assertFalse(WebhookSigner::verify(self::secretFor(self::TOMMY), $signature, $request->body(), $now));
        $this->assertFalse(WebhookSigner::verify(self::secretFor(self::JANICE), $signature, $request->body().' ', $now));

        $this->assertSame([
            'id' => $delivery->uuid,
            'type' => 'ticket.created',
            'created_at' => '2026-10-29T09:00:00Z',
            'project_id' => self::BH,
            'project_name' => 'Blue Harbor',
            'ticket' => ['id' => $ticket['id'], 'ref' => 'BH-1', 'title' => 'Ship the brief', 'status' => 'todo',
                'url' => 'https://bridge.example.test/projects/blue-harbor/tickets/BH-1'],
            'actor' => ['type' => 'agent', 'id' => self::CAPTAIN, 'name' => 'Captain William Diego'],
            'recipient_agent_id' => self::JANICE,
            'recipient_roles' => ['pm'],
            'excerpt' => 'Bold start then more',
            'url' => 'https://bridge.example.test/projects/blue-harbor/tickets/BH-1',
            'data' => ['status' => 'todo', 'priority' => 'p3', 'assignee' => ['type' => 'agent', 'id' => self::TOMMY, 'name' => 'Tommy Suarez']],
        ], array_diff_key($payload, ['event_id' => true]));
        // One event id for every recipient of the same change; one delivery id each.
        $tommy = $this->received(WebhookDispatcher::TICKET_CREATED)[1]['payload'];
        $this->assertSame($payload['event_id'], $tommy['event_id']);
        $this->assertNotSame($payload['id'], $tommy['id']);

        // The delivery log row.
        $this->assertSame([AgentWebhookDelivery::DELIVERED, 1, 200, null, 'ticket.created'], [$delivery->status, $delivery->attempts, $delivery->last_status_code, $delivery->last_error, $delivery->event]);
        $this->assertNotNull($delivery->delivered_at);
        $this->assertNull($delivery->next_retry_at);
        $this->assertSame($payload, $delivery->payload);
        $hook = AgentWebhook::query()->where('agent_id', self::JANICE)->sole();
        $this->assertSame([200, 'delivered'], [$hook->last_status_code, $hook->last_status]);
    }

    #[Test]
    public function the_acting_agent_never_pings_itself_but_the_pm_still_hears_about_it(): void
    {
        // The PM creates a ticket for Tommy: only Tommy hears about it.
        $this->newTicket(['actor' => self::JANICE, 'assignee' => self::TOMMY]);
        $this->assertSame([self::TOMMY => ['assignee']], $this->recipientsOf(WebhookDispatcher::TICKET_CREATED));

        // Tommy moves his own ticket: only the PM gets ticket.status_changed, with from/to.
        $this->postJson('/api/tickets/BH-1/move', ['status' => 'in_progress', 'actor' => self::TOMMY])->assertOk();
        $this->assertSame([self::JANICE => ['pm']], $this->recipientsOf(WebhookDispatcher::STATUS_CHANGED));
        $this->assertSame(['from' => 'todo', 'to' => 'in_progress', 'from_label' => 'To do', 'to_label' => 'In progress'],
            $this->received(WebhookDispatcher::STATUS_CHANGED)[0]['payload']['data']);
        $this->assertSame(['type' => 'agent', 'id' => self::TOMMY, 'name' => 'Tommy Suarez'], $this->received(WebhookDispatcher::STATUS_CHANGED)[0]['payload']['actor']);

        // Reordering inside the column is no status change.
        $this->newTicket(['actor' => self::JANICE, 'status' => 'in_progress']);
        $this->postJson('/api/tickets/BH-1/move', ['status' => 'in_progress', 'position' => 1, 'actor' => self::TOMMY])->assertOk();
        $this->assertCount(1, $this->received(WebhookDispatcher::STATUS_CHANGED));
    }

    #[Test]
    public function a_pm_who_is_also_the_assignee_gets_one_delivery_with_both_roles(): void
    {
        $this->newTicket(['actor' => self::CAPTAIN, 'assignee' => self::JANICE]);

        $this->assertSame([self::JANICE => ['pm', 'assignee']], $this->recipientsOf(WebhookDispatcher::TICKET_CREATED));
        $this->assertSame(1, AgentWebhookDelivery::query()->where('event', WebhookDispatcher::TICKET_CREATED)->count());
    }

    #[Test]
    public function reassigning_pings_the_pm_the_new_and_the_previous_assignee(): void
    {
        $this->newTicket(['actor' => self::JANICE, 'assignee' => self::TOMMY]);
        $this->patchJson('/api/tickets/BH-1', ['assignee' => self::SHODAN, 'actor' => self::CAPTAIN])->assertOk();

        $this->assertSame([self::JANICE => ['pm'], self::SHODAN => ['assignee'], self::TOMMY => ['previous_assignee']],
            $this->recipientsOf(WebhookDispatcher::TICKET_ASSIGNED));
        $data = $this->received(WebhookDispatcher::TICKET_ASSIGNED)[0]['payload']['data'];
        $this->assertSame([self::TOMMY, self::SHODAN], [$data['from']['id'], $data['to']['id']]);

        // Reassigning to a person: no agent assignee left, the PM and the previous assignee still hear it.
        $this->patchJson('/api/tickets/BH-1', ['assignee' => 'owner', 'actor' => self::CAPTAIN])->assertOk();
        $last = array_slice($this->received(WebhookDispatcher::TICKET_ASSIGNED), -2);
        $this->assertSame([[self::JANICE, ['pm']], [self::SHODAN, ['previous_assignee']]], array_map(fn ($r) => [$r['agent'], $r['payload']['recipient_roles']], $last));
    }

    #[Test]
    public function a_web_change_by_a_person_fires_too_and_the_mcp_path_fires_the_same_way(): void
    {
        $this->asOwner()->postJson('/projects/blue-harbor/tickets', ['title' => 'From the board'])->assertCreated();
        $created = $this->received(WebhookDispatcher::TICKET_CREATED);
        $this->assertSame([self::JANICE], array_column($created, 'agent'));
        $this->assertSame(['type' => 'human', 'id' => Actor::TILEN], array_intersect_key($created[0]['payload']['actor'], ['type' => 1, 'id' => 1]));

        $token = $this->workspaceUser()->createToken(self::TOMMY, ['*'])->plainTextToken;
        $this->tool($token, 'move_ticket', ['key' => 'BH-1', 'status' => 'in_progress']);
        $this->assertSame([self::JANICE => ['pm']], $this->recipientsOf(WebhookDispatcher::STATUS_CHANGED));
    }

    #[Test]
    public function only_the_owners_comments_fire_the_comment_event(): void
    {
        $this->newTicket(['actor' => self::JANICE, 'assignee' => self::TOMMY]);

        // Agent comments (API) never fire it.
        $this->postJson('/api/tickets/BH-1/comments', ['body' => 'Agent note', 'actor' => self::CAPTAIN])->assertCreated();
        $this->assertSame([], $this->received(WebhookDispatcher::COMMENT_CREATED));
        // A member of the workspace is a person, but not the owner.
        $this->actingAs($this->workspaceUser(), 'web')->postJson('/projects/blue-harbor/tickets/BH-1/comments', ['body' => 'Member note'])->assertCreated();
        $this->assertSame([], $this->received(WebhookDispatcher::COMMENT_CREATED));

        $comment = $this->tilenSays('BH-1', ['body' => 'Please use **the blue one**', 'is_owner_input' => true])->assertCreated()->json('data.id');
        $this->assertSame([self::JANICE => ['pm'], self::TOMMY => ['assignee']], $this->recipientsOf(WebhookDispatcher::COMMENT_CREATED));
        $payload = $this->received(WebhookDispatcher::COMMENT_CREATED)[0]['payload'];
        $this->assertSame(['comment_id' => $comment, 'is_voice' => false, 'to_pm' => true, 'input_choice' => null], $payload['data']);
        $this->assertSame('Please use the blue one', $payload['excerpt']);
        $this->assertSame('human', $payload['actor']['type']);

        $this->tilenSays('BH-1', ['body' => 'Just a note'])->assertCreated();
        $this->assertFalse($this->received(WebhookDispatcher::COMMENT_CREATED)[2]['payload']['data']['to_pm']);
    }

    #[Test]
    public function a_voice_comment_fires_only_once_its_transcript_is_written(): void
    {
        Storage::fake('local');
        config(['services.openrouter.key' => 'fake-key-for-tests']);
        $this->app->instance(AudioProcessor::class, new class extends AudioProcessor
        {
            public function ffmpegAvailable(): bool
            {
                return false;
            }

            public function ffprobeAvailable(): bool
            {
                return true;
            }

            public function duration(string $path): ?float
            {
                return 8.0;
            }

            public function isReadableAudio(string $path): bool
            {
                return true;
            }
        });
        Http::fake([OpenRouterTranscriber::ENDPOINT => Http::response(['text' => 'Go with the blue one.', 'usage' => ['seconds' => 8]])]);
        $this->newTicket(['actor' => self::JANICE, 'assignee' => self::TOMMY]);
        Queue::fake();

        $file = UploadedFile::fake()->createWithContent('voice.m4a', str_repeat("\0", 4096))->mimeType('audio/mp4');
        $this->asOwner()->post('/projects/blue-harbor/tickets/BH-1/comments', ['audio' => $file, 'is_owner_input' => '1'], ['Accept' => 'application/json'])->assertStatus(202);
        $this->assertSame([], $this->received(WebhookDispatcher::COMMENT_CREATED));
        $this->assertSame(0, AgentWebhookDelivery::query()->where('event', WebhookDispatcher::COMMENT_CREATED)->count());

        $audio = TicketCommentAudio::acrossWorkspaces()->sole();
        app(VoiceComments::class)->transcribe($audio, app(ChunkedTranscriber::class), app(VocabularyPrompt::class));
        $deliveries = AgentWebhookDelivery::query()->where('event', WebhookDispatcher::COMMENT_CREATED)->orderBy('agent_id')->get();
        $this->assertSame([self::JANICE, self::TOMMY], $deliveries->pluck('agent_id')->all());
        $this->assertSame(['comment_id' => $audio->fresh()->ticket_comment_id, 'is_voice' => true, 'to_pm' => true, 'input_choice' => null], $deliveries[0]->payload['data']);
        $this->assertSame('Go with the blue one.', $deliveries[0]->payload['excerpt']);
        Queue::assertPushed(SendWebhookDelivery::class, 2);
    }

    #[Test]
    public function answering_a_question_pings_the_pm_and_the_agent_that_asked(): void
    {
        $ticket = $this->waitingTicket(['actor' => self::TOMMY]);
        $id = 'q-'.$ticket['id'];

        $this->asOwner()->postJson("/projects/blue-harbor/questions/$id/answer", ['choice' => 'Yes', 'text' => 'Ship it'])->assertCreated();

        $this->assertSame([self::JANICE => ['pm'], self::TOMMY => ['asker']], $this->recipientsOf(WebhookDispatcher::QUESTION_ANSWERED));
        $data = $this->received(WebhookDispatcher::QUESTION_ANSWERED)[0]['payload']['data'];
        $this->assertSame([$id, 'Approve the copy?', 'Yes', 'Ship it', false], [$data['question_id'], $data['question'], $data['answer_choice'], $data['answer_text'], $data['is_voice']]);
        // The answer is also the owner's comment, flagged to the PM (Tommy created it but is not assigned).
        $this->assertSame([self::JANICE => ['pm']], $this->recipientsOf(WebhookDispatcher::COMMENT_CREATED));
        $this->assertTrue($this->received(WebhookDispatcher::COMMENT_CREATED)[0]['payload']['data']['to_pm']);

        // A plain (not to-the-PM) comment answers nothing.
        $this->tilenSays($ticket['key'], ['body' => 'Aside'])->assertCreated();
        $this->assertCount(2, $this->received(WebhookDispatcher::QUESTION_ANSWERED));
    }

    #[Test]
    public function a_legacy_question_answer_pings_the_pm_and_the_asking_agent(): void
    {
        $question = app(CurrentWorkspace::class)->runAs(app(CurrentWorkspace::class)->default(), fn () => Question::query()->create([
            'id' => 'q-legacy-1', 'project_id' => self::BH, 'text' => 'Launch on Monday?', 'type' => 'yesno', 'asked_by' => self::TOMMY,
        ]));

        $this->asOwner()->post("/projects/blue-harbor/questions/{$question->id}/answer", ['answer_choice' => 'yes'])->assertRedirect();

        $this->assertSame([self::JANICE => ['pm'], self::TOMMY => ['asker']], $this->recipientsOf(WebhookDispatcher::QUESTION_ANSWERED));
        $payload = $this->received(WebhookDispatcher::QUESTION_ANSWERED)[0]['payload'];
        $this->assertSame(['q-legacy-1', 'yes', null], [$payload['data']['question_id'], $payload['data']['answer_choice'], $payload['data']['answer_text']]);
        $this->assertNull($payload['ticket']);
    }

    #[Test]
    public function an_owner_instruction_edit_pings_only_that_agent_and_a_sync_never_does(): void
    {
        // The profile uses a usage id; its Bridge agent is found by name (agent-shodan is "Shodan").
        $profile = ['agent_id' => '5b79509e-da30-43eb-a944-a73c98593b18', 'name' => 'Shodan', 'title' => 'Lead Developer', 'description' => 'You are Shodan.'];
        $owner = $this->workspaceOwner()->createToken('sync', ['boards:read', 'agents:write'])->plainTextToken;
        $this->bearer($owner, 'POST', '/api/agent-profiles', ['profiles' => [$profile]])->assertOk();
        $this->assertSame(0, AgentWebhookDelivery::query()->count());

        $text = "You are Shodan, the lead developer.\n".str_repeat('Keep the build green. ', 30);
        $this->asOwner()->postJson('/usage/agents/'.$profile['agent_id'].'/instructions', ['description' => $text])->assertCreated();

        $this->assertSame([self::SHODAN => ['self']], $this->recipientsOf(WebhookDispatcher::INSTRUCTIONS_UPDATED));
        $payload = $this->received(WebhookDispatcher::INSTRUCTIONS_UPDATED)[0]['payload'];
        $this->assertSame(280, mb_strlen($payload['excerpt']));
        $this->assertStringEndsWith('…', $payload['excerpt']);
        $this->assertSame([$profile['agent_id'], 1, 'pending', hash('sha256', $text), AgentProfile::hashOf('You are Shodan.'), mb_strlen($text)],
            array_values(array_intersect_key($payload['data'], array_flip(['profile_agent_id', 'revision', 'status', 'description_hash', 'previous_hash', 'length']))));
        $this->assertNull($payload['project_id']);

        // The daily sync applying it, and a roster sync, send nothing.
        $edit = $payload['data']['edit_id'];
        $this->bearer($owner, 'POST', "/api/agent-instruction-edits/$edit/applied", ['description_hash' => hash('sha256', $text)])->assertOk();
        $this->bearer($owner, 'POST', '/api/agents/sync', ['agents' => [['agent_id' => $profile['agent_id'], 'full_name' => 'Shodan · Lead Developer', 'section' => 'Dev', 'section_order' => 1, 'description' => 'Reset']]])->assertOk();
        $this->assertSame(1, AgentWebhookDelivery::query()->count());
    }

    #[Test]
    public function disabled_and_event_filtered_webhooks_are_skipped_silently(): void
    {
        $this->hook(self::TOMMY, ['enabled' => false]);
        $this->hook(self::JANICE, ['events' => [WebhookDispatcher::STATUS_CHANGED]]);

        $this->newTicket(['actor' => self::CAPTAIN, 'assignee' => self::TOMMY]);
        $this->assertSame(0, AgentWebhookDelivery::query()->count());

        $this->postJson('/api/tickets/BH-1/move', ['status' => 'done', 'actor' => self::CAPTAIN])->assertOk();
        $this->assertSame([self::JANICE => ['pm']], $this->recipientsOf(WebhookDispatcher::STATUS_CHANGED));

        config(['bridge.webhooks.enabled' => false]);
        $this->postJson('/api/tickets/BH-1/move', ['status' => 'todo', 'actor' => self::CAPTAIN])->assertOk();
        $this->assertSame(1, AgentWebhookDelivery::query()->count());
    }

    #[Test]
    public function nothing_is_sent_for_a_rolled_back_change_and_it_waits_for_the_commit(): void
    {
        $project = Project::query()->findOrFail(self::BH);
        try {
            DB::transaction(function () use ($project) {
                app(TicketService::class)->create($project, ['title' => 'Never', 'assignee' => self::TOMMY], new Actor(self::CAPTAIN, 'agent', 'api'));
                $this->assertSame(0, AgentWebhookDelivery::query()->count());
                throw new RuntimeException('roll back');
            });
        } catch (RuntimeException) {
        }
        $this->assertSame(0, AgentWebhookDelivery::query()->count());
        $this->assertSame([], $this->received());
    }

    #[Test]
    public function reads_config_changes_tests_and_deliveries_trigger_no_events(): void
    {
        $this->newTicket(['actor' => self::CAPTAIN]);
        $count = AgentWebhookDelivery::query()->count();

        $this->getJson('/api/tickets/BH-1')->assertOk();
        $this->getJson('/api/projects/'.self::BH.'/board')->assertOk();
        $this->hook(self::JANICE, ['enabled' => true, 'url' => 'https://other.hooks.test/in']);
        $this->asOwner()->getJson('/agents/webhooks?agent='.self::JANICE)->assertOk();
        $this->assertSame($count, AgentWebhookDelivery::query()->count());

        $this->asOwner()->postJson('/agents/webhooks/'.self::JANICE.'/test')->assertStatus(202);
        $this->assertSame([WebhookDispatcher::TEST], AgentWebhookDelivery::query()->where('id', '>', $count)->pluck('event')->all());
    }

    #[Test]
    public function retryable_failures_back_off_and_re_sign_each_attempt(): void
    {
        Queue::fake();
        $this->webhooksRespond(Http::sequence()->push('', 503)->push('', 429)->push('', 200));
        $this->newTicket(['actor' => self::CAPTAIN]);
        $delivery = AgentWebhookDelivery::query()->sole();
        $sender = app(WebhookSender::class);

        $sender->attempt($delivery->id);
        $delivery->refresh();
        $this->assertSame([AgentWebhookDelivery::PENDING, 1, 503, 'HTTP 503'], [$delivery->status, $delivery->attempts, $delivery->last_status_code, $delivery->last_error]);
        $this->assertTrue($delivery->next_retry_at->equalTo(Carbon::now()->addSeconds(60)));
        Queue::assertPushed(SendWebhookDelivery::class, fn (SendWebhookDelivery $job) => $job->deliveryId === $delivery->id && $job->delay === 60);
        $this->assertSame('retrying', AgentWebhook::query()->where('agent_id', self::JANICE)->value('last_status'));

        $this->travel(61)->seconds();
        $sender->attempt($delivery->id);
        $this->assertTrue($delivery->refresh()->next_retry_at->equalTo(Carbon::now()->addSeconds(300)));
        Queue::assertPushed(SendWebhookDelivery::class, fn (SendWebhookDelivery $job) => $job->delay === 300);

        $this->travel(301)->seconds();
        $sender->attempt($delivery->id);
        $delivery->refresh();
        $this->assertSame([AgentWebhookDelivery::DELIVERED, 3, 200, null, null], [$delivery->status, $delivery->attempts, $delivery->last_status_code, $delivery->last_error, $delivery->next_retry_at]);

        // Same delivery id every time, a fresh t (and so a fresh signature) on each attempt, all valid for the body.
        $sent = $this->received();
        $this->assertSame([$delivery->uuid], array_values(array_unique(array_map(fn ($r) => $r['request']->header('Bridge-Delivery')[0], $sent))));
        $stamps = array_map(fn ($r) => (int) substr(explode(',', $r['request']->header('Bridge-Signature')[0])[0], 2), $sent);
        $this->assertCount(3, array_unique($stamps));
        foreach ($sent as $i => $r) {
            $this->assertTrue(WebhookSigner::verify(self::secretFor(self::JANICE), $r['request']->header('Bridge-Signature')[0], $r['request']->body(), $stamps[$i]));
        }
    }

    #[Test]
    public function timeouts_retry_until_the_last_attempt_then_fail(): void
    {
        Queue::fake();
        $this->webhooksRespond(Http::failedConnection('cURL error 28: Operation timed out for https://agent-janice.hooks.test/in'));
        $this->newTicket(['actor' => self::CAPTAIN]);
        $delivery = AgentWebhookDelivery::query()->sole();

        foreach (WebhookSender::backoff() as $seconds) {
            app(WebhookSender::class)->attempt($delivery->id);
            $this->assertSame([AgentWebhookDelivery::PENDING, 'Timed out'], [$delivery->refresh()->status, $delivery->last_error]);
            Queue::assertPushed(SendWebhookDelivery::class, fn (SendWebhookDelivery $job) => $job->delay === $seconds);
        }
        app(WebhookSender::class)->attempt($delivery->id);
        $delivery->refresh();
        $this->assertSame([AgentWebhookDelivery::FAILED, 6, null, 'Timed out', null], [$delivery->status, $delivery->attempts, $delivery->last_status_code, $delivery->last_error, $delivery->next_retry_at]);
        $this->assertSame(6, WebhookSender::maxAttempts());
        $this->assertSame([60, 300, 900, 3600, 21600], WebhookSender::backoff());
        $this->assertStringNotContainsString('hooks.test', (string) $delivery->last_error);
    }

    #[Test]
    public function other_client_errors_and_gone_fail_at_once_without_disabling_the_webhook(): void
    {
        foreach ([404 => 'HTTP 404 (not retried)', 410 => 'HTTP 410 (not retried)', 301 => 'HTTP 301 (not retried)'] as $code => $error) {
            Queue::fake();
            $this->webhooksRespond(Http::response('', $code));
            AgentWebhookDelivery::query()->delete();
            $this->newTicket(['actor' => self::CAPTAIN]);
            $delivery = AgentWebhookDelivery::query()->sole();
            app(WebhookSender::class)->attempt($delivery->id);
            $delivery->refresh();
            $this->assertSame([AgentWebhookDelivery::FAILED, 1, $code, $error], [$delivery->status, $delivery->attempts, $delivery->last_status_code, $delivery->last_error]);
            Queue::assertPushed(SendWebhookDelivery::class, 1); // only the first attempt, no retry
            $this->assertTrue(AgentWebhook::query()->where('agent_id', self::JANICE)->value('enabled'));
        }
    }

    #[Test]
    public function the_address_is_checked_again_at_delivery_time(): void
    {
        Queue::fake();
        $this->newTicket(['actor' => self::CAPTAIN]);
        $delivery = AgentWebhookDelivery::query()->sole();
        $this->dns['agent-janice.hooks.test'] = ['93.184.216.34', '10.1.2.3']; // DNS changed after the URL was saved

        app(WebhookSender::class)->attempt($delivery->id);

        $delivery->refresh();
        $this->assertSame([AgentWebhookDelivery::FAILED, 'Not sent: The URL points to a private or reserved address.'], [$delivery->status, $delivery->last_error]);
        $this->assertSame([], $this->received());
    }

    #[Test]
    public function a_webhook_disabled_or_removed_before_delivery_sends_nothing(): void
    {
        Queue::fake();
        $this->newTicket(['actor' => self::CAPTAIN]);
        $delivery = AgentWebhookDelivery::query()->sole();
        $this->hook(self::JANICE, ['enabled' => false]);

        app(WebhookSender::class)->attempt($delivery->id);

        $this->assertSame([AgentWebhookDelivery::FAILED, 0], [$delivery->refresh()->status, $delivery->attempts]);
        $this->assertSame([], $this->received());
    }

    #[Test]
    public function the_prune_command_drops_old_finished_deliveries(): void
    {
        Queue::fake();
        $this->newTicket(['actor' => self::CAPTAIN, 'assignee' => self::TOMMY]);
        $this->newTicket(['actor' => self::CAPTAIN]);
        [$old, $pendingOld, $fresh] = AgentWebhookDelivery::query()->orderBy('id')->get()->all();
        $old->forceFill(['status' => AgentWebhookDelivery::DELIVERED, 'created_at' => now()->subDays(31)])->save();
        $pendingOld->forceFill(['created_at' => now()->subDays(31)])->save();

        $this->artisan('bridge:webhooks-prune --dry-run')->expectsOutputToContain('would delete 1')->assertSuccessful();
        $this->assertSame(3, AgentWebhookDelivery::query()->count());
        $this->artisan('bridge:webhooks-prune')->expectsOutputToContain('Deleted 1')->assertSuccessful();
        $this->assertSame([$pendingOld->id, $fresh->id], AgentWebhookDelivery::query()->orderBy('id')->pluck('id')->all());
    }
}
