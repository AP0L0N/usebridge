<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FindsTickets;
use App\Models\Project;
use App\Models\ProjectReadState;
use App\Models\Ticket;
use App\Models\TicketReadState;
use App\Services\Tickets\Actor;
use App\Services\Tickets\BoardView;
use App\Services\Tickets\ProjectStatusService;
use App\Services\Tickets\TicketService;
use App\Services\Tickets\TicketView;
use App\Services\Tickets\VoiceComments;
use App\Support\BoardColumns;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Response;

/**
 * Ticket writes from the Bridge UI (logged-in session, CSRF) as the signed-in user: Actor::forUser ('user:<id>', or the
 * legacy 'tilen' for the default workspace's owner), type human, source ui.
 * Every endpoint answers JSON when the request wants it (Accept: application/json), otherwise redirects back.
 */
class TicketController extends Controller
{
    use FindsTickets;

    public function __construct(private readonly TicketService $tickets) {}

    /**
     * Deep link, the one canonical ticket URL (TicketView::url): the board with the ticket open (modal on desktop,
     * full-screen sheet on mobile). The same path with a lower-case key or a ticket id redirects to the canonical one.
     */
    public function show(Request $request, ProjectController $projects, string $slug, string $key): Response|RedirectResponse
    {
        $ticket = $this->ticket($key, $this->projectBySlug($slug));
        if ($key !== $ticket->key) {
            return self::toCanonical($request, $ticket);
        }

        return $projects->show($request, $slug, $ticket);
    }

    /**
     * Alternate ticket links (/tickets/{ref}, /boards/{slug}/tickets/{ref}, …; {ref} = key in any case, or id): 302 to the
     * canonical URL. Keys are unique, and the lookup stays inside the viewer's workspace, so anything else is a 404.
     */
    public function redirect(Request $request): RedirectResponse
    {
        $ticket = $this->ticket((string) $request->route('ref'));
        abort_if($ticket->project === null || $ticket->project->trashed(), 404);

        return self::toCanonical($request, $ticket);
    }

    private static function toCanonical(Request $request, Ticket $ticket): RedirectResponse
    {
        return redirect()->route('projects.tickets.show', ['slug' => $ticket->project->slug, 'key' => $ticket->key, ...$request->query()]);
    }

