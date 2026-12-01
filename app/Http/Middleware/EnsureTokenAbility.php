<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Token abilities (docs/MULTI-USER-PLAN.md §4), derived from the route: reads need boards:read, writes boards:write,
 * except status updates / project status (status:write), agents and agent instructions (agents:write), usage upload (usage:write) and the
 * Polymarket feed (polymarket:write). The agent's own webhook (api.agent-webhook.*, reads too) needs webhooks:manage.
 * '*' and the legacy 'ceo' ability (BRIDGE_API_TOKEN) allow everything.
 */
class EnsureTokenAbility
{
    public const FULL = ['*', 'ceo'];

    public const ABILITIES = ['boards:read', 'boards:write', 'status:write', 'agents:write', 'webhooks:manage', 'usage:write', 'polymarket:write'];

    /** Route name prefix of the agent's own webhook endpoints (docs/API-WEBHOOKS.md), every method. */
    public const WEBHOOK_ROUTES = 'api.agent-webhook.';

    public const WEBHOOKS = 'webhooks:manage';

    /** route name => ability, for writes outside boards:write */
    private const WRITE_ABILITIES = [
        'api.status-updates.store' => 'status:write',
        'api.status-updates.destroy' => 'status:write',
        'api.projects.status.update' => 'status:write',
        'api.agents.store' => 'agents:write',
        'api.agents.update' => 'agents:write',
        'api.agent-profiles.store' => 'agents:write',
        'api.agents.sync' => 'agents:write',
        'api.agent-instruction-edits.applied' => 'agents:write',
        'api.agent-instruction-edits.rejected' => 'agents:write',
        'api.agent-instruction-edits.conflict' => 'agents:write',
        'api.usage.days.store' => 'usage:write',
        'api.polymarket.feed.store' => 'polymarket:write',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $needed = self::abilityFor($request);
        if (self::allows($request->user(), $needed)) {
            return $next($request);
        }

        return response()->json(['message' => self::lacks($needed)], 403);
    }

    /** The token (of $user) has $ability, '*' or the legacy 'ceo'. Also used by the MCP tools. */
    public static function allows(mixed $user, string $ability): bool
    {
        foreach ([...self::FULL, $ability] as $a) {
            if ($user?->tokenCan($a)) {
                return true;
            }
        }

        return false;
    }

    public static function lacks(string $ability): string
    {
        return "This token lacks the '$ability' ability.";
    }

    public static function abilityFor(Request $request): string
    {
        if (str_starts_with((string) $request->route()?->getName(), self::WEBHOOK_ROUTES)) {
            return self::WEBHOOKS;
        }
        if ($request->isMethodSafe()) {
            return 'boards:read';
        }

        return self::WRITE_ABILITIES[$request->route()?->getName()] ?? 'boards:write';
    }
}
