<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\AgentWebhook;
use App\Models\User;
use App\Services\Tickets\Actor;
use App\Services\Webhooks\AgentWebhooks;
use App\Services\Webhooks\WebhookDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * GET /agents/webhooks: the workspace owner sets up any agent's outgoing webhook (docs/API-WEBHOOKS.md): every Bridge
 * agent (agents.id, the ids tickets and PMs use) with its webhook state; ?agent= opens one with its delivery log.
 * Writes are JSON (session + CSRF). 403 for anyone but the workspace owner. The secret is never sent to the page:
 * only secret_set and its last 4 characters; a generated one comes back once, in the response that made it.
 */
class AgentWebhookController extends Controller
{
    public function __construct(private readonly AgentWebhooks $webhooks) {}

    public function index(Request $request): Response
    {
        self::authorizeOwner();
        $hooks = AgentWebhook::query()->get()->keyBy('agent_id');
        $agents = Agent::query()->orderBy('name')->orderBy('id')->get()->map(fn (Agent $a) => [
            'id' => $a->id,
            'name' => $a->name,
            'role' => $a->role_label,
            'webhook' => $hooks->has($a->id) ? AgentWebhooks::present($hooks[$a->id]) : null,
        ])->values()->all();
        $selectedId = (string) $request->query('agent', '');
        $selected = collect($agents)->firstWhere('id', $selectedId);

        return Inertia::render('Agents/Webhooks', [
            'agents' => $agents,
            'selected' => $selected === null ? null : [
                ...$selected,
                'deliveries' => $hooks->has($selectedId) ? $this->webhooks->deliveries($hooks[$selectedId]) : [],
            ],
            'events' => WebhookDispatcher::EVENTS,
        ]);
    }

    /** {url, secret?, enabled?, events?}: create (201, with the generated secret when none was given) or update. */
    public function update(Request $request, string $agentId): JsonResponse
    {
        self::authorizeOwner();
        $saved = $this->webhooks->save(Agent::query()->findOrFail($agentId), $request->only(['url', 'secret', 'enabled', 'events']));

        return response()->json(['data' => [
            ...AgentWebhooks::present($saved['webhook']),
            ...($saved['secret'] === null ? [] : ['secret' => $saved['secret']]),
        ]], $saved['created'] ? 201 : 200);
    }

    public function rotateSecret(string $agentId): JsonResponse
    {
        self::authorizeOwner();
        $webhook = $this->webhook($agentId);
        $secret = $this->webhooks->rotate($webhook);

        return response()->json(['data' => [...AgentWebhooks::present($webhook->refresh()), 'secret' => $secret]]);
    }

    public function destroy(string $agentId): JsonResponse
    {
        self::authorizeOwner();
        $this->webhooks->delete($this->webhook($agentId));

        return response()->json(null, 204);
    }

    public function test(Request $request, WebhookDispatcher $dispatcher, string $agentId): JsonResponse
    {
        self::authorizeOwner();
        /** @var User $user */
        $user = $request->user();
        $delivery = $dispatcher->test($this->webhook($agentId), Actor::forUser($user));

        return response()->json(['data' => ['delivery_id' => $delivery->uuid, 'event' => $delivery->event]], 202);
    }

    private static function authorizeOwner(): void
    {
        abort_unless(AgentsController::canEdit(), 403, 'Only the workspace owner can manage agent webhooks.');
    }

    private function webhook(string $agentId): AgentWebhook
    {
        return $this->webhooks->find(Agent::query()->findOrFail($agentId)) ?? abort(404, 'This agent has no webhook yet.');
    }
}