    /** Quick add: {title*, status backlog|todo (default backlog), workstream (the board's tab; default the project's default)}. */
    public function store(Request $request, string $slug): JsonResponse|RedirectResponse
    {
        $project = $this->projectBySlug($slug);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:140'],
            'status' => ['nullable', Rule::in([BoardColumns::BACKLOG, BoardColumns::TODO])],
            ...TicketService::workstreamRules(),
        ]);
        $ticket = $this->tickets->create($project, ['title' => $data['title'], 'status' => $data['status'] ?? BoardColumns::BACKLOG, 'workstream' => $data['workstream'] ?? null], $this->actor($request));

        return $this->respond($request, $ticket, 201);
    }

    public function update(Request $request, string $slug, string $key): JsonResponse|RedirectResponse
    {
        $ticket = $this->ticket($key, $this->projectBySlug($slug));
        $data = $request->validate(TicketService::rules(false));

        return $this->respond($request, $this->tickets->update($ticket, $data, $this->actor($request)));
    }

    /** {status*, position|before_id|after_id, ask…}. */
    public function move(Request $request, string $slug, string $key): JsonResponse|RedirectResponse
    {
        $ticket = $this->ticket($key, $this->projectBySlug($slug));
        $data = $request->validate([
            'status' => ['required', TicketService::statusRule()],
            ...TicketService::placementRules(),
            ...TicketService::askRules(),
        ]);

        return $this->respond($request, $this->tickets->move($ticket, $data, $this->actor($request)));
    }

    /**
     * {body (required unless input_choice is one of the ask options), is_owner_input (alias is_tilen_input), input_choice}.
     * An input comment sets tilen_input_at (PM pickup); "Change answer" is simply another input comment.
     * A voice comment: multipart `audio` (no body) + the same is_owner_input flag; 202 with the stand-in while it is
     * transcribed (VoiceComments), 201 with the comment when the queue already ran it.
     */
    public function comment(Request $request, VoiceComments $voice, string $slug, string $key): JsonResponse|RedirectResponse
    {
        $ticket = $this->ticket($key, $this->projectBySlug($slug));
        if ($request->has('audio') || $request->hasFile('audio')) {
            $data = $request->validate([
                'audio' => ['required', 'prohibits:body,input_choice', ...VoiceComments::rules()['audio']],
                'is_owner_input' => ['sometimes', 'boolean'],
                'is_tilen_input' => ['sometimes', 'boolean'],
            ]);
            $isInput = (bool) ($data['is_owner_input'] ?? false) || (bool) ($data['is_tilen_input'] ?? false);
            $audio = $voice->store($ticket, $this->actor($request), $request->file('audio'), $isInput);
            if (! $request->expectsJson()) {
                return back(303);
            }
            $view = (new TicketView)->voiceComment($audio, $ticket->fresh());

            return response()->json(['data' => $view], $view['id'] === null ? 202 : 201);
        }
        $data = $request->validate([
            'body' => ['nullable', 'string', 'max:10000'],
            'is_owner_input' => ['sometimes', 'boolean'],
            'is_tilen_input' => ['sometimes', 'boolean'],
            'input_choice' => ['nullable', 'string', 'max:60'],
        ]);
        $isInput = (bool) ($data['is_owner_input'] ?? false) || (bool) ($data['is_tilen_input'] ?? false);
        $comment = $this->tickets->uiComment($ticket, $this->actor($request), $data['body'] ?? null, $data['input_choice'] ?? null, $isInput);

        if ($request->expectsJson()) {
            return response()->json(['data' => (new TicketView)->comment($comment->fresh(), $ticket->fresh())], 201);
        }

        return back(303);
    }

    public function archive(Request $request, string $slug, string $key): JsonResponse|RedirectResponse
    {
        $ticket = $this->ticket($key, $this->projectBySlug($slug));

        return $this->respond($request, $this->tickets->archive($ticket, $this->actor($request)));
    }

    public function unarchive(Request $request, string $slug, string $key): JsonResponse|RedirectResponse
    {
        $ticket = $this->ticket($key, $this->projectBySlug($slug));

        return $this->respond($request, $this->tickets->unarchive($ticket, $this->actor($request)));
    }

    /** The signed-in user opened the ticket: clears their unread_for_me (read state per user actor id). */
    public function seen(Request $request, string $slug, string $key): JsonResponse|RedirectResponse
    {
        $ticket = $this->ticket($key, $this->projectBySlug($slug));
        TicketReadState::query()->updateOrCreate(['user' => $this->actor($request)->id, 'ticket_id' => $ticket->id], ['last_seen_at' => Carbon::now()]);

        return $this->respond($request, $ticket);
    }

    /** The signed-in user opened the project: last_seen_at + status_seen_at (the status-change toast shows once). */
    public function projectSeen(Request $request, string $slug): JsonResponse|RedirectResponse
    {
        $project = $this->projectBySlug($slug);
        $now = Carbon::now();
        ProjectReadState::query()->updateOrCreate(['user' => $this->actor($request)->id, 'project_id' => $project->id], ['last_seen_at' => $now, 'status_seen_at' => $now]);

        return $request->expectsJson() ? response()->json(['data' => (new BoardView)->project($project->fresh())]) : back(303);
    }

    /** Status override {status, note}: set_by = the signed-in user's actor id, human, source ui. Archive/reopen allowed. */
    public function status(Request $request, ProjectStatusService $status, string $slug): JsonResponse|RedirectResponse
    {
        $project = $this->projectBySlug($slug);
        $data = $request->validate([
            'status' => ['required', Rule::in(Project::STATUSES)],
            'note' => ['nullable', 'string', 'max:280'],
        ]);
        $event = $status->set($project, $data['status'], TicketService::clean($data['note'] ?? null), $this->actor($request));
        if (! $request->expectsJson()) {
            return back(303);
        }
        $view = new TicketView;

        return response()->json([
            'data' => ['project_id' => $project->id, 'current' => $status->current($project->fresh(), $view), 'event' => $status->event($event, $view)],
            'warnings' => TicketService::warnings($project),
        ]);
    }

    /** The signed-in web user as actor (the web routes require a login). */
    private function actor(Request $request): Actor
    {
        return Actor::forUser($request->user());
    }

    private function respond(Request $request, Ticket $ticket, int $code = 200): JsonResponse|RedirectResponse
    {
        if (! $request->expectsJson()) {
            return back(303);
        }

        return response()->json(['data' => (new TicketView)->ticket($ticket->fresh()), 'warnings' => TicketService::warnings($ticket->project)], $code);
    }
}
