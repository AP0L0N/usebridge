<?php

return [
    /*
    | Bridge r1 migration: carry r0 items over as open Required inputs?
    | true  (default) = projects.needs_decision + open/assigned project CEO-queue items
    |                   become open inputs.
    | false ("start clean") = no inputs are created; the r0 data is still kept
    |                   in legacy_r0_* tables either way.
    | Only read once, by migration 2026_10_12_180000. Set BRIDGE_R1_CARRY_OVER=false
    | in .env (or inline on the migrate command) and clear the config cache first.
    */
    'r1_carry_over' => filter_var(env('BRIDGE_R1_CARRY_OVER', true), FILTER_VALIDATE_BOOL),

    /*
    | Tickets cutover: when true, legacy write endpoints (questions, inputs, next-steps, ceo-queue-items; web input
    | resolve and question answer) answer 410 and point to docs/API-TICKETS.md. GETs keep working. Flip at UI cutover.
    */
    'legacy_read_only' => filter_var(env('BRIDGE_LEGACY_READ_ONLY', false), FILTER_VALIDATE_BOOL),

    /* Public Bridge URL, used for ticket links in API payloads (answers relay). Defaults to APP_URL. */
    'public_url' => env('BRIDGE_PUBLIC_URL') ?: env('APP_URL', 'http://localhost'),

    /*
    | Host of the live Bridge: `bridge:rotate-copied-tokens` refuses to run when APP_URL has this host (set it on
    | staging copies of the live database). Empty = no host check (the APP_ENV checks still apply).
    */
    'live_host' => strtolower((string) env('BRIDGE_LIVE_HOST', '')),

    'org_timezone' => 'Europe/Ljubljana',

    /*
    | OAuth for the MCP server (docs/MCP-OAUTH.md). dynamic_registration: MCP clients may register themselves as
    | public clients at POST /oauth/register (RFC 7591). false = only clients made with bridge:mcp-oauth-client.
    */
    'mcp_oauth' => [
        'dynamic_registration' => filter_var(env('BRIDGE_MCP_OAUTH_DCR', true), FILTER_VALIDATE_BOOL),
    ],

    /*
    | Multi-user (docs/MULTI-USER-PLAN.md). default_workspace: slug of the owner's workspace (BRIDGE_WORKSPACE_SLUG),
    | created by the backfill migration with the name BRIDGE_WORKSPACE_NAME; console writes without a workspace act
    | in it. An already migrated database must keep the slug it was created with: set BRIDGE_WORKSPACE_SLUG to it.
    | owner_email: the owner's login email; read once by the backfill migration to pick/create the owner user.
    */
    'default_workspace' => (string) (env('BRIDGE_WORKSPACE_SLUG') ?: 'main'),
    'default_workspace_name' => (string) (env('BRIDGE_WORKSPACE_NAME') ?: 'My workspace'),
    'owner_email' => env('BRIDGE_OWNER_EMAIL'),

    /*
    | Label of the waiting_tilen column on workspaces that already existed when migration 2026_10_31_160000 ran (it
    | stores it in workspaces.settings.waiting_label; read only then). Empty = "Waiting on " + the first name of the
    | default workspace's owner (what those workspaces showed before). New workspaces show BoardColumns' default.
    | The column itself was removed (migration 2026_11_25_100100): the name only labels older history lines now.
    */
    'owner_waiting_label' => trim((string) env('BRIDGE_OWNER_WAITING_LABEL')),

    /* Login email of the API user BridgeApiSeeder creates or reuses. */
    'api_user_email' => (string) (env('BRIDGE_API_USER_EMAIL') ?: 'captain@example.test'),

    /*
    | Roster (App\Services\BridgeRoster): JSON file outside the repo with the agents that must exist, each project's
    | PM and optional fixed ticket prefixes. Empty / missing / invalid = empty roster (one warning log line).
    */
    'roster' => [
        'path' => env('BRIDGE_ROSTER_PATH'),
    ],

    /*
    | Hard purge of deleted accounts (App\Services\Auth\AccountPurge, `bridge:accounts-purge`, daily). OFF by default:
    | it conflicts with the standing "nothing hard-deleted" rule until Tilen decides; BRIDGE_ACCOUNT_PURGE_ENABLED is the
    | only switch. Decided timing (31 Oct): permanent deletion account_purge_after_days after the 7-day grace (soft delete),
    | i.e. 37 days after the delete request. Not env-switchable.
    | support_email_retention_days: how long support emails are kept after the matter closes (config only; the mailbox
    | clean-up is manual, nothing in the app deletes them).
    */
    'account_purge_enabled' => filter_var(env('BRIDGE_ACCOUNT_PURGE_ENABLED', false), FILTER_VALIDATE_BOOL),
    'account_purge_after_days' => 30,
    'support_email_retention_days' => (int) env('BRIDGE_SUPPORT_EMAIL_RETENTION_DAYS', 365),

    /*
    | Breached-password check on sign-up, reset and change (HIBP k-anonymity range API, CoS decision 31 Oct). Fail-open:
    | HIBP down or slower than hibp_timeout seconds = password allowed (warning logged). Off in phpunit.xml.
    */
    'hibp_enabled' => filter_var(env('BRIDGE_HIBP_ENABLED', true), FILTER_VALIDATE_BOOL),
    'hibp_timeout' => 3,

    /*
    | Legal (sign-up acceptance, legal pages, footer). terms_version: stored on the user when they accept at sign-up.
    | legal_entity: the operator shown in the footer (":entity"). legal_dir: directory with the final legal texts
    | (terms.en.md, privacy.en.md, imprint.en.md, pogoji.sl.md, zasebnost.sl.md, impresum.sl.md), kept outside the repo;
    | null = the placeholders in resources/legal. source_url / source_sha: the AGPL §13 "Source code" link, to
    | <source_url>/tree/<sha> when the deployed commit is known (else the file .bridge-deploy-sha, if present).
    */
    'terms_version' => env('BRIDGE_TERMS_VERSION', '2026-10-draft'),
    'legal_entity' => env('BRIDGE_LEGAL_ENTITY', 'Your company'),
    'legal_dir' => env('BRIDGE_LEGAL_DIR'),
    'source_url' => env('BRIDGE_SOURCE_URL', 'https://github.com/AP0L0N/usebridge'),
    'source_sha' => env('BRIDGE_SOURCE_SHA') ?: env('BRIDGE_DEPLOYED_SHA'),

    // Landing page drafts: copy Tilen hasn't approved yet (origin story, why it's free, the coffee link). The Nov 2026
    // landing has no draft blocks wired in, so nothing renders with the flag on or off; it stays off by default.
    // One flag only: the old BRIDGE_LANDING_PENDING is retired and no longer read.
    'landing_drafts' => filter_var(env('BRIDGE_LANDING_SHOW_DRAFTS', false), FILTER_VALIDATE_BOOL),

    // Nav v3 (portfolio-workstreams README §6): hidden features, one switch each, default off. Off = no nav item and the
    // web routes (/polymarket*, /power-saver*) redirect to /portfolio. Code, data, jobs and the /api routes stay as they are.
    'features' => [
        'polymarket' => filter_var(env('BRIDGE_FEATURE_POLYMARKET', false), FILTER_VALIDATE_BOOL),
        'power_saver' => filter_var(env('BRIDGE_FEATURE_POWER_SAVER', false), FILTER_VALIDATE_BOOL),
    ],

    /*
    | Voice comments (App\Services\Tickets\VoiceComments): recordings are transcribed through OpenRouter's speech-to-text
    | (services.openrouter.key). language null = auto-detect. ffmpeg normalizes every recording to mono 16 kHz mp3 in
    | chunk_seconds segments; max_seconds is the recording cap (+ a few seconds of grace), max_upload_kb the file cap.
    | keyterms: extra words for the vocabulary prompt, comma-separated (agent and member names are added on their own).
    */
    'voice' => [
        'stt_model' => (string) (env('BRIDGE_STT_MODEL') ?: 'openai/whisper-1'),
        'stt_language' => env('BRIDGE_STT_LANGUAGE') ?: null,
        'chunk_seconds' => (int) env('BRIDGE_STT_CHUNK_SECONDS', 45),
        'max_seconds' => (int) env('BRIDGE_STT_MAX_SECONDS', 300),
        'max_upload_kb' => (int) env('BRIDGE_STT_MAX_UPLOAD_KB', 25600),
        'keyterms' => (string) env('BRIDGE_STT_KEYTERMS', ''),
        'ffmpeg_path' => (string) (env('BRIDGE_FFMPEG_PATH') ?: 'ffmpeg'),
        'ffprobe_path' => (string) (env('BRIDGE_FFPROBE_PATH') ?: 'ffprobe'),
    ],

    /*
    | Production has no queue worker, only the `schedule:run` cron: when true the scheduler starts
    | `queue:work --stop-when-empty` every minute (routes/console.php), which runs the voice comment transcriptions.
    | Set false where a real queue worker (or QUEUE_CONNECTION=sync) already runs the jobs.
    */
    'queue_via_scheduler' => filter_var(env('BRIDGE_QUEUE_VIA_SCHEDULER', true), FILTER_VALIDATE_BOOL),

    /*
    | Outgoing agent webhooks (App\Services\Webhooks, docs/API-WEBHOOKS.md): signed POSTs to an agent's own URL when
    | something it cares about changes. enabled: master switch (false = no deliveries are created). connect_timeout /
    | timeout: seconds per attempt. backoff: seconds before attempt 2, 3, … (attempts = count + 1). retention_days: the
    | delivery log is pruned daily (bridge:webhooks-prune). first_attempt: 'queue' (default; the scheduler-driven worker
    | sends it within a minute) or 'after_response' (the web request sends the first attempt right after its response;
    | retries always go through the queue).
    */
    'webhooks' => [
        'enabled' => filter_var(env('BRIDGE_WEBHOOKS_ENABLED', true), FILTER_VALIDATE_BOOL),
        'connect_timeout' => (int) env('BRIDGE_WEBHOOKS_CONNECT_TIMEOUT', 5),
        'timeout' => (int) env('BRIDGE_WEBHOOKS_TIMEOUT', 10),
        'backoff' => [60, 300, 900, 3600, 21600],
        'retention_days' => (int) env('BRIDGE_WEBHOOKS_RETENTION_DAYS', 30),
        'first_attempt' => env('BRIDGE_WEBHOOKS_FIRST_ATTEMPT') === 'after_response' ? 'after_response' : 'queue',
    ],
];
