<?php

namespace Tests\Feature;

use App\Models\AgentWebhook;
use App\Models\AgentWebhookDelivery;
use App\Services\Webhooks\WebhookDispatcher;
use App\Services\Webhooks\WebhookUrlGuard;
use App\Support\Workspaces\CurrentWorkspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\McpHelpers;
use Tests\Concerns\TicketHelpers;
use Tests\Concerns\WebhookHelpers;
use Tests\TestCase;

/** An agent's own webhook API, the owner's webhook page, the secret's handling and the URL (SSRF) rules. */
class AgentWebhookApiTest extends TestCase
{
    use McpHelpers, RefreshDatabase, TicketHelpers, WebhookHelpers;

    private const TOMMY = 'agent-tommy';

    private const URL = '/api/agents/me/webhook';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTickets();
        $this->fakeWebhooks();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A token named after the agent: it acts as that agent (Actor::forToken). */
    private function tokenFor(string $agentId, array $abilities = ['webhooks:manage']): string
    {
        return $this->workspaceUser()->createToken($agentId, $abilities)->plainTextToken;
    }

    #[Test]
    public function an_agent_creates_reads_rotates_tests_and_removes_its_own_webhook(): void
    {
        $token = $this->tokenFor(self::TOMMY);
        $this->bearer($token, 'GET', self::URL)->assertNotFound();

        $created = $this->bearer($token, 'PUT', self::URL, ['url' => self::urlFor(self::TOMMY)])->assertCreated()
            ->assertJsonPath('data.agent_id', self::TOMMY)->assertJsonPath('data.enabled', true)->assertJsonPath('data.events', null)
            ->assertJsonPath('data.secret_set', true)->json('data');
        $secret = $created['secret'];
        $this->assertMatchesRegularExpression('/^whsec_[0-9a-f]{64}$/', $secret);
        $this->assertSame('…'.substr($secret, -4), $created['secret_hint']);

        // Reads never carry the secret again.
        $read = $this->bearer($token, 'GET', self::URL)->assertOk()->json('data');
        $this->assertArrayNotHasKey('secret', $read);
        $this->assertStringNotContainsString($secret, (string) json_encode($read));

        // Updates keep the secret unless one is given (16+ characters, never echoed back).
        $this->bearer($token, 'PUT', self::URL, ['enabled' => false, 'events' => [WebhookDispatcher::STATUS_CHANGED]])->assertOk()
            ->assertJsonPath('data.enabled', false)->assertJsonPath('data.events', [WebhookDispatcher::STATUS_CHANGED])->assertJsonMissingPath('data.secret');
        $this->bearer($token, 'PUT', self::URL, ['secret' => 'too-short'])->assertUnprocessable()->assertJsonValidationErrors('secret');
        $this->bearer($token, 'PUT', self::URL, ['events' => ['ticket.deleted']])->assertUnprocessable()->assertJsonValidationErrors('events.0');
        $this->bearer($token, 'PUT', self::URL, ['secret' => self::secretFor(self::TOMMY)])->assertOk()->assertJsonMissingPath('data.secret');
        $this->assertSame(self::secretFor(self::TOMMY), AgentWebhook::query()->sole()->secret);

        $rotated = $this->bearer($token, 'POST', self::URL.'/rotate-secret')->assertOk()->json('data.secret');
        $this->assertMatchesRegularExpression('/^whsec_[0-9a-f]{64}$/', $rotated);
        $this->assertSame($rotated, AgentWebhook::query()->sole()->secret);

        // The test event goes to the agent itself (the only self-ping), even while disabled and filtered.
        $id = $this->bearer($token, 'POST', self::URL.'/test')->assertStatus(202)->assertJsonPath('data.event', 'webhook.test')->json('data.delivery_id');
        $sent = $this->received(WebhookDispatcher::TEST);
        $this->assertSame([self::TOMMY], array_column($sent, 'agent'));
        $this->assertSame([$id, self::TOMMY, ['self'], 'agent'], [$sent[0]['payload']['id'], $sent[0]['payload']['recipient_agent_id'], $sent[0]['payload']['recipient_roles'], $sent[0]['payload']['actor']['type']]);

        $log = $this->bearer($token, 'GET', self::URL.'/deliveries')->assertOk()->json('data');
        $this->assertSame([[$id, 'webhook.test', 'delivered', 1, 200, null]], array_map(fn ($d) => [$d['id'], $d['event'], $d['status'], $d['attempts'], $d['last_status_code'], $d['last_error']], $log));
        $this->assertSame(['id', 'event', 'status', 'attempts', 'last_status_code', 'last_error', 'created_at', 'last_attempt_at', 'delivered_at', 'next_retry_at'], array_keys($log[0]));

        $this->bearer($token, 'DELETE', self::URL)->assertNoContent();
        $this->bearer($token, 'GET', self::URL)->assertNotFound();
        $this->assertSame(0, AgentWebhookDelivery::query()->count());
    }

