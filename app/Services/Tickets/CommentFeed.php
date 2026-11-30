<?php

namespace App\Services\Tickets;

use App\Models\TicketComment;
use App\Support\BoardColumns;

/**
 * Captain's answers relay (GET /api/ticket-comments/feed): comments in id order after a cursor, with the ticket and
 * project attached so a relay message needs no further lookups. Retracted comments are left out, and so are superseded
 * owner inputs (QA MED-1: replaced by a newer input before pickup); an input that replaced earlier ones lists them in
 * supersedes_comment_ids, so a relay that already sent the old answer can say it changed. Comments visitors posted on
 * a public share link are never in it (any author filter).
 *
 * @param  array{after?:?int, since?:?string, author?:?string, inputs_only?:?bool, project_id?:?string, limit?:?int}  $f
 */
final class CommentFeed
{
    public const DEFAULT_LIMIT = 50;

    /** @var array<int, list<int>> comment id => ids of the inputs it superseded (current page) */
    private array $supersedes = [];

    public function __construct(private readonly TicketView $view = new TicketView) {}

    public function page(array $f): array
    {
        $limit = (int) ($f['limit'] ?? self::DEFAULT_LIMIT);
        // Never a public share link visitor's comment: the relay brings people's answers to the PM, and visitors are not input.
        $q = TicketComment::query()->whereNull('retracted_at')->whereNull('superseded_at')
            ->where('author_type', '!=', TicketComment::PUBLIC_AUTHOR)->with(['ticket.project', 'audio'])->orderBy('id');

        if (isset($f['after']) && $f['after'] !== null) {
            $q->where('id', '>', (int) $f['after']);
        } elseif (! empty($f['since'])) {
            $q->where('created_at', '>=', TicketView::time($f['since']));
        }
        match ($f['author'] ?? 'humans') {
            // People in the UI ('tilen' = the old name of this filter).
            'humans', 'tilen' => $q->where(fn ($w) => $w->where('author_id', Actor::TILEN)->orWhere('author_id', 'like', HumanActors::USER_PREFIX.'%')),
            'agents' => $q->where('author_type', 'agent'),
            default => null,
        };
        if (! empty($f['inputs_only'])) {
            $q->where('is_tilen_input', true);
        }
        if (! empty($f['project_id'])) {
            $q->whereHas('ticket', fn ($t) => $t->where('project_id', $f['project_id']));
        }

        $rows = $q->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit);
        $last = $rows->last();
        $this->supersedes = TicketComment::query()->whereIn('superseded_by_comment_id', $rows->modelKeys())->orderBy('id')
            ->get(['id', 'superseded_by_comment_id'])->groupBy('superseded_by_comment_id')
            ->map(fn ($g) => $g->pluck('id')->all())->all();

        return [
            'data' => $rows->map(fn (TicketComment $c) => $this->item($c))->values()->all(),
            // Store it and pass it back as ?after=; it stays put when the page is empty.
            'next_cursor' => $last ? (string) $last->id : (isset($f['after']) && $f['after'] !== null ? (string) $f['after'] : null),
            'has_more' => $hasMore,
        ];
    }

    private function item(TicketComment $c): array
    {
        $t = $c->ticket;
        $p = $t->project;

        return [
            'id' => $c->id,
            'cursor' => (string) $c->id,
            'body' => $c->body,
            // A voice comment: body = its transcript; audio_url = the recording over the API.
            'is_voice' => $c->audio !== null,
            'audio_url' => $c->audio ? TicketView::audioUrl($c->audio) : null,
            'is_tilen_input' => $c->is_tilen_input,
            'is_owner_input' => $c->is_tilen_input,
            'input_choice' => $c->input_choice,
            'supersedes_comment_ids' => $this->supersedes[$c->id] ?? [],
            'author_type' => $c->author_type,
            'author_id' => $c->author_id,
            'author_name' => $this->view->name($c->author_id),
            'created_at' => $c->created_at?->toIso8601String(),
            'ticket' => [
                'id' => $t->id,
                'key' => $t->key,
                'title' => $t->title,
                'status' => $t->status,
                'status_label' => BoardColumns::label($t->status),
                'assignee_type' => $t->assignee_type,
                'assignee_id' => $t->assignee_id,
                'assignee_name' => $this->view->name($t->assignee_id),
                'ask' => $t->ask,
                'needs_pm_pickup' => $t->needsPmPickup(),
                'url' => TicketView::url($p, $t->key),
            ],
            'project' => [
                'id' => $p->id,
                'name' => $p->name,
                'slug' => $p->slug,
                'pm_agent_id' => $p->owner_agent_id,
                'pm_name' => $this->view->name($p->owner_agent_id),
            ],
        ];
    }
}
