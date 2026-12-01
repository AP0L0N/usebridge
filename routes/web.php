<?php

use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\AgentsController;
use App\Http\Controllers\AgentWebhookController;
use App\Http\Controllers\Auth\AccountDeletionController;
use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\McpOAuthController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\ProfileController;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\Auth\SignupController;
use App\Http\Controllers\Auth\TokenController;
use App\Http\Controllers\CursorCsvController;
use App\Http\Controllers\Pages\AccountPageController;
use App\Http\Controllers\Pages\AuthPageController;
use App\Http\Controllers\Pages\LegalPageController;
use App\Http\Controllers\Pages\OnboardingController;
use App\Http\Controllers\PolymarketController;
use App\Http\Controllers\PortfolioController;
use App\Http\Controllers\PowerSaverController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ProjectSetupController;
use App\Http\Controllers\PublicShareController;
use App\Http\Controllers\QuestionPanelController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\StatusUpdateController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\TicketRefController;
use App\Http\Controllers\TicketShareLinkController;
use App\Http\Controllers\UsageController;
use App\Http\Controllers\VoiceCommentController;
use App\Http\Controllers\WorkstreamController;
use App\Http\Middleware\EnsureUserWorkspace;
use App\Http\Middleware\LegacyReadOnly;
use App\Http\Middleware\RequireAdmin;
use App\Http\Middleware\RequireAppFeature;
use App\Http\Middleware\RequireVerifiedEmail;
use App\Http\Middleware\RequireWorkspaceFeature;
use App\Http\Middleware\ShowLandingToGuests;
use App\Models\Workspace;
use App\Support\Legal\LegalPages;
use Illuminate\Support\Facades\Route;

// Legal pages (EN + SL): public, no login; the footer on every page links to them.
foreach (LegalPages::PAGES as $id => $page) {
    Route::get($page['path'], LegalPageController::class)->defaults('legalPage', $id)->name('legal.'.$id);
}

// Public ticket share links (ShareLinks): no login, the only public routes into ticket data, all under /s/{token}. The
// token is checked in the controller, so an unknown, expired or revoked one answers the same 404 page. Headers
// (noindex, no Referer): the global PublicShareHeaders.
Route::prefix('/s/{token}')->group(function () {
    Route::get('/', [PublicShareController::class, 'show'])->middleware('throttle:share-view')->name('share.show');
    Route::post('/comments', [PublicShareController::class, 'comment'])->middleware('throttle:share-comment')->name('share.comments.store');
});

// Accounts (docs/MULTI-USER-PLAN.md §2, §8): Inertia screens (GET) over the JSON writes. Guests land on /login; a
// logged-in user acts in their own workspace (the shared AUTH-1 workspace password was removed before launch).
Route::get('/login', [AuthPageController::class, 'login'])->name('login.show');
Route::get('/signup', [AuthPageController::class, 'signup'])->name('signup.show');
Route::get('/forgot-password', [AuthPageController::class, 'forgot'])->name('password.request');
Route::get('/reset-password/{token}', [AuthPageController::class, 'reset'])->name('password.reset');
Route::get('/signup/form', [SignupController::class, 'form'])->name('signup.form');
Route::post('/signup', [SignupController::class, 'store'])->middleware('throttle:signup')->name('signup');
Route::post('/login', [LoginController::class, 'login'])->name('login');
Route::post('/login/cancel-deletion', [LoginController::class, 'cancelDeletion'])->name('login.cancel-deletion');
Route::post('/logout', [LoginController::class, 'logout'])->name('logout');
Route::post('/forgot-password', [PasswordController::class, 'forgot'])->middleware('throttle:6,1')->name('password.email');
Route::post('/reset-password', [PasswordController::class, 'reset'])->middleware('throttle:6,1')->name('password.update');
Route::get('/email/verify', [EmailVerificationController::class, 'notice'])->name('verification.notice');
// Signed, checked in the controller (S5) so an invalid / expired link gets a page with a resend, not a bare 403.
Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
    ->middleware('throttle:6,1')->name('verification.verify');
Route::post('/email/verification-notification', [EmailVerificationController::class, 'resend'])
    ->middleware(['auth', 'throttle:6,1'])->name('verification.send');
// Email change link (mail to the new address): signed, checked in the controller so an expired link gets a message.
Route::get('/account/email/verify/{id}/{hash}', [ProfileController::class, 'verify'])
    ->whereNumber('id')->middleware('throttle:6,1')->name('account.email.verify');

