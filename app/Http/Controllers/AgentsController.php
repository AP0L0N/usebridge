<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Agents\AgentInstructions;
use App\Services\Tickets\Actor;
use App\Services\Webhooks\WebhookDispatcher;
use App\Support\Workspaces\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * GET /agents: the agents the roster sync listed (docs/agents-sync.md), one flat list, each linking to
 * /usage/agents/{agentId}. POST /usage/agents/{agentId}/instructions: the workspace owner saves a proposed description
 * (a new revision, pending until the daily sync applies it; docs/agent-instructions-sync.md).
 */
class AgentsController extends Controller
{
    public function __construct(private readonly AgentInstructions $instructions) {}

    /** One flat list: each row has Geist Mono initials, the name (opens /usage/agents/{id}, unchanged) and the full description. */
    public function index(): Response
    {
        $agents = array_map(fn (array $a): array => [
            ...$a,
            'initials' => self::initials((string) ($a['name'] ?: $a['fullName'])),
        ], $this->instructions->list());

        return Inertia::render('Agents/Index', ['agents' => $agents, 'canManageWebhooks' => self::canEdit()]);
    }

    /** "Ava" → "AV", "Sam Rivera" → "SR" (two letters, upper case). */
    public static function initials(string $name): string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $letters = count($words) >= 2
            ? mb_substr($words[0], 0, 1).mb_substr($words[1], 0, 1)
            : mb_substr($words[0] ?? '?', 0, 2);

        return mb_strtoupper($letters);
    }

    /**
     * {description}. 403 unless the workspace owner, 404 for an agent this workspace does not know. The agent hears
     * about the new text through its webhook (agent.instructions_updated).
     */
    public function saveInstructions(Request $request, WebhookDispatcher $webhooks, string $agentId): JsonResponse
    {
        abort_unless(self::canEdit(), 403, 'Only the workspace owner can edit agent instructions.');
        abort_unless($this->instructions->knows($agentId), 404);
        $data = $request->validate(['description' => ['required', 'string', 'max:20000']]);
        if ($this->instructions->profile($agentId)?->description === $data['description']) {
            throw ValidationException::withMessages(['description' => 'This is already the agent\'s current description.']);
        }

        /** @var User $user */
        $user = $request->user();
        $edit = $this->instructions->propose($user, $agentId, $data['description']);
        $webhooks->instructionsUpdated($edit, Actor::forUser($user));

        return response()->json(['data' => AgentInstructions::presentEdit($edit)], 201);
    }

    /** The logged-in user owns the current workspace (EnsureUserWorkspace has set it). */
    public static function canEdit(): bool
    {
        $workspace = app(CurrentWorkspace::class)->get();
        $user = Auth::guard('web')->user();

        return $user instanceof User && $workspace !== null && $workspace->isOwnedBy($user);
    }
}