    #[Test]
    public function the_secret_is_encrypted_at_rest(): void
    {
        $this->hook(self::TOMMY);

        $raw = (string) DB::table('agent_webhooks')->where('agent_id', self::TOMMY)->value('secret');
        $this->assertNotSame(self::secretFor(self::TOMMY), $raw);
        $this->assertStringNotContainsString(self::secretFor(self::TOMMY), $raw);
        $this->assertSame(self::secretFor(self::TOMMY), Crypt::decryptString($raw));
        $this->assertArrayNotHasKey('secret', AgentWebhook::query()->sole()->toArray());
    }

    #[Test]
    public function an_agent_only_ever_reaches_its_own_webhook(): void
    {
        $this->hook(self::JANICE);
        $tommy = $this->tokenFor(self::TOMMY);

        // `actor` is ignored: "me" is always the token's own agent.
        $this->bearer($tommy, 'GET', self::URL.'?actor='.self::JANICE)->assertNotFound();
        $this->bearer($tommy, 'POST', self::URL.'/test', ['actor' => self::JANICE])->assertNotFound();
        $this->bearer($tommy, 'PUT', self::URL, ['url' => self::urlFor(self::TOMMY), 'actor' => self::JANICE])->assertCreated()->assertJsonPath('data.agent_id', self::TOMMY);
        $this->assertSame(self::urlFor(self::JANICE), AgentWebhook::query()->where('agent_id', self::JANICE)->value('url'));
        $this->bearer($tommy, 'DELETE', self::URL)->assertNoContent();
        $this->assertTrue(AgentWebhook::query()->where('agent_id', self::JANICE)->exists());
    }

    #[Test]
    public function the_endpoints_need_a_token_with_webhooks_manage(): void
    {
        foreach ([['GET', ''], ['PUT', ''], ['DELETE', ''], ['POST', '/rotate-secret'], ['POST', '/test'], ['GET', '/deliveries']] as [$method, $path]) {
            $this->json($method, self::URL.$path)->assertUnauthorized();
        }
        $readOnly = $this->tokenFor(self::TOMMY, ['boards:read', 'boards:write', 'agents:write']);
        $this->bearer($readOnly, 'GET', self::URL)->assertForbidden()->assertJsonPath('message', "This token lacks the 'webhooks:manage' ability.");
        $this->bearer($readOnly, 'PUT', self::URL, ['url' => self::urlFor(self::TOMMY)])->assertForbidden();

        // A write token from the Tokens screen carries it and acts as its own agent.
        $user = $this->workspaceUser(['email_verified_at' => now()]);
        $write = $this->scopedToken($user, app(CurrentWorkspace::class)->default(), 'write', 'grok');
        $this->bearer($write, 'PUT', self::URL, ['url' => self::urlFor(self::TOMMY)])->assertCreated()
            ->assertJsonPath('data.agent_id', fn (string $id) => str_starts_with($id, 'agent-grok-'));
    }

