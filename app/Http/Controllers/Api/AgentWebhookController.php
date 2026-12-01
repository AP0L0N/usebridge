<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\AgentWebhook;
use App\Services\Tickets\Actor;
use App\Services\Webhooks\AgentWebhooks;
use App\Services\Webhooks\WebhookDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The calling agent's own webhook (docs/API-WEBHOOKS.md), /api/agents/me/webhook…, ability webhooks:manage on every
 * method. "me" is the token's own agent (the agent a write without `actor` acts as: a token named after an agent, else
 * the token's agent); an `actor` in the request is ignored, so an agent can never read or change another agent's
 * webhook. The secret is returned once (create without one, rotate-secret), never on reads.
 */
class AgentWebhookController extends Controller
{
    public function __construct(private readonly AgentWebhooks $webhooks) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => AgentWebhooks::present($this->webhook($request))]);
    }

    /** {url, secret?, enabled?, events?}: create (201, with the generated secret when none was given) or update (200). */
    public function update(Request $request): JsonResponse
    {
        $saved = $this->webhooks->save($this->me($request), $request->only(['url', 'secret', 'enabled', 'events']));

        return response()->json(['data' => [
            ...AgentWebhooks::present($saved['webhook']),
            ...($saved['secret'] === null ? [] : ['secret' => $saved['secret']]),
        ]], $saved['created'] ? 201 : 200);
    }

    public function rotateSecret(Request $request): JsonResponse
    {
        $webhook = $this->webhook($request);
        $secret = $this->webhooks->rotate($webhook);

        return response()->json(['data' => [...AgentWebhooks::present($webhook->refresh()), 'secret' => $secret]]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $this->webhooks->delete($this->webhook($request));

        return response()->json(null, 204);
    }

    /** Queues a webhook.test to this agent's own URL (202); the delivery shows up in …/deliveries. */
    public function test(Request $request, WebhookDispatcher $dispatcher): JsonResponse
    {
        $webhook = $this->webhook($request);
        $delivery = $dispatcher->test($webhook, Actor::forToken(null, $request->user()));

        return response()->json(['data' => ['delivery_id' => $delivery->uuid, 'event' => $delivery->event]], 202);
    }

    /** The newest 50 deliveries (?limit=1..50): event, status, attempts, codes and errors; never payload or secret. */
    public function deliveries(Request $request): JsonResponse
    {
        $limit = (int) ($request->validate(['limit' => ['sometimes', 'integer', 'min:1', 'max:'.AgentWebhooks::DELIVERY_LOG]])['limit'] ?? AgentWebhooks::DELIVERY_LOG);

        return response()->json(['data' => $this->webhooks->deliveries($this->webhook($request), $limit)]);
    }

    private function me(Request $request): Agent
    {
        return Agent::query()->findOrFail(Actor::forToken(null, $request->user())->id);
    }

    private function webhook(Request $request): AgentWebhook
    {
        return $this->webhooks->find($this->me($request)) ?? abort(404, 'No webhook is set up for this agent. PUT /api/agents/me/webhook creates one.');
    }
}