Route::middleware(['auth', EnsureUserWorkspace::class])->prefix('account')->group(function () {
    Route::get('/', [AccountPageController::class, 'show'])->name('account.show');
    Route::patch('/', [ProfileController::class, 'update'])->middleware('throttle:account-update')->name('account.update');
    Route::post('/email/resend', [ProfileController::class, 'resend'])->middleware('throttle:account-email')->name('account.email.resend');
    Route::delete('/email/pending', [ProfileController::class, 'cancel'])->middleware('throttle:account-update')->name('account.email.cancel');
    Route::put('/password', [PasswordController::class, 'change'])->name('account.password');
    Route::get('/sessions', [SessionController::class, 'index'])->name('account.sessions');
    Route::delete('/sessions/others', [SessionController::class, 'destroyOthers'])->name('account.sessions.others');
    Route::delete('/sessions', [SessionController::class, 'destroyAll'])->name('account.sessions.all');
    Route::get('/tokens', [AccountPageController::class, 'tokens'])->name('account.tokens');
    Route::post('/tokens', [TokenController::class, 'store'])->middleware(RequireVerifiedEmail::class)->name('account.tokens.store');
    Route::delete('/tokens/{id}', [TokenController::class, 'destroy'])->whereNumber('id')->name('account.tokens.destroy');
    Route::post('/delete', [AccountDeletionController::class, 'request'])->middleware('throttle:account-update')->name('account.delete');
    Route::get('/export', [AccountDeletionController::class, 'export'])->middleware('throttle:6,1')->name('account.export');
});

// Owner admin: user list + disable/enable only (docs/MULTI-USER-PLAN.md §5); 404 unless a logged-in is_admin user.
Route::middleware(RequireAdmin::class)->prefix('admin')->group(function () {
    Route::get('/users', [AdminUserController::class, 'index'])->name('admin.users');
    Route::post('/users/{id}/disable', [AdminUserController::class, 'disable'])->whereNumber('id')->name('admin.users.disable');
    Route::post('/users/{id}/enable', [AdminUserController::class, 'enable'])->whereNumber('id')->name('admin.users.enable');
});

// OAuth consent for MCP clients (docs/MCP-OAUTH.md): a guest logs in first and comes back (LoginController).
Route::middleware(EnsureUserWorkspace::class)->group(function () {
    Route::get('/oauth/authorize', [McpOAuthController::class, 'consent'])->name('mcp.oauth.authorize');
    Route::post('/oauth/authorize', [McpOAuthController::class, 'decide'])->middleware('throttle:30,1')->name('mcp.oauth.decide');
});

Route::get('/welcome', OnboardingController::class)->middleware(['auth', EnsureUserWorkspace::class])->name('onboarding');

// A logged-in user's own projects (onboarding step 1, board "Column labels"): JSON, own workspace only (§8).
Route::middleware(['auth', EnsureUserWorkspace::class])->group(function () {
    Route::post('/projects', [ProjectSetupController::class, 'store'])->middleware('throttle:30,1')->name('projects.store');
    Route::put('/projects/{slug}/column-labels', [ProjectSetupController::class, 'updateColumnLabels'])->name('projects.column-labels.update');
    // Portfolio Finder (README §3): rename / soft-delete a project; add, rename, delete (with ticket transfer), reorder workstreams.
    Route::patch('/projects/{slug}', [ProjectSetupController::class, 'rename'])->middleware('throttle:60,1')->name('projects.rename');
    Route::post('/projects/{slug}/workstreams', [WorkstreamController::class, 'store'])->middleware('throttle:60,1')->name('workstreams.store');
    Route::patch('/projects/{slug}/workstreams/{id}', [WorkstreamController::class, 'update'])->middleware('throttle:60,1')->name('workstreams.update');
    Route::delete('/projects/{slug}/workstreams/{id}', [WorkstreamController::class, 'destroy'])->middleware('throttle:60,1')->name('workstreams.destroy');
    Route::post('/projects/{slug}/workstreams/{id}/move-tickets', [WorkstreamController::class, 'moveTickets'])->middleware('throttle:60,1')->name('workstreams.move-tickets');
    Route::post('/projects/{slug}/workstreams/{id}/default', [WorkstreamController::class, 'makeDefault'])->middleware('throttle:60,1')->name('workstreams.default');
    Route::post('/projects/{slug}/workstreams/{id}/reorder', [WorkstreamController::class, 'reorder'])->middleware('throttle:60,1')->name('workstreams.reorder');
});

// `/` shows the public landing page to pure guests, the Portfolio to everyone else (ShowLandingToGuests runs first).
Route::get('/', PortfolioController::class)->middleware([ShowLandingToGuests::class, EnsureUserWorkspace::class])->name('portfolio');

