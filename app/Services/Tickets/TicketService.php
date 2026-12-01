<?php

namespace App\Services\Tickets;

use App\Models\Agent;
use App\Models\Label;
use App\Models\Project;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\TicketEvent;
use App\Models\TicketShareLink;
use App\Services\Webhooks\WebhookDispatcher;
use App\Support\BoardColumns;
use App\Support\CommentMarkdown;
use App\Support\TicketPrefix;
use App\Support\TicketRefs;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Every ticket write (API agents, people in the UI, the carry-over command) goes through here, so the rules live once:
 * - key = {prefix}-{seq} from projects.ticket_seq, bumped under a row lock, never reused.
 * - waiting_on_input (tickets.waiting_on_input_at) flags "input is needed from the workspace owner" on a ticket in any
 *   column, with or without an ask. It is set and cleared only explicitly (create / update), each logged as an event
 *   (waiting_set / waiting_cleared); moving the ticket or an owner input comment never changes it, and clearing it does
 *   not acknowledge owner input (needs_pm_pickup is separate: ackInput).
 * - done_at is set on entering done and cleared on leaving. Positions are dense (0..n-1) per column.
 * - every change appends ticket_events and bumps projects.last_activity_at. No hard deletes.
 * - every ticket_events row also goes to WebhookDispatcher (agent webhooks, sent after the transaction commits).
 */
final class TicketService
{
    /** 422 on `status` for the removed waiting_tilen column: says what replaced it. */
    public const WAITING_COLUMN_REMOVED = 'The waiting_tilen column was removed. Keep the ticket in its column and send waiting_on_input: true (with an ask, if you have a question) instead.';

