# Otack Manager — External REST API

Integration guide for third-party clients (CI runners, Zapier-style automations,
internal services, MCP bridges) that want to drive an Otack Manager instance
over HTTP.

This document is the human-readable companion to [`docs/openapi.yaml`](openapi.yaml)
(OpenAPI 3.1.0). Where the two differ, the OpenAPI file is the contract — but
this document is the source of truth for **why** the API is shaped the way it is.

---

## Table of contents

1. [Overview](#1-overview)
2. [Integration setup — the 9-step checklist](#2-integration-setup)
3. [Authentication](#3-authentication)
4. [Request / response conventions](#4-request--response-conventions)
5. [Endpoint reference](#5-endpoint-reference)
6. [End-to-end recipes](#6-end-to-end-recipes)
7. [Rate limiting](#7-rate-limiting)
8. [Security & best practices](#8-security--best-practices)
9. [Versioning & deprecation](#9-versioning--deprecation)
10. [Troubleshooting](#10-troubleshooting)
11. [Reference](#11-reference)

---

## 1. Overview

Otack Manager exposes a versioned REST/JSON API under `/api/v1/`. The surface
mirrors the manager + employee capabilities of the web UI — projects, kanban
columns, tasks, comments, tags, attachments, forms and quizzes, the wiki — plus a
read-only window onto submissions and polls. Every endpoint returns JSON (with one exception: file uploads
accept `multipart/form-data`).

The API is **not** a replacement for the admin UI. It deliberately does **not**
expose user management, application settings, public-form submission, public
poll voting, short-link redirection, the in-app updater, or Compass. Those have
separate channels (admin web UI, public form URLs, public poll URLs, GitHub
releases). The API talks to authenticated humans-as-services and their
project/task data — nothing else.

`/api/v1/` is a stable contract. Any breaking change (removed field, changed
type, semantically different meaning) ships under a new prefix, e.g. `/api/v2/`.
Additive changes (new optional fields, new endpoints, new error subcodes) ship
inside v1 without notice. See [§9 Versioning](#9-versioning--deprecation).

The machine-readable contract lives at [`docs/openapi.yaml`](openapi.yaml) and
is also served live at `GET /api/v1/openapi.yaml` (no auth, no rate limit) so
clients can pull the schema for the exact instance they're talking to.

Stack note for the curious: the backend is PHP 8.2+ on SQLite or MySQL 8. None
of that is observable from the wire — consumers only see HTTP + JSON.

---

## 2. Integration setup

A nine-step walk to a working integration.

### 2.1 Decide who the integration runs as

**Recommendation:** create a dedicated `employee` user (e.g.
`ci-bot@example.com`) and use **that** account's token. Don't use a personal
admin's token.

Why: tokens in v1 do not carry scopes. A token has exactly the same powers as
the user it was issued for. The only effective scoping lever is **project
membership** — so the service-account pattern lets you limit blast radius by
adding the bot to only the projects it needs to touch.

If the bot is added to projects A and B but not C, it cannot see or write to C
even though its token is technically valid.

### 2.2 Get an API token

1. Log in as the service-account user.
2. Go to **Profile → API tokens** (`/profile/tokens`).
3. Click **Create token**, give it a descriptive label (e.g.
   `"jira-sync"`, `"CI release pipeline"`).
4. The next screen reveals the token **once**, in the form `otk_…`. Copy it.
   Otack stores only a hash — the raw value cannot be retrieved later.

If you lose the token, revoke it and create a new one. No "show me again"
button exists by design.

### 2.3 Store the token securely

- Use an environment variable: `OTACK_API_TOKEN`.
- Or a secrets manager (Vault, AWS Secrets Manager, Doppler, …).
- **Never** commit a token to git or paste it into a chat. The string itself
  is the credential — there is no second factor.
- Strip the `Authorization` header from any logs you write.

### 2.4 Configure the base URL

Per environment:

```bash
# Production
OTACK_API_URL=https://your-otack-host.example.com/api/v1

# Local dev
OTACK_API_URL=http://localhost:8000/api/v1
```

Pin the prefix to `/api/v1` — that's the version boundary. The day you migrate
to v2, only this string changes.

### 2.5 Smoke-test the auth

```bash
curl -sS -H "Authorization: Bearer $OTACK_API_TOKEN" "$OTACK_API_URL/me"
```

Expected output (`200 OK`):

```json
{ "id": 7, "name": "CI Bot", "email": "ci-bot@example.com", "role": "employee", "locale": "en" }
```

Failure modes:

| Symptom | Cause |
|---|---|
| `401 unauthorized` | Token wrong, revoked, expired, or user blocked |
| `404 not_found` | Wrong base URL, or instance routing is broken |
| Connection refused / DNS error | Wrong host, instance down, firewall |

### 2.6 Plan for rate limits

The API allows **60 requests per minute per token** in a sliding window. On
overflow you get `429` plus a `Retry-After` header in seconds. See
[§7 Rate limiting](#7-rate-limiting) for the algorithm and backoff strategy.

The counter is keyed on token id, so independent integrations using
independent tokens get independent budgets, even if they belong to the same
user.

### 2.7 Plan for errors

The response body's `error` field is a machine-stable code; the `message`
field is English prose that may change wording. **Switch on `error`, never on
`message`.** The full set of v1 codes is in [§4](#error-envelope).

For `422 validation_failed` responses, an additional `fields` object lists
which fields failed and why — that's the right place to surface "please fix X"
back to your users.

### 2.8 Idempotency

V1 does not implement an `Idempotency-Key` header. The recommended pattern for
client-side retries:

- **Reads** are naturally idempotent — retry freely.
- **Writes** that you might retry: pre-check (e.g. `GET /projects/{id}/tasks?…`
  to look for an existing matching task) before re-issuing the `POST`. Accept
  that you may occasionally create duplicates and dedupe in your own pipeline.
- One endpoint is **deliberately idempotent by design**:
  `POST /projects/{id}/pin` takes a `pinned: true|false` boolean and applies
  state-not-action — repeated calls converge.

### 2.9 Local development

Spin up a local Otack:

```bash
make dev    # PHP built-in server on :8000
```

Issue a token via `http://localhost:8000/profile/tokens` and point your
integration at `http://localhost:8000/api/v1`. Do not test against production.

---

## 3. Authentication

### 3.1 Token format

```
Authorization: Bearer otk_<random>
```

- Prefix `otk_` is fixed (lets us grep tokens out of pastes).
- The remainder is opaque random — do not parse it.
- This is the only authentication mechanism. No API keys, no OAuth, no HMAC.

### 3.2 What `401 unauthorized` means

Any of (we never distinguish — distinguishing would leak):

- `Authorization` header missing
- header malformed (not `Bearer otk_…`)
- token unknown to this instance
- token revoked
- token expired (if it had an `expires_at`)
- the user behind the token is no longer `status='active'`

If you get a 401 you didn't expect, re-issue at `/profile/tokens`.

### 3.3 Token lifecycle

```
            (admin or owner revokes)
created ────────────────────────────► revoked  ┐
   │                                            ├─► (terminal)
   └───► (optional expires_at passes) ──────────┘
```

A token is born active. It can carry an optional `expires_at` you set at
creation time. Otherwise it lives until revoked. Revocation is terminal — the
same `otk_…` string cannot be re-activated.

### 3.4 Worked example

Request:

```bash
curl -sS \
  -H "Authorization: Bearer $OTACK_API_TOKEN" \
  "$OTACK_API_URL/me"
```

Response (`200 OK`):

```json
{
  "id": 7,
  "name": "Ada Lovelace",
  "email": "ada@example.com",
  "role": "employee",
  "locale": "en"
}
```

---

## 4. Request / response conventions

### 4.1 Content-Type

| Method | Content-Type the API expects |
|---|---|
| `GET` / `DELETE` | none (no body) |
| `POST` / `PATCH` (default) | `application/json; charset=utf-8` |
| `POST /api/v1/attachments` (only) | `multipart/form-data` |

Responses are always `application/json; charset=utf-8` except `204 No Content`
(empty body, no Content-Type).

### 4.2 HTTP methods

- `GET` — read a resource or collection. Idempotent. Safe to retry.
- `POST` — create a resource, or perform a non-idempotent action
  (`/tasks/{id}/move`, `/projects/{id}/columns/reorder`, etc.).
- `PATCH` — partial update. Send only the fields you want to change.
- `DELETE` — destroy.

There are no `PUT` endpoints in v1.

### 4.3 Status codes

| Code | Meaning | Body |
|---|---|---|
| 200 | Success | Resource or list |
| 201 | Created | Created resource |
| 204 | Success, no body | empty |
| 400 | Malformed request | error |
| 401 | Auth failed | error |
| 403 | Forbidden | error |
| 404 | Not found / not visible | error |
| 409 | Conflict (e.g. delete non-empty column) | error |
| 422 | Validation failed | error with `fields` |
| 429 | Rate limited | error + `Retry-After` header |
| 5xx | Server error | error |

Note: `404` is also used when the caller cannot see the resource. This is
deliberate (no "exists but you can't see it" leak).

### 4.4 Error envelope

Every non-2xx response has the same shape:

```json
{
  "error": "validation_failed",
  "message": "title is required",
  "fields": { "title": "required" }
}
```

`fields` is present only on `422`. The `error` codes used in v1:

| `error` | Status | When |
|---|---|---|
| `unauthorized` | 401 | Auth failed (see §3.2) |
| `forbidden` | 403 | Authenticated but the action isn't allowed for this user/role |
| `not_found` | 404 | No such resource, or the caller cannot see it |
| `validation_failed` | 422 | Body or query failed validation; `fields` enumerates |
| `malformed_json` | 400 | Body wasn't parseable JSON on a write endpoint |
| `rate_limited` | 429 | 60-req/min window exceeded — see `Retry-After` |
| `conflict` | 409 | State precondition failed (e.g. column still has tasks) |
| `server_error` | 500 | Unhandled exception in the handler |

### 4.5 Timestamps

All timestamps are ISO-8601 UTC with the `Z` suffix:

```
2026-06-03T14:23:01Z
```

Storage rows that pre-date timestamp normalisation may surface as the raw
underlying string — clients should be robust to either ISO-8601 or
`YYYY-MM-DD HH:MM:SS` and treat both as UTC.

### 4.6 Pagination

List endpoints use **cursor-based pagination on `id`**:

```
GET /api/v1/projects?limit=50&after=42
```

Query params:

| Param | Type | Default | Max |
|---|---|---|---|
| `limit` | int | 50 | 100 |
| `after` | int | 0 | n/a — the cursor from the previous page |

Response:

```json
{
  "items": [ /* … */ ],
  "next_cursor": 91
}
```

When there are no more pages, `next_cursor` is `null`.

**Fetch-all pseudocode:**

```python
cursor = 0
while True:
    r = http.get(f"{url}/projects", params={"limit": 100, "after": cursor},
                 headers={"Authorization": f"Bearer {token}"})
    r.raise_for_status()
    body = r.json()
    yield from body["items"]
    if body["next_cursor"] is None:
        break
    cursor = body["next_cursor"]
```

Note: `GET /api/v1/polls/{id}/voters` returns voters newest-first (highest
id first). It uses the same id-based `?after=` cursor as every other list
endpoint — `next_cursor` is the smallest id in the current page, which you
pass back as `?after=` to fetch the next (older) page.

---

## 5. Endpoint reference

Organised by resource. Within each resource, listed in CRUD order. Every
endpoint registered in `ApiKernel` is documented here. Response shapes are
sourced from the handlers' `serialize*` methods — they match what the wire
delivers byte-for-byte.

Conventions used in the examples below:

```bash
export OTACK_API_URL=http://localhost:8000/api/v1
export OTACK_API_TOKEN=otk_yourtokenhere
```

### 5.1 Meta

#### `GET /ping`

Cheap liveness probe that requires a valid token. Useful for smoke-testing
deployment without the cost of a real query.

**Auth:** any active token.

**Response 200:**

```json
{ "ok": true, "user_id": 7 }
```

**Example:**

```bash
curl -sS -H "Authorization: Bearer $OTACK_API_TOKEN" "$OTACK_API_URL/ping"
```

---

#### `GET /me`

Returns the authenticated user's identity.

**Auth:** any active token.

**Response 200:**

```json
{
  "id": 7,
  "name": "Ada Lovelace",
  "email": "ada@example.com",
  "role": "admin",
  "locale": "en"
}
```

`role` is one of `admin | manager | employee`.

**Example:**

```bash
curl -sS -H "Authorization: Bearer $OTACK_API_TOKEN" "$OTACK_API_URL/me"
```

---

### 5.2 Projects

#### `GET /projects`

List projects visible to the caller.

**Auth:** any active token. Admins see all projects; everyone else sees
projects they're a member of (or originally created).

**Query parameters:**

- `limit` (int, default 50, max 100)
- `after` (int, cursor) — see [§4.6 Pagination](#46-pagination)

**Response 200:**

```json
{
  "items": [
    {
      "id": 42,
      "name": "Website Redesign",
      "description": "<p>Public marketing site rebuild.</p>",
      "repo_url": "git@github.com:org/website.git",
      "default_branch": "main",
      "dev_branch": "develop",
      "dev_url": "https://dev.website.example.com",
      "agent_instructions": "Run `make test` before pushing. Never touch payments/.",
      "slug": "website-redesign",
      "color": "#8B7C68",
      "status": "active",
      "pinned": false,
      "created_at": "2026-06-01T12:00:00Z",
      "updated_at": "2026-06-01T12:00:00Z"
    }
  ],
  "next_cursor": null
}
```

The list shape carries the same fields as the detail shape below — just
without `columns` / `members`.

**Example:**

```bash
curl -sS -H "Authorization: Bearer $OTACK_API_TOKEN" \
  "$OTACK_API_URL/projects?limit=100"
```

---

#### `GET /projects/{id}`

Full project detail with columns + members embedded.

**Auth:** caller must be able to see the project (admin, member, or creator).

**Path parameters:**

- `id` (int) — project id.

**Response 200:**

```json
{
  "id": 42,
  "name": "Website Redesign",
  "description": "<p>Public marketing site rebuild.</p>",
  "repo_url": "git@github.com:org/website.git",
  "default_branch": "main",
  "dev_branch": "develop",
  "dev_url": "https://dev.website.example.com",
  "agent_instructions": "Run `make test` before pushing. Never touch payments/.",
  "slug": "website-redesign",
  "color": "#8B7C68",
  "status": "active",
  "pinned": false,
  "source_task_id": null,
  "created_at": "2026-06-01T12:00:00Z",
  "updated_at": "2026-06-01T12:00:00Z",
  "columns": [
    { "id": 101, "name": "To Do", "position": 0, "is_done": false, "is_backlog": false },
    { "id": 102, "name": "Doing", "position": 1, "is_done": false, "is_backlog": false },
    { "id": 103, "name": "Done",  "position": 2, "is_done": true,  "is_backlog": false }
  ],
  "members": [
    { "user_id": 7, "name": "Ada Lovelace", "role": "owner" }
  ]
}
```

`is_done` / `is_backlog` mark the column's role in the board: `is_done`
columns are where the app considers a task finished; `is_backlog` columns
are excluded from the default "first column" a new task lands in (see
`POST /projects/{id}/tasks` below). Both are booleans, never null.

`source_task_id` is the task this project was created from (see
[`POST /tasks/{id}/promote-to-project`](#post-tasksidpromote-to-project)),
otherwise `null`.

`description` is sanitised HTML authored in the project's WYSIWYG editor —
not plain text, don't treat it as Markdown. **This API sanitises
`description` on write**: `POST /projects` and `PATCH /projects/{id}` run the
value through the same HTML allow-list the web UI's edit form uses, so tags
and attributes outside that list (`<script>`, `onerror=`, `javascript:` hrefs)
are stripped before it is stored. What you read back may therefore differ from
what you sent.

`repo_url`, `default_branch`, `dev_branch`, `dev_url`, and
`agent_instructions` describe the project's connection to a source
repository for automated workers. They're all free-form and unvalidated —
the API does not check that `repo_url` is reachable or that the branches
exist. `agent_instructions` is plain text (not HTML/Markdown), meant to be
read by a machine, e.g. "run `make test` before pushing; never touch
`payments/`."

**Errors:**

- `404 not_found` — project does not exist, or caller cannot see it.

---

#### `POST /projects`

Create a project. The caller is auto-added as `owner` and the board gets its
default columns, as in the web UI.

**Auth:** admin or manager (`canCreateProject`).

**Request body:**

```json
{
  "name": "Website Redesign",
  "description": "Optional description",
  "color": "#8B7C68"
}
```

Only `name` is required. `repo_url`, `default_branch`, `dev_branch`,
`dev_url`, and `agent_instructions` are **not** accepted at creation time —
set them afterwards with `PATCH /projects/{id}`.

**Response 201:** the project shape (no `columns` / `members` — use
`GET /projects/{id}` to fetch those).

**Errors:**

- `403 forbidden` — caller is an `employee`.
- `422 validation_failed` — `name` missing/empty or longer than 255 characters.

**Example:**

```bash
curl -sS -X POST \
  -H "Authorization: Bearer $OTACK_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"name":"Website Redesign"}' \
  "$OTACK_API_URL/projects"
```

---

#### `PATCH /projects/{id}`

Update mutable project fields. Send only the fields you want to change.

**Auth:** `canEditProject` — admin, manager, or owner-membership.

**Request body** (all optional):

```json
{
  "name": "New name",
  "color": "#A8C8E8",
  "description": "Updated body",
  "status": "archived",
  "repo_url": "git@github.com:org/website.git",
  "default_branch": "main",
  "dev_branch": "develop",
  "dev_url": "https://dev.website.example.com",
  "agent_instructions": "Run `make test` before pushing. Never touch payments/."
}
```

`status` is one of `active | planning | under_review | on_hold | archived`;
anything else is a `422`. Unrecognised fields are ignored.

`on_hold` means paused. A project that stays on hold for six months is archived
automatically; any status change restarts the count.

`description` is sanitised before it is stored — this endpoint runs it
through the same HTML allow-list the web UI's edit form uses, so disallowed
tags and attributes are stripped and the stored value may differ from what
you sent (see the `GET /projects/{id}` entry above). The same applies to
`description` on `POST /projects`.

A field set to `null` is treated as **absent** (no-op), not as "clear it" —
unlike `PATCH /tasks/{id}`, there is currently no way to blank out
`description`, `repo_url`, `default_branch`, `dev_branch`, `dev_url`, or
`agent_instructions` back to `null` through this endpoint. Sending `""`
stores a literal empty string, not `null`.

**Response 200:** updated project shape.

**Errors:**

- `403 forbidden` — caller cannot edit.
- `404 not_found` — no such project.
- `422 validation_failed` — unknown `status`, or a value longer than its
  limit: `name` 255 characters, `repo_url` and `dev_url` 500,
  `default_branch` and `dev_branch` 100, `color` 8.

---

#### `DELETE /projects/{id}`

Permanently delete the project. Like the web UI, a form submission that was
converted into this project is detached (`converted_project_id` → `null`,
status back to `new`), and each of the project's tasks gets the
[`DELETE /tasks/{id}`](#delete-tasksid) cleanup before it is removed.

**Auth:** **admin only.** Managers, owners, and members cannot delete projects
via the API.

**Response 204:** no body.

**Errors:**

- `403 forbidden` — caller isn't admin.
- `404 not_found` — no such project.
- `409 crm_paid_payments` — a client (pipeline) project with received
  payments can't be deleted; archive it instead (`PATCH` with
  `"status": "archived"`).

---

#### `POST /projects/{id}/pin`

Set the project's pinned state. Idempotent — repeated calls converge.

**Auth:** caller must see the project.

**Request body:**

```json
{ "pinned": true }
```

`pinned` defaults to `false` if omitted.

**Response 200:**

```json
{ "id": 42, "pinned": true }
```

Note: pin state is **global per project**, not per-user — pinning a project
pins it in every member's UI.

---

#### `POST /projects/{id}/members`

Add a user as a project member.

**Auth:** `canEditProject`.

**Request body:**

```json
{ "user_id": 12 }
```

**Response 201:**

```json
{ "project_id": 42, "user_id": 12 }
```

**Errors:**

- `403 forbidden`
- `404 not_found` — no such project
- `422 validation_failed` — `user_id` missing/zero

---

#### `DELETE /projects/{id}/members/{user_id}`

Remove a user from the project.

**Auth:** `canEditProject`.

**Response 204.**

**Errors:**

- `422 validation_failed` — the user is the project's last owner
  (`fields.user_id` = `last_owner`).

---

### 5.3 Columns

#### `GET /projects/{id}/columns`

List a project's columns in board order.

**Auth:** caller must see the project.

**Response 200:**

```json
{
  "items": [
    {
      "id": 101,
      "project_id": 42,
      "name": "To Do",
      "color": null,
      "position": 0,
      "is_done": false,
      "is_backlog": false
    }
  ]
}
```

`is_done` flags the "Done" terminal column. `is_backlog` flags the backlog
(off-board) column.

---

#### `POST /projects/{id}/columns`

Create a column in a project.

**Auth:** `canEditProject`.

**Request body:**

```json
{ "name": "In review", "position": 2 }
```

Only `name` is required (up to 255 characters). `position` is optional — if
omitted, the new column goes to the end.

**Response 201:** column shape.

---

#### `PATCH /columns/{id}`

Update a column.

**Auth:** `canEditProject` on the parent project.

**Request body** (all optional):

```json
{ "name": "Renamed", "position": 1, "color": "#A8C8E8" }
```

**Response 200:** updated column shape.

---

#### `DELETE /columns/{id}`

Delete a column.

**Auth:** `canEditProject`.

**Query parameters:**

- `force=true` — if the column still contains tasks, delete them too. Without
  this flag, a non-empty column returns `409 conflict`.

**Response 204** on success.

**Errors:**

- `409 conflict` with `fields: {tasks: "<count>"}` when the column has tasks
  and `force` is not set.
- `409 conflict` with `fields: {column: "last_done"}` or
  `{column: "last_backlog"}` when it is the project's only done or only backlog
  column. `force` does not override this.

---

#### `POST /projects/{id}/columns/reorder`

Set the absolute order of a project's columns. Idempotent state assignment.

**Auth:** `canEditProject`.

**Request body:**

```json
{ "order": [103, 101, 102] }
```

Every `id` in `order` must belong to the project — foreign ids return
`422 validation_failed`.

**Response 200:** the updated `items` array in new order.

---

### 5.4 Tasks

#### `GET /tasks`

Cross-project task list — "what is assigned to a given user, anywhere I can
see it". This is the endpoint an automated worker (the agent bridge, a CI
runner, a Slack bot) polls to find its own work without knowing which
projects exist in advance.

**Auth:** any active token. Visibility is bounded by project membership:
admins see every project, everyone else only sees tasks in projects they
belong to.

**Query parameters:**

- `limit` (int, default 50, max 100), `after` (cursor) — pagination, see
  [§4.6 Pagination](#46-pagination)
- `assignee_id` (int) — defaults to the caller. Any caller may set this to
  look up someone else's tasks; the result set stays bounded by the
  **caller's own** project membership (not the target assignee's), so this
  can never be used to peek into a project the caller cannot see.
- `agent_state` (one of `researching|awaiting_approval|implementing|review|blocked`)
  — filter to tasks in that execution phase. See
  [`agent_state`](#agent_state-fields) below. A value outside that set is
  rejected with `422 validation_failed` rather than returning an empty page,
  so a typo in an automated client can't masquerade as "no work assigned".
- `updated_after` (ISO-8601 timestamp) — only tasks whose `updated_at` is at
  or after this instant. The bound is **inclusive**, and a value with no
  fractional seconds (which is all this API ever emits — see
  [§4.5 Timestamps](#45-timestamps)) is treated as the *start* of that second,
  so it covers every task updated within it. Consequence: polling with the
  `updated_at` of the newest task you saw returns that task again. The feed is
  **at-least-once** at the second boundary — de-duplicate by `id`. This is
  deliberate: the alternative, an exclusive bound, would silently and
  permanently drop any task updated in the same second as your cursor.

**Response 200:** paginated list of the **light** task shape (same shape as
`GET /projects/{id}/tasks`).

```json
{
  "items": [
    {
      "id": 501,
      "project_id": 42,
      "column_id": 101,
      "title": "Write docs",
      "position": 1024.0,
      "priority": "high",
      "assignee_id": 12,
      "due_date": "2026-06-30",
      "sub_status": null,
      "agent_state": "implementing",
      "created_at": "2026-06-01T12:00:00Z",
      "updated_at": "2026-06-01T12:00:00Z"
    }
  ],
  "next_cursor": 501
}
```

**Example:**

```bash
# Everything assigned to me, across every project I'm in
curl -sS -H "Authorization: Bearer $OTACK_API_TOKEN" \
  "$OTACK_API_URL/tasks"

# Everything I'm actively implementing, across projects
curl -sS -H "Authorization: Bearer $OTACK_API_TOKEN" \
  "$OTACK_API_URL/tasks?agent_state=implementing"
```

---

#### `GET /tasks/{id}`

Fetch a single task with full detail.

**Auth:** caller must see the parent project.

**Response 200:**

```json
{
  "id": 501,
  "project_id": 42,
  "column_id": 101,
  "title": "Write docs",
  "position": 1024.0,
  "priority": "high",
  "assignee_id": 12,
  "due_date": "2026-06-30",
  "sub_status": null,
  "agent_state": null,
  "participants": [
    { "user_id": 14, "name": "Anna" }
  ],
  "created_at": "2026-06-01T12:00:00Z",
  "updated_at": "2026-06-01T12:00:00Z",
  "description": "<p>Sanitised HTML body</p>",
  "created_by": 7,
  "comments_count": 3,
  "attachments_count": 1,
  "tags": [
    { "id": 9, "name": "docs", "color": "#A8C8E8" }
  ],
  "links": [502, 504],
  "from_form": false,
  "promoted_project_id": null
}
```

`links` is the array of other task ids linked to this one (symmetric).

<a id="participants-field"></a>
`participants` lists the project members working on the task next to the
assignee: `[{"user_id": int, "name": string}]` ordered by name, `[]` when
there are none. The assignee is never listed (it has its own field `assignee_id`);
no avatars or emails. It is also present on every item of the task lists
(`GET /tasks`, `GET /projects/{id}/tasks`), fetched for the whole page in
one query. Write it with `POST /projects/{id}/tasks` or `PATCH /tasks/{id}`.

`description` is sanitised HTML authored in the task's WYSIWYG editor —
not plain text, don't treat it as Markdown. **This API sanitises
`description` on write**: `POST /projects/{id}/tasks` and `PATCH /tasks/{id}`
run the value through the same HTML allow-list the web UI uses, so tags and
attributes outside that list (`<script>`, `onerror=`, `javascript:` hrefs)
are stripped before it is stored. What you read back may therefore differ
from what you sent.

Task descriptions use the **wider** allow-list — the same one the app's
Knowledge base wiki uses, not the narrower one project descriptions get
(see `PATCH /projects/{id}` below). Permitted tags:
`p`, `div`, `strong`, `em`, `u`, `s`, `del`, `a`, `code`, `pre`, `ul`, `ol`,
`li`, `br`, `blockquote`, `hr`, `h1`–`h6`, `img`, `table`, `thead`, `tbody`,
`tr`, `th`, `td`. Permitted attributes: `href`/`title`/`target` on `a`
(`href` limited to `http(s):`, `mailto:`, or an in-page `#fragment`);
`src`/`alt`/`title` on `img` (`src` limited to `http(s):` or `data:image/`);
`align`/`colspan`/`rowspan` on `th`/`td`. Every other tag/attribute is
stripped — `id` included, so a description cannot collide with an element id
the app's own page markup uses — and no tag ever keeps an `on*` event handler.

That last guarantee covers what is *stored*. One more step runs after the
allow-list, on the way to the browser: the server-side pass that turns bare
URLs into link cards. It does add markup the allow-list doesn't mention —
`span` and `i` wrappers, plus `class`/`rel`/`spellcheck` on the anchor — so
it is not literally true that nothing reaches the browser beyond what the
allow-list permits. What matters for safety is narrower and still holds:
`LinkPreview::enhance()` never writes caller-controlled bytes into an
attribute value. Everything it adds is a fixed, server-controlled literal;
the only caller-derived value it emits is an `href`, and that value's
`https?://` prefix is pinned by the matcher that found it.

Headings and tables are the point of the wider list: an automated worker
writing a structured summary into a task description keeps its structure
instead of having it silently flattened to plain paragraphs.

`promoted_project_id` is the project created from this task (see
[`POST /tasks/{id}/promote-to-project`](#post-tasksidpromote-to-project)),
otherwise `null`.

`from_form` is `true` when the task was auto-created from a public form
submission — its title/description were written by an anonymous internet
visitor, not a project member. Automated clients (the agent bridge in
particular) should treat `from_form: true` as a signal to wait for a human
to triage/re-assign the task before acting on it; the API does not enforce
this itself.

<a id="agent_state-fields"></a>
**`agent_state` / `agent_state_at`:** `agent_state` is a nullable, closed
enum (`researching | awaiting_approval | implementing | review | blocked`)
that the app itself never sets — it exists purely for an external agent
bridge to record where a task is in its own execution model. It is
deliberately not `sub_status` (which the app owns and which `move()` can
clear). `agent_state_at` is stamped server-side to the current time
whenever `agent_state` changes via `PATCH /tasks/{id}`; clients cannot set
it directly, and **it is not returned in any API response** — it's an
internal column used for staleness detection, not part of the public
contract.

---

#### `GET /projects/{id}/tasks`

List tasks in a project.

**Auth:** caller must see the project.

**Query parameters:**

- `limit` (int, default 50, max 100), `after` (cursor) — pagination
- `column_id` (int) — filter to one column
- `assignee_id` (int) — filter by assignee
- `tag_id` (int) — filter by tag
- `status` (string) — filter by column-status family
- `priority` (one of `none|low|medium|high|urgent`)
- `search` (string) — substring on title/description
- `agent_state` (one of `researching|awaiting_approval|implementing|review|blocked`)
  — filter by execution phase, see [§5.4 `GET /tasks/{id}`](#agent_state-fields).
  A value outside that set is rejected with `422 validation_failed`, not
  answered with an empty page.

**Response 200:** paginated list of the **light** task shape (no description,
no counts, no tags, no links; `participants` is included — fetch the single-task endpoint for the rich
shape):

```json
{
  "items": [
    {
      "id": 501,
      "project_id": 42,
      "column_id": 101,
      "title": "Write docs",
      "position": 1024.0,
      "priority": "high",
      "assignee_id": 12,
      "due_date": "2026-06-30",
      "sub_status": null,
      "agent_state": null,
      "participants": [{ "user_id": 14, "name": "Anna" }],
      "created_at": "2026-06-01T12:00:00Z",
      "updated_at": "2026-06-01T12:00:00Z"
    }
  ],
  "next_cursor": 501
}
```

---

#### `POST /projects/{id}/tasks`

Create a task in a project.

**Auth:** member of the project, or admin.

**Request body:**

```json
{
  "title": "Write docs",
  "description": "<p>Sanitised HTML body</p>, optional",
  "column_id": 101,
  "assignee_id": 12,
  "due_date": "2026-06-30",
  "priority": "high",
  "sub_status": null,
  "tag_ids": [3, 7],
  "participants": [14, 15]
}
```

Only `title` is required. Defaults:

- `column_id` → first non-backlog column by position
- `priority` → `none` (any unknown value is normalised to `none`)
- `due_date` → none. A value must be a real `YYYY-MM-DD` date, otherwise
  `422 validation_failed` with `fields: {due_date: "invalid"}`.

`description` is sanitised before it is stored, through the wider (task)
allow-list — see the [`GET /tasks/{id}`](#get-tasksid) entry above for the
full tag/attribute list. The stored value may differ from what you sent.

`participants` is an optional array of user ids with the same rules as
`PATCH /tasks/{id}` below; it is validated before anything is created.

**Response 201:** the rich task shape (same as `GET /tasks/{id}`).

**Errors:**

- `403 forbidden` — caller is not a member.
- `404 not_found` — project does not exist or invisible.
- `422 validation_failed` — `title` empty or longer than 255 characters,
  `column_id` does not belong to the
  project, project has no columns, or `participants` is not an array of ids
  ≥ 1 / contains a non-member (`fields.invalid_user_ids` lists them).

**Example:**

```bash
curl -sS -X POST \
  -H "Authorization: Bearer $OTACK_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"title":"Write docs","column_id":101,"priority":"high"}' \
  "$OTACK_API_URL/projects/42/tasks"
```

---

#### `PATCH /tasks/{id}`

Update mutable task fields.

**Auth:** `canEditTask`.

> **`canEditTask` — what it means.** Nine endpoints in this section gate on
> this rule, so it is worth stating once. A caller may fully edit a task
> (title, description, column, assignee, priority, due date, `agent_state`,
> plus delete, tag and attachment mutation, link/unlink, and
> promote-to-project) when **any** of the following holds:
>
> - they are an `admin`; or
> - they created the task (`created_by`); or
> - **they are the task's `assignee_id`** — an assignee holds the full edit
>   bundle above, not merely the right to move the task along; or
> - they are a `manager` **and** an owner-member of the task's project.
>
> The assignee clause is what lets a service account drive a task it was
> handed in the web UI to completion (see [§2.1](#21-decide-who-the-integration-runs-as)).
> Everyone else gets `403 forbidden`. Note this is broader than mere project
> membership: being on the project is not by itself enough.

**Request body** (all optional):

```json
{
  "title": "New title",
  "description": "Updated body or empty string to clear",
  "column_id": 102,
  "assignee_id": null,
  "due_date": "2026-07-15",
  "priority": "medium",
  "sub_status": "blocked",
  "agent_state": "implementing",
  "participants": [14, 15]
}
```

- Pass `""` or `null` for `description`, `assignee_id`, `due_date`,
  `sub_status` to clear them.
- Changing `column_id` applies the board's [`sub_status` rule](#sub_status-on-move)
  exactly like `POST /tasks/{id}/move`. Re-sending the current `column_id`
  leaves `sub_status` alone, and an explicit `sub_status` in the same body
  wins over the rule.
- `description` is sanitised on write — this endpoint runs it through the same
  wider HTML allow-list the web UI's task editor uses (see
  [`GET /tasks/{id}`](#get-tasksid) for the full tag/attribute list), so
  disallowed tags and attributes are stripped and the stored value may differ
  from what you sent. Clearing is unaffected: `""`/`null` still stores `NULL`,
  never a sanitised empty string.
- `title` longer than 255 characters is a `422`.
- `priority` unknowns are coerced to `none`.
- `agent_state` must be one of `researching | awaiting_approval |
  implementing | review | blocked`, or `null`/`""` to clear it — an
  unrecognised value is rejected with `422 validation_failed` rather than
  silently stored, so a typo in an automated client surfaces immediately
  instead of parking the task in a phase nothing will ever pick up.
  Setting it stamps `agent_state_at` server-side; you cannot set that
  timestamp yourself, and it isn't in the response (see
  [§5.4 `GET /tasks/{id}`](#agent_state-fields)).
- `participants` (array of user ids, see [`participants`](#participants-field))
  **replaces** the whole set; `[]` clears it. Ids must be integers ≥ 1 and
  members of the task's project, otherwise `422 validation_failed` with
  `fields.invalid_user_ids` (for non-members) and nothing is written. The
  assignee (including one set in the same request) is silently dropped from
  the list. Re-sending the current set changes nothing and notifies nobody.
  Setting `assignee_id` to a current participant removes that user from
  `participants`.

**Response 200:** rich task shape.

---

#### `POST /tasks/{id}/move`

Move a task between columns (and/or within a column) by setting a new
`position`.

**Auth:** `canEditTask`.

**Request body:**

```json
{ "column_id": 103, "position": 512.0 }
```

`position` is a float (the board uses sparse floats to avoid renumbering
siblings on every reorder).

<a id="sub_status-on-move"></a>
**`sub_status` on move** — same rule as dragging a card on the web board.
"To Do" is the first non-backlog column by position:

- into To Do from a done column → `"reopened"`;
- into To Do from any other non-backlog column → `"returned"`;
- into To Do from the backlog (or within To Do) → unchanged;
- into any other column → cleared to `null`.

**Response 200:** updated task shape; its `sub_status` is the value after
the move.

**Errors:**

- `422 validation_failed` — `column_id` missing, or doesn't belong to the
  task's project.

---

#### `DELETE /tasks/{id}`

Delete a task, with the same cleanup as deleting it in the web UI: removes
task-link rows pointing to or from it, detaches a form submission that was
converted into it (`converted_task_id` → `null`, submission status back to
`new`, so it can be re-promoted) and clears a poll's `summary_task_id`
pointing at it.

**Auth:** `canEditTask`.

**Response 204.**

---

#### `POST /tasks/{id}/promote-to-project`

Create a new project from a task. The task is not deleted: it moves to the Done
column of its own project and stays linked to the new one.

**Auth:** `canEditTask` **and** `canPromoteTaskToProject` (admin / manager).

**Behaviour:**

- Creates a project whose `name` = the task's title, `description` = the
  task's description. The copy is re-sanitised through the **narrow**
  (project) allow-list, not the wider one task descriptions use — a heading
  or table in the task's description will not survive the copy. This is a
  known, accepted asymmetry, not a bug: project descriptions stay on the
  narrow list everywhere.
- Adds the caller as `owner` of the new project; the task's assignee and
  participants (those who are still approved members of the task's project)
  become members.
- Seeds the project's default columns.
- Copies the comments with their authors, dates, replies and files, and the
  task's own files. No activity rows or notifications are produced per copied
  comment.
- Recreates the task's tags as project-scope tags on the new project.
- Moves the task to the first `is_done` column of its project. If there is no
  such column, the task stays where it was and `source_task_state` says so.
- Links both ways: `source_task_id` on the project, `promoted_project_id` on
  the task.
- One task makes one project. Repeating the call returns the existing project
  with `"created": false` and changes nothing.

All of it happens in one transaction: on an error nothing is created.

**Response 200:**

```json
{
  "project_id": 88,
  "url": "/projects/88?tab=overview",
  "created": true,
  "source_task_state": "done"
}
```

`source_task_state`: `done` — the task is in a done column; `no_done_column` —
its project has none, the task was not moved; `unchanged` — repeated call.

---

#### `POST /tasks/{id}/links`

Create a symmetric link between two tasks.

**Auth:** `canEditTask` on the caller's side. The caller must also be able to
see the **other** task's project (visibility check applies to both).

**Request body:**

```json
{ "other_id": 502 }
```

**Response 201:**

```json
{ "task_id": 501, "other_id": 502, "created": true }
```

`created` is `false` when the link already existed — calls are idempotent.

---

#### `DELETE /tasks/{id}/links/{other_id}`

Remove a link.

**Auth:** `canEditTask`.

**Response 204.**

---

### 5.5 Comments

Comments live on either tasks or projects (`entity_type` discriminator).

#### `GET /tasks/{id}/comments`

List comments on a task.

**Auth:** caller must see the parent project.

**Query parameters:** `limit`, `after` (id cursor).

**Response 200:**

```json
{
  "items": [
    {
      "id": 9001,
      "entity_type": "task",
      "entity_id": 501,
      "user_id": 7,
      "body": "First!",
      "parent_id": null,
      "created_at": "2026-06-01T12:00:00Z",
      "author_name": "Ada",
      "attachments": [
        {
          "id": 77,
          "entity_type": "comment",
          "entity_id": 9001,
          "filename": "uploads/2026/06/ab12cd.pdf",
          "path": "/uploads/2026/06/ab12cd.pdf",
          "original_name": "spec.pdf",
          "mime": "application/pdf",
          "size": 48213,
          "is_image": false,
          "uploaded_by": 7,
          "created_at": "2026-06-01T12:00:05Z"
        }
      ]
    }
  ],
  "next_cursor": null
}
```

`body` is raw Markdown — clients render. `attachments` lists the files
attached to that comment in the web UI (`entity_type: "comment"`), in the
same shape as `GET /tasks/{id}/attachments`, oldest first; `[]` when there
are none. They are visible to whoever can see the comment (the parent
project's rule). The task's and project's own attachment endpoints keep
returning only their own files. `POST /comments` returns `attachments: []`.

---

#### `GET /projects/{id}/comments`

List comments at the project level (not task-level — for those use the task
endpoint).

**Auth:** caller must see the project. Same query params and response shape
as the task variant.

---

#### `POST /comments`

Create a comment.

**Auth:** caller must see the parent project.

**Request body:**

```json
{
  "entity":    "task",
  "entity_id": 501,
  "body":      "Looks good to me",
  "parent_id": 9001
}
```

- `entity` is `"task"`, `"project"` or `"knowledge_page"` (a [wiki](#510-wiki)
  page; any approved user may comment, and no notification is sent).
- `parent_id` is optional. If supplied, it must reference a comment on the
  same `(entity, entity_id)`; it is normalised to the root of its thread (so
  threads are at most two levels deep).

**Response 201:** the comment shape (same as the list-item shape).

**Errors:**

- `422 validation_failed` — `entity` not in `task|project|knowledge_page`, `entity_id`
  missing, `body` empty, or `parent_id` references a different thread.

---

#### `DELETE /comments/{id}`

Delete a comment.

**Auth:** `canDeleteComment` — admin, manager, or the comment's own author.

**Response 204.**

---

### 5.6 Tags

Tags live in a global catalogue. They are attached to projects (project-scope
tag) and to tasks (task-scope tag) via mapping tables.

#### `GET /projects/{id}/tags`

List tags currently attached to a project.

**Auth:** caller must see the project.

**Response 200:**

```json
{
  "items": [
    { "id": 9, "name": "docs", "color": "#A8C8E8", "scope": "project" }
  ]
}
```

---

#### `GET /tags`

List **all** tags in the global catalogue (admin only — non-admins use the
project-scoped variant).

**Auth:** admin.

**Response 200:** same `{items: [Tag]}` shape.

**Errors:**

- `403 forbidden` — non-admin caller.

---

#### `POST /tags`

Create a new tag in the global catalogue (admin only).

**Auth:** admin.

**Request body:**

```json
{ "name": "design", "color": "#A8C8E8", "scope": "task" }
```

- `name` — up to 64 characters.
- `color` defaults to `"#8B7C68"`.
- `scope` is `"task"` or `"project"`; defaults to `"task"`.

**Response 201:** the tag shape.

---

#### `POST /projects/{id}/tags`

Attach an existing tag to a project.

**Auth:** `canEditProject`.

**Request body:**

```json
{ "tag_id": 9 }
```

**Response 201:**

```json
{ "project_id": 42, "tag_id": 9 }
```

---

#### `DELETE /projects/{id}/tags/{tag_id}`

Detach a tag from a project.

**Auth:** `canEditProject`.

**Response 204.**

---

#### `POST /tasks/{id}/tags`

Attach an existing tag to a task.

**Auth:** `canEditTask`.

**Request body:**

```json
{ "tag_id": 9 }
```

**Response 201:**

```json
{ "task_id": 501, "tag_id": 9 }
```

---

#### `DELETE /tasks/{id}/tags/{tag_id}`

Detach a tag from a task.

**Auth:** `canEditTask`.

**Response 204.**

---

### 5.7 Attachments

The **only** endpoint in v1 that accepts `multipart/form-data`. Everything
else is JSON.

#### `GET /tasks/{id}/attachments`

List attachments on a task.

**Auth:** caller must see the parent project.

**Response 200:**

```json
{
  "items": [
    {
      "id": 12345,
      "entity_type": "task",
      "entity_id": 501,
      "filename": "uploads/2026/06/abc123.png",
      "path": "/uploads/2026/06/abc123.png",
      "original_name": "screenshot.png",
      "mime": "image/png",
      "size": 218411,
      "is_image": true,
      "uploaded_by": 7,
      "created_at": "2026-06-01T12:00:00Z"
    }
  ]
}
```

`path` is a leading-slash variant of `filename`, ready to drop into an `<img>`
or `<a href>` once you've prefixed your instance origin.

---

#### `GET /projects/{id}/attachments`

List attachments at the project level. Same shape as the task variant.

---

#### `POST /attachments`

Upload a file and attach it to a task or project.

**Auth:**

- `canEditTask` if `entity=task`.
- `canEditProject` if `entity=project`.

**Content-Type:** `multipart/form-data`.

**Form fields:**

- `entity` (string) — `"task"` or `"project"`
- `entity_id` (int) — the parent id
- `file` (file) — the file to upload

**Size limits** (server-configurable):

- Images: `UPLOAD_MAX_IMAGE` (default 5 MB)
- Other files: `UPLOAD_MAX_FILE` (default 50 MB)

**Allowed MIME types:**

- Images: `image/jpeg`, `image/png`, `image/gif`, `image/webp`
- Documents: `application/pdf`, MS Office, OpenXML Office, `text/plain`,
  `text/csv`, `application/json`, `application/xml`, `text/xml`
- Archives: `application/zip`, `application/x-7z-compressed`,
  `application/x-rar-compressed`
- Media: `video/mp4`, `audio/mpeg`

`image/svg+xml` is **rejected** (XSS-on-the-canvas surface). Anything else
returns `422 validation_failed`.

**Response 201:** the attachment shape.

**Example:**

```bash
curl -sS -X POST \
  -H "Authorization: Bearer $OTACK_API_TOKEN" \
  -F "entity=task" \
  -F "entity_id=501" \
  -F "file=@./screenshot.png" \
  "$OTACK_API_URL/attachments"
```

---

#### `DELETE /attachments/{id}`

Delete an attachment. The file leaves the disk (best-effort) only with the last
attachment that uses it: a project created from a task shares the task's files.

**Auth:** admin, **or** the original uploader. Not gated by
`canEditProject` / `canEditTask` — this mirrors the web UI: any uploader can
clean up their own files.

**Response 204.**

---

### 5.8 Forms and quizzes

The public forms feature stays public-only for *submission*. The API lists the
forms you own, creates and changes them, and downloads submissions. Deleting a
form and replacing its public link stay in the web UI.

#### `GET /forms`

List forms.

**Auth:** admin or manager (`canViewFormsData`). Managers see only forms they
created; admins see everything.

**Query parameters:**

- `q` (string) — substring search on title.

**Response 200:** `{items: [Form]}`.

**Form list shape:**

```json
{
  "id": 17,
  "hash": "f_abc123",
  "url": "https://example.com/f/f_abc123",
  "kind": "form",
  "title": "Contact us",
  "description": null,
  "status": "published",
  "locale": "en",
  "project_id": 42,
  "created_by": 7,
  "created_at": "2026-06-01T12:00:00Z",
  "updated_at": "2026-06-01T12:00:00Z"
}
```

---

#### `GET /forms/{id}`

Full form detail with parsed field definitions.

**Auth:** admin or owner (`canViewFormsData` + creator).

**Response 200:** form list shape plus:

```json
{
  "fields": [ /* JSON-decoded field defs, in display order */ ],
  "steps": null,
  "footer": { /* JSON-decoded footer block */ },
  "auto_create_task": true,
  "task_title_template": "New lead: {{name}}",
  "success_message": "Thanks!",
  "promo_code": null,
  "promo_label": null,
  "embed_domains": ["example.com"]
}
```

- `kind` — `form` or `quiz`. A quiz is always staged and ends with a contact
  step (`name`, `email`, `phone`).
- `steps` — `null` for a one-page form, otherwise the ordered list
  `{id, title, required, contact, note}`. `note` is plain text shown below the
  fields.
- A field is `{key, type, label, required, options}` plus, on a staged form,
  `step` (id of its step) and, when it depends on an answer above,
  `show_if: {field, option}`. An answer to a hidden field is stored empty.
- In a field's `label` and a step's `title` and `note`, an `http(s)` URL becomes a
  link on the public page, and `[text](https://example.com)` a link with its own
  text. The app shows submissions without the markup; the API returns the text as
  it was written.
- `promo_code`, `promo_label` — shown to the visitor on the thank-you screen
  after the submission is saved.
- `embed_domains` — sites that may show the public page in an iframe. A domain
  includes its subdomains and means `https`; `localhost` and `127.0.0.1` work
  over `http` and `https` on any port. An empty list means no other site can
  show the page; the direct link always works.

---

#### `POST /forms`

Create a form or a quiz. The public page at `url` works at once.

**Auth:** admin or manager (`canManageForms`).

**Request body:** `title` and, for a form, `fields` are required. The other
keys are those of the detail shape: `kind`, `description`, `locale`, `steps`,
`footer`, `project_id`, `auto_create_task`, `task_title_template`,
`success_message`, `promo_code`, `promo_label`, `embed_domains`.

A quiz that ends with a promo code:

```json
{
  "title": "Get 20% off",
  "kind": "quiz",
  "locale": "en",
  "steps": [
    {"id": "s1", "title": "Your business", "required": true},
    {"id": "s2", "title": "Contacts", "contact": true, "note": "One code per customer."}
  ],
  "fields": [
    {"key": "goods", "type": "radio", "label": "What do you sell?", "required": true,
     "options": ["Clothes", "Other"], "step": "s1"},
    {"key": "goods_other", "type": "text", "label": "What exactly?", "step": "s1",
     "show_if": {"field": "goods", "option": "Other"}}
  ],
  "promo_code": "HELLO20",
  "promo_label": "Your promo code"
}
```

- `name`, `email` and `phone` are added to the contact step of a quiz by the
  server (`email` is required). Send them yourself, with `step` set to the
  contact step and the types `text`, `email`, `phone`, to change a label or
  make one required.
- Leave out `steps` (or send `null`) for a one-page form. A step that no field
  points to is dropped.
- `show_if` points to a choice field above on the same step that has no
  condition of its own.
- `footer` is empty unless sent: nothing is shown below the form.
- HTML in `description` and `footer.note` is sanitised.
- `embed_domains` is an array of up to 20 strings, empty unless sent. A pasted
  URL is reduced to its domain (`https://www.Example.com/page` is stored as
  `example.com`). An entry that is not a domain is an error with its index:
  `{"embed_domains[1]": "invalid"}`.

**Response 201:** the detail shape.

**Response 422:** nothing is saved. `fields` names every broken part:
`{"error": "validation_failed", "message": "fields[1].show_if: unknown_field",
"fields": {"fields[1].show_if": "unknown_field"}}`. A project the caller cannot
reach is `{"project_id": "not_found"}`.

---

#### `PATCH /forms/{id}`

Change a form. Keys absent from the body keep their values; `footer` is merged
key by key; `fields`, `steps` and `embed_domains` are replaced whole, so send
the full lists.
A `GET` response can be edited and sent back: `id`, `hash`, `url` and other
read-only keys are ignored.

**Auth:** admin or owner. Someone else's form is a 404.

If the caller has lost access to the project the form is attached to, saving
detaches the form from it, as in the web UI.

**Response 200:** the detail shape. **422** as for `POST`.

---

#### `GET /forms/{id}/submissions`

List submissions to a form.

**Auth:** admin or form owner.

**Query parameters:** `limit`, `after` (id cursor), `status` (string).

**Response 200:**

```json
{
  "items": [
    {
      "id": 9876,
      "form_id": 17,
      "status": "new",
      "created_at": "2026-06-01T12:00:00Z",
      "updated_at": "2026-06-01T12:00:00Z",
      "form_title": "Contact us"
    }
  ],
  "next_cursor": null
}
```

The list shape is light. Use `GET /submissions/{id}` for the parsed answers.

---

#### `GET /submissions/{id}`

Fetch a single submission with its parsed answers and a form snapshot.

**Auth:** admin or form owner.

**Response 200:**

```json
{
  "id": 9876,
  "form_id": 17,
  "status": "new",
  "answers": { "name": "Ada", "email": "ada@example.com" },
  "footer": { "honeypot_ms": 12345 },
  "remote_ip": "203.0.113.4",
  "converted_task_id": 9001,
  "converted_project_id": null,
  "created_at": "2026-06-01T12:00:00Z",
  "updated_at": "2026-06-01T12:00:00Z",
  "form": {
    "id": 17,
    "title": "Contact us",
    "fields": [ /* … */ ]
  }
}
```

---

### 5.9 Polls (read-only)

Read-only.

#### `GET /polls`

List polls.

**Auth:** admin or manager (`canManagePolls`). Managers see only their own
polls.

**Query parameters:**

- `status` (`draft|active|closed`)
- `q` (string) — substring on title.

**Response 200:**

```json
{
  "items": [
    {
      "id": 5,
      "hash": "p_xyz789",
      "title": "Pizza Friday menu",
      "description": null,
      "status": "active",
      "locale": "en",
      "project_id": null,
      "created_by": 7,
      "created_at": "2026-06-01T12:00:00Z",
      "updated_at": "2026-06-01T12:00:00Z",
      "vote_count": 23
    }
  ]
}
```

---

#### `GET /polls/{id}`

Full poll with stats.

**Auth:** admin or owner.

**Response 200:** poll list shape plus:

```json
{
  "fields": [ /* poll field defs */ ],
  "footer": { /* footer block */ },
  "contact_field": "email",
  "success_message": "Thanks for voting!",
  "embed_domains": [],
  "activated_at": "2026-06-01T12:00:00Z",
  "closed_at": null,
  "summary_task_id": null,
  "stats": {
    "total": 23,
    "options": [
      { "key": "margherita", "label": "Margherita", "count": 12, "pct": 52.2 },
      { "key": "pepperoni",  "label": "Pepperoni",  "count": 11, "pct": 47.8 }
    ]
  }
}
```

`embed_domains` — as for forms (section 5.8). It is edited in the poll builder.

`stats.options` always lists every option, including zero-vote ones — useful
for rendering full bars.

---

#### `GET /polls/{id}/voters`

List individual votes for a poll.

**Auth:** admin or owner.

**Query parameters:**

- `limit` (int, default 50, max 200)
- `after` (int) — cursor-by-id, same convention as every other list endpoint.
  Returns rows with id strictly less than `after` (newest-first / id DESC).

**Response 200:**

```json
{
  "items": [
    {
      "id": 33,
      "contact": "ada@example.com",
      "choice_key": "margherita",
      "choice_label": "Margherita",
      "remote_ip": "203.0.113.4",
      "created_at": "2026-06-01T12:00:00Z"
    }
  ],
  "next_cursor": 33
}
```

When `next_cursor` is non-null, pass it back as `?after=...`. When it's null,
you've reached the end.

---

### 5.10 Wiki

The knowledge base (`/knowledge` in the web UI), with the same rights: every
approved user reads, admin and manager create and change, only an admin deletes.
A page is addressed by `{page}`: its numeric id or its slug. Digits are always
read as an id.

#### `GET /wiki`

List pages, oldest id first, without their text.

**Query parameters:** `limit`, `after` (id cursor), `q` (substring of title or
text), `category` (slug or id), `tag` (name or id). A category or tag that does
not exist matches nothing.

**Response 200:** `{items: [WikiPage], next_cursor}`.

```json
{
  "id": 12,
  "slug": "deploy-guide",
  "title": "Deploy guide",
  "category": {"id": 3, "slug": "guides", "name": "Guides"},
  "tags": [{"id": 8, "name": "howto", "color": "#8B7C68"}],
  "author": {"id": 7, "name": "Ada"},
  "updated_at": "2026-06-01T12:00:00.123456Z",
  "url": "https://example.com/knowledge/deploy-guide"
}
```

`category` is `null` for an uncategorised page.

#### `GET /wiki/{page}`

The list shape plus `body_md` (raw Markdown), `created_at`, `comments_count`
and `versions_count`.

#### `POST /wiki`

**Auth:** admin or manager.

```json
{"title": "Deploy guide", "body_md": "## Steps", "category": "guides", "tags": ["howto"]}
```

- `title` is required, at most 240 characters. The slug is made from it; a
  taken slug gets `-2`, `-3`, …
- `body_md` — Markdown, at most 1,000,000 characters. It is stored as sent; the
  web page sanitises what it renders.
- `category` — slug (string) or id (integer) of an existing category, or `null`.
- `tags` — names or ids of existing wiki tags.

**Response 201:** the detail shape. **422** names the broken key in `fields`
(for example `{"tags": "unknown"}`).

#### `PATCH /wiki/{page}`

**Auth:** admin or manager.

Keys absent from the body keep their values; `tags` replaces the whole set,
`category: null` clears it. The slug does not change with the title.

`base_version` is required: send the `updated_at` you read. If somebody saved
the page since, nothing is written and the answer is **409** `conflict`; read
the page again and redo your change.

As in the web editor, a change does **not** save a version snapshot. Snapshots
are made only with the button on the page's Versions screen.

**Response 200:** the detail shape.

#### `DELETE /wiki/{page}`

**Auth:** admin. **Response 204.**

#### `GET /wiki/{page}/comments`

Comments of the page, oldest first, in the [comment shape](#55-comments), with
`limit` and `after`. Add one with `POST /comments`
(`entity: "knowledge_page"`, `entity_id`: the page's id); delete with
`DELETE /comments/{id}` (author or admin).

#### `GET /wiki-categories`

`{items: [{id, slug, name}]}`. Categories are managed in the web UI.

---

## 6. End-to-end recipes

### 6.1 Sync tasks from an external issue tracker into an Otack project

**Goal:** every new issue created in your external tracker becomes an Otack
task with the right tag.

Discover the target project and its "To Do" column:

```bash
# 1. Find the project
curl -sS -H "Authorization: Bearer $OTACK_API_TOKEN" \
  "$OTACK_API_URL/projects?limit=100" | jq '.items[] | select(.name == "Inbound issues")'
#   → grab .id, say 42

# 2. Find the right column
curl -sS -H "Authorization: Bearer $OTACK_API_TOKEN" \
  "$OTACK_API_URL/projects/42" | jq '.columns[] | select(.name == "To Do")'
#   → grab .id, say 101
```

For each new issue, create a task and attach a tag:

```bash
# 3. Create the task
TASK_JSON=$(curl -sS -X POST \
  -H "Authorization: Bearer $OTACK_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
        "title":       "[EX-1234] Login broken on Safari",
        "description": "Reported by Ada. Repro: …",
        "column_id":   101,
        "priority":    "high"
      }' \
  "$OTACK_API_URL/projects/42/tasks")

TASK_ID=$(echo "$TASK_JSON" | jq '.id')

# 4. Tag it
curl -sS -X POST \
  -H "Authorization: Bearer $OTACK_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"tag_id": 9}' \
  "$OTACK_API_URL/tasks/$TASK_ID/tags"
```

For deduplication, store the external issue id in a comment (or in the task
title prefix `[EX-1234]`) and use `GET /projects/42/tasks?search=EX-1234`
before creating.

### 6.2 Notify chat when a task moves to Done

**Goal:** poll the API and post to Slack/Telegram every time a task lands in
the Done column.

```python
import time, requests, os

URL   = os.environ["OTACK_API_URL"]
TOKEN = os.environ["OTACK_API_TOKEN"]
H     = {"Authorization": f"Bearer {TOKEN}"}

PROJECT_ID = 42
DONE_ID    = 103

cursor = load_cursor() or 0   # persist between runs

while True:
    r = requests.get(
        f"{URL}/projects/{PROJECT_ID}/tasks",
        params={"column_id": DONE_ID, "after": cursor, "limit": 100},
        headers=H,
        timeout=10,
    )
    if r.status_code == 429:
        time.sleep(int(r.headers.get("Retry-After", "30")))
        continue
    r.raise_for_status()
    body = r.json()
    for t in body["items"]:
        notify_slack(f"✅ Task done: {t['title']} (#{t['id']})")
        cursor = max(cursor, t["id"])
    save_cursor(cursor)

    time.sleep(60)
```

Rate-limit math: this poller is one request per minute (well under the
60/min/token budget). You can run ~50 such pollers on a single token before
hitting the cap.

`cursor` here only catches tasks whose id is monotonically increasing — i.e.
brand-new tasks landing in Done. To catch *moves* (existing tasks getting
moved into Done), drive off `updated_at` and the Activity Log instead. The
current API doesn't expose Activity Log directly in v1; check the
[design spec](superpowers/specs/2026-06-03-external-api-design.md) for the
phase-2 plan.

### 6.3 Upload a file attachment

```bash
curl -sS -X POST \
  -H "Authorization: Bearer $OTACK_API_TOKEN" \
  -F "entity=task" \
  -F "entity_id=501" \
  -F "file=@./design-mockup.png" \
  "$OTACK_API_URL/attachments"
```

Response:

```json
{
  "id": 12345,
  "entity_type": "task",
  "entity_id": 501,
  "filename": "uploads/2026/06/abc123.png",
  "path": "/uploads/2026/06/abc123.png",
  "original_name": "design-mockup.png",
  "mime": "image/png",
  "size": 218411,
  "is_image": true,
  "uploaded_by": 7,
  "created_at": "2026-06-03T14:00:00Z"
}
```

The file is now reachable at `https://your-otack-host.example.com/uploads/2026/06/abc123.png`
(prepend the instance origin to `path`).

Size & MIME limits live in the FileUploader service. Defaults:

- `UPLOAD_MAX_IMAGE` — 5 MB
- `UPLOAD_MAX_FILE` — 50 MB

Override per-instance via `.env`. See [`§5.7`](#57-attachments) for the
allowed MIME list.

---

## 7. Rate limiting

### 7.1 Algorithm

Sliding-window counter keyed on `api_tokens.id`:

- **60 requests per 60 seconds**.
- 61st request inside a window returns `429 rate_limited`.
- `Retry-After` header carries the seconds until the window resets.
- Counter is **per token**, not per user — independent integrations on
  independent tokens have independent budgets even when they belong to the
  same user.

### 7.2 Burst intuition

- 60 requests at second 0 → all succeed.
- 61st request at second 0.1 → `429`, `Retry-After: 60`.
- After 60 seconds the window rolls over; first request inside the new
  window resets the count to 1.

### 7.3 Backoff pseudocode

```python
def call(url, **kw):
    while True:
        r = http.request(url, **kw)
        if r.status_code != 429:
            return r
        sleep_s = int(r.headers.get("Retry-After", "30"))
        time.sleep(sleep_s)
```

A naive `time.sleep(Retry-After)` is fine — the limiter resets cleanly, no
jitter is necessary for a single-client poller. For many parallel workers on
the same token, add jitter (e.g. `sleep(retry + random.uniform(0, 5))`) so
they don't all hit the API at the same instant when the window rolls.

### 7.4 Sizing your token

If your integration needs > 60 req/min sustained:

- Split it into multiple service-account users with their own tokens (each
  gets its own 60/min budget), **or**
- Batch reads with `limit=100` to fetch more rows per request, **or**
- Cache reads client-side — `GET /projects` doesn't change every minute.

---

## 8. Security & best practices

### 8.1 Service accounts over personal accounts

A token is bearer-equivalent to the user's session. Issue tokens to *bots*,
not *people*:

- If a person leaves, their account gets disabled and their tokens die with
  it. Your integration breaks.
- If a service account is dedicated to one integration, you can revoke its
  token without disrupting other integrations.
- Membership scope on a service account is also easier to audit ("the
  CI bot only sees `projects/42` and `projects/43`").

### 8.2 No scopes in v1

V1 tokens are user-equivalent — they cannot be narrowed to "read-only" or
"only Project X". Mitigations:

- **Use service accounts** (above).
- **Limit project membership** of the service-account user.
- **Set `role='employee'`** on the service-account user unless you genuinely
  need manager powers (managers can create projects, promote tasks, view
  forms/polls; employees cannot).

Token scopes are on the v2 wishlist.

### 8.3 Rotate tokens on ownership changes

When a person leaves the team:

- Revoke all of their tokens at `/profile/tokens` (or admin's
  `/users/{id}` page).
- If those tokens powered integrations, reissue from a service account.

Rotate proactively (e.g. annually) on long-lived service-account tokens.

### 8.4 HTTPS only in production

The API does not enforce TLS — that's the front proxy's job — but you should:

- Run Otack behind HTTPS in any non-dev environment.
- Set HSTS at the proxy.
- Never use `curl -k` outside local dev.

### 8.5 Don't log tokens

Treat the entire `Authorization` header as a secret. In your client logger:

```python
# Bad
logger.info("request", headers=dict(r.headers))

# Good
safe_headers = {k: v for k, v in r.headers.items() if k.lower() != "authorization"}
logger.info("request", headers=safe_headers)
```

### 8.6 Audit trail

Every authenticated API call is recorded in the `activity_log` table with
`event = "api.<handler>.<action>"`. Admins can inspect the trail at
`/users/{id}` (per-user activity tab) or directly in the database. If a token
gets compromised, the trail is your forensic source.

Mutations made through the API also produce the same domain side effects
as the web UI, attributed to the token's user: Telegram notifications
(`comment.created`, `task.status_changed`, `task.assignee_changed`, …) and
the domain `activity_log` rows shown on project/task activity feeds. So a
write via a token appears twice in `activity_log` — once as
`api.<handler>.<action>`, once as the domain event.

---

## 9. Versioning & deprecation

### 9.1 Stability promises (v1)

- The URL prefix `/api/v1/` is stable.
- Response field types are stable.
- `error` codes are stable (machine-stable strings).
- Existing fields are never removed inside v1.

### 9.2 What can change inside v1 without notice

- **New endpoints** added under `/api/v1/`.
- **New optional fields** added to existing responses (clients must tolerate
  unknown keys).
- **New optional query parameters** added to existing endpoints.
- **`message` field wording** — translation tweaks, clarifications.

### 9.3 Replacements

If we ever need to replace a field with a differently-named one, we dual-emit
both fields for the rest of v1's life:

```json
{ "old_field": "x", "new_field": "x" }
```

The old field stays until v2.

### 9.4 v2

Breaking changes ship under `/api/v2/`. The OpenAPI spec for v2 will be
published before any v2 endpoint goes live. We will keep v1 running for a
documented sunset window (TBD, expected ≥ 6 months) so consumers have a
migration runway.

### 9.5 Behaviour changes in 1.11.0

Release 1.11.0 changes how these v1 calls behave. No field was removed.

- `POST /tasks/{id}/promote-to-project` moves the source task to the first done
  column of its project, and a repeated call returns the project created the
  first time. Before, the task stayed where it was and every call created
  another project.
- `POST /projects` creates the default board columns with the project.
- `PATCH /projects/{id}` and the create and update calls for tasks, columns and
  tags answer `422` to an unknown project status, a value longer than its limit
  or a `due_date` that is not a date. Before, such values were stored or failed
  with a database error. Removing the last owner of a project is also a `422`.
- `DELETE /columns/{id}` answers `409` for the last done or the last backlog
  column of a project, even with `force=true`.

---

## 10. Troubleshooting

| Symptom | Likely cause | Fix |
|---|---|---|
| `401` on first call | Token wrong, revoked, or expired | Re-issue via `/profile/tokens` |
| `401` after some time | Token expired | Check `expires_at` in `/profile/tokens` |
| `403` on routes that worked yesterday | User role demoted | Ask admin to restore role |
| `404` on a project you created | Admin removed you from membership | Ask admin to re-add you |
| `422` with `{"fields":{"X":"required"}}` | Missing required field `X` | Add it to the request body |
| `422 column_id does not belong to project` | Cross-project column id | Re-fetch `GET /projects/{id}` columns |
| `409 conflict` deleting a column | Column still has tasks | Pass `?force=true` or move the tasks first |
| `429` once a minute regularly | Polling above 60/min/token | Increase poll interval or split tokens |
| `Connection refused` | Wrong URL or instance down | `curl -I "$OTACK_API_URL"` |
| TLS errors | Self-signed dev cert | `curl -k` in dev only — never in prod |
| Empty `next_cursor` but more data exists | You may be reading a stale snapshot | Re-poll with the latest cursor |
| Comment `parent_id` rejected as invalid | Parent belongs to a different entity | Use a parent comment on the same task/project |

---

## 11. Reference

### 11.1 Machine-readable contract

- **OpenAPI**: [`docs/openapi.yaml`](openapi.yaml). Also served live (no auth)
  at `GET /api/v1/openapi.yaml` — useful when targeting a specific instance.

Load it into your tool of choice:

- **Postman**: *Import → File → openapi.yaml*. Set the collection variable
  `base_url` to your instance origin.
- **Insomnia**: *Create → Import From File → openapi.yaml*.
- **Swagger UI** locally: `npx @apidevtools/swagger-cli serve docs/openapi.yaml`
  or use the [redoc-cli](https://github.com/Redocly/redoc) variant.

### 11.2 Design notes

- [`docs/superpowers/specs/2026-06-03-external-api-design.md`](superpowers/specs/2026-06-03-external-api-design.md)
  — full design spec (token model, dispatch architecture, decisions log).

### 11.3 Companion docs

- [`docs/INTEGRATION-CHECKLIST.md`](INTEGRATION-CHECKLIST.md) — one-page
  checklist for integrators. Bring this to your code review.

### 11.4 MCP bridge

A native MCP (Model Context Protocol) server that re-exposes this REST API as
a curated set of typed tools is on the roadmap but **not built yet, and not
scheduled ahead of client-side work that has to come first** — see
[`docs/MCP.md`](MCP.md) for the intent, the tool list under consideration,
and the condition that gates building it. Until it lands, drive the API
directly via the patterns above.
