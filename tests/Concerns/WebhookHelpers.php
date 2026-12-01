<?php

namespace Tests\Concerns;

use App\Models\Agent;
use App\Models\AgentWebhook;
use App\Services\Webhooks\AgentWebhooks;
use App\Services\Webhooks\HostResolver;
use App\Support\Workspaces\CurrentWorkspace;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/**
 * Agent webhooks in tests: no DNS (a fixed resolver: *.hooks.test is public, anything in $this->dns overrides it), no
 * real HTTP (Http::fake + preventStrayRequests), and the deliveries an agent's URL received.
 */
trait WebhookHelpers
{
    /** @var array<string, list<string>> host => addresses */
    public array $dns = [];

    protected function fakeWebhooks(int $status = 200): void
    {
        $this->app->instance(HostResolver::class, new class($this) extends HostResolver
        {
            public function __construct(private readonly object $test) {}

            public function resolve(string $host): array
            {
                return $this->test->dns[$host] ?? (str_ends_with($host, '.hooks.test') ? ['93.184.216.34'] : []);
            }
        });
        $this->webhooksRespond(Http::response('', $status));
    }

    /** Replace the fake answer of every *.hooks.test URL (a fresh Http factory: earlier stubs would win otherwise). */
    protected function webhooksRespond(mixed $response): void
    {
        Http::swap(new Factory($this->app['events']));
        Http::preventStrayRequests();
        Http::fake(['*.hooks.test/*' => $response]);
    }

    protected static function secretFor(string $agentId): string
    {
        return 'test-secret-'.$agentId.'-0123456789';
    }

    protected static function urlFor(string $agentId): string
    {
        return 'https://'.$agentId.'.hooks.test/in';
    }

    /** A webhook for $agentId (in the default workspace), saved through the service like the UI and API do. */
    protected function hook(string $agentId, array $input = []): AgentWebhook
    {
        $current = app(CurrentWorkspace::class);

        return $current->runAs($current->default(), fn () => app(AgentWebhooks::class)->save(Agent::query()->findOrFail($agentId),
            ['url' => self::urlFor($agentId), 'secret' => self::secretFor($agentId), ...$input])['webhook']);
    }

    /**
     * Webhook POSTs received so far, in order.
     *
     * @return list<array{agent: string, request: HttpRequest, payload: array<string, mixed>}>
     */
    protected function received(?string $type = null): array
    {
        $out = [];
        foreach (Http::recorded() as [$request]) {
            $host = (string) parse_url($request->url(), PHP_URL_HOST);
            if (! str_ends_with($host, '.hooks.test')) {
                continue;
            }
            $payload = json_decode($request->body(), true);
            if ($type === null || $payload['type'] === $type) {
                $out[] = ['agent' => substr($host, 0, -strlen('.hooks.test')), 'request' => $request, 'payload' => $payload];
            }
        }

        return $out;
    }

    /** @return array<string, list<string>> recipient agent => roles, for one event type */
    protected function recipientsOf(string $type): array
    {
        $out = [];
        foreach ($this->received($type) as $r) {
            $out[$r['agent']] = $r['payload']['recipient_roles'];
        }
        ksort($out);

        return $out;
    }
}
