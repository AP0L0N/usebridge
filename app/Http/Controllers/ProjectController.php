<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\Label;
use App\Models\Project;
use App\Models\Question;
use App\Models\RequiredInput;
use App\Models\StatusUpdate;
use App\Models\Ticket;
use App\Models\TicketShareLink;
use App\Models\User;
use App\Models\Workstream;
use App\Services\InputResolution;
use App\Services\QuestionAnswer;
use App\Services\Tickets\Actor;
use App\Services\Tickets\BoardView;
use App\Services\Tickets\HumanActors;
use App\Services\Tickets\OpenAsks;
use App\Services\Tickets\ProjectStatusService;
use App\Services\Tickets\Questions;
use App\Services\Tickets\TicketView;
use App\Services\Tickets\Workstreams;
use App\Services\Webhooks\WebhookDispatcher;
use App\Support\BoardColumns;
use App\Support\TicketRefs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ProjectController extends Controller
{
    /**
     * The Kanban board (SPEC §2). The old sections (status feed, Required inputs, Next steps, Questions) are no longer
     * shown; their tables stay as read-only history. Props are closures so partial reloads (60 s poll: only=board,
     * ticket modal: only=ticket) compute just what they ask for. ?done=all lists every Done ticket ("Show N older").
     * Without a workstream in the URL (/projects/{slug}, or a ?ws= that no longer resolves) it redirects to the default
     * workstream's board (?ws={id}, the rest of the query kept); a ticket deep link opens on the ticket's own workstream.
     */
    public function show(Request $request, string $slug, ?Ticket $ticket = null): Response|RedirectResponse
    {
        $project = Project::query()->where('slug', $slug)->firstOrFail();
        $view = new TicketView;
        $ref = $request->query('ws');
        if ($ticket === null && (! is_string($ref) || Workstreams::resolve($project, $ref) === null)) {
            return redirect()->route('projects.show', ['slug' => $project->slug, ...$request->query(), 'ws' => self::workstream($project, null)->id]);
        }
        $workstream = self::workstream($project, $ref, $ticket);
        // Opening a workstream's board clears its badge for this user right away (README §2).
        if ($request->user() instanceof User) {
            Workstreams::markViewed($workstream, $request->user());
        }

        return Inertia::render('Board', [
            ...self::boardProps($request, $project, $workstream, $ticket, $view),
            // r4 Questions for you: the open asks, oldest first (OpenAsks; also GET /api/projects/{id}/asks). Answer = the
            // owner input comment route (projects.tickets.comments.store); partial reload only=openAsks,board after it.
            'openAsks' => fn () => OpenAsks::list($project, $view),
            // r4 Questions panel (design/r4): {open, answered, closed, has_any} (Questions::panel; also GET
            // /api/projects/{id}/questions). Writes: projects.questions.answer|dismiss|restore; reload only=questions,board.
            'questions' => fn () => Questions::panel($project, $view),
            'now' => now()->toIso8601String(),
        ]);
    }

    /**
     * Props of one workstream's board (the Board page, and the Portfolio's board column): closures, so partial reloads
     * (60 s poll: only=board, ticket modal: only=ticket) compute just what they ask for. ?done=all lists every Done ticket.
     *
     * @return array<string, mixed>
     */
    public static function boardProps(Request $request, Project $project, Workstream $workstream, ?Ticket $ticket, TicketView $view): array
    {
        $doneSince = $request->query('done') === 'all' ? Carbon::createFromTimestamp(0) : null;

        return [
            // `stamp` (taken before the build, so a write in between only causes one extra reload): the 60 s poll's ETag.
            'board' => function () use ($request, $project, $doneSince, $workstream, $view) {
                $board = new BoardView($view);
                $stamp = $board->stamp($project, $workstream->id);

                return [...self::withShareFlags(self::withTitleRefs($board->build($project, $doneSince, false, $workstream->id), $project), $request), 'stamp' => $stamp];
            },
            // Workstream tabs (README §1.3): board order, the viewer's badges; `workstream` = the selected id (?ws=).
            'workstreams' => fn () => Workstreams::rowsFor([$project], $request->user())[$project->id] ?? [],
            'workstream' => $workstream->id,
            'statusHistory' => fn () => (new ProjectStatusService)->history($project, $view, 50),
            // Go-live N1: the newest posted status update (POST /api/status-updates, MCP post_status), shown under the status.
            'latestUpdate' => fn () => self::latestUpdate($project, $view),
            'people' => fn () => self::people(HumanActors::viewerId()),
            'labels' => fn () => Label::query()->orderBy('name')->get()->map->toView()->values()->all(),
            'doneAll' => $doneSince !== null,
            // Column labels editor: logged-in workspace members only.
            'columnLabelsUrl' => $request->user() !== null ? route('projects.column-labels.update', $project->slug) : null,
            'defaultColumns' => BoardColumns::all(),
            'ticket' => fn () => $ticket ? self::ticketDetail($ticket, $view) : null,
        ];
    }

    /**
     * The 60 s board poll's cheap check: the workstream's change stamp (BoardView::stamp) as an ETag. 304 with no body
     * while If-None-Match still matches; otherwise 200 and the board reloads (only=board,…).
     */
    public function boardStamp(Request $request, string $slug): JsonResponse
    {
        $project = Project::query()->where('slug', $slug)->firstOrFail();
        $stamp = (new BoardView)->stamp($project, self::workstream($project, $request->query('ws'))->id);
        $response = response()->json(['data' => ['stamp' => $stamp]])->setEtag($stamp)->setPrivate();
        $response->isNotModified($request);

        return $response;
    }

    /**
     * Card titles with ticket references (README §11.2): `title_refs` = the title with mentions of existing tickets as
     * [[ticket:…]] tokens, only on cards whose title mentions one. Read time only (titles are stored plain); web only,
     * so the REST / MCP board stays as it was.
     *
     * @param  array{columns: list<array{tickets: list<array<string, mixed>>}>}  $board
     * @return array<string, mixed>
     */
    private static function withTitleRefs(array $board, Project $project): array
    {
        $titles = [];
        foreach ($board['columns'] as $c => $col) {
            foreach ($col['tickets'] as $i => $t) {
                $titles["$c:$i"] = (string) $t['title'];
            }
        }
        foreach (TicketRefs::tokenizeMany($titles, $project->workspace_id) as $at => $tokenized) {
            [$c, $i] = explode(':', $at);
            $board['columns'][(int) $c]['tickets'][(int) $i]['title_refs'] = $tokenized;
        }

        return $board;
    }

    /**
     * Cards with an active public share link get `shared: true` (the card's "shared" icon): only for the workspace owner,
     * who alone manages the links (Gate 'share-ticket'), in one query for the whole board. Web only: the REST / MCP board
     * and every other viewer never see share link data.
     *
     * @param  array{columns: list<array{tickets: list<array<string, mixed>>}>}  $board
     * @return array<string, mixed>
     */
    private static function withShareFlags(array $board, Request $request): array
    {
        $user = $request->user();
        $workspace = HumanActors::workspace();
        if (! $user instanceof User || $workspace === null || ! $workspace->isOwnedBy($user)) {
            return $board;
        }
        $ids = collect($board['columns'])->flatMap(fn (array $col) => array_column($col['tickets'], 'id'))->all();
        $shared = array_flip(TicketShareLink::query()->whereIn('ticket_id', $ids)->active()->distinct()->pluck('ticket_id')->all());
        foreach ($board['columns'] as $c => $col) {
            foreach ($col['tickets'] as $i => $t) {
                $board['columns'][$c]['tickets'][$i]['shared'] = isset($shared[$t['id']]);
            }
        }

        return $board;
    }

    /**
     * ?ws= (id, or a current / older name), else the deep-linked ticket's workstream, else the project's default
     * workstream; without a default the first tab, and "General" is created only for a project that has none at all.
     */
    public static function workstream(Project $project, mixed $ref, ?Ticket $ticket = null): Workstream
    {
        if (is_string($ref) && ($found = Workstreams::resolve($project, $ref))) {
            return $found;
        }
        if ($ticket !== null && ($own = Workstream::query()->find($ticket->workstream_id))) {
            return $own;
        }
        $all = Workstreams::ordered($project);

        return $all->firstWhere('is_default', true) ?? $all->first() ?? Workstreams::ensureDefault($project);
    }

    /** @return array{id:string,body:string,agent_id:string,agent_name:?string,source:?string,created_at:?string,count:int}|null */
    public static function latestUpdate(Project $project, TicketView $view): ?array
    {
        $q = StatusUpdate::query()->where('project_id', $project->id);
        $u = (clone $q)->orderByDesc('created_at')->orderByDesc('id')->first();

        return $u === null ? null : [
            'id' => $u->id,
            'body' => $u->body,
            'agent_id' => $u->agent_id,
            'agent_name' => $view->name($u->agent_id),
            'source' => $u->source,
            'created_at' => $u->created_at?->toIso8601String(),
            'count' => $q->count(),
        ];
    }

    /** Ticket detail for the modal: detail() plus when the signed-in user last opened it (the thread's "New" divider). */
    public static function ticketDetail(Ticket $ticket, TicketView $view): array
    {
        $titleRefs = TicketRefs::tokenizeMany([(string) $ticket->title], $ticket->workspace_id)[0] ?? null;

        return [
            ...$view->detail($ticket),
            'last_seen_at' => $ticket->viewerReadState?->last_seen_at?->toIso8601String(),
            // The sidebar's "Share publicly" list: the workspace owner only (Gate 'share-ticket').
            'can_share' => Gate::allows('share-ticket', $ticket),
            ...($titleRefs !== null ? ['title_refs' => $titleRefs] : []),
        ];
    }

    /**
     * The workspace's people (the viewer first, role "You"; then the owner and members) and agents, for avatars, role
     * tags and the assignee picker. Human ids are actor ids (HumanActors). @return list<array{id:string,name:string,role:string,type:string}>
     */
    public static function people(string $viewer): array
    {
        $workspace = HumanActors::workspace();
        $humans = collect(HumanActors::users($workspace))
            ->map(function ($u) use ($workspace, $viewer) {
                $id = HumanActors::idFor($u, $workspace);

                return [
                    'id' => $id,
                    'name' => (string) Actor::label($id, [Actor::TILEN => HumanActors::ownerFirstName($workspace), $id => $u->name]),
                    'role' => $id === $viewer ? 'You' : ($workspace?->isOwnedBy($u) ? 'Owner' : 'Member'),
                    'type' => 'human',
                ];
            })
            ->sortBy(fn (array $h) => $h['id'] === $viewer ? 0 : 1)->values()->all();

        return [
            ...$humans,
            ...Agent::query()->orderBy('name')->get(['id', 'name', 'role_label'])
                ->map(fn (Agent $a) => ['id' => $a->id, 'name' => $a->name, 'role' => (string) $a->role_label, 'type' => 'agent'])->all(),
        ];
    }

    /** Web-session tick/untick (CSRF-protected web route). resolved_by = the signed-in user's actor id. */
    public function resolveInput(Request $request, string $slug, string $id): RedirectResponse
    {
        $data = $request->validate(['resolved' => ['required', 'boolean']]);
        $project = Project::query()->where('slug', $slug)->firstOrFail();
        $input = RequiredInput::query()->where('project_id', $project->id)->findOrFail($id);
        $data['resolved'] ? InputResolution::resolve($input, Actor::forUser($request->user())->id) : InputResolution::reopen($input);

        return back(303);
    }

    /** r4 web-session answer (CSRF-protected web route); same rules as the API PATCH. Webhook: question.answered. */
    public function answerQuestion(Request $request, string $slug, string $id): RedirectResponse
    {
        $data = $request->validate(QuestionAnswer::rules());
        $project = Project::query()->where('slug', $slug)->firstOrFail();
        $question = Question::query()->where('project_id', $project->id)->where('state', '!=', 'closed')->findOrFail($id);
        QuestionAnswer::answer($question, $data['answer_choice'] ?? null, $data['answer_text'] ?? null)->save();
        app(WebhookDispatcher::class)->questionAnswered($question, Actor::forUser($request->user()));

        return back(303);
    }

    /** Archive/unarchive from the UI: logged in project_status_events as the signed-in user/human/ui, nothing is deleted. */
    public function archive(Request $request, ProjectStatusService $status, string $slug): JsonResponse|RedirectResponse
    {
        $project = Project::query()->where('slug', $slug)->firstOrFail();
        $status->archive($project, Actor::forUser($request->user()));

        return $this->archiveResponse($request, $status, $project);
    }

    public function unarchive(Request $request, ProjectStatusService $status, string $slug): JsonResponse|RedirectResponse
    {
        $project = Project::query()->where('slug', $slug)->firstOrFail();
        $status->unarchive($project, Actor::forUser($request->user()));

        return $this->archiveResponse($request, $status, $project);
    }

    private function archiveResponse(Request $request, ProjectStatusService $status, Project $project): JsonResponse|RedirectResponse
    {
        if (! $request->expectsJson()) {
            return back(303);
        }

        return response()->json(['data' => ['project_id' => $project->id, 'current' => $status->current($project->fresh(), new TicketView)]]);
    }
}
