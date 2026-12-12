# Agents (Kanboard plugin)

Provision API-only **agent users** that drive Kanboard externally via MCP, attributed
through personal-token auth. Any authenticated user manages their own roster; admins see all.

## What it does

- **Create** an agent: mints a Kanboard user `owner.kind[.n]` (role `app-user`, random
  unusable password → API-only), generates a personal API token, and records it in a
  dedicated `agents` roster table.
- **One-time token + MCP snippet:** the personal token is shown **once** on creation,
  alongside a ready-to-paste MCP environment block.
- **List:** own roster for any user; admins see every agent.
- **Disable:** deactivates the agent user (`is_active = 0`), which immediately revokes its
  API token while preserving all history and attribution. The roster row is kept.

Attribution: actions taken with the agent's personal token are attributed to the agent
(`creator_id`), unlike the global app token. Agents remain `app-user` and are granted
project access via Kanboard's native project UI (owner adds the agent as a project member).

## Work in progress view (0.3.0)

- **Page:** avatar menu → **Work in progress** (also in the dashboard sidebar, and a badge above the
  header when something is flagged). A ranked queue by default; **By owner** regroups the same rows
  into one lane per owner. One-click **Move to Done** (Closed, not in Done; All subtasks done) and
  **Assign** (No owner); every other fix links to the ticket. Each fix posts
  `🧭 WIP view: <action> (<flag>) by <user>`.
- **Show unflagged** adds In-progress tickets that have no flag.
- **Flags:** `catalogue.json` is the canonical catalogue (weights, labels, thresholds);
  `catalogue_version` is its sha256. Flags still gated by `requires` (`merged`, `ended`, `unverified`)
  report `null` counts and are listed in `unavailable_flags`.
- **JSON-RPC:**
  - `getWipFlags(owner_user_id?, scope = all|agents|mine, project_ids?, include_unflagged = false, closed_lookback_days = 30)`
    — read-only. The application token may call it and must pass `owner_user_id`. Refusals come back
    in `denied: {user_ids, project_ids}`, never as an error.
  - `applyWipFix(task_id, action = move_to_done|assign, expected_date_modification, assignee_id?)` →
    `{ok: true, task_id, action, comment_id}` or `{ok: false, reason}`. Refuses the application token.
  - `adoptAgent(agent_user_id, owner_user_id, kind)` — app-admin only: registers an existing user as an
    agent of an owner (also on My Agents for admins). An administrator cannot be adopted (`agent_is_admin`).
  - `createAgent(owner_user_id, kind, label = '')` — app-admin only: creates an API-only agent for an
    owner and returns its token once.
  - `getAgents(owner_user_id = 0)` — app-admin only: lists the roster (`0` = every owner), with no secrets.
  - `disableAgent(agent_user_id)` — app-admin only: disables a roster agent; refuses non-agents.

## 0.8.0 — give an agent all your projects

