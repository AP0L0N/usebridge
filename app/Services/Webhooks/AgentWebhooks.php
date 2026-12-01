<?php

namespace App\Services\Webhooks;

use App\Models\Agent;
use App\Models\AgentWebhook;
use App\Models\AgentWebhookDelivery;
use Closure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * An agent's webhook config (docs/API-WEBHOOKS.md), shared by the agent's own API (Api\AgentWebhookController) and
 * the owner's page (AgentWebhookController). The secret is the caller's (16+ characters) or generated ('whsec_' + 32
 * random bytes as hex); a generated one is returned once, in the response that made it, and never again: views carry
 * secret_set and a hint of its last 4 characters. Saving never sends an event.
 */
final class AgentWebhooks
{
    public const SECRET_PREFIX = 'whsec_';

    public const SECRET_MIN = 16;

    public const DELIVERY_LOG = 50;

    public function __construct(private readonly WebhookUrlGuard $guard) {}

    /** @return array<string, list<mixed>> PUT body: url (required on create), secret?, enabled?, events? */
    public function rules(bool $create): array
    {
        return [
            'url' => [$create ? 'required' : 'sometimes', 'string', 'max:'.WebhookUrlGuard::MAX_LENGTH, $this->urlRule()],
            'secret' => ['sometimes', 'nullable', 'string', 'min:'.self::SECRET_MIN, 'max:255'],
            'enabled' => ['sometimes', 'boolean'],
            'events' => ['sometimes', 'nullable', 'array', 'max:'.count(WebhookDispatcher::EVENTS)],
            'events.*' => ['required', 'string', 'distinct', Rule::in(WebhookDispatcher::EVENTS)],
        ];
    }

    public function find(Agent $agent): ?AgentWebhook
    {
        return AgentWebhook::query()->where('agent_id', $agent->id)->first();
    }

    /**
     * Create or update the agent's webhook from an unvalidated body. secret omitted (or null) on create = generated.
     *
     * @return array{webhook: AgentWebhook, secret: ?string, created: bool} secret: the generated one, else null
     */
    public function save(Agent $agent, array $input): array
    {
        $webhook = $this->find($agent);
        $data = Validator::make($input, $this->rules($webhook === null))->validate();
        $generated = null;
        $webhook ??= new AgentWebhook(['agent_id' => $agent->id, 'workspace_id' => $agent->workspace_id]);
        $created = ! $webhook->exists;

        if (array_key_exists('url', $data)) {
            $webhook->url = trim($data['url']);
        }
        if (filled($data['secret'] ?? null)) {
            $this->setSecret($webhook, (string) $data['secret']);
        } elseif ($created) {
            $this->setSecret($webhook, $generated = self::newSecret());
        }
        if (array_key_exists('enabled', $data)) {
            $webhook->enabled = (bool) $data['enabled'];
        } elseif ($created) {
            $webhook->enabled = true;
        }
        if (array_key_exists('events', $data)) {
            $webhook->events = $data['events'] === null || $data['events'] === [] ? null : array_values(array_intersect(WebhookDispatcher::EVENTS, $data['events']));
        }
        $webhook->save();

        return ['webhook' => $webhook->refresh(), 'secret' => $generated, 'created' => $created];
    }

    /** A new generated secret, returned once; the old one stops working at once. */
    public function rotate(AgentWebhook $webhook): string
    {
        $this->setSecret($webhook, $secret = self::newSecret());
        $webhook->save();

        return $secret;
    }

    /** Removes the config and its delivery log; queued attempts find no webhook and stop. */
    public function delete(AgentWebhook $webhook): void
    {
        $webhook->delete();
    }

    /** @return array<string, mixed> never the secret */
    public static function present(AgentWebhook $webhook): array
    {
        return [
            'agent_id' => $webhook->agent_id,
            'url' => $webhook->url,
            'enabled' => $webhook->enabled,
            'events' => $webhook->events,
            'secret_set' => true,
            'secret_hint' => '…'.$webhook->secret_hint,
            'last_delivery_at' => $webhook->last_delivery_at?->toIso8601String(),
            'last_status' => $webhook->last_status,
            'last_status_code' => $webhook->last_status_code,
            'created_at' => $webhook->created_at?->toIso8601String(),
            'updated_at' => $webhook->updated_at?->toIso8601String(),
        ];
    }

    /** @return list<array<string, mixed>> newest first */
    public function deliveries(AgentWebhook $webhook, int $limit = self::DELIVERY_LOG): array
    {
        return AgentWebhookDelivery::query()->where('agent_webhook_id', $webhook->id)->orderByDesc('id')->limit($limit)->get()
            ->map(fn (AgentWebhookDelivery $d) => $d->toView())->values()->all();
    }

    public static function newSecret(): string
    {
        return self::SECRET_PREFIX.bin2hex(random_bytes(32));
    }

    private function setSecret(AgentWebhook $webhook, string $secret): void
    {
        $webhook->secret = $secret;
        $webhook->secret_hint = mb_substr($secret, -4);
    }

    private function urlRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && ($problem = $this->guard->problem(trim($value))) !== null) {
                $fail($problem);
            }
        };
    }
}