    /** A column key; the removed waiting_tilen key gets its own message. */
    public static function statusRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if ($value === BoardColumns::WAITING_TILEN) {
                $fail(self::WAITING_COLUMN_REMOVED);
            } elseif (! in_array($value, BoardColumns::keys(), true)) {
                $fail("The selected $attribute is invalid.");
            }
        };
    }

    /** $status when it is a column of the board; 422 otherwise (every write path, whatever the caller validated). */
    private static function column(string $status): string
    {
        if (! in_array($status, BoardColumns::keys(), true)) {
            throw ValidationException::withMessages(['status' => $status === BoardColumns::WAITING_TILEN ? self::WAITING_COLUMN_REMOVED : 'The selected status is invalid.']);
        }

        return $status;
    }

    /** Validation rules for the editable ticket fields (create: title required). */
    public static function rules(bool $create): array
    {
        $s = $create ? [] : ['sometimes'];

        return [
            'title' => $create ? ['required', 'string', 'max:140'] : ['sometimes', 'required', 'string', 'max:140'],
            'description' => [...$s, 'nullable', 'string', 'max:20000'],
            'status' => [...$s, 'nullable', self::statusRule()],
            'assignee' => ['sometimes', 'nullable', 'string', 'max:120'],
            'assignee_type' => ['sometimes', 'nullable', Rule::in(Ticket::ASSIGNEE_TYPES)],
            'assignee_id' => ['sometimes', 'nullable', 'string', 'max:120'],
            'priority' => [...$s, 'nullable', Rule::in(Ticket::PRIORITIES)],
            'due_on' => [...$s, 'nullable', 'date_format:Y-m-d'],
            'blocked_reason' => [...$s, 'nullable', 'string', 'max:140'],
            ...self::askRules(),
            'waiting_on_input' => ['sometimes', 'boolean'],
            'labels' => ['sometimes', 'nullable', 'array', 'max:20'],
            'labels.*' => ['required', 'string', 'max:24'],
            ...self::placementRules(),
            ...self::workstreamRules(),
        ];
    }

    /** Optional workstream (id, current or older name); omitted = the project's default (create) / unchanged. */
    public static function workstreamRules(): array
    {
        return ['workstream' => ['sometimes', 'nullable', 'string', 'max:120']];
    }

    /** POST /api/tickets/{ticket}/move and MCP move_ticket. */
    public static function moveRules(): array
    {
        return [
            'status' => ['required', self::statusRule()],
            ...self::placementRules(),
            ...self::askRules(),
            ...self::workstreamRules(),
        ];
    }

    /** Agent comments (API and MCP). */
    public static function commentRules(): array
    {
        return ['body' => ['required', 'string', 'max:10000']];
    }

    public static function askRules(): array
    {
        return [
            'ask' => ['sometimes', 'nullable', 'string', 'max:280'],
            'ask_context' => ['sometimes', 'nullable', 'string', 'max:500'],
            'ask_options' => ['sometimes', 'nullable', 'array', 'max:4'],
            'ask_options.*' => ['required', 'string', 'max:60', 'distinct'],
        ];
    }

    public static function placementRules(): array
    {
        return [
            'position' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'before_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'after_id' => ['sometimes', 'nullable', 'string', 'max:64'],
        ];
    }

    // ---------------------------------------------------------------- create

    /**
     * @param  array  $data  validated fields (see rules())
     * @param  array  $extra  raw attributes for the carry-over (created_at, waiting_on_input_at, source_type/id, created_by…)
     */
    public function create(Project $project, array $data, Actor $actor, array $extra = [], bool $allowArchivedProject = false): Ticket
    {
        abort_if(! $allowArchivedProject && $project->isArchived(), 409, "Project {$project->name} is archived; reopen it before adding tickets.");

        return DB::transaction(function () use ($project, $data, $actor, $extra) {
            $status = self::column($data['status'] ?? BoardColumns::TODO);
            $ask = $this->askFields($data);
            [$assigneeType, $assigneeId] = $this->assignee($data) ?? [null, null];
            $workstream = Workstreams::forTicket($project, $data['workstream'] ?? null, $actor);
            $now = Carbon::now();

            $ticket = new Ticket;
            $ticket->forceFill([
                'id' => 'tk-'.Str::lower((string) Str::ulid()),
                'project_id' => $project->id,
                'workstream_id' => $workstream->id,
                'key' => $this->nextKey($project),
                'title' => trim($data['title']),
                'description' => $data['description'] ?? null,
                'status' => $status,
                'position' => 0,
                'assignee_type' => $assigneeType,
                'assignee_id' => $assigneeId,
                'priority' => $data['priority'] ?? 'p3',
                'due_on' => $data['due_on'] ?? null,
                'blocked_reason' => self::clean($data['blocked_reason'] ?? null),
                ...$ask,
                'waiting_on_input_at' => empty($data['waiting_on_input']) ? null : $now,
                'done_at' => $status === BoardColumns::DONE ? $now : null,
                'created_by' => $actor->id,
                'created_by_type' => $actor->type,
                ...$extra,
            ])->save();

            $this->place($ticket, $this->placement($data, $ticket));
            if (! empty($data['labels'])) {
                $ticket->labels()->sync($this->labelIds($data['labels']));
            }
            $this->event($ticket, 'created', null, ['status' => $ticket->status, 'title' => $ticket->title, 'key' => $ticket->key], $actor);
            if ($ticket->waiting_on_input_at !== null) {
                $this->event($ticket, 'waiting_set', null, ['waiting_on_input_at' => $ticket->waiting_on_input_at->toIso8601String()], $actor);
            }
            Project::touchActivity($project->id);

            return $ticket->refresh();
        });
    }

    /** {prefix}-{seq}: seq bumped under a row lock so concurrent creates never collide; keys are never reused. */
    private function nextKey(Project $project): string
    {
        $locked = Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();
        $prefix = $locked->ticket_prefix;
        if (blank($prefix)) {
            $prefix = TicketPrefix::forProject((string) $locked->id, (string) $locked->name, Project::acrossWorkspaces()->withTrashed()->whereNotNull('ticket_prefix')->pluck('ticket_prefix'));
        }
        $seq = (int) $locked->ticket_seq;
        do {
            $seq++;
            $key = $prefix.'-'.$seq;
        } while (Ticket::acrossWorkspaces()->where('key', $key)->exists()); // keys are globally unique (for now)
        Project::query()->whereKey($project->id)->toBase()->update(['ticket_seq' => $seq, 'ticket_prefix' => $prefix]);
        $project->ticket_seq = $seq;
        $project->ticket_prefix = $prefix;

        return $key;
    }

    // ---------------------------------------------------------------- update / move

    /** PATCH: any editable field; labels replace the set; status/position/before_id/after_id behave like move. */
    public function update(Ticket $ticket, array $data, Actor $actor): Ticket
    {
        $this->ensureWritable($ticket);

        return DB::transaction(function () use ($ticket, $data, $actor) {
            foreach (['title', 'description'] as $f) {
                // The description is compared (and stored) with its ticket references as tokens (TicketRefs).
                $new = array_key_exists($f, $data) && $f === 'description' ? TicketRefs::tokenize($data[$f], $ticket->workspace_id, Ticket::TICKET_REF_FIELDS['description']) : ($data[$f] ?? null);
                if (array_key_exists($f, $data) && $new !== $ticket->{$f}) {
                    $old = $ticket->{$f};
                    $ticket->{$f} = $f === 'title' ? trim((string) $new) : $new;
                    $this->event($ticket, 'edited', [$f => $old], [$f => $ticket->{$f}], $actor);
                }
            }
            if (($assignee = $this->assignee($data)) !== null && $assignee !== [$ticket->assignee_type, $ticket->assignee_id]) {
                $from = ['type' => $ticket->assignee_type, 'id' => $ticket->assignee_id];
                [$ticket->assignee_type, $ticket->assignee_id] = $assignee;
                $this->event($ticket, 'assigned', $from, ['type' => $ticket->assignee_type, 'id' => $ticket->assignee_id], $actor);
            }
            if (array_key_exists('priority', $data) && ($data['priority'] ?? 'p3') !== $ticket->priority) {
                $this->event($ticket, 'priority', ['priority' => $ticket->priority], ['priority' => $data['priority'] ?? 'p3'], $actor);
                $ticket->priority = $data['priority'] ?? 'p3';
            }
            if (array_key_exists('due_on', $data) && $data['due_on'] !== $ticket->due_on?->format('Y-m-d')) {
                $this->event($ticket, 'due', ['due_on' => $ticket->due_on?->format('Y-m-d')], ['due_on' => $data['due_on']], $actor);
                $ticket->due_on = $data['due_on'];
            }
            if (array_key_exists('blocked_reason', $data)) {
                $new = TicketRefs::tokenize(self::clean($data['blocked_reason']), $ticket->workspace_id, Ticket::TICKET_REF_FIELDS['blocked_reason']);
                if ($new !== $ticket->blocked_reason) {
                    $this->event($ticket, $new === null ? 'unblocked' : 'blocked', ['blocked_reason' => $ticket->blocked_reason], ['blocked_reason' => $new], $actor);
                    $ticket->blocked_reason = $new;
                }
            }
            $this->applyAsk($ticket, $data, $actor);
            $this->applyWaitingOnInput($ticket, $data, $actor);
            $this->applyWorkstream($ticket, $data, $actor);
            if (array_key_exists('labels', $data)) {
                $this->syncLabels($ticket, $data['labels'] ?? [], $actor);
            }

            $placementGiven = array_intersect_key($data, array_flip(['position', 'before_id', 'after_id'])) !== [];
            $status = $data['status'] ?? $ticket->status;
            if ($status !== $ticket->status || $placementGiven) {
                $this->moveWithin($ticket, $status, $data, $actor);
            } else {
                $ticket->save();
            }
            Project::touchActivity($ticket->project_id);

            return $ticket->refresh();
        });
    }

    /** POST move: {status, before_id|after_id|position (default end of column), ask…}. */
    public function move(Ticket $ticket, array $data, Actor $actor): Ticket
    {
        $this->ensureWritable($ticket);

        return DB::transaction(function () use ($ticket, $data, $actor) {
            $this->applyAsk($ticket, $data, $actor);
            $this->applyWorkstream($ticket, $data, $actor);
            $this->moveWithin($ticket, $data['status'], $data, $actor);
            Project::touchActivity($ticket->project_id);

            return $ticket->refresh();
        });
    }

    private function moveWithin(Ticket $ticket, string $status, array $data, Actor $actor): void
    {
        $from = ['status' => $ticket->status, 'position' => $ticket->position];
        $fromStatus = $ticket->status;
        $now = Carbon::now();

        $ticket->status = self::column($status);
        if ($status !== $fromStatus) {
            $ticket->done_at = $status === BoardColumns::DONE ? $now : null;
        }
        $ticket->save();

        $this->place($ticket, $this->placement($data, $ticket));
        if ($status !== $fromStatus) {
            $this->renumber($ticket->project_id, $fromStatus);
        }
        $to = ['status' => $ticket->status, 'position' => $ticket->position];
        if ($to !== $from) {
            $this->event($ticket, 'moved', $from, $to, $actor);
        }
    }

    /** Insert $ticket at $index (null = end) of its column and renumber the column densely. */
    private function place(Ticket $ticket, ?int $index): void
    {
        $ids = $this->columnIds($ticket->project_id, $ticket->status, $ticket->id);
        if ($ticket->archived_at === null) {
            $index = $index === null ? count($ids) : max(0, min($index, count($ids)));
            array_splice($ids, $index, 0, [$ticket->id]);
        }
        $this->writePositions($ids);
        $ticket->position = (int) Ticket::query()->whereKey($ticket->id)->value('position');
    }

    private function renumber(string $projectId, string $status): void
    {
        $this->writePositions($this->columnIds($projectId, $status));
    }

    /** @return list<string> live (not archived) ticket ids of a column in board order */
    private function columnIds(string $projectId, string $status, ?string $except = null): array
    {
        $q = Ticket::query()->where('project_id', $projectId)->where('status', $status)->whereNull('archived_at');
        if ($except !== null) {
            $q->whereKeyNot($except);
        }

        return $q->orderBy('position')->orderBy('created_at')->orderBy('id')->pluck('id')->all();
    }

    /** Renumbering does not touch updated_at (only the moved ticket changed). */
    private function writePositions(array $ids): void
    {
        $current = Ticket::query()->whereIn('id', $ids)->pluck('position', 'id');
        foreach (array_values($ids) as $i => $id) {
            if ((int) ($current[$id] ?? -1) !== $i) {
                Ticket::query()->whereKey($id)->toBase()->update(['position' => $i]);
            }
        }
    }

    /** Target index from before_id / after_id / position; null = end of column. */
    private function placement(array $data, Ticket $ticket): ?int
    {
        foreach (['before_id' => 0, 'after_id' => 1] as $field => $offset) {
            if (! empty($data[$field])) {
                $ref = Ticket::findByRef($data[$field]);
                if (! $ref || $ref->project_id !== $ticket->project_id || $ref->status !== $ticket->status || $ref->archived_at !== null || $ref->id === $ticket->id) {
                    throw ValidationException::withMessages([$field => "$field must be another live ticket in the target column ({$ticket->status})."]);
                }
                $ids = $this->columnIds($ticket->project_id, $ticket->status, $ticket->id);

                return (int) array_search($ref->id, $ids, true) + $offset;
            }
        }

        return isset($data['position']) ? (int) $data['position'] : null;
    }

    private function applyAsk(Ticket $ticket, array $data, Actor $actor): void
    {
        $ask = $this->askFields($data, $ticket->workspace_id);
        $from = [];
        $to = [];
        foreach ($ask as $f => $v) {
            if ($v !== $ticket->{$f}) {
                $from[$f] = $ticket->{$f};
                $to[$f] = $v;
                $ticket->{$f} = $v;
            }
        }
        if ($to !== []) {
            $this->event($ticket, 'ask_set', $from, $to, $actor);
        }
    }

    /**
     * `waiting_on_input` given and different: sets the flag (waiting_on_input_at = now, event waiting_set) or clears it
     * (event waiting_cleared). Sending true on a flagged ticket keeps the time it was first set.
     */
    private function applyWaitingOnInput(Ticket $ticket, array $data, Actor $actor): void
    {
        if (! array_key_exists('waiting_on_input', $data) || (bool) $data['waiting_on_input'] === $ticket->isWaitingOnOwner()) {
            return;
        }
        if ($data['waiting_on_input']) {
            $ticket->waiting_on_input_at = Carbon::now();
            $this->event($ticket, 'waiting_set', null, ['waiting_on_input_at' => $ticket->waiting_on_input_at->toIso8601String()], $actor);
        } else {
            $this->event($ticket, 'waiting_cleared', ['waiting_on_input_at' => $ticket->waiting_on_input_at->toIso8601String()], null, $actor);
            $ticket->waiting_on_input_at = null;
        }
    }

    /** `workstream` given and different: the ticket moves there (logged as a `workstream` event). */
    private function applyWorkstream(Ticket $ticket, array $data, Actor $actor): void
    {
        if (TicketService::clean($data['workstream'] ?? null) === null) {
            return;
        }
        Workstreams::moveTicket($ticket, Workstreams::forTicket($ticket->project, $data['workstream'], $actor), $actor);
    }

    /** @return array<string, mixed> only the ask fields present in $data, normalised (ticket references as tokens when $workspaceId is given) */
    private function askFields(array $data, ?int $workspaceId = null): array
    {
        $out = [];
        $refs = fn (?string $v, string $field) => $workspaceId === null ? $v : TicketRefs::tokenize($v, $workspaceId, Ticket::TICKET_REF_FIELDS[$field]);
        if (array_key_exists('ask', $data)) {
            $out['ask'] = $refs(self::clean($data['ask']), 'ask');
        }
        if (array_key_exists('ask_context', $data)) {
            $out['ask_context'] = $refs(self::clean($data['ask_context']), 'ask_context');
        }
        if (array_key_exists('ask_options', $data)) {
            $opts = array_values(array_filter(array_map(fn ($o) => trim((string) $o), $data['ask_options'] ?? []), fn ($o) => $o !== ''));
            $out['ask_options'] = $opts === [] ? null : $opts;
        }

        return $out;
    }

    // ---------------------------------------------------------------- ack / archive

    public function ackInput(Ticket $ticket, Actor $actor): Ticket
    {
        $this->ensureWritable($ticket);
        if (! $ticket->needsPmPickup()) {
            throw ValidationException::withMessages(['ticket' => "Nothing to acknowledge on {$ticket->key}: no owner input waiting for pickup."]);
        }

        return DB::transaction(function () use ($ticket, $actor) {
            $ticket->tilen_input_ack_at = Carbon::now();
            $ticket->save();
            $this->event($ticket, 'input_acked', null, ['tilen_input_at' => $ticket->tilen_input_at->toIso8601String(), 'via' => 'ack'], $actor);
            Project::touchActivity($ticket->project_id);

            return $ticket->refresh();
        });
    }

    public function archive(Ticket $ticket, Actor $actor): Ticket
    {
        if ($ticket->archived_at !== null) {
            return $ticket;
        }

        return DB::transaction(function () use ($ticket, $actor) {
            $ticket->archived_at = Carbon::now();
            $ticket->save();
            $this->renumber($ticket->project_id, $ticket->status);
            $this->event($ticket, 'archived', null, ['status' => $ticket->status], $actor);
            Project::touchActivity($ticket->project_id);

            return $ticket->refresh();
        });
    }

    public function unarchive(Ticket $ticket, Actor $actor): Ticket
    {
        abort_if($ticket->project->isArchived(), 409, "Project {$ticket->project->name} is archived; reopen it first.");
        if ($ticket->archived_at === null) {
            return $ticket;
        }

        return DB::transaction(function () use ($ticket, $actor) {
            $ticket->archived_at = null;
            $ticket->save();
            $this->place($ticket, null);
            $this->event($ticket, 'unarchived', null, ['status' => $ticket->status, 'position' => $ticket->position], $actor);
            Project::touchActivity($ticket->project_id);

            return $ticket->refresh();
        });
    }

    // ---------------------------------------------------------------- comments

    /**
     * Post a comment. An owner input comment (is_tilen_input, human actors in the UI only) sets tickets.tilen_input_at,
     * so the ticket needs PM pickup until acked; the status and the waiting-on-input flag never change. "Change answer" =
     * another input comment.
     * The body is stored as safe Markdown (CommentMarkdown::sanitize; plain text stays as typed apart from raw HTML).
     * With $supersede (the UI path, uiComment), a new input supersedes the ticket's pending ones: see supersedePending().
     */
    public function comment(Ticket $ticket, Actor $actor, string $body, bool $isInput = false, ?string $choice = null, ?CarbonInterface $at = null, bool $checkWritable = true, bool $supersede = false): TicketComment
    {
        if ($checkWritable) {
            $this->ensureWritable($ticket);
        }
        if (($isInput || $choice !== null) && ! $actor->isHuman()) {
            throw ValidationException::withMessages(['is_tilen_input' => Actor::TILEN_ONLY_UI.'.']);
        }

        return DB::transaction(function () use ($ticket, $actor, $body, $isInput, $choice, $at, $supersede) {
            $at ??= Carbon::now();
            $pending = $isInput && $supersede ? $this->pendingInputs($ticket) : collect();
            $comment = new TicketComment;
            $comment->forceFill([
                'ticket_id' => $ticket->id,
                'author_type' => $actor->type === 'agent' ? 'agent' : 'human',
                'author_id' => $actor->id,
                'body' => CommentMarkdown::sanitize($body),
                'is_tilen_input' => $isInput,
                'input_choice' => $isInput ? $choice : null,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
            $comment->timestamps = false;
            $comment->save();

            if ($isInput) {
                $ticket->tilen_input_at = $at;
            }
            $ticket->updated_at = Carbon::now();
            $ticket->save();
            $this->event($ticket, 'commented', null, ['comment_id' => $comment->id, 'is_tilen_input' => $isInput, 'input_choice' => $comment->input_choice], $actor, $at);
            $this->supersede($ticket, $pending, $comment, $actor, $at);
            Project::touchActivity($ticket->project_id);

            return $comment;
        });
    }

    /**
     * QA MED-1: the ticket's pending owner inputs = live (not retracted, not superseded) input comments the PM has not
     * picked up (the ticket needs pickup and the comment is newer than the last ack). Picked-up inputs are never pending.
     */
    private function pendingInputs(Ticket $ticket): Collection
    {
        if (! $ticket->needsPmPickup()) {
            return collect();
        }
        $ack = $ticket->tilen_input_ack_at;

        return TicketComment::query()->where('ticket_id', $ticket->id)->where('is_tilen_input', true)
            ->whereNull('retracted_at')->whereNull('superseded_at')
            ->when($ack !== null, fn ($q) => $q->where('created_at', '>', $ack))
            ->lockForUpdate()->orderBy('id')->get();
    }

    /**
     * A newer owner input supersedes the pending ones (never deleted: superseded_at + superseded_by_comment_id, the body
     * stays visible and flagged) and logs one input_superseded event, so the ticket keeps exactly one pending input.
     */
    private function supersede(Ticket $ticket, Collection $pending, TicketComment $by, Actor $actor, CarbonInterface $at): void
    {
        if ($pending->isEmpty()) {
            return;
        }
        TicketComment::query()->whereKey($pending->modelKeys())->update([
            'superseded_at' => $at,
            'superseded_by_comment_id' => $by->id,
        ]);
        $this->event($ticket, 'input_superseded', null, ['comment_ids' => $pending->modelKeys(), 'by_comment_id' => $by->id], $actor, $at);
    }

    /**
     * A comment from the Bridge UI: the ticket drawer's comment / "Your input" box (POST /projects/{slug}/tickets/{key}/comments)
     * and the r4 Questions panel answer (POST /projects/{slug}/questions/{id}/answer) both post through here.
     * $choice must be one of the ask options or "other"; a choice-only input uses the choice as its body.
     * An owner input from either box supersedes the ticket's pending (not yet picked up) owner inputs, whoever wrote
     * them: the ticket has one pending answer slot, so the newest input is the answer the PM picks up.
     */
    public function uiComment(Ticket $ticket, Actor $actor, ?string $body, ?string $choice, bool $isInput): TicketComment
    {
        $choice = self::clean($choice);
        $isInput = $isInput || $choice !== null;
        if ($choice !== null && $choice !== 'other' && ! in_array($choice, $ticket->ask_options ?? [], true)) {
            throw ValidationException::withMessages(['input_choice' => 'Choose one of the ask options or "other".']);
        }
        $body = self::clean($body);
        if ($body === null) {
            if ($choice === null || $choice === 'other') {
                throw ValidationException::withMessages(['body' => $choice === 'other' ? 'Add a note for "Something else".' : 'Write a comment.']);
            }
            $body = $choice;
        }

        return $this->comment($ticket, $actor, $body, $isInput, $choice, supersede: true);
    }

    /**
     * A visitor's comment on a public share link (POST /s/{token}/comments): author_type 'public', author_id
     * 'public:<link id>', the typed name in public_name. Never owner input: no input flag or choice, tilen_input_at,
     * supersede or pickup, so it neither clears the waiting-on-input highlight nor reaches the PM as an answer.
     */
    public function publicComment(Ticket $ticket, TicketShareLink $link, string $name, string $body): TicketComment
    {
        $this->ensureWritable($ticket);
        $actor = new Actor(TicketComment::PUBLIC_AUTHOR.':'.$link->id, TicketComment::PUBLIC_AUTHOR, TicketComment::PUBLIC_AUTHOR);

        return DB::transaction(function () use ($ticket, $actor, $name, $body) {
            $at = Carbon::now();
            $comment = new TicketComment;
            $comment->forceFill([
                'ticket_id' => $ticket->id,
                'author_type' => TicketComment::PUBLIC_AUTHOR,
                'author_id' => $actor->id,
                'public_name' => $name,
                'body' => CommentMarkdown::sanitize($body),
                'is_tilen_input' => false,
                'input_choice' => null,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
            $comment->timestamps = false;
            $comment->save();

            $ticket->updated_at = $at;
            $ticket->save();
            $this->event($ticket, 'commented', null, ['comment_id' => $comment->id, 'is_tilen_input' => false, 'input_choice' => null], $actor, $at);
            Project::touchActivity($ticket->project_id);

            return $comment;
        });
    }

    /** Soft retract (own comments only). The row stays; the body is hidden in every view. */
    public function retract(TicketComment $comment, Actor $actor): TicketComment
    {
        abort_if($comment->author_id !== $actor->id, 403, 'You can only retract your own comments.');
        if ($comment->retracted_at === null) {
            $comment->retracted_at = Carbon::now();
            $comment->save();
            Project::touchActivity($comment->ticket->project_id);
        }

        return $comment;
    }

    // ---------------------------------------------------------------- labels

    private function syncLabels(Ticket $ticket, array $names, Actor $actor): void
    {
        $old = $ticket->labels()->pluck('name')->sort()->values()->all();
        $ids = $this->labelIds($names);
        $ticket->labels()->sync($ids);
        $new = Label::query()->whereIn('id', $ids)->orderBy('name')->pluck('name')->all();
        if ($old !== $new) {
            $this->event($ticket, 'labelled', ['labels' => $old], ['labels' => $new], $actor);
        }
    }

    /** Names -> label ids; unknown names are created grey (case-insensitive match on existing labels). */
    public function labelIds(array $names): array
    {
        $ids = [];
        foreach ($names as $name) {
            $name = trim((string) $name);
            if ($name === '') {
                continue;
            }
            $label = Label::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first()
                ?? Label::create(['id' => 'lb-'.Str::lower((string) Str::ulid()), 'name' => mb_substr($name, 0, 24), 'color' => 'grey']);
            $ids[$label->id] = $label->id;
        }

        return array_values($ids);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Assignee from `assignee` shorthand (agent id | 'owner' (legacy 'tilen') | 'user:<id>' of a member | free-text
     * human) or assignee_type + assignee_id. 'owner'/'tilen' store the owner's actor id (HumanActors::ownerId).
     *
     * @return array{0:?string,1:?string}|null null = not given (leave unchanged)
     */
    private function assignee(array $data): ?array
    {
        if (array_key_exists('assignee', $data)) {
            return $this->assigneeFromText($data['assignee'], 'assignee');
        }
        if (! array_key_exists('assignee_type', $data) && ! array_key_exists('assignee_id', $data)) {
            return null;
        }
        $type = $data['assignee_type'] ?? null;
        $id = self::clean($data['assignee_id'] ?? null);
        if ($type === null) {
            return $this->assigneeFromText($id, 'assignee_id');
        }
        if ($id === null) {
            throw ValidationException::withMessages(['assignee_id' => 'assignee_id is required with assignee_type.']);
        }
        if ($type === 'agent') {
            if (! Agent::query()->whereKey($id)->exists()) {
                throw ValidationException::withMessages(['assignee_id' => "Unknown agent '$id' (GET /api/agents)."]);
            }

            return ['agent', $id];
        }

        return ['human', $this->humanAssignee($id, 'assignee_id')];
    }

    /** Owner shorthand -> owner id; 'user:<id>' must be someone in this workspace; other text stays as is. */
    private function humanAssignee(string $id, string $field): string
    {
        if (($owner = HumanActors::ownerAlias($id)) !== null) {
            return $owner;
        }
        if (HumanActors::isUserId($id) && ! HumanActors::isMemberId($id)) {
            throw ValidationException::withMessages([$field => "Unknown person '$id' in this workspace."]);
        }

        return $id;
    }

    private function assigneeFromText(?string $text, string $field): array
    {
        $text = self::clean($text);
        if ($text === null) {
            return [null, null];
        }
        if (HumanActors::ownerAlias($text) === null && Agent::query()->whereKey($text)->exists()) {
            return ['agent', $text];
        }

        return ['human', $this->humanAssignee($text, $field)];
    }

    /** 409 for edits on an archived ticket or a ticket of an archived project. */
    public function ensureWritable(Ticket $ticket): void
    {
        abort_if($ticket->project->trashed(), 404, "Unknown ticket '{$ticket->key}'.");
        abort_if($ticket->project->isArchived(), 409, "Project {$ticket->project->name} is archived; tickets are read-only.");
        abort_if($ticket->archived_at !== null, 409, "Ticket {$ticket->key} is archived; unarchive it first.");
    }

    public function event(Ticket $ticket, string $type, ?array $from, ?array $to, Actor $actor, ?CarbonInterface $at = null): TicketEvent
    {
        $e = new TicketEvent;
        $e->forceFill([
            'ticket_id' => $ticket->id,
            'project_id' => $ticket->project_id,
            'workstream_id' => $ticket->workstream_id,
            'type' => $type,
            'from' => $from,
            'to' => $to,
            'actor_id' => $actor->id,
            'actor_type' => $actor->type,
            'source' => $actor->source,
            'created_at' => $at ?? Carbon::now(),
        ]);
        $e->timestamps = false;
        $e->save();
        app(WebhookDispatcher::class)->ticketEvent($e);

        return $e;
    }

    /**
     * Status/ticket mismatch hints for the PM (SPEC §3): the PM's status stays the source of truth.
     *
     * @return list<array{code:string,count:int,message:string}>
     */
    public static function warnings(Project $project): array
    {
        $status = Project::query()->whereKey($project->id)->value('status');
        if ($status !== 'smooth') {
            return [];
        }
        $n = Ticket::query()->where('project_id', $project->id)->waitingOnInput()->whereNull('archived_at')->count();

        return $n > 0 ? [[
            'code' => 'status_smooth_but_waiting_tickets',
            'count' => $n,
            'message' => "Project status is Smooth sailing but $n ticket".($n === 1 ? '' : 's').' wait on '.HumanActors::ownerFirstName($project->workspace).'.',
        ]] : [];
    }

    public static function clean(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $v = trim((string) $v);

        return $v === '' ? null : $v;
    }
}
