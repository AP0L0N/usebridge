<?php

namespace App\Services\Webhooks;

use App\Jobs\SendWebhookDelivery;
use App\Models\Agent;
use App\Models\AgentInstructionEdit;
use App\Models\AgentProfile;
use App\Models\AgentWebhook;
use App\Models\AgentWebhookDelivery;
use App\Models\Project;
use App\Models\Question;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\TicketCommentAudio;
use App\Models\TicketEvent;
use App\Models\Workspace;
use App\Services\Tickets\Actor;
use App\Services\Tickets\HumanActors;
use App\Services\Tickets\Questions;
use App\Services\Tickets\TicketView;
use App\Support\TicketRefs;
use App\Support\Workspaces\CurrentWorkspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The one place that turns Bridge changes into webhook deliveries (docs/API-WEBHOOKS.md). Called from the shared write
 * paths (TicketService::event for every ticket change, web + API + MCP + the voice transcription job; the legacy
 * question answer routes; the owner's instruction save), never from reads, webhook config or deliveries.
 * Everything runs after the surrounding transaction commits (DB::afterCommit), so a receiver that reads the API right
 * away sees the change, and a rolled-back write sends nothing.
 * Recipients: the project's PM (projects.owner_agent_id) and the ticket's assignee agent (assignee_type 'agent'), as
 * each event lists; deduped (roles merged); never the agent that made the change; agents without an enabled webhook
 * subscribed to the event are skipped silently. System actors (the carry-over command) never send anything.
 */
final class WebhookDispatcher
{
    public const COMMENT_CREATED = 'ticket.comment.created';

    public const TICKET_CREATED = 'ticket.created';

    public const TICKET_ASSIGNED = 'ticket.assigned';

    public const STATUS_CHANGED = 'ticket.status_changed';

    public const QUESTION_ANSWERED = 'question.answered';

    public const INSTRUCTIONS_UPDATED = 'agent.instructions_updated';

    public const TEST = 'webhook.test';

    /** Events an agent can subscribe to (webhook.test is always sent: it is asked for explicitly). */
    public const EVENTS = [self::COMMENT_CREATED, self::TICKET_CREATED, self::TICKET_ASSIGNED, self::STATUS_CHANGED,
        self::QUESTION_ANSWERED, self::INSTRUCTIONS_UPDATED];

    public const EXCERPT_LENGTH = 280;

    /** ticket_events types that can become a webhook event. */
    private const TICKET_EVENT_TYPES = ['created', 'assigned', 'moved', 'commented'];

    public function __construct(private readonly CurrentWorkspace $current) {}

    public static function enabled(): bool
    {
        return (bool) config('bridge.webhooks.enabled');
    }

    /** A ticket_events row was written (TicketService::event): created, assigned, moved (column change) or commented. */
    public function ticketEvent(TicketEvent $event): void
    {
        if (! self::enabled() || ! in_array($event->type, self::TICKET_EVENT_TYPES, true) || ! in_array($event->actor_type, ['agent', 'human'], true)) {
            return;
        }
        if ($event->type === 'moved' && ($event->from['status'] ?? null) === ($event->to['status'] ?? null)) {
            return; // reordered within its column
        }
        $this->afterCommit((int) $event->workspace_id, fn () => $this->fromTicketEvent($event));
    }

    /** A legacy r4 v1 question (questions table) got its answer (web answer route or API PATCH). */
    public function questionAnswered(Question $question, ?Actor $actor): void
    {
        if (! self::enabled()) {
            return;
        }
        $this->afterCommit((int) $question->workspace_id, function () use ($question, $actor) {
            $question = Question::query()->find($question->id);
            $project = $question === null ? null : Project::query()->withTrashed()->find($question->project_id);
            if ($question === null || $project === null || $question->state !== 'answered') {
                return;
            }
            $answer = $question->answer_text ?? $question->answer_choice;
            $this->send(self::QUESTION_ANSWERED, $actor, $this->recipients($project, null, ['pm'], [$question->asked_by => 'asker']), [
                'project' => $project,
                'excerpt' => $answer,
                'url' => self::projectUrl($project),
                'data' => [
                    'question_id' => $question->id,
                    'question' => self::excerpt($question->text),
                    'answer_choice' => $question->answer_choice,
                    'answer_text' => $question->answer_text,
                    'comment_id' => null,
                    'is_voice' => false,
                ],
            ]);
        });
    }

    /**
     * The workspace owner saved a new description for an agent in Bridge (AgentInstructions::propose). Only that agent
     * hears about it: its Bridge agent (agents.id) is found from the profile (see agentForProfile()). Sync ingests,
     * roster syncs, seeds and "applied" reports never call this.
     */
    public function instructionsUpdated(AgentInstructionEdit $edit, Actor $actor): void
    {
        if (! self::enabled()) {
            return;
        }
        $this->afterCommit((int) $edit->workspace_id, function () use ($edit, $actor) {
            $agent = self::agentForProfile($edit->agent_id);
            if ($agent === null) {
                return;
            }
            $text = (string) $edit->proposed_description;
            $this->send(self::INSTRUCTIONS_UPDATED, $actor, [$agent->id => ['self']], [
                'excerpt' => $text,
                'url' => rtrim((string) config('bridge.public_url'), '/').'/usage/agents/'.rawurlencode($edit->agent_id),
                'data' => [
                    'profile_agent_id' => $edit->agent_id,
                    'edit_id' => $edit->id,
                    'revision' => $edit->revision,
                    'status' => $edit->status,
                    'description_hash' => $edit->proposedHash(),
                    'previous_hash' => $edit->base_hash,
                    'length' => mb_strlen($text),
                ],
            ]);
        });
    }

    /**
     * A webhook.test to the webhook's own agent (UI "Send test" or POST …/webhook/test). Sent even when the webhook is
     * disabled or filters events, and the only event an agent may send itself.
     */
    public function test(AgentWebhook $webhook, Actor $actor): AgentWebhookDelivery
    {
        return $this->deliver($webhook, self::TEST, self::payload(self::TEST, $actor, $webhook->agent_id, ['self'], [
            'excerpt' => 'Test delivery from Bridge.',
            'url' => rtrim((string) config('bridge.public_url'), '/').'/agents/webhooks?agent='.rawurlencode($webhook->agent_id),
            'data' => ['message' => 'This is a test. If you can read it, your webhook works.'],
        ]));
    }

    /**
     * The Bridge agent (agents.id) of an instructions profile (agent_profiles.agent_id, a usage id): the agent with that
     * very id, else the one agent of the workspace whose name equals the profile's name (case-insensitive). None or
     * several = null (nobody is pinged).
     */
    public static function agentForProfile(string $profileAgentId): ?Agent
    {
        $agent = Agent::query()->find($profileAgentId);
        if ($agent !== null) {
            return $agent;
        }
        $name = trim((string) AgentProfile::query()->where('agent_id', $profileAgentId)->value('name'));
        if ($name === '') {
            return null;
        }
        $matches = Agent::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->limit(2)->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    private function fromTicketEvent(TicketEvent $event): void
    {
        $ticket = Ticket::query()->find($event->ticket_id);
        $project = $ticket?->project;
        if ($ticket === null || $project === null) {
            return;
        }
        $actor = new Actor((string) $event->actor_id, (string) $event->actor_type, (string) $event->source);
        $from = $event->from ?? [];
        $to = $event->to ?? [];
        $base = ['project' => $project, 'ticket' => $ticket, 'url' => TicketView::url($project, $ticket->key)];

        match ($event->type) {
            'created' => $this->send(self::TICKET_CREATED, $actor, $this->recipients($project, $ticket), [...$base,
                'excerpt' => $ticket->description ?? $ticket->title,
                'data' => [
                    'status' => $ticket->status,
                    'priority' => $ticket->priority,
                    'assignee' => self::assignee($ticket->assignee_type, $ticket->assignee_id),
                ],
            ]),
            'assigned' => $this->send(self::TICKET_ASSIGNED, $actor,
                $this->recipients($project, $ticket, ['pm', 'assignee'], ($from['type'] ?? null) === 'agent' ? [$from['id'] ?? null => 'previous_assignee'] : []), [...$base,
                    'excerpt' => $ticket->title,
                    'data' => [
                        'from' => self::assignee($from['type'] ?? null, $from['id'] ?? null),
                        'to' => self::assignee($to['type'] ?? null, $to['id'] ?? null),
                    ],
                ]),
            'moved' => $this->send(self::STATUS_CHANGED, $actor, $this->recipients($project, $ticket), [...$base,
                'excerpt' => $ticket->title,
                'data' => [
                    'from' => $from['status'] ?? null,
                    'to' => $to['status'] ?? null,
                    'from_label' => self::columnLabel($project, $from['status'] ?? null),
                    'to_label' => self::columnLabel($project, $to['status'] ?? null),
                ],
            ]),
            'commented' => $this->fromComment($event, $actor, $project, $ticket, $base),
        };
    }

    /**
     * ticket.comment.created for a comment by the workspace owner (typed, or a voice comment once its transcript is
     * written); question.answered when the comment, by any person, is the answer of the ticket's current question round.
     */
    private function fromComment(TicketEvent $event, Actor $actor, Project $project, Ticket $ticket, array $base): void
    {
        $comment = TicketComment::query()->find($event->to['comment_id'] ?? null);
        if ($comment === null || $comment->retracted_at !== null || $comment->author_type !== 'human' || ! $actor->isHuman()) {
            return;
        }
        $isVoice = TicketCommentAudio::query()->where('ticket_comment_id', $comment->id)->exists();
        $body = TicketRefs::expand($comment->body);

        if ($actor->id === HumanActors::ownerId($project->workspace)) {
            $this->send(self::COMMENT_CREATED, $actor, $this->recipients($project, $ticket), [...$base,
                'excerpt' => $body,
                'data' => [
                    'comment_id' => $comment->id,
                    'is_voice' => $isVoice,
                    'to_pm' => (bool) $comment->is_tilen_input,
                    'input_choice' => $comment->input_choice,
                ],
            ]);
        }

        if (! $comment->is_tilen_input) {
            return;
        }
        $round = Questions::find($project, Questions::id($ticket));
        if ($round === null || $round['answer']?->id !== $comment->id) {
            return;
        }
        $asker = $round['asked']?->actor_id ?? $ticket->created_by;
        $choice = $comment->input_choice;
        $this->send(self::QUESTION_ANSWERED, $actor, $this->recipients($project, $ticket, ['pm'], [$asker => 'asker']), [...$base,
            'excerpt' => $body,
            'data' => [
                'question_id' => Questions::id($ticket),
                'question' => self::excerpt(TicketRefs::expand($round['text'])),
                'answer_choice' => $choice,
                'answer_text' => $choice !== null && $comment->body === $choice ? null : $body,
                'comment_id' => $comment->id,
                'is_voice' => $isVoice,
            ],
        ]);
    }

    /**
     * agent id => roles. $roles picks which of pm / assignee take part (default both); $extra adds more agent ids with a
     * role (ids that are not agents of this workspace are dropped).
     *
     * @param  list<string>  $roles
     * @param  array<string|int, string>  $extra
     * @return array<string, list<string>>
     */
    private function recipients(Project $project, ?Ticket $ticket, array $roles = ['pm', 'assignee'], array $extra = []): array
    {
        $out = [];
        $add = function (?string $id, string $role) use (&$out) {
            if ($id !== null && $id !== '' && ! in_array($role, $out[$id] ?? [], true)) {
                $out[$id][] = $role;
            }
        };
        if (in_array('pm', $roles, true)) {
            $add($project->owner_agent_id, 'pm');
        }
        if (in_array('assignee', $roles, true) && $ticket?->assignee_type === 'agent') {
            $add($ticket->assignee_id, 'assignee');
        }
        foreach ($extra as $id => $role) {
            $add((string) $id, $role);
        }
        $agents = Agent::query()->whereIn('id', array_keys($out))->pluck('id')->all();

        return array_intersect_key($out, array_flip($agents));
    }

    /**
     * One delivery per recipient with an enabled webhook subscribed to $event; never to the acting agent.
     *
     * @param  array<string, list<string>>  $recipients
     * @param  array{project?: Project, ticket?: Ticket, excerpt?: ?string, url?: string, data?: array<string, mixed>}  $parts
     */
    private function send(string $event, ?Actor $actor, array $recipients, array $parts): void
    {
        if ($actor !== null && $actor->type === 'agent') {
            unset($recipients[$actor->id]);
        }
        if ($recipients === []) {
            return;
        }
        $webhooks = AgentWebhook::query()->whereIn('agent_id', array_keys($recipients))->get();
        $eventId = (string) Str::uuid();
        foreach ($webhooks as $webhook) {
            if ($webhook->wants($event)) {
                $this->deliver($webhook, $event, self::payload($event, $actor, $webhook->agent_id, $recipients[$webhook->agent_id], $parts, $eventId));
            }
        }
    }

    /**
     * The JSON body (docs/API-WEBHOOKS.md "Payload"); `id` is filled per delivery in deliver().
     *
     * @param  list<string>  $roles
     * @param  array{project?: Project, ticket?: Ticket, excerpt?: ?string, url?: string, data?: array<string, mixed>}  $parts
     * @return array<string, mixed>
     */
    private static function payload(string $event, ?Actor $actor, string $recipient, array $roles, array $parts, ?string $eventId = null): array
    {
        $project = $parts['project'] ?? null;
        $ticket = $parts['ticket'] ?? null;

        return [
            'id' => null,
            'event_id' => $eventId ?? (string) Str::uuid(),
            'type' => $event,
            'created_at' => Carbon::now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'project_id' => $project?->id,
            'project_name' => $project?->name,
            'ticket' => $ticket === null || $project === null ? null : [
                'id' => $ticket->id,
                'ref' => $ticket->key,
                'title' => $ticket->title,
                'status' => $ticket->status,
                'url' => TicketView::url($project, $ticket->key),
            ],
            'actor' => $actor === null ? null : [
                'type' => $actor->isHuman() ? 'human' : $actor->type,
                'id' => $actor->id,
                'name' => Actor::label($actor->id),
            ],
            'recipient_agent_id' => $recipient,
            'recipient_roles' => $roles,
            'excerpt' => self::excerpt($parts['excerpt'] ?? null),
            'url' => $parts['url'] ?? rtrim((string) config('bridge.public_url'), '/'),
            'data' => $parts['data'] ?? (object) [],
        ];
    }

    /** Write the pending log row and queue its first attempt (or send it right after the response, see config). */
    private function deliver(AgentWebhook $webhook, string $event, array $payload): AgentWebhookDelivery
    {
        $uuid = (string) Str::uuid();
        $delivery = AgentWebhookDelivery::query()->create([
            'workspace_id' => $webhook->workspace_id,
            'uuid' => $uuid,
            'agent_webhook_id' => $webhook->id,
            'agent_id' => $webhook->agent_id,
            'event' => $event,
            'payload' => ['id' => $uuid, ...array_diff_key($payload, ['id' => true])],
            'status' => AgentWebhookDelivery::PENDING,
            'attempts' => 0,
        ]);
        if (config('bridge.webhooks.first_attempt') === 'after_response' && ! app()->runningInConsole()) {
            SendWebhookDelivery::dispatchAfterResponse($delivery->id);
        } else {
            SendWebhookDelivery::dispatch($delivery->id);
        }

        return $delivery;
    }

    /** Run $fanOut once the current transaction commits (now, outside one), acting in the change's workspace. */
    private function afterCommit(int $workspaceId, callable $fanOut): void
    {
        DB::afterCommit(function () use ($workspaceId, $fanOut) {
            $workspace = Workspace::query()->find($workspaceId);
            if ($workspace === null) {
                return;
            }
            $this->current->runAs($workspace, function () use ($fanOut) {
                if (AgentWebhook::query()->where('enabled', true)->exists()) {
                    $fanOut();
                }
            });
        });
    }

    /** Plain text of at most EXCERPT_LENGTH characters: Markdown / HTML stripped, whitespace collapsed. */
    public static function excerpt(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        $plain = strip_tags(TicketRefs::expand($text) ?? '');
        $plain = preg_replace(['/!?\[([^\]]*)\]\([^)]*\)/u', '/[*_`#>~]+/u', '/\s+/u'], ['$1', '', ' '], $plain) ?? $plain;
        $plain = trim(html_entity_decode($plain, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return mb_strlen($plain) > self::EXCERPT_LENGTH ? rtrim(mb_substr($plain, 0, self::EXCERPT_LENGTH - 1)).'…' : $plain;
    }

    /** @return array{type: ?string, id: ?string, name: ?string}|null */
    private static function assignee(?string $type, ?string $id): ?array
    {
        return $id === null ? null : ['type' => $type, 'id' => $id, 'name' => Actor::label($id)];
    }

    private static function columnLabel(Project $project, ?string $status): ?string
    {
        foreach ($project->boardColumns() as $column) {
            if ($column['key'] === $status) {
                return $column['label'];
            }
        }

        return null;
    }

    private static function projectUrl(Project $project): string
    {
        return rtrim((string) config('bridge.public_url'), '/').'/projects/'.$project->slug;
    }
}