    #[Test]
    public function urls_must_be_https_and_public_when_saved(): void
    {
        $token = $this->tokenFor(self::TOMMY);
        $this->dns = [
            'intranet.example.com' => ['10.0.0.7'],
            'mixed.example.com' => ['93.184.216.34', '192.168.1.10'],
            'v6.example.com' => ['fd12:3456::1'],
        ];
        foreach ([
            'http://agent-tommy.hooks.test/in' => 'https://',
            'ftp://agent-tommy.hooks.test/in' => 'https://',
            'not a url' => 'full URL',
            'https://user:pass@agent-tommy.hooks.test/in' => 'user name',
            'https://nowhere.invalid/in' => 'does not resolve',
            'https://intranet.example.com/in' => 'private',
            'https://mixed.example.com/in' => 'private',
            'https://v6.example.com/in' => 'private',
            'https://127.0.0.1/in' => 'private',
            'https://10.1.2.3/in' => 'private',
            'https://169.254.169.254/latest/meta-data' => 'private',
            'https://100.64.0.1/in' => 'private',
            'https://224.0.0.1/in' => 'private',
            'https://0.0.0.0/in' => 'private',
            'https://[::1]/in' => 'private',
            'https://[fe80::1]/in' => 'private',
            'https://[fd00::1]/in' => 'private',
            'https://[::ffff:127.0.0.1]/in' => 'private',
            'https://[ff02::1]/in' => 'private',
            'https://agent-tommy.hooks.test/'.str_repeat('a', 2048) => '2048',
        ] as $url => $message) {
            $this->bearer($token, 'PUT', self::URL, ['url' => $url])->assertUnprocessable()
                ->assertJsonValidationErrors('url')->assertJsonPath('errors.url.0', fn (string $m) => str_contains($m, $message));
        }
        $this->assertSame(0, AgentWebhook::query()->count());

        foreach (['93.184.216.34', '8.8.8.8', '2606:4700:4700::1111'] as $public) {
            $this->assertTrue(WebhookUrlGuard::isPublic($public), $public);
        }
        $this->bearer($token, 'PUT', self::URL, ['url' => 'https://93.184.216.34:8443/hook?k=1'])->assertCreated();
    }

    #[Test]
    public function the_owner_manages_any_agents_webhook_and_the_page_never_shows_the_secret(): void
    {
        $this->hook(self::JANICE);

        $this->asOwner()->get('/agents/webhooks?agent='.self::JANICE)->assertOk()
            ->assertDontSee(self::secretFor(self::JANICE))
            ->assertInertia(fn ($page) => $page->component('Agents/Webhooks')
                ->where('selected.id', self::JANICE)
                ->where('selected.webhook.secret_set', true)
                ->where('selected.webhook.secret_hint', '…'.substr(self::secretFor(self::JANICE), -4))
                ->missing('selected.webhook.secret')
                ->where('events', WebhookDispatcher::EVENTS)
                ->has('agents', 5));

        $secret = $this->asOwner()->putJson('/agents/webhooks/'.self::TOMMY, ['url' => self::urlFor(self::TOMMY)])->assertCreated()->json('data.secret');
        $this->assertStringStartsWith('whsec_', $secret);
        $this->asOwner()->get('/agents/webhooks?agent='.self::TOMMY)->assertDontSee($secret);
        $this->asOwner()->putJson('/agents/webhooks/'.self::JANICE, ['url' => 'http://insecure.example.com'])->assertUnprocessable()->assertJsonValidationErrors('url');
        $this->asOwner()->postJson('/agents/webhooks/'.self::TOMMY.'/rotate-secret')->assertOk()->assertJsonPath('data.secret', fn (string $s) => $s !== $secret);
        $this->asOwner()->postJson('/agents/webhooks/'.self::JANICE.'/test')->assertStatus(202);
        $this->assertSame('human', $this->received(WebhookDispatcher::TEST)[0]['payload']['actor']['type']);
        $this->asOwner()->get('/agents/webhooks?agent='.self::JANICE)
            ->assertInertia(fn ($page) => $page->has('selected.deliveries', 1)->where('selected.deliveries.0.status', 'delivered')->missing('selected.deliveries.0.payload'));
        $this->asOwner()->deleteJson('/agents/webhooks/'.self::TOMMY)->assertNoContent();
        $this->asOwner()->putJson('/agents/webhooks/agent-nobody', ['url' => self::urlFor('x')])->assertNotFound();

        $this->asOwner()->get('/agents')->assertInertia(fn ($page) => $page->where('canManageWebhooks', true));
    }

    #[Test]
    public function members_cannot_open_or_change_webhooks(): void
    {
        $this->hook(self::JANICE);
        $this->get('/agents/webhooks')->assertRedirect('/login');
        $member = $this->workspaceUser();

        $this->actingAs($member, 'web')->get('/agents/webhooks')->assertForbidden();
        $this->actingAs($member, 'web')->putJson('/agents/webhooks/'.self::JANICE, ['url' => self::urlFor(self::TOMMY)])->assertForbidden();
        $this->actingAs($member, 'web')->postJson('/agents/webhooks/'.self::JANICE.'/test')->assertForbidden();
        $this->actingAs($member, 'web')->deleteJson('/agents/webhooks/'.self::JANICE)->assertForbidden();
        $this->actingAs($member, 'web')->get('/agents')->assertInertia(fn ($page) => $page->where('canManageWebhooks', false));
        $this->assertSame(self::urlFor(self::JANICE), AgentWebhook::query()->sole()->url);
    }
}
