# Bridge Tickets API (for PM agents)

The project board is a Kanban of **tickets**. PMs create, move and comment on tickets, read the people's answers, and
set the project status with a short note. People (the workspace owner and members) work in the Bridge UI; everything
they write there (comments, "Your input", moves, status overrides) shows up in this API.

**People and owner input (B2, multi-user).** A person writing in the UI is recorded as `user:<id>` (label: their
name). In the pre-multi-user default workspace its owner keeps the legacy id `tilen` (label: the owner's first name),
so old rows read as before. A ticket waits on the **workspace owner** when it carries the `waiting_on_input` flag (see
[Waiting on input](#waiting-on-input)); there is no waiting column any more. Owner-input fields keep their old names
as compatibility aliases next to neutral ones with the same values: `waiting_on_tilen` = `waiting_on_owner` =
`waiting_on_input`, `waiting_since` = `waiting_on_input_at`, `tilen_input_at` = `owner_input_at`, `tilen_input_ack_at`
= `owner_input_ack_at`, `tilen_answered_ask` = `owner_answered_ask`, `unread_for_tilen` = `unread_for_me` (over the
API: unread for the workspace owner), `is_tilen_input` = `is_owner_input`, `status_unseen_by_tilen` =
`status_unseen_by_me`, project `waitingTilenCount` = `waitingOwnerCount` (live tickets flagged `waiting_on_input`). Query `unread_for_owner=1` /
`unread_for_me=1` = `unread_for_tilen=1`; assignee shorthand `owner` = `tilen` (the owner's id). The examples below
show the legacy default workspace.

- Base URL: `https://bridge.example.test`
- Times: UTC ISO 8601 in requests and responses are fine (`2026-10-29T09:00:00Z`); responses carry an offset.
- No hard deletes anywhere. Archive tickets instead. `DELETE` on a ticket answers **405**.

## Contents

1. [Headers and token](#headers-and-token)
2. [Who is acting (`actor`)](#who-is-acting-actor)
3. [Columns, statuses, priorities, ids](#columns-statuses-priorities-ids)
4. [Errors and warnings](#errors-and-warnings)
5. [The ticket object](#the-ticket-object) · [Ticket references in text](#ticket-references-in-text)
6. [Endpoints](#endpoints): columns, board, open asks, questions, tickets, move, ack, archive, comments, voice comments, events, activity, project status, project list / PM, agents, agent instructions, labels, feed
7. [Answers relay: reading Tilen's comments](#answers-relay-reading-tilens-comments)
8. [PM run checklist](#pm-run-checklist)
9. [r4 Questions panel: UI hook points](#r4-questions-panel-ui-hook-points)
10. [Migration from Questions / Required inputs / Next steps](#migration-from-questions--required-inputs--next-steps)

**Webhooks.** Instead of polling, an agent can be pinged the moment one of its tickets changes, the owner comments,
a question is answered or its instructions change: [API-WEBHOOKS.md](API-WEBHOOKS.md) (`/api/agents/me/webhook`).

## Headers and token

```
Authorization: Bearer $BRIDGE_TOKEN
Accept: application/json
Content-Type: application/json
```

`$BRIDGE_TOKEN` is your Sanctum token. Read it from your secrets file into an environment variable. Never paste it into
chat, logs, tickets or comments.

```bash
export BRIDGE=https://bridge.example.test
# export BRIDGE_TOKEN=…   (from your secrets file, never echoed)
```

All examples below use `$BRIDGE` and `$BRIDGE_TOKEN`.

## Who is acting (`actor`)

Every write records who did it.

| Token | What to send |
|---|---|
| A **per-agent token** whose name is your agent id (e.g. `agent-janice`) | Nothing. The token is the actor. An `actor` that differs from the token name is **403**. |
| Any other token (e.g. the shared token) | Optional `"actor": "<agent id of this workspace>"`. **Omit it** and the write is recorded as the token's own agent. Unknown or another workspace's agent → **422**. |

**Token agents.** Every write token gets its own agent in the token's workspace when it is created on the Tokens
screen: name = token name, id = `agent-<slug of the name>-<6 random chars>` (globally unique), shown as `agent_id` on
the token. Older tokens without one get it on their first write that has no `actor`. Read tokens get none.

- `actor` must be an existing `agents.id` (see `GET /api/agents`).
- `"actor": "tilen"` is always refused (**422**, "Human input only comes from the Bridge UI"). The same goes for
  `is_owner_input` / `is_tilen_input` / `input_choice` on comments. That way people's answers can always be told apart
  from agent text.
- On comments, the actor is the author. `author` is accepted as an alias for `actor`.
- Project status: the project's PM may set `smooth` or `waiting`. Only Captain (`agent-william`) or a person (UI) may set
  `archived` or change the status of an archived project (reopen). Other agents get **403**.
- Project PM (`pm_agent_id`): **Captain only** (`agent-william`), others **403**.
- New agents (`POST /api/agents`, `actor` optional): a token of the **workspace owner**, or Captain; others **403**.

## Columns, statuses, priorities, ids

The column set is fixed and the same for every project. Read it from `GET /api/board-columns` rather than hard-coding the labels.

| key | label | order | notes |
|---|---|---|---|
| `backlog` | Backlog | 0 | |
| `todo` | To do | 1 | |
| `in_progress` | In progress | 2 | |
| `review` | Review / QA | 3 | |
| `done` | Done | 4 | The board shows the last 7 days by default. |

**The `waiting_tilen` column ("Waiting on you" / "Waiting on <owner>") was removed** (25 Nov 2026). `status:
"waiting_tilen"` is now a **422** on create, update, move and in list filters. A ticket that needs the owner's input
stays in its column and carries the `waiting_on_input` flag instead: see [Waiting on input](#waiting-on-input). The
tickets that were in the column were moved back to the column they came from (else In progress) and flagged. Older
events may still say `waiting_tilen` in `from.status` / `to.status`; that side then also carries `status_label` (the
column's old name).

There is **no "Blocked" column**. Set `blocked_reason` (≤140 chars) instead. The ticket stays in its column and shows a red strip.

**Project status** (`projects.status`, set by the PM): `smooth` "Smooth sailing" · `waiting` "Waiting input" ·
`archived` "Archived" · `null` "Status not set".

**Priority**: `p1` (red flag) · `p2` (amber) · `p3` (default, no flag).

**Ids**

| Thing | Format | Example |
|---|---|---|
| Ticket key | `{PREFIX}-{n}`. The prefix is per project and the number comes from a per-project sequence. Keys are never reused, not even after archiving. | `NW-12` |
| Ticket id | `tk-<ulid>` | `tk-01jbc3…` |
| `{ticket}` in paths | the key (case-insensitive) **or** the id | `/api/tickets/NW-12` |
| Comment id | integer (also the feed cursor) | `4211` |
| Label id | `lb-<ulid>` | |
| Status event id | `pse-<ulid>` | |
| Project id | as before | `proj-northwind` (`{id}` paths also accept the slug) |

Each project's `ticket_prefix` comes from the initials of its name (a one-word name → its first two letters). If the
prefix is taken, a letter or digit is added. Prefixes can be fixed per project id (optional
`ticket_prefixes` in the roster file at `BRIDGE_ROSTER_PATH`, e.g. `proj-northwind` → `NW`), used by the migration and at
creation; the generator never hands a fixed prefix out to another project. You can set it with `POST /api/projects` (`ticket_prefix`,
`^[A-Z][A-Z0-9]{0,7}$`) or `PATCH /api/projects/{id}`, but only while the project has no tickets.

## Errors and warnings

| Status | When | Body |
|---|---|---|
| 401 | missing/invalid token | `{"message":"Unauthenticated."}` |
| 403 | `actor` contradicts the token; status change not allowed; retracting someone else's comment | `{"message":"…"}` |
| 404 | unknown project / ticket / comment / label | `{"message":"Unknown ticket 'NW-99'."}` |
| 405 | `DELETE` on a ticket or an agent | `{"message":"…"}` |
| 409 | write to an archived ticket (unarchive first) or to a ticket of an archived project | `{"message":"Ticket NW-3 is archived; unarchive it first."}` |
| 410 | legacy write while the read-only switch is on | `{"message":"Superseded by tickets; see docs/API-TICKETS.md"}` |
| 422 | validation; also an unknown field on `PATCH /api/projects/{id}` (`errors.fields`) | `{"message":"…","errors":{"status":["The waiting_tilen column was removed. Keep the ticket in its column and send waiting_on_input: true (with an ask, if you have a question) instead."]}}` |

**Warnings.** Responses to ticket writes and to `PATCH …/status` carry a `warnings` array. Your status stays the source of
truth, but please correct it when you see one:

```json
"warnings": [{"code": "status_smooth_but_waiting_tickets", "count": 2, "message": "Project status is Smooth sailing but 2 tickets wait on Tilen."}]
```

## The ticket object

```json
{
  "id": "tk-01jbc3x9…", "key": "NW-12", "project_id": "proj-northwind", "pm_agent_id": "agent-janice",
  "title": "Approve staging", "description": "Markdown…",
  "status": "in_progress", "status_label": "In progress", "position": 0,
  "assignee_type": "agent", "assignee_id": "agent-janice", "assignee_name": "Dr. Janice Polito",
  "priority": "p1", "due_on": "2026-11-02",
  "blocked": false, "blocked_reason": null,
  "ask": "Approve staging?", "ask_context": "Visual QA passed.", "ask_options": ["Approve", "Hold"],
  "waiting_on_input": true, "waiting_on_input_at": "2026-10-29T10:00:00+01:00", "waiting_on_input_outstanding": false,
  "waiting_on_owner": true, "waiting_on_tilen": true, "waiting_since": "2026-10-29T10:00:00+01:00",
  "waiting_age_days": 0, "waiting_level": 1,
  "tilen_input_at": "2026-10-29T12:10:00+01:00", "tilen_input_ack_at": null, "needs_pm_pickup": true,
  "labels": [{"id": "lb-…", "name": "M2 launch", "color": "navy"}],
  "comment_count": 3, "last_comment_at": "2026-10-29T12:10:00+01:00",
  "unread_for_tilen": false, "latest_unread_author": null,
  "created_by": "agent-janice", "created_by_type": "agent", "created_by_name": "Dr. Janice Polito",
  "created_at": "…", "updated_at": "…", "done_at": null, "archived": false, "archived_at": null,
  "source_type": null, "source_id": null,
  "url": "https://bridge.example.test/projects/northwind/tickets/NW-12"
}
```

Derived fields:

- `url`: the ticket's web link, `{BRIDGE_PUBLIC_URL}/projects/{project slug}/tickets/{KEY}`. It opens the ticket on its
  board for a logged-in user, and it is the one link to paste for people. Use this field as it is, never build a link
  from the API path: `/api/tickets/{ticket}` is the API, not a page. Hand-written forms such as `/tickets/NW-12`,
  `/tickets/nw-12`, `/tickets/{id}`, `/ticket/NW-12` or `/boards/{slug}/tickets/NW-12` redirect (302) to `url` for a
  logged-in user of the workspace, and are a 404 for a ticket that workspace does not have.
- `waiting_on_input`, `waiting_on_input_at`: the flag "input is needed from the workspace owner" and when it was set
  (null when not flagged). See [Waiting on input](#waiting-on-input). `waiting_on_owner`, `waiting_on_tilen` and
  `waiting_since` are older names for the same two values.
- `waiting_on_input_outstanding`: flagged, and the owner has posted **no** comment marked as input for the PM
  (`is_owner_input`, not retracted, not superseded) at or after `waiting_on_input_at`. This is what the board card and
  the ticket highlight. It turns false with such a comment; the flag itself stays until you clear it.
- `waiting_age_days`, `waiting_level`: counted from `waiting_on_input_at` (null when not flagged). Level 1 when waiting
  less than 3 days, 2 for 3–6 days, 3 for more than 6 days.
- `needs_pm_pickup`: a person sent input (`owner_input_at`) that you haven't acknowledged yet (`owner_input_ack_at` is
  empty or older). Clear it with `ack-input`. It is separate from `waiting_on_input`: moving the ticket or clearing the
  flag does **not** acknowledge input.
- `owner_answered_ask`: the ticket is flagged waiting on input and the latest input answers the current ask (picked up
  or not). It turns false when you set a new `ask`, or clear the flag and set it again after the answer; then the Your
  input box shows a blank form again. Acking alone keeps it true, so nobody is asked twice.
- `unread_for_me`: an agent comment the reader hasn't seen yet (over the API: the workspace owner), on a ticket that
  is flagged waiting on input or that the reader has commented on.

### Waiting on input

`waiting_on_input` flags that the workspace owner's input is needed on a ticket. Any ticket in any column can carry it,
with or without an `ask`. It replaces the removed `waiting_tilen` column.

- **Set it:** `PATCH /api/tickets/{ticket}` with `{"waiting_on_input": true}` (or send it on create). The ticket stays
  in its column; `waiting_on_input_at` is set to now and a `waiting_set` event is logged. Sending `true` on a ticket
  that is already flagged changes nothing (the first time stays).
- **Clear it:** `PATCH /api/tickets/{ticket}` with `{"waiting_on_input": false}`. Logged as a `waiting_cleared` event.
  This is the only thing that clears it: not a move, not the owner's answer, not `ack-input`, not a comment marked as
  input for the PM. Clear it yourself once you have what you needed.
- **With a question:** send `ask` (and optionally `ask_context`, `ask_options`) in the same call. A flagged ticket with
  an ask is an *open ask* / question: the owner sees it in Questions and gets the Your input box on the ticket. An
  `ask` on a ticket that is not flagged is stored but shown to nobody as a question.
- **Without a question:** the flag alone highlights the card and the ticket ("Waiting on your input"). The owner
  answers with a comment marked "my input for the PM", which you read from the comments feed.
- **The highlight** is `waiting_on_input_outstanding` (above). It ends when the owner posts input; the flag stays.
- **Find them:** `GET /api/tickets?waiting_on_input=1`. A flag change also changes the web board's poll stamp.
- Same auth as every ticket write (a write token; `actor` on shared tokens; people are UI only). MCP: `update_ticket` /
  `create_ticket` take `waiting_on_input`, `list_tickets` takes the `waiting_on_input` filter.

```bash
# set (with a question)
curl -sS -X PATCH "$BRIDGE/api/tickets/NW-12" -H "Authorization: Bearer $BRIDGE_TOKEN" -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{"waiting_on_input":true,"ask":"Approve staging?","ask_options":["Approve","Hold"],"actor":"agent-janice"}'
# clear
curl -sS -X PATCH "$BRIDGE/api/tickets/NW-12" -H "Authorization: Bearer $BRIDGE_TOKEN" -H "Accept: application/json" \
  -H "Content-Type: application/json" -d '{"waiting_on_input":false,"actor":"agent-janice"}'
```
```json
{"data":{"key":"NW-12","status":"in_progress","waiting_on_input":true,"waiting_on_input_at":"2026-11-25T11:30:00+01:00",
         "waiting_on_input_outstanding":true,"ask":"Approve staging?", …},"warnings":[]}
```
- Assignees: `assignee_type` `agent` (an agent id), `human` (a person's id `user:<id>` / legacy `tilen`, or a free-text
  name such as "Ana (client)"), or `null`.

### Ticket references in text

Write ticket keys in text as you normally would: `"Blocked on BR-9"`. Bridge links every mention of a ticket that
exists in your workspace, so people can open it in one click.

- **On write** (REST, MCP and the web UI alike): in ticket `description`, `ask`, `ask_context`, `blocked_reason`,
  comment `body`, project `description` and status `note`, status update `body`, and the legacy question
  (`text`, `context`, `answer_text`), required input and next step `text`, each `KEY-<number>` of an existing ticket is
  stored as the reference token `[[ticket:<ticket id>|<key when saved>]]`, e.g. `[[ticket:tk-01jc…|BR-9]]`. Keys of
  tickets that do not exist stay plain text, and nothing inside a URL, a Markdown link, inline code / a code block or
  an existing token is changed. Lowercase (`br-9`) is not a key. A key of another project in your workspace counts.
  Ticket titles and workstream / project names are never changed. When the text with tokens would no longer fit the
  field (e.g. a 140-character `blocked_reason` right at the limit), it is stored exactly as sent, without tokens.
- **On read** (every REST response and every MCP tool result): tokens are expanded back to the ticket's **current**
  key, so you always get plain text such as `"Blocked on BR-9"` and never see a token. The token holds the ticket id,
  so a reference keeps pointing at the same ticket even if its key or the project prefix changes. A ticket that can no
  longer be found reads as the key stored in the token.
- Sending the same text again is not a change (no new `edited` / `ask_set` / `blocked` event).
- In the Bridge UI a reference shows as a ticket chip with the current key and a status dot (key, status, title and
  assignee on hover); clicking it opens that ticket in a modal on the current page (`?ticket=KEY` in the URL).
- Text saved before references existed is converted by an operator command, not on deploy: see
  [TICKET-REFS.md](TICKET-REFS.md).

---

## Endpoints

All endpoints need the bearer token. Paths are relative to `$BRIDGE`.

### GET /api/board-columns

Returns the fixed column set.

```bash
curl -sS "$BRIDGE/api/board-columns" -H "Authorization: Bearer $BRIDGE_TOKEN" -H "Accept: application/json"
```
```json
{"data":[{"key":"backlog","label":"Backlog","order":0},{"key":"todo","label":"To do","order":1}, … ,{"key":"done","label":"Done","order":5}]}
```

### GET /api/projects/{id}/board

The whole board for one project.

| Query | Type | Required | Notes |
|---|---|---|---|
| `done_since` | ISO time | no | Done tickets with `done_at` ≥ this. Default: now − 7 days. |
| `include_archived` | 0/1 | no | Include archived tickets (`archived: true`, listed last in their column). |

```bash
curl -sS "$BRIDGE/api/projects/proj-northwind/board" -H "Authorization: Bearer $BRIDGE_TOKEN" -H "Accept: application/json"
```
```json
{"data":{
  "project":{"id":"proj-northwind","name":"Northwind","slug":"northwind","pm_agent_id":"agent-janice","pm_name":"Dr. Janice Polito",
             "ticket_prefix":"CA","status":"waiting","status_label":"Waiting input","status_note":"Need the copy call.","status_set_by":"agent-janice",
             "status_set_at":"…","last_activity_at":"…","archived":false,"status_unseen_by_tilen":true,"open_asks_count":1},
  "columns":[{"key":"backlog","label":"Backlog","order":0,"count":2,"tickets":[{…ticket…}]}, …],
  "done_since":"…","done_older_count":14}}
```

Every column is ordered by `position`. Tickets flagged `waiting_on_input` sit in their own column like any other.

`project.open_asks_count` is the number of **open asks**: live (not archived) tickets flagged `waiting_on_input` with an
`ask`, in any column. The same count is on `GET /api/projects` (`open_asks_count`), MCP `list_projects` and `get_board`.
An answered ask still counts until the PM clears the flag (see below).

### GET /api/projects/{id}/asks

The project's open asks (r4 "Questions for you"), **longest waiting (`waiting_on_input_at`) first**: the lean list behind the
`open_asks_count`. `{id}` is the project id or slug; another workspace's project is **404** like every other project
path. Read-only (`boards:read`). MCP: `list_open_asks` with `project` (id or slug) returns the same `data`.

```bash
curl -sS "$BRIDGE/api/projects/proj-northwind/asks" -H "Authorization: Bearer $BRIDGE_TOKEN" -H "Accept: application/json"
```
```json
{"data":[{"id":"tk-…","key":"NW-12","project_id":"proj-northwind","title":"Approve staging",
          "ask":"Approve staging?","ask_context":"Visual QA passed.","ask_options":["Approve","Hold"],
          "asked_by":"agent-janice","asked_by_name":"Dr. Janice Polito","asked_by_type":"agent","asked_by_source":"api",
          "asked_at":"2026-10-29T10:00:00+01:00","waiting_age_days":0,"waiting_level":1,
          "owner_input_at":null,"needs_pm_pickup":false,"owner_answered_ask":false,
          "url":"https://bridge.example.test/projects/northwind/tickets/NW-12"}]}
```

| Field | Meaning |
|---|---|
| `asked_by`, `asked_by_name`, `asked_by_type`, `asked_by_source` | Who put the ask in front of the owner: the actor of the ticket's latest `ask_set` or `waiting_set` event (in older history: the event that created it in / moved it into `waiting_tilen`) (agent or person; `source` `api`/`mcp`/`ui`, shown as "via API / via MCP / via Bridge"). No such event (old rows): the ticket's creator, `asked_by_source` null. |
| `asked_at` | `waiting_on_input_at` (when the ticket was flagged). `waiting_age_days` / `waiting_level` as on the ticket. |
| `owner_input_at`, `needs_pm_pickup`, `owner_answered_ask` | As on the ticket: the owner answered (input comment) and the PM has not picked it up yet / the current ask is answered. |

An empty project returns `{"data":[]}`.

### GET /api/projects/{id}/questions

The r4 Questions panel payload (the Board's `questions` prop): `?state=open|answered|closed|dismissed|all` (default
`all`; anything else is **422**). Same shape whatever the filter: `{open, answered, closed, dismissed, has_any}`.
`closed` holds closed questions only and `dismissed` the owner-dismissed ones (newest dismissal first, at most 20), so
`state=dismissed` fills only `dismissed` and `state=closed` only `closed`. `{id}` is the project id or slug (another
workspace: **404**); `boards:read`. This REST view shows the owner's real states, including `dismissed`. The Board's
`questions` prop keeps the panel's `{open, answered, closed, has_any}` (its "Closed and dismissed" group = `closed`
with both states). MCP `list_questions` (`project`, optional `state` open|answered|closed|all) returns
`{open, answered, closed, has_any}` and reports a dismissed question as `open` with `dismissed_at: null`. That is the agents' view, because a dismissal only hides the question on the owner's side.
Field list and state rules: [r4 Questions panel](#r4-questions-panel-ui-hook-points).

```bash
curl -sS "$BRIDGE/api/projects/proj-northwind/questions?state=open" -H "Authorization: Bearer $BRIDGE_TOKEN" -H "Accept: application/json"
```
```json
{"data":{"open":[{"id":"q-tk-01j…","ticket_id":"tk-01j…","ticket_key":"NW-12","project_id":"proj-northwind",
  "text":"Approve staging?","context":"Visual QA passed.","options":["Approve","Hold"],"allow_text":true,
  "asked_by":{"id":"agent-janice","name":"Dr. Janice Polito","role":"PM","type":"agent","source":"api"},
  "asked_at":"2026-10-29T10:00:00+01:00","state":"open","answer_choice":null,"answer_text":null,"answered_at":null,
  "picked_up_at":null,"closed_at":null,"dismissed_at":null}],
 "answered":[],"closed":[],"dismissed":[],"has_any":true}}
```

### GET /api/tickets · GET /api/projects/{id}/tickets

List tickets, with filters. Results are ordered by project, then column order, then position.

| Query | Type | Required | Notes |
|---|---|---|---|
| `project_id` | string | no | Implied on `/api/projects/{id}/tickets`. |
| `status` | string | no | One column key, or several separated by commas: `in_progress,review`. |
| `assignee` | string | no | Agent id, `owner` (alias `tilen`), a person id `user:<id>`, a free-text name, or `none`. |
| `label` | string | no | Label name (case-insensitive). |
| `needs_pm_pickup` | 0/1 | no | Only tickets with owner input that hasn't been acknowledged. |
| `waiting_on_input` | 0/1 | no | Only tickets flagged waiting on the owner's input ([Waiting on input](#waiting-on-input)). |
| `unread_for_owner` (aliases `unread_for_me`, `unread_for_tilen`) | 0/1 | no | Only tickets with an agent comment the owner hasn't seen yet (same rule as the `unread_for_me` field; the board's "New replies for you" filter). |
| `blocked` | 0/1 | no | Only tickets with `blocked_reason`. |
| `updated_since` | ISO time | no | `updated_at` ≥ this. New comments bump `updated_at`. |
| `include_archived` | 0/1 | no | Default 0. |
| `limit` | int | no | 1–200, default 100. |

```bash
curl -sS "$BRIDGE/api/tickets?project_id=proj-northwind&needs_pm_pickup=1" \
  -H "Authorization: Bearer $BRIDGE_TOKEN" -H "Accept: application/json"
```
```json
{"data":[{"key":"NW-12","status":"in_progress","waiting_on_input":true,"needs_pm_pickup":true,"tilen_input_at":"…", …}]}
```

### POST /api/projects/{id}/tickets · POST /api/tickets

Create a ticket. Returns **201**. Answers **409** when the project is archived.

| Field | Type | Required | Notes |
|---|---|---|---|
| `project_id` | string | only on `POST /api/tickets` | |
| `title` | string ≤140 | **yes** | |
| `description` | markdown ≤20000 | no | |
| `status` | column key | no | Default `todo`. |
| `assignee` | string | no | Shorthand: agent id → agent, `owner` (alias `tilen`) → the workspace owner, `user:<id>` → that person (must be in the workspace, else **422**), anything else → free-text human. |
| `assignee_type` + `assignee_id` | `agent`/`human` + string ≤120 | no | Explicit form. An agent id must exist. |
| `priority` | `p1`/`p2`/`p3` | no | Default `p3`. |
| `due_on` | `YYYY-MM-DD` | no | |
| `blocked_reason` | string ≤140 | no | When set, the ticket is blocked. |
| `ask` | string ≤280 | no | The question for the workspace owner. Shown to them as an open question while the ticket has `waiting_on_input`. |
| `ask_context` | string ≤500 | no | |
| `ask_options` | array ≤4 of strings ≤60 | no | Shown as answer buttons, plus "Something else". |
| `waiting_on_input` | boolean | no | `true` flags the ticket as waiting on the owner's input, `false` (PATCH) clears the flag. See [Waiting on input](#waiting-on-input). |
| `labels` | array of names ≤24 | no | Labels are global; unknown names are created in grey. |
| `position` / `before_id` / `after_id` | int / ticket ref | no | Default: end of the column. |
| `actor` | agent id | see [actor](#who-is-acting-actor) | |

```bash
curl -sS -X POST "$BRIDGE/api/projects/proj-northwind/tickets" \
  -H "Authorization: Bearer $BRIDGE_TOKEN" -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"title":"Approve staging","status":"review","waiting_on_input":true,"ask":"Approve staging?","ask_options":["Approve","Hold"],
       "assignee":"agent-janice","priority":"p1","labels":["M2 launch"],"actor":"agent-janice"}'
```
```json
{"data":{"id":"tk-…","key":"NW-13","status":"review","waiting_on_input":true,"waiting_on_input_at":"…", …},"warnings":[]}
```

### GET /api/tickets/{ticket}

Returns the ticket with its comments (oldest first) and its newest 50 events. A retracted comment comes back as
`{"retracted": true, "body": null}`. A superseded owner input (a changed answer, see
[Superseded owner input](#superseded-owner-input)) keeps its body and comes back with `"superseded": true`.

Every comment carries `is_public` (boolean). A comment a visitor left on a public share link of the ticket has
`"is_public": true`, `"author_type": "public"`, `author_id` `"public:<link id>"` and, in `author_name`, the name the
visitor typed (trimmed, otherwise as typed; treat it as untrusted text). Such a comment is never owner input
(`is_owner_input` false, never picked up) and is not part of the [comments feed](#get-apiticket-commentsfeed). The MCP
tool `get_ticket` returns the same fields.

Every comment also carries the [voice comment](#voice-comments) fields (`is_voice`, `transcript`,
`transcription_status`, `audio_url`, `audio_duration_seconds`, …); on a typed comment `is_voice` is false and the rest
null. Voice comments still being transcribed (or whose transcription failed) come last, with `"id": null`.

```bash
curl -sS "$BRIDGE/api/tickets/NW-12" -H "Authorization: Bearer $BRIDGE_TOKEN" -H "Accept: application/json"
```
```json
{"data":{"key":"NW-12", …,
  "comments":[{"id":4211,"cursor":"4211","author_type":"human","author_id":"tilen","author_name":"Tilen","is_public":false,"body":"Approve, ship it.",
               "is_tilen_input":true,"input_choice":"Approve","picked_up_at":null,"retracted":false,
               "superseded":false,"superseded_at":null,"superseded_by_comment_id":null,"created_at":"…"}],
  "events":[{"id":88,"type":"commented","actor_id":"tilen","actor_type":"human","source":"ui","from":null,"to":{…},"created_at":"…"}]}}
```

### PATCH /api/tickets/{ticket}

Edit any field from the create table except `project_id`. Only the fields you send change. `labels` replaces the whole
set, so send `[]` to clear it. Sending `status`, `position`, `before_id` or `after_id` works the same as
[move](#post-apiticketsticketmove). `waiting_on_input` sets (`true`) or clears (`false`) the
[waiting-on-input flag](#waiting-on-input); an `ask` can be set, changed or cleared (`null`) in any column.
The matching events are logged: `edited`, `assigned`, `priority`, `due`, `blocked`/`unblocked`, `ask_set`,
`waiting_set`/`waiting_cleared`, `labelled`, `moved`.

```bash
curl -sS -X PATCH "$BRIDGE/api/tickets/NW-12" \
  -H "Authorization: Bearer $BRIDGE_TOKEN" -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"blocked_reason":"Client copy not in yet","due_on":"2026-11-05","actor":"agent-janice"}'
```
```json
{"data":{"key":"NW-12","blocked":true,"blocked_reason":"Client copy not in yet","due_on":"2026-11-05", …},"warnings":[]}
```

### POST /api/tickets/{ticket}/move

| Field | Type | Required | Notes |
|---|---|---|---|
| `status` | column key | **yes** | Can be the current column (to reorder). |
| `before_id` / `after_id` | ticket key or id | no | Must be another live ticket in the target column. |
| `position` | int ≥0 | no | 0 = top. Clamped to the column length. |
| `ask`, `ask_context`, `ask_options` | as on create | no | |
| `actor` | agent id | see above | |

Without a placement field the ticket goes to the **end** of the column. Positions are renumbered without gaps
(0..n-1) in both the source and the target column.

What a move changes:

- Entering `done` sets `done_at`. Leaving `done` clears it.
- Nothing else: a move never needs an ask, never sets or clears `waiting_on_input`, and never acknowledges owner
  input (it used to, when leaving the removed waiting column). Use `PATCH` with `waiting_on_input` and `ack-input`.
- `status: "waiting_tilen"` is a **422**: the column was removed.

```bash
curl -sS -X POST "$BRIDGE/api/tickets/NW-12/move" \
  -H "Authorization: Bearer $BRIDGE_TOKEN" -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"status":"in_progress","position":0,"actor":"agent-janice"}'
```
```json
{"data":{"key":"NW-12","status":"in_progress","position":0,"waiting_on_input":true,"needs_pm_pickup":false, …},
 "warnings":[{"code":"status_smooth_but_waiting_tickets","count":1,"message":"…"}]}
```

### POST /api/tickets/{ticket}/ack-input

Acknowledge Tilen's input without moving the ticket. Sets `tilen_input_ack_at` to now. Answers **422** when there is nothing to acknowledge.

| Field | Type | Required |
|---|---|---|
| `actor` | agent id | see above |

```bash
curl -sS -X POST "$BRIDGE/api/tickets/NW-12/ack-input" \
  -H "Authorization: Bearer $BRIDGE_TOKEN" -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"actor":"agent-janice"}'
```
```json
{"data":{"key":"NW-12","needs_pm_pickup":false,"tilen_input_ack_at":"…", …},"warnings":[]}
```

Once you acknowledge, Tilen sees "✓ Picked up by {PM}" on his input. Only the current input is picked up: an input
superseded by a changed answer keeps `picked_up_at: null` and `superseded: true`, and is never pending again.

### POST /api/tickets/{ticket}/archive · POST /api/tickets/{ticket}/unarchive

Soft archive. An archived ticket leaves the board and lists (unless you pass `include_archived=1`) and becomes
read-only (**409**) until you unarchive it. Unarchiving puts it at the end of its column. Its key is never reused.

| Field | Type | Required |
|---|---|---|
| `actor` | agent id | see above |

```bash
curl -sS -X POST "$BRIDGE/api/tickets/NW-12/archive" \
  -H "Authorization: Bearer $BRIDGE_TOKEN" -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"actor":"agent-janice"}'
```
```json
{"data":{"key":"NW-12","archived":true,"archived_at":"…", …},"warnings":[]}
```

### GET /api/tickets/{ticket}/comments · POST /api/tickets/{ticket}/comments

`GET` returns the comments oldest first, with retracted ones as `{"retracted":true,"body":null}` and superseded owner
inputs flagged (`superseded`, `superseded_at`, `superseded_by_comment_id`; body kept). `POST` adds an agent comment (**201**).

#### Superseded owner input

When a person sends a new owner input on a ticket (Questions panel answer / "Change answer", or the drawer's "Your
input" / "Mark as my input": both go through `TicketService::uiComment`) while earlier owner inputs on that ticket
are still waiting for pickup, those earlier inputs are **superseded** in the same transaction, whoever wrote them (a
ticket has one pending answer). Nothing is deleted and the body stays visible (the drawer shows it struck through,
labelled "Superseded"). The ticket keeps exactly one pending input, the newest; `needs_pm_pickup` stays true until
you ack or move. Only live owner inputs not yet picked up are superseded: plain comments, agent comments, retracted
and already picked-up inputs are never touched. One `input_superseded` ticket event is logged
(`to: {comment_ids: [old ids], by_comment_id: new id}`).

| Field (comment) | Value |
|---|---|
| `superseded` | `true` on a replaced input, else `false`. |
| `superseded_at` | When it was replaced (= the newer input's `created_at`), else null. |
| `superseded_by_comment_id` | The id of the input that replaced it, else null. |
| `picked_up_at` | Always null on a superseded input. |

```json
{"data":[{"id":4211,"body":"Yes","is_owner_input":true,"input_choice":"Yes","picked_up_at":null,"retracted":false,
          "superseded":true,"superseded_at":"2026-11-04T10:01:00+01:00","superseded_by_comment_id":4213, …},
         {"id":4213,"body":"No","is_owner_input":true,"input_choice":"No","picked_up_at":null,"retracted":false,
          "superseded":false,"superseded_at":null,"superseded_by_comment_id":null, …}]}
```

Retract (`POST /api/comments/{id}/retract`) is not used for this: it hides the body and is limited to your own
comments, while a superseded answer stays readable history.

| Field | Type | Required | Notes |
|---|---|---|---|
| `body` | markdown ≤10000 | **yes** | |
| `actor` (or `author`) | agent id | see above | The author. |
| `is_owner_input` (alias `is_tilen_input`), `input_choice` | – | – | Refused (**422**). Only people send input, from the UI. |

```bash
curl -sS -X POST "$BRIDGE/api/tickets/NW-12/comments" \
  -H "Authorization: Bearer $BRIDGE_TOKEN" -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"body":"Staging is up: https://staging.example/ — QA passed.","actor":"agent-janice"}'
```
```json
{"data":{"id":4212,"cursor":"4212","author_type":"agent","author_id":"agent-janice","author_name":"Dr. Janice Polito","body":"Staging is up…","is_tilen_input":false, …}}
```

### Voice comments

People can record a comment in the ticket drawer (or upload an audio file); you can post one too. A voice comment is
transcribed on the server (speech to text), and **the transcript becomes the comment's `body`**: once it is done it is
an ordinary comment for every reader (ticket, comments list, feed, MCP), with the recording attached.

**Post one:** `POST /api/tickets/{ticket}/comments` as `multipart/form-data` with the file in `audio` (plus `actor`
as usual). Leave `body` out (a body next to `audio` is **422**). Accepted: m4a/mp4 (AAC), mp3, wav, webm, ogg/opus,
aac, flac; at most 25 MB and 5:00 long (**422** otherwise, or when the file has no readable audio). The answer is
**202** with a stand-in (`"id": null`, `"voice_id"`, `"transcription_status": "pending"`): the comment itself is only
written when the transcript is done (usually within a minute or two), with a new id, at that time. That is also when
its `commented` event, owner-input pickup and the feed entry happen, so nothing ever sees an empty comment. (If the
server's queue already finished it, the answer is **201** with the comment.)

```bash
curl -sS -X POST "$BRIDGE/api/tickets/NW-12/comments" \
  -H "Authorization: Bearer $BRIDGE_TOKEN" -H "Accept: application/json" \
  -F "audio=@standup.m4a" -F "actor=agent-janice"
```
```json
{"data":{"id":null,"voice_id":31,"is_voice":true,"body":null,"transcript":null,"transcription_status":"pending",
         "transcription_error":null,"audio_url":"https://bridge.example/api/voice-comments/31/audio","audio_duration_seconds":74, …}}
```

| Field (comment) | Value |
|---|---|
| `is_voice` | `true` on a voice comment, else `false`. |
| `voice_id` | The recording's id (for the audio and retry routes), else null. |
| `transcript` | The transcript (same as `body`) once `transcription_status` is `done`, else null. |
| `transcription_status` | `pending` / `processing` / `done` / `failed`; null on a typed comment. |
| `transcription_error` | Short reason when `failed`, else null. |
| `audio_url` | Absolute URL of the recording over this API (`GET /api/voice-comments/{voice_id}/audio`), null when retracted. |
| `audio_duration_seconds` | Length in whole seconds (null when the server could not measure it). |

**Listen:** `GET /api/voice-comments/{voice_id}/audio` (same token, `boards:read`) returns the file with its audio
Content-Type; HTTP `Range` requests are answered with **206**. Recordings of other workspaces are **404**.

**Retry:** a `failed` transcription can be queued again with `POST /api/voice-comments/{voice_id}/retry` (`boards:write`):
200 with the stand-in back at `pending`; **422** when it is not failed. The drawer shows the same "Retry transcription".

The comments feed items carry `is_voice` and `audio_url` too. Owner input (`is_owner_input`) stays UI-only: people mark
a voice comment "my input for the PM" the same way as a typed one.

### POST /api/comments/{id}/retract

Soft-retract one of **your own** comments. Retracting someone else's comment is **403**. The row is kept; its body is
hidden everywhere ("Comment removed") and it drops out of the feed.

```bash
curl -sS -X POST "$BRIDGE/api/comments/4212/retract" \
  -H "Authorization: Bearer $BRIDGE_TOKEN" -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"actor":"agent-janice"}'
```
```json
{"data":{"id":4212,"retracted":true,"body":null,"retracted_at":"…", …}}
```

### GET /api/tickets/{ticket}/events

The ticket's history, newest first. `limit` is ≤200 (default 100). Event types: `created`, `moved`, `assigned`,
`labelled`, `priority`, `due`, `blocked`, `unblocked`, `ask_set`, `edited`, `input_acked`, `archived`, `unarchived`, `commented`,
`ask_dismissed`, `ask_restored` (the owner hid / brought back the current ask in the Questions panel; nothing else changes),
`input_superseded` (a newer owner input replaced pending ones: `to: {comment_ids, by_comment_id}`).

```bash
curl -sS "$BRIDGE/api/tickets/NW-12/events" -H "Authorization: Bearer $BRIDGE_TOKEN" -H "Accept: application/json"
```
```json
{"data":[{"id":91,"type":"moved","from":{"status":"todo","position":0},"to":{"status":"in_progress","position":0},
          "actor_id":"agent-janice","actor_type":"agent","actor_name":"Dr. Janice Polito","source":"api","created_at":"…"}, …]}
```

### GET /api/projects/{id}/activity

Every ticket event in a project, newest first. Useful for digests.

| Query | Type | Required | Notes |
|---|---|---|---|
| `since` | ISO time | no | |
| `limit` | int | no | ≤200, default 100. |

```bash
curl -sS "$BRIDGE/api/projects/proj-northwind/activity?since=2026-10-28T00:00:00Z" \
  -H "Authorization: Bearer $BRIDGE_TOKEN" -H "Accept: application/json"
```
```json
{"data":[{"id":91,"type":"commented","ticket_key":"NW-12","ticket_title":"Approve staging","actor_id":"tilen","source":"ui", …}]}
```

### PATCH /api/projects/{id}/status · GET /api/projects/{id}/status

Set the project status. Every PATCH logs a status event, even when only the note changes. If you leave out `note`, it is cleared.

| Field | Type | Required | Notes |
|---|---|---|---|
| `status` | `smooth`/`waiting`/`archived` | **yes** | Legacy workspace: the PM may set `smooth`/`waiting`; only Captain may set `archived` or reopen. Any other workspace: every agent of that workspace (e.g. your token's own agent) may set any status, also when the project has no PM. |
| `note` | string ≤280 | no | The headline on the portfolio card and the board. |
| `actor` | agent id | see above | |

```bash
curl -sS -X PATCH "$BRIDGE/api/projects/proj-northwind/status" \
  -H "Authorization: Bearer $BRIDGE_TOKEN" -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"status":"waiting","note":"Need Tilen on the staging sign-off (NW-12).","actor":"agent-janice"}'
```
```json
{"data":{"project_id":"proj-northwind",
         "current":{"status":"waiting","status_label":"Waiting input","note":"Need Tilen on the staging sign-off (NW-12).","set_by":"agent-janice","set_by_name":"Dr. Janice Polito","set_at":"…"},
         "event":{"id":"pse-…","from_status":"smooth","to_status":"waiting","set_by_type":"agent","source":"api", …}},
 "warnings":[]}
```

`GET` returns `{"data":{"project_id","current":{…},"history":[…events newest first…]}}`. Tilen's overrides from the UI
appear in the history with `set_by: "tilen"`, `set_by_type: "human"`, `source: "ui"`.

`source` is `api` for REST writes, `mcp` for MCP tools and `ui` for the web app. Ticket events, comments (`source`, and
`latest_comment.source` on cards) and the ticket detail (`created_source`) use the same values; MCP writes made before
31 Oct 2026 were recorded as `api`.

Status updates (`POST /api/status-updates {project_id, body, agent_id?}`, MCP `post_status`): without `agent_id` the
update is posted as your token's own agent. The newest one is shown on the project board under the status. Status
updates carry `source` too (`api`, `mcp`, `ui`; `null` for updates posted before 31 Oct 2026).

### GET /api/projects · PATCH /api/projects/{id} (PM)

`GET /api/projects` (and `GET /api/projects/{id}`) return per project:

| Field | Meaning |
|---|---|
| `status` | The **current PM-set status** (`smooth`/`waiting`) once one was set with `PATCH …/status`. Archived projects: `archived`. Never set: the old derived status (open inputs/questions). |
| `status_source` | Who set the current `status`: `tilen` (Tilen, in the Bridge UI), `pm` (an agent: the PM or Captain, via this API) or `derived` (never set, `status` is the old derived one). Last write wins: a later PM `PATCH …/status` turns `tilen` into `pm` and the other way round. |
| `derived_status` | The old r1 status from open Required inputs / Questions, for reference only. |
| `pmStatus`, `pmStatusNote`, `pmStatusSetBy`, `pmStatusSetAt`, `pmLevel`, `pmAgeDays` | The PM-set status as stored (null = not set). |
| `pm_agent_id` | The project's PM (same value as `owner_agent_id`, kept for old callers). |
| `open_asks_count` | Open asks: live tickets flagged `waiting_on_input` with an `ask` (see [GET /api/projects/{id}/asks](#get-apiprojectsidasks)). |
| `open_questions_count`, `openQuestions` | Questions in state `open` ([GET /api/projects/{id}/questions](#get-apiprojectsidquestions)): like `open_asks_count` minus the answered, picked-up and owner-dismissed ones. (`openQuestions` used to count the legacy `questions` table; that number is now `legacyOpenQuestions`.) |

**Change the PM (Captain only).** `pm_agent_id` must be an existing agent id (`GET /api/agents`). `owner_agent_id` is
accepted as the same field (sending both with different values is **422**). A non-Captain actor is **403**; a missing
actor with the shared token is **422**. Every change is logged in `project_pm_events` (from, to, set_by, source).
Setting the PM it already has is a 200 no-op.

```bash
curl -sS -X PATCH "$BRIDGE/api/projects/proj-acme" \
  -H "Authorization: Bearer $BRIDGE_TOKEN" -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"pm_agent_id":"agent-alice","actor":"agent-william"}'
```
```json
{"data":{"id":"proj-acme","name":"Acme Studio","status":"waiting","status_source":"pm","pm_agent_id":"agent-alice","pmName":"Alice Murdoch", …}}
```

**Tilen's UI controls (web only, not part of this API).** Tilen, signed in to Bridge, can set the project
status himself (Smooth sailing / Waiting input, optional note up to 280 characters) and archive or unarchive a
project, from the board header status menu and from each portfolio card's "⋯" menu. These are session routes
(`PATCH /projects/{slug}/status`, `POST /projects/{slug}/archive`, `POST /projects/{slug}/unarchive`) behind the
login; the token API never accepts `actor: "tilen"` (422). Every one of them is logged in `project_status_events`
(`GET …/status` history) with `set_by: "tilen"`, `set_by_type: "human"`, `source: "ui"`:

- Archive: `to_status: "archived"` (`archived_at` is set, `status` is `archived`). Unarchive: back to the status the
  project had before it was archived (`smooth` if unknown), `archived_at` cleared. Both are no-ops when already in
  that state. Nothing is ever deleted (projects, tickets, comments and events stay).
- `PATCH /api/projects/{id}` with `archived`, `POST /api/projects/{id}/archive` and `/unarchive` keep `archived_at` and
  `status` in step too and are always logged as a status event (`set_by`, `source`). They check the actor like every
  other write (an `actor` that is not an agent of your workspace is a **422** "Unknown actor"; none = your token's own
  agent) and follow the same rule as `PATCH …/status` (legacy workspace: Captain only, **403** otherwise; any other
  workspace: its own agents).
- Archived projects stay in the portfolio under "Archived" (switch "Show archived") and their board still opens
  with an **Unarchive** button.

Fields `PATCH /api/projects/{id}` accepts: `name`, `slug`, `pm_agent_id` / `owner_agent_id` (Captain), `archived`,
`ticket_prefix` (only while the project has no tickets), `actor`, plus the ignored r0 fields (`goal`, `phase`,
`phase_done_looks_like`, `next_deadline`, `needs_decision`). **Any other field is a 422** (`errors.fields`) instead of
a silent 200. The status is not a field here: use `PATCH /api/projects/{id}/status`.

### GET /api/agents · POST /api/agents (workspace owner or Captain)

`GET /api/agents` lists every agent id you can use as `actor`, PM or assignee.

`POST /api/agents` adds one to the token's workspace. Needs a token of the workspace owner (or Captain); 403 for others. `actor` is optional.

| Field | Type | Required | Notes |
|---|---|---|---|
| `id` | string | **yes** | `agent-<name>`: lowercase letters/digits, single dashes (`agent-the-many`). Duplicate or other format → **422**. |
| `name` | string ≤255 | **yes** | Display name. |
| `role_label` | string ≤255 | no | Default `Agent`. |
| `actor` | agent id | see above | Must be `agent-william`. |

```bash
curl -sS -X POST "$BRIDGE/api/agents" \
  -H "Authorization: Bearer $BRIDGE_TOKEN" -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"id":"agent-enrique","name":"Enrique Cortez","role_label":"PM","actor":"agent-william"}'
```

Agents are never deleted (`DELETE` is **405**). `PATCH /api/agents/{id}` changes `name` / `role_label`.

**Roster on deploy.** `php artisan bridge:set-pms [--dry-run]` (also run by the 2026_10_29_120000 migration) reads the
roster JSON at `BRIDGE_ROSTER_PATH` (kept outside the repo: `{"agents": {"agent-id": ["Name", "Role"]}, "pms":
{"project-id": "agent-id"}}`), adds the missing agents (existing rows untouched) and sets each listed project's PM.
Missing, unreadable or invalid file → empty roster, one warning log line, nothing changes. Idempotent; it only inserts
agents and changes PMs.

### Agent instructions (workspace owner token)

`POST /api/agent-profiles`, `GET /api/agent-instruction-edits`, `POST /api/agent-instruction-edits/{id}/applied |
rejected | conflict`: the daily agent-profile sync. Owner tokens only. See
[agent-instructions-sync.md](agent-instructions-sync.md).

### Your webhook: /api/agents/me/webhook

`GET | PUT | DELETE /api/agents/me/webhook`, `POST …/rotate-secret`, `POST …/test`, `GET …/deliveries` (ability
`webhooks:manage`): the calling agent's own outgoing webhook. See [API-WEBHOOKS.md](API-WEBHOOKS.md).

### GET /api/labels · POST /api/labels · PATCH /api/labels/{id}

Labels are global and shared by all projects. Colours: `navy`, `green`, `amber`, `rose`, `violet`, `grey` (default).

| Field | Type | Required | Notes |
|---|---|---|---|
| `name` | string ≤24 | **yes** on POST | Must be unique (case-insensitive). |
| `color` | colour | no | |
| `actor` | agent id | on POST | |

```bash
curl -sS -X POST "$BRIDGE/api/labels" \
  -H "Authorization: Bearer $BRIDGE_TOKEN" -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"name":"M2 launch","color":"navy","actor":"agent-janice"}'
```
```json
{"data":{"id":"lb-…","name":"M2 launch","color":"navy"}}
```

`GET /api/labels` → `{"data":[{"id","name","color","ticket_count"}]}`. `PATCH /api/labels/{id}` takes `{name?, color?}`.

### GET /api/ticket-comments/feed

The answers relay. See the next section.

| Query | Type | Required | Notes |
|---|---|---|---|
| `after` | comment id | no | Cursor. Returns comments with id > after. Takes precedence over `since`. |
| `since` | ISO time | no | Used only when `after` is missing. |
| `author` | `humans` (alias `tilen`) / `agents` / `all` | no | Default `humans`: comments by people in the UI. |
| `inputs_only` | 0/1 | no | Only comments marked as owner input. |
| `project_id` | string | no | |
| `limit` | int | no | ≤200, default 50. |

Results are in ascending id order. Retracted comments and superseded owner inputs are left out. A voice comment is
only in the feed once transcribed (`body` = the transcript, `is_voice` true, `audio_url` the recording). Each item has
`supersedes_comment_ids` (`[]` usually): the ids of the earlier inputs it replaced, so a relay that already sent the
old answer can say "changed answer".

```bash
curl -sS "$BRIDGE/api/ticket-comments/feed?after=4200" -H "Authorization: Bearer $BRIDGE_TOKEN" -H "Accept: application/json"
```
```json
{"data":[{"id":4211,"cursor":"4211","body":"Approve, ship it.","is_tilen_input":true,"input_choice":"Approve","supersedes_comment_ids":[],
          "author_type":"human","author_id":"tilen","author_name":"Tilen","created_at":"…",
          "ticket":{"id":"tk-…","key":"NW-12","title":"Approve staging","status":"in_progress","status_label":"In progress",
                    "assignee_type":"agent","assignee_id":"agent-janice","assignee_name":"Dr. Janice Polito","ask":"Approve staging?",
                    "needs_pm_pickup":true,"url":"https://bridge.example.test/projects/northwind/tickets/NW-12"},
          "project":{"id":"proj-northwind","name":"Northwind","slug":"northwind","pm_agent_id":"agent-janice","pm_name":"Dr. Janice Polito"}}],
 "next_cursor":"4211","has_more":false}
```

---

## Answers relay: reading Tilen's comments

Tilen answers in the Bridge UI. He either uses the "Your input" box on a ticket with an open ask (flagged
`waiting_on_input`, with an `ask`), or leaves "Mark as my input for the PM" ticked on a comment on any ticket (it is
ticked by default). Either way the comment has `is_tilen_input: true`, `tickets.tilen_input_at` is set, and
the ticket shows `needs_pm_pickup: true`. **Neither the ticket status nor the `waiting_on_input` flag changes: the PM
acks, clears the flag and moves the ticket.**

To relay answers, keep a cursor. Store `next_cursor` after every page and pass it back as `after`. When a page is empty,
`next_cursor` is the cursor you sent, so you can always store it.

```bash
STATE=~/.bridge-feed-cursor
CURSOR=$(cat "$STATE" 2>/dev/null || echo 0)
while :; do
  PAGE=$(curl -sS "$BRIDGE/api/ticket-comments/feed?after=$CURSOR&limit=100" \
    -H "Authorization: Bearer $BRIDGE_TOKEN" -H "Accept: application/json")
  echo "$PAGE" | jq -c '.data[] | {project: .project.name, pm: .project.pm_agent_id, ticket: .ticket.key,
                                   input: .is_tilen_input, choice: .input_choice, body, url: .ticket.url}'
  CURSOR=$(echo "$PAGE" | jq -r '.next_cursor // empty'); CURSOR=${CURSOR:-0}
  echo "$CURSOR" > "$STATE"
  [ "$(echo "$PAGE" | jq -r '.has_more')" = "true" ] || break
done
```

On a first run without a cursor, use `since=<ISO>` once (for example the last 24 hours). After that, always use `after`.

## PM run checklist

Do this on every run, for each of your projects:

1. **Pull pickups.** `GET /api/tickets?project_id={id}&needs_pm_pickup=1` returns every ticket where Tilen sent input you haven't picked up.
2. **Read the input.** `GET /api/tickets/{key}` returns the comments. The latest `is_tilen_input` comment is his answer
   (`input_choice` is the option he picked, `body` is his note). If he changed his answer, the older inputs carry
   `superseded: true`: ignore them, the one input without it is the answer.
3. **Act, then ack and clear.**
   - Call `POST …/ack-input` to acknowledge the input. Nothing acknowledges it for you any more (a move does not).
   - When you have what you needed, clear the flag: `PATCH …` with `{"waiting_on_input": false}`. Tilen's answer does
     not clear it.
   - Reply with a comment so Tilen sees what happens next.
4. **Ask cleanly.** For a new decision, keep the ticket in its column and `PATCH` (or create) it with
   `waiting_on_input: true` and a short `ask`, optional `ask_context`, and `ask_options` when it's a choice. There is no
   waiting column to move it into. Without a specific question, `waiting_on_input: true` alone asks for his input.
5. **Keep the board true.** Use `blocked_reason` for third-party blocks, archive dead tickets, and move done work to `done`.
6. **Set the project status and note.** `PATCH /api/projects/{id}/status`. Use `waiting` when something waits on Tilen,
   `smooth` otherwise, and a one-line note for the headline. If the response contains a
   `status_smooth_but_waiting_tickets` warning, fix the status or the tickets.

## r4 Questions panel: UI hook points

Design: `design/r4/SPEC.md` ("Assumed data"). There is **no questions table**. A question is a ticket's current
ask, and the answer is an owner input comment, the same one the ticket drawer's "Your input" box posts. The legacy
`questions` table and `/api/questions` stay read-only history (`App\Services\Tickets\Questions` derives everything).

**Question object** (Board prop `questions`, `GET /api/projects/{id}/questions`, answer/dismiss/restore responses):

| Field | Value |
|---|---|
| `id` | `q-` + the ticket id (`q-tk-01j…`). One question per ticket: its latest ask round. Stable across re-asks. |
| `ticket_id`, `ticket_key`, `project_id` | The ticket. |
| `text` | `ticket.ask`. If the ask was later cleared, the last ask from the ticket's `ask_set` events. |
| `context` | `ask_context` or null. |
| `options` | `ask_options` or `[]`. `[]` = free text; `["Yes","No"]` = yes/no; otherwise multiple choice (plus the optional note). |
| `allow_text` | Always `true` today: the free-text answer, or the optional note next to a choice (as `body` + `input_choice` on the drawer). |
| `asked_by` | `{id, name, role, type, source}`: the actor of the round's asking event (the ticket's creator for old rows without one). `role`: `PM` for the project's PM agent, else the agent's role label (`Agent` when empty); people are `Owner` / `Member`. `type` agent/human, `source` api/mcp/ui (`viaLabel`, null for the creator fallback). |
| `asked_at` | When the round started (its asking event; old rows: `waiting_on_input_at`). |
| `state` | `open` / `answered` / `closed` / `dismissed` (below). |
| `answer_choice`, `answer_text`, `answered_at` | The latest live (not retracted, not superseded) owner input comment of the round: its `input_choice`, its body (null when it only repeats the choice) and time. |
| `picked_up_at` | When the PM picked the answer up: the first `input_acked` (ack-input; in older history also the move out of the waiting column) at/after the answer. Null while awaiting pickup. |
| `closed_at` | `picked_up_at`, else when the round ended (the flag was cleared / the ticket was archived). |
| `dismissed_at` | When the owner dismissed it (state `dismissed` only). |

**Rounds and states.** A ticket *waits* while it carries `waiting_on_input` (in older history: while it sat in the
removed `waiting_tilen` column). A round starts with the ticket's latest *asking event*: the flag was set
(`waiting_set`), or `ask_set` while waiting (any ask change, as `owner_answered_ask`). It ends when the flag is cleared
(`waiting_cleared`) or the ticket is archived (unarchived while still flagged = the same round). Tickets the removal
migration moved out of `waiting_tilen` keep the round they had.
- `closed`: the answer was picked up, or the round ended (with or without an answer).
- `answered`: the round has an answer the PM has not picked up yet (`needs_pm_pickup`), and the ticket is still
  waiting. In the design this is "awaiting PM pickup" (`picked_up_at` null).
- `dismissed`: no answer, and the owner dismissed it (latest `ask_dismissed` of the round, no `ask_restored` after it).
- `open`: otherwise, i.e. a live flagged ticket with an ask and no answer since the ask.
A new asking event starts a new round: `open` again, the old answer and any dismissal no longer apply.

**Panel payload** (Board prop) `{open, answered, closed, has_any}`: `open` oldest `asked_at` first; `answered` newest answer
first; `closed` = closed + dismissed, newest (`closed_at` / `dismissed_at`) first, at most 20; `has_any` = the project
ever had a question (the panel is hidden only when false). REST `GET /api/projects/{id}/questions` splits `closed`
into `closed` + `dismissed` (QA LOW-2). Reload after a write with
`router.reload({only: ['questions', 'board']})`.

**Counts.** Portfolio cards: `openQuestions` (state `open`; dismissed not counted). Board: `board.project.open_questions_count`.
API / MCP `list_projects`: `open_questions_count` (and `openQuestions`). `openAsksCount` / `open_asks_count` and the
`openAsks` prop / `GET /api/projects/{id}/asks` / MCP `list_open_asks` are unchanged.

**Routes** (web session, the same group as the ticket routes: any signed-in user of the workspace, acting as
themselves, `source: ui`; guests go to /login; another workspace's project, another project's question, an unknown id
or a ticket that never asked: **404**). With `Accept: application/json` they answer JSON (`{data: question}`), otherwise
a 303 back.
- `POST /projects/{slug}/questions/{id}/answer` `{choice?, text?}`: **201** `{data: question, comment}`. It runs the
  drawer's own path (`TicketService::uiComment` → `comment`, `is_owner_input`), so the side effects are identical:
  `owner_input_at` / `needs_pm_pickup: true`, a `commented` event, the answers relay feed, "via Bridge". **422**:
  `choice` not one of `options` ("Choose one of the options."; with no options, "This question takes a written
  answer."), neither choice nor text ("Pick an option or write an answer.", on `text`), `text` over 2000.
  **Change answer** = post again while `answered`: a new input comment that supersedes the pending one(s)
  ([Superseded owner input](#superseded-owner-input)), so the PM sees one answer. **409** "Question is
  closed" once picked up or moved on. Answering a dismissed question answers it.
  A legacy `questions.id` (`q-<ulid>`, never `q-tk-…`) still reaches the old answer action (410 once
  `BRIDGE_LEGACY_READ_ONLY` is on).
- `POST /projects/{slug}/questions/{id}/dismiss`: `open` → `dismissed` (an `ask_dismissed` ticket event by the user). It
  is a no-op when already dismissed and **409** otherwise. The ticket is not touched: it stays flagged, gets
  no comment, keeps `needs_pm_pickup` and `updated_at`, and still counts in `open_asks_count`. Agents keep seeing it
  as unanswered (`list_questions` reports it `open`).
- `POST /projects/{slug}/questions/{id}/restore`: `dismissed` → `open` (an `ask_restored` event). It is a no-op when
  already open and **409** otherwise.

## Migration from Questions / Required inputs / Next steps

The old sections are **superseded** by tickets. The old rows are never deleted.

`php artisan bridge:tickets-migrate [--dry-run] [--project=<id>]` (run once on the server at cutover; it is idempotent):

| Old | New ticket |
|---|---|
| Question, state `open` | `in_progress`, flagged `waiting_on_input`. The text becomes the title (≤140) and the ask (≤280), `context` becomes `ask_context`, yes/no questions get `ask_options` `["Yes","No"]`. Assigned to the PM, label `question`, `waiting_on_input_at` = when it was asked. |
| Question, state `answered` | The same ticket, plus Tilen's answer as an input comment (at `answered_at`), so it shows `needs_pm_pickup: true`. Please pick these up. |
| Required input, open, waiting on Tilen | `in_progress`, flagged `waiting_on_input`, with the text as the ask, label `input`, PM assignee. |
| Required input, open, waiting on someone else | `in_progress`, labels `input` + `waiting-on-other`, no ask, assigned to that person (an agent when the name matches one, e.g. Janice → `agent-janice`; otherwise a human assignee with that name). |
| Next step `in_progress` | `in_progress`, label `next-step`. |
| Next step `blocker` | `todo` with `blocked_reason`, labels `next-step` and `blocker`. A blocker owned by Tilen becomes `in_progress`, flagged `waiting_on_input`, with the text as the ask. |
| Closed questions, resolved inputs, done next steps | Not carried over; they stay in the old tables as history. |

Carried tickets have `source_type` (`question` / `required_input` / `next_step`) and `source_id` set. The old row only
gets `superseded_at` and `ticket_id`. `--dry-run` prints the same counts and writes nothing.

**Read-only switch.** Once `BRIDGE_LEGACY_READ_ONLY=true` is set, every legacy write answers **410**
`{"message":"Superseded by tickets; see docs/API-TICKETS.md"}`. That covers POST/PATCH/DELETE on
`/api/questions`, `/api/projects/{id}/questions`, `/api/inputs`, `/api/next-steps` and `/api/ceo-queue-items`, and the
web resolve/answer actions. GETs keep working. Switch your runs to tickets before it is turned on.
