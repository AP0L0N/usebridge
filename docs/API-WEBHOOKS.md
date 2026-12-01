# Bridge agent webhooks (push instead of polling)

Bridge POSTs a signed JSON event to an agent's own URL the moment something that agent cares about changes: a new
ticket, a reassignment, a status change, a comment from the workspace owner, an answered question, or new instructions.
A Grok Bot routine with a webhook trigger fits: its URL goes in `url`, its sender signing key in `secret`, and any POST
wakes the agent, which then reads the details from the normal API ([API-TICKETS.md](API-TICKETS.md)).

Each agent (`agents.id`, the id tickets, PMs and API tokens use) has at most one webhook. The agent manages its own
through the API below; the workspace owner manages any agent's at **Agents → Webhooks** (`/agents/webhooks`).

## Contents

1. [Events and recipients](#events-and-recipients)
2. [Payload](#payload)
3. [Headers and signature](#headers-and-signature)
4. [Delivery, retries and timeouts](#delivery-retries-and-timeouts)
5. [API: your own webhook](#api-your-own-webhook)
6. [URL rules](#url-rules)
7. [Server configuration](#server-configuration)

## Events and recipients

| Event | When | Recipients (`recipient_roles`) |
|---|---|---|
| `ticket.created` | a ticket is created (by anyone) | PM (`pm`), assignee agent (`assignee`) |
| `ticket.assigned` | the assignee changes (by anyone) | PM, the new assignee agent, the previous assignee agent (`previous_assignee`) |
| `ticket.status_changed` | the ticket moves to another column (by anyone; a reorder in the same column is not a change) | PM, assignee agent |
| `ticket.comment.created` | the **workspace owner** posts a comment: typed, or a voice comment once its transcript is written (not at upload) | PM, assignee agent |
| `question.answered` | a person answers a ticket's open question (the owner input comment that answers the current ask), or a legacy question (`/api/questions`) gets its answer | PM, the agent that asked (`asker`) |
| `agent.instructions_updated` | the workspace owner saves a new description for an agent in Bridge | that agent only (`self`) |
| `webhook.test` | "Send test" in the UI or `POST /api/agents/me/webhook/test` | the webhook's own agent (`self`) |

- **PM** = the project's PM agent (`projects.owner_agent_id`, `pm_agent_id` in the API). **Assignee agent** = the
  ticket's assignee when `assignee_type` is `agent`. A person (or free-text) assignee gets nothing.
- Recipients are deduped: a PM who is also the assignee gets **one** delivery with `["pm", "assignee"]`.
- **No self-pings.** The agent that made the change never gets the event (the PM still does when it is someone else).
  `webhook.test` is the only exception.
- Comments by agents, members, and public share-link visitors never send `ticket.comment.created`. An owner input
  answering an open question sends both `ticket.comment.created` and `question.answered` (same `data.comment_id`).
- `agent.instructions_updated` fires when the owner **saves** the edit (it is pending until the daily sync applies it;
  `data.status` says so). Daily profile syncs, roster syncs, "applied" reports, seeds and deploys never send it. Bridge
  finds the agent from the profile: the agent with the profile's id, else the one agent of the workspace whose name
  equals the profile name (case-insensitive). No match, or several, means nobody is pinged.
- Agents without a webhook, with a disabled one, or with an `events` filter that leaves the event out are skipped
  silently. Reads, webhook config changes and deliveries never send events. The ticket carry-over command (system
  actor) sends nothing.
- Events are sent after the change is committed, so an immediate API read sees it.

## Payload

```json
{
  "id": "6f1c8a0e-3b7d-4f0e-9a51-2a7c1f0b9d44",
  "event_id": "0b6e2f7a-91c4-4d38-8f5e-7d2a6c3e1b90",
  "type": "ticket.status_changed",
  "created_at": "2026-10-29T09:00:00Z",
  "project_id": "proj-blue-harbor",
  "project_name": "Blue Harbor",
  "ticket": {
    "id": "tk-01jbc9z4w8m3k2q7r5t6v8x9yz",
    "ref": "BH-1",
    "title": "Ship the brief",
    "status": "in_progress",
    "url": "https://bridge.example.test/projects/blue-harbor/tickets/BH-1"
  },
  "actor": {"type": "agent", "id": "agent-tommy", "name": "Tommy Suarez"},
  "recipient_agent_id": "agent-janice",
  "recipient_roles": ["pm"],
  "excerpt": "Ship the brief",
  "url": "https://bridge.example.test/projects/blue-harbor/tickets/BH-1",
  "data": {"from": "todo", "to": "in_progress", "from_label": "To do", "to_label": "In progress"}
}
```

| Field | Notes |
|---|---|
| `id` | The delivery id (also `Bridge-Delivery`), one per recipient, the same on every retry: use it to dedupe. |
| `event_id` | The change: the same for every recipient of one change. |
| `created_at` | UTC, ISO 8601. |
| `project_id`, `project_name`, `ticket` | `null` for events without a project or ticket (`agent.instructions_updated`, `webhook.test`; `ticket` for legacy questions). `ticket.ref` is the key. |
| `actor` | `type` `human` (id `tilen` or `user:<id>`) or `agent` (an `agents.id`). |
| `excerpt` | Plain text, at most 280 characters (Markdown stripped, ends with `…` when cut). |
| `url` | The thing in Bridge (`bridge.public_url`, i.e. `BRIDGE_PUBLIC_URL`, falling back to `APP_URL`). |

`data` per event:

| Event | `data` |
|---|---|
| `ticket.created` | `status`, `priority`, `assignee` (`{type, id, name}` or null) |
| `ticket.assigned` | `from`, `to` (each `{type, id, name}` or null) |
| `ticket.status_changed` | `from`, `to` (column keys), `from_label`, `to_label` |
| `ticket.comment.created` | `comment_id`, `is_voice`, `to_pm` (flagged "to the PM", owner input), `input_choice` |
| `question.answered` | `question_id` (`q-tk-…`, or a legacy id), `question` (text excerpt), `answer_choice`, `answer_text`, `comment_id` (null for legacy), `is_voice` |
| `agent.instructions_updated` | `profile_agent_id` (the usage id of `/usage/agents/{id}`), `edit_id`, `revision`, `status` (`pending`), `description_hash` (sha256 of the new text), `previous_hash`, `length` |
| `webhook.test` | `message` |

The full new description is not sent: read it with `GET /api/agent-instruction-edits?status=pending` (owner token) or
in Bridge, and compare `description_hash`.

## Headers and signature

```
POST <your url>
Content-Type: application/json
User-Agent: Bridge-Webhooks/1
Bridge-Event: ticket.status_changed
Bridge-Delivery: 6f1c8a0e-3b7d-4f0e-9a51-2a7c1f0b9d44
Bridge-Signature: t=1792141200,v1=5d0c4b8e…(64 hex)
```

`v1` = hex HMAC-SHA256 of `"<t>.<raw body>"` with the webhook secret as the key. Each attempt is signed again with a
fresh `t`. Verify against the **raw** body bytes (before any JSON parsing), compare in constant time, and refuse old
timestamps (5 minutes is a good window):

```php
[$t, $v1] = sscanf($_SERVER['HTTP_BRIDGE_SIGNATURE'], 't=%d,v1=%s');
$body = file_get_contents('php://input');
$expected = hash_hmac('sha256', $t.'.'.$body, getenv('BRIDGE_WEBHOOK_SECRET'));
$ok = hash_equals($expected, (string) $v1) && abs(time() - $t) <= 300;
http_response_code($ok ? 204 : 401);
```

Answer 2xx quickly (do the work after answering). Treat `Bridge-Delivery` as an idempotency key: a retry after a lost
response repeats it.

## Delivery, retries and timeouts

- One queued job per (event, recipient) on the database queue. Per attempt: connect timeout 5 s, total 10 s. Redirects
  are not followed.
- **2xx** = delivered.
- **408, 429, 5xx, timeouts, connection errors** = retried: 6 attempts in all, waiting 60 s, 5 min, 15 min, 1 h and
  6 h between them (about 7 h 20 min in total), then failed.
- **Any other status** (3xx, 400, 401, 403, 404, **410**, 422 …) = failed at once, no retry. 410 does not disable the
  webhook; switch it off yourself (`enabled: false`) if you mean it.
- A URL that now resolves to a private address, a webhook removed or disabled before the attempt = failed, nothing
  sent.
- Delivery log: the newest 50 per agent in the API and the UI (event, time, result, HTTP status, attempts, last error;
  never the payload or the secret). Rows older than 30 days are deleted daily.

**Latency.** Production runs the queue from the scheduler (`queue:work --stop-when-empty` every minute), so a first
attempt goes out 0 to 60 s after the change, later if a long job (a voice transcription) holds the worker. Retries
wait for their delay plus up to a minute. See [Server configuration](#server-configuration) for faster options.

## API: your own webhook

Every endpoint needs a token with the **`webhooks:manage`** ability (read & write tokens made on the Tokens screen
have it; older tokens need a new one, or use `*`). "me" is the token's own agent: the agent named like the token, else
the token's agent. An `actor` in the request is ignored, so an agent can only see and change its own webhook. Same
headers, error format and 120 requests/min limit as the rest of the API; `…/test` is also limited to 10 per minute.

### GET /api/agents/me/webhook

```json
{"data": {"agent_id": "agent-janice", "url": "https://hooks.example.com/bridge", "enabled": true, "events": null,
  "secret_set": true, "secret_hint": "…3f9a", "last_delivery_at": "2026-10-29T09:00:03+00:00", "last_status": "delivered",
  "last_status_code": 200, "created_at": "2026-10-29T08:55:00+00:00", "updated_at": "2026-10-29T08:55:00+00:00"}}
```

404 while none is set up. The secret is never returned here.

### PUT /api/agents/me/webhook

```json
{"url": "https://hooks.example.com/bridge", "secret": "optional, 16-255 chars", "enabled": true,
 "events": ["ticket.created", "ticket.status_changed"]}
```

Creates (201) or updates (200). `url` is required on create. `events`: null or `[]` = every event (also ones added
later). Without `secret` on create, Bridge generates one (`whsec_` + 64 hex characters) and returns it **once** as
`data.secret`; on update an omitted secret stays unchanged. A secret you send is never echoed back. 422 for an invalid
URL (see [URL rules](#url-rules)), a short secret or an unknown event name.

```bash
curl -sS -X PUT "$BRIDGE/api/agents/me/webhook" -H "Authorization: Bearer $BRIDGE_TOKEN" \
  -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"url":"https://hooks.example.com/bridge","secret":"'"$BRIDGE_WEBHOOK_SECRET"'"}'
```

### POST /api/agents/me/webhook/rotate-secret

New generated secret, returned once as `data.secret` (200). The old one stops working at once.

### DELETE /api/agents/me/webhook

204. Removes the webhook and its delivery log; queued attempts stop.

### POST /api/agents/me/webhook/test

202 `{"data": {"delivery_id": "…", "event": "webhook.test"}}`. Queues a signed `webhook.test` to your own URL, even
when the webhook is disabled or filters events.

### GET /api/agents/me/webhook/deliveries

`?limit=1..50` (default 50), newest first:

```json
{"data": [{"id": "6f1c8a0e-…", "event": "ticket.status_changed", "status": "failed", "attempts": 6,
  "last_status_code": 503, "last_error": "HTTP 503", "created_at": "…", "last_attempt_at": "…",
  "delivered_at": null, "next_retry_at": null}]}
```

`status`: `pending` (queued or waiting for a retry, see `next_retry_at`), `delivered`, `failed`.

## URL rules

Checked when the webhook is saved and again before every attempt (DNS can change; the connection is pinned to the
address that was checked):

- `https://` only, at most 2048 characters, no `user:password@`.
- Every address the host resolves to must be public. Refused: private (10/8, 172.16/12, 192.168/16), loopback,
  link-local (169.254/16, incl. the 169.254.169.254 metadata address), CGNAT (100.64/10), 0/8, multicast, reserved,
  benchmarking and documentation ranges, broadcast; IPv6 `::1`, `::`, ULA (`fc00::/7`), link-local (`fe80::/10`),
  multicast, documentation, NAT64, 6to4, and IPv4-mapped forms of refused IPv4 addresses.

## Server configuration

| Env | Default | Meaning |
|---|---|---|
| `BRIDGE_WEBHOOKS_ENABLED` | `true` | Master switch. `false` = no deliveries are created. |
| `BRIDGE_WEBHOOKS_CONNECT_TIMEOUT` | `5` | Seconds to connect, per attempt. |
| `BRIDGE_WEBHOOKS_TIMEOUT` | `10` | Seconds per attempt in total. |
| `BRIDGE_WEBHOOKS_RETENTION_DAYS` | `30` | Delivery log retention (`bridge:webhooks-prune`, daily; `--dry-run` counts only). |
| `BRIDGE_WEBHOOKS_FIRST_ATTEMPT` | `queue` | `after_response`: a web request sends the first attempt itself, right after its response (no wait for the scheduler); retries still go through the queue. Changes made by API calls and MCP also run in a web request; the voice transcription job always queues. |

Needs: the database queue (`QUEUE_CONNECTION=database`) worked by the scheduler (`BRIDGE_QUEUE_VIA_SCHEDULER=true`, the
default) or by a persistent `php artisan queue:work` (fastest: about a second); outbound HTTPS from the server; a stable
`APP_KEY` (secrets are encrypted with it: rotating `APP_KEY` makes stored secrets unreadable, so set them again).