Route::middleware(EnsureUserWorkspace::class)->group(function () {
    // The Finder keeps its selection in the URL (/portfolio?project=…), so Back from a board returns to the same state.
    Route::get('/portfolio', PortfolioController::class)->name('portfolio.finder');
    Route::get('/projects/{slug}', [ProjectController::class, 'show'])->name('projects.show');
    // The open board's 60 s change poll: ETag of BoardView::stamp, 304 while unchanged (?ws= = the board's workstream).
    Route::get('/projects/{slug}/board-stamp', [ProjectController::class, 'boardStamp'])->name('projects.board-stamp');
    Route::post('/projects/{slug}/status-updates', [StatusUpdateController::class, 'store'])->name('projects.status-updates.store');
    Route::post('/projects/{slug}/inputs/{id}/resolve', [ProjectController::class, 'resolveInput'])
        ->middleware(LegacyReadOnly::class)->name('projects.inputs.resolve');
    // r4 Questions panel (QuestionPanelController): {id} = 'q-' + ticket id. A legacy questions.id still reaches the old
    // answer action through LegacyReadOnly (410 once BRIDGE_LEGACY_READ_ONLY is on).
    Route::post('/projects/{slug}/questions/{id}/answer', [QuestionPanelController::class, 'answer'])->name('projects.questions.answer');
    Route::post('/projects/{slug}/questions/{id}/dismiss', [QuestionPanelController::class, 'dismiss'])->name('projects.questions.dismiss');
    Route::post('/projects/{slug}/questions/{id}/restore', [QuestionPanelController::class, 'restore'])->name('projects.questions.restore');
    // Tickets: board writes from the web UI as the signed-in user (Actor::forUser, source ui). JSON with Accept: application/json, else redirect back.
    Route::get('/projects/{slug}/tickets/{key}', [TicketController::class, 'show'])->name('projects.tickets.show');
    Route::post('/projects/{slug}/tickets', [TicketController::class, 'store'])->name('projects.tickets.store');
    // Other ways a ticket link gets written (agents copy the API's /tickets/{key}): 302 to the canonical URL above.
    foreach (['/tickets/{ref}', '/ticket/{ref}', '/projects/{slug}/ticket/{ref}', '/boards/{slug}/tickets/{ref}', '/board/{slug}/tickets/{ref}'] as $i => $path) {
        Route::get($path, [TicketController::class, 'redirect'])->where('ref', 'tk-[A-Za-z0-9_-]+|[A-Za-z][A-Za-z0-9]{0,7}-\d+')->name('tickets.redirect.'.$i);
    }
    Route::patch('/projects/{slug}/tickets/{key}', [TicketController::class, 'update'])->name('projects.tickets.update');
    Route::post('/projects/{slug}/tickets/{key}/move', [TicketController::class, 'move'])->name('projects.tickets.move');
    Route::post('/projects/{slug}/tickets/{key}/comments', [TicketController::class, 'comment'])->name('projects.tickets.comments.store');
    // Voice comments (VoiceComments): the recording for the thread's player (byte ranges) and "Retry transcription".
    Route::get('/projects/{slug}/tickets/{key}/voice/{id}/audio', [VoiceCommentController::class, 'audio'])->whereNumber('id')->name('projects.tickets.voice.audio');
    Route::post('/projects/{slug}/tickets/{key}/voice/{id}/retry', [VoiceCommentController::class, 'retry'])->whereNumber('id')->middleware('throttle:30,1')->name('projects.tickets.voice.retry');
    Route::post('/projects/{slug}/tickets/{key}/archive', [TicketController::class, 'archive'])->name('projects.tickets.archive');
    Route::post('/projects/{slug}/tickets/{key}/unarchive', [TicketController::class, 'unarchive'])->name('projects.tickets.unarchive');
    Route::post('/projects/{slug}/tickets/{key}/seen', [TicketController::class, 'seen'])->name('projects.tickets.seen');
    Route::post('/projects/{slug}/seen', [TicketController::class, 'projectSeen'])->name('projects.seen');
    // Public share links of a ticket (the drawer sidebar): workspace owner only (Gate 'share-ticket'), session only.
    Route::middleware(['auth', 'throttle:60,1'])->prefix('/projects/{slug}/tickets/{key}/share-links')->group(function () {
        Route::get('/', [TicketShareLinkController::class, 'index'])->name('projects.tickets.share-links.index');
        Route::post('/', [TicketShareLinkController::class, 'store'])->name('projects.tickets.share-links.store');
        Route::patch('/{id}', [TicketShareLinkController::class, 'update'])->whereNumber('id')->name('projects.tickets.share-links.update');
        Route::delete('/{id}', [TicketShareLinkController::class, 'destroy'])->whereNumber('id')->name('projects.tickets.share-links.destroy');
    });
    // Ticket references in text ([[ticket:id|key]], App\Support\TicketRefs): batch lookup for the chips, modal payload by id.
    Route::get('/ticket-refs', [TicketRefController::class, 'index'])->name('ticket-refs.index');
    // {id}: a ticket id from a token, or a key (?ticket=KEY deep links to a ticket of another project).
    Route::get('/ticket-refs/{id}', [TicketRefController::class, 'show'])->where('id', 'tk-[A-Za-z0-9_-]+|[A-Za-z][A-Za-z0-9]{0,7}-\d+')->name('ticket-refs.show');
    // Global search (Cmd/Ctrl+K in the app shell): tickets, projects and workstreams of the workspace; ?archived=1 = "Show archived".
    Route::get('/search', SearchController::class)->name('search');
    Route::patch('/projects/{slug}/status', [TicketController::class, 'status'])->name('projects.status.update');
    Route::post('/projects/{slug}/archive', [ProjectController::class, 'archive'])->name('projects.archive');
    Route::post('/projects/{slug}/unarchive', [ProjectController::class, 'unarchive'])->name('projects.unarchive');
    // Nav v3: Power Saver is hidden behind BRIDGE_FEATURE_POWER_SAVER (off = redirect to /portfolio).
    Route::middleware(RequireAppFeature::class.':power_saver')->group(function () {
        Route::get('/power-saver', [PowerSaverController::class, 'show'])->name('power-saver');
        Route::patch('/power-saver', [PowerSaverController::class, 'update'])->middleware('throttle:30,1')->name('power-saver.update');
    });
    Route::get('/usage', [UsageController::class, 'index'])->name('usage');
    Route::get('/usage/agents/{agentId}', [UsageController::class, 'agent'])
        ->where('agentId', '[A-Za-z0-9_-]{1,64}')
        ->name('usage.agent');
    // Agent instructions: the owner saves a proposed description (403 for others); the daily sync applies it.
    Route::post('/usage/agents/{agentId}/instructions', [AgentsController::class, 'saveInstructions'])
        ->where('agentId', '[A-Za-z0-9_-]{1,64}')
        ->middleware('throttle:30,1')
        ->name('usage.agent.instructions');
    Route::get('/agents', [AgentsController::class, 'index'])->name('agents');
    // Agent webhooks (docs/API-WEBHOOKS.md): the workspace owner edits any agent's webhook (403 for others).
    Route::get('/agents/webhooks', [AgentWebhookController::class, 'index'])->name('agents.webhooks');
    Route::middleware('throttle:30,1')->prefix('/agents/webhooks/{agentId}')->where(['agentId' => '[A-Za-z0-9_-]{1,64}'])->group(function () {
        Route::put('/', [AgentWebhookController::class, 'update'])->name('agents.webhooks.update');
        Route::delete('/', [AgentWebhookController::class, 'destroy'])->name('agents.webhooks.destroy');
        Route::post('/rotate-secret', [AgentWebhookController::class, 'rotateSecret'])->name('agents.webhooks.rotate-secret');
        Route::post('/test', [AgentWebhookController::class, 'test'])->name('agents.webhooks.test');
    });
    // Cursor dashboard CSV export (individual plan): the workspace owner only; 404 for others.
    Route::post('/usage/cursor-csv', [CursorCsvController::class, 'store'])->middleware('throttle:cursor-csv')->name('usage.cursor-csv');
    // Polymarket desk: hidden behind BRIDGE_FEATURE_POLYMARKET (off = redirect to /portfolio); when on, only workspaces
    // with the polymarket feature, and only their owner; 404 for everyone else.
    Route::get('/polymarket', [PolymarketController::class, 'index'])
        ->middleware([RequireAppFeature::class.':polymarket', RequireWorkspaceFeature::class.':'.Workspace::FEATURE_POLYMARKET.',owner'])->name('polymarket');
    // Anything else under the hidden features: /portfolio while the switch is off, 404 when it is on.
    foreach (['polymarket' => 'polymarket', 'power-saver' => 'power_saver'] as $path => $feature) {
        Route::get("/$path/{rest}", fn () => abort(404))->where('rest', '.*')->middleware(RequireAppFeature::class.':'.$feature);
    }
    // r0 screens removed in r1.
    Route::redirect('/ops', '/');
    Route::redirect('/queue', '/');
});