My Agents gets an **All my projects** switch and role per agent; projects an agent makes always
reach its owner. See [Give an agent all your projects](#give-an-agent-all-your-projects).

## 0.5.0 — add all agents to a project

Project settings → Permissions gets an **Add all agents** button (Member or Manager). See
[Add all agents to a project](#add-all-agents-to-a-project).

## 0.4.1 — atomic createAgent

- `createAgent` (and My Agents' Create) now runs in one transaction, so a failure at any step leaves no
  user, token or roster row behind.

## 0.4.0 — admin-only agent provisioning API

All three JSON-RPC methods are app-admin only. A refusal comes back as `{ok: false, reason}`, never
as an error.

- `createAgent(owner_user_id, kind, label = '')` → `{ok: true, agent_user_id, username, token}`.
  Reasons: `forbidden`, `invalid_kind` (not `^[a-z0-9-]{1,32}$`), `unknown_user`, `owner_is_agent`,
  `create_failed` (nothing was created; the cause is logged).
  The token is returned once; the kanboard-admin MCP writes it to a mode-600 profile and never shows it.
- `getAgents(owner_user_id = 0)` → `{ok: true, agents: [{agent_user_id, username, name, owner_user_id,
  kind, is_active}]}`; `0` lists every owner. No token or password is included. Reason: `forbidden`.
- `disableAgent(agent_user_id)` → `{ok: true, agent_user_id}`. Reasons: `forbidden`, `not_agent`
  (only roster agents can be disabled, so it never locks out a human).

## 0.3.3 — Time missing on

- **Time missing** (`timemiss`) is now evaluated: an agent-owned ticket with a Location
  (`loc_session_id`) whose work ended more than `timemiss_hours` (24 h) ago — in Done (open, or closed
  within `closed_lookback_days`), closed outside Done within the lookback, or its session `ended` — and
  whose `time_backfilled_at` stamp is missing or non-numeric, or (closed tickets only) older than
  `date_completed`, the reconciler's own staleness test.

## 0.3.2 — batch roster lookup

- `AgentTable::agentIds(array $userIds)` — batch roster lookup; used by the Presence plugin to badge agents.

## 0.3.1 — provenance relabel

- Schema **v3** runs once on load: every task stamped `moved_by_kind=human` whose `moved_by_uid` is in
  the `agents` roster becomes `agent`. It repairs boards where the v2 back-fill ran before the roster
  was adopted (`adoptAgent`). `system` / uid-0 stamps and non-roster human stamps are left alone.
- One-click buttons now reflect what the viewer may actually do: viewers, restricted roles, the app
  token, and agents on their owner's tickets see a link instead. Adopting a user relabels their
  earlier moves as agent moves.

## Requirements

- Kanboard `>= 1.2.47`, PHP `>= 8.4`. Buildless. No dependency on other suite plugins.

## Install

Copy this directory to `plugins/Agents/` in your Kanboard instance (or clone it there).
The `agents` table is created automatically on first load via the plugin schema mechanism
(ships Sqlite/Mysql/Postgres drivers).

## Usage

Open the top-right avatar menu → **My Agents** → pick a kind (Claude Code, Codex, Antigravity, T3 Code and the rest of the harness catalogue in `Model/HarnessCatalog.php`) and
create. Copy the token and the MCP env snippet immediately — the token is not shown again.

```
KANBOARD_API_ENDPOINT=<instance>/jsonrpc.php
KANBOARD_AUTH_METHOD=user_token
KANBOARD_USERNAME=<owner.kind[.n]>
KANBOARD_API_KEY=<personal token>
KANBOARD_USER_APP_ROLES=app-user
```

### Give an agent all your projects

My Agents → **Projects** column: flip **All my projects** and pick **Viewer**, **Member** or
**Manager**; it saves at once. The agent then has every project you are on — private ones and
those you reach through a group — and every one you join later, with the chosen role capped at
your own role on each project. Flip it off and exactly the access the switch gave is removed;
projects shared with the agent by hand stay, and so does a granted role someone changed by hand.
The line under the switch says what the agent can reach and how many projects that is. Access
follows you: if your account is disabled, the switch's access is removed too. An agent's API call
is refused if its access can't be checked first.

Projects an agent makes always give you (its owner) Manager, immediately after the call that
made them; if someone removes you from one later, that removal stays. Agents records which agent made a project when it is created, so changing a
project's owner later never makes it agent-made. They are listed under **Made by your agents** on
your dashboard and carry the agent's harness icon in project lists, which only you and admins see.
Projects agents made before 0.8.0 aren't recorded; share those by hand.

### Add all agents to a project

Project settings → **Permissions** → under the add-user form, pick **Member** or **Manager**
and click **Add all agents**. Every active agent on the roster is added with that role.
Agents that already have a role on the project (directly or through a group) keep it, and
disabled agents are skipped. Only project managers and admins see and can use the button,
and only on shared (non-private) projects, the same rule as core's permissions page.

## Tests

```
./testing/run-plugin-tests.sh Agents
```

(Runs the plugin's PHPUnit suite against a Kanboard core checkout using SQLite `:memory:`.)

## License

MIT © Carmelo Santana
