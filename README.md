# Agents (Kanboard plugin)

Provision API-only **agent users** that work in Kanboard through JSON-RPC or MCP.
Each user manages their own roster. Administrators see all agents.

## What it does

- **Create** an agent: mints a Kanboard user `owner.kind[.n]` (role `app-user`, random
  unusable password → API-only), generates a personal API token, and records it in a
  dedicated `agents` roster table.
- **Personal API token** for JSON-RPC, shown **once** when the agent is created.
- **Named MCP tokens** for individual clients. With McpServer installed, eligible owners and administrators
  can create, rotate and revoke them from [My Agents](#manage-mcp-tokens).
- **List:** own roster for any user; admins see every agent.
- **Disable** deactivates the agent user (`is_active = 0`) while preserving its history,
  attribution and roster row. Revoke individual MCP tokens separately.

Actions taken with the agent's own credentials are attributed to the agent
(`creator_id`). Newly created agents are `app-user` and are granted
project access via Kanboard's native project UI (owner adds the agent as a project member).

## MCP tools

With **McpServer 0.7.0 or later**, MCP clients get these tools. Install McpServer 0.7.0
before Agents 0.12.0: earlier versions refuse the whole tool list.

| Tool | What it does | Who may call it |
| --- | --- | --- |
| `agent_roster` | `list`: your agents, newest first, with harness, state and project counts | Any signed-in account, read-only tokens included. An agent sees only itself, unless its owner allowed that credential to create agents |
| `agent_create` | `create`: one new agent on the owner's roster | Only a credential the human owner allowed, see below |
| `agent_disable` | `disable`: switch off one agent. `confirm` must repeat the username | Only the human owner, with their own read-write token |
| `wip_fix` | `move_to_done` and `assign`: the one-click fixes from [Work in progress](#work-in-progress-view-030) | Whoever may apply the same fix on that page |

Tokens, project access, the creation permission and adoption stay in **My Agents**. No tool
returns a credential, and each tool that a credential cannot use is left out of its tool list.

Disabling cannot be undone by the owner. Only an administrator can enable the account again, and
the agent's private projects stay closed. Its MCP tokens are refused while it is disabled but are
not revoked, so revoke them first if the account may be enabled later.

### Let one client create agents

Existing credentials start with agent creation off. The permission is specific to one
read-write token per agent. Only its human roster owner can turn it on.

1. Connect directly to `/mcp`. Call `whoami` and match `credential.id` to the
   number in **My Agents → MCP tokens** for that account. Use separate
   credentials for each device.
2. On the chosen row, click **Allow agent creation**. Refresh the connection.
   If the token page is unavailable for an older agent, an administrator must
   first grant you token management for it.
3. Call `agent_create` with `{"action":"create","kind":"pi","label":"QA"}`.
   Each successful call creates a distinct account. If a result is lost, check
   `agent_roster` before retrying: the newest agent comes first.
4. The result contains the new username, its user ID and the My Agents link. The new agent
   belongs to the human owner, starts as an app user and has no project grants, personal
   API token, MCP credentials or permission to provision others. Use **My Agents**
   to issue credentials and share projects separately.

`agent_create` refuses once the owner has 50 active agents. My Agents has no limit.

**Stop agent creation** removes permission without disconnecting that client.
Selecting another token replaces the grant. Rotation requires a new grant.
Withdrawal of owner access clears it. Revoked and expired credentials cannot
use the tool. The read-only, core and admin catalogs exclude it.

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
    `{ok: true, task_id, action, comment_id}` or `{ok: false, reason}`. Refuses the application token. If an
    automatic action of the project gives the ticket to somebody else or moves it on, the fix stops there.
  - `adoptAgent(agent_user_id, owner_user_id, kind)` — app-admin only: registers an existing user as an
    agent of an owner (also on My Agents for admins). An administrator cannot be adopted (`agent_is_admin`).
  - `createAgent(owner_user_id, kind, label = '')` — app-admin only: creates an API-only agent for an
    owner and returns its personal JSON-RPC token once.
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
  The personal API token is returned once for JSON-RPC. Named MCP tokens are managed through the web UI.
- `getAgents(owner_user_id = 0)` → `{ok: true, agents: [{agent_user_id, username, name, owner_user_id,
  kind, is_active}]}`; `0` lists every owner. No token or password is included. Reason: `forbidden`.
- `disableAgent(agent_user_id)` → `{ok: true, agent_user_id}`. Reasons: `forbidden`, `not_agent`
  (only roster agents can be disabled, so it never locks out a human), `disable_failed`.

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

Open the avatar menu → **My Agents**, pick a kind and choose **Create agent**.
For JSON-RPC, save the username and personal API token shown once on this page.
Use them with the displayed `/jsonrpc.php` endpoint.

### Connect a computer with one key

With McpServer 0.9.0 or later, open **Profile → Machines** (linked from My Agents), name the computer and tick the
agents that work on it. They share one key there and each keeps its own name. See
[Connect a computer and its agents](https://github.com/carmelosantana/kanboard-mcp-server#connect-a-computer-and-its-agents).
Only agents whose MCP tokens you may manage are listed. Machine keys cannot create agents: that permission stays with
one named MCP token.

### Manage MCP tokens

With **McpServer 0.5.0 or later** enabled, open **My Agents → MCP tokens** on an active
agent’s row. The agent is already selected. McpServer stores and validates the tokens.
Agents works standalone without these controls.

Owners can manage new standard agents they provision. For an existing, adopted or
manager account, an administrator opens that agent’s **MCP tokens → Owner token management**,
checks the owner and the agent’s permissions, then selects **Allow owner to manage tokens**.
This gives the owner access to everything the agent can do, even on projects they do
not share. Approval applies only to that owner and application role. Administrator
accounts are never eligible. Removing owner access prevents future management.
Revoke issued tokens separately to disconnect existing clients.

McpServer 0.6.0 also lists approved agents under **Profile → MCP tokens → Account**.
The token name is a client label. The account selection determines who acts.

1. Give the client a name and choose a scope and expiry. The defaults are **Read-only**
   and **30 days**. Choose **Read-write** for Packet and edits. The agent's project
   permissions still apply.
2. Choose **Create token** and save the credential immediately. In the client, use the
   displayed server URL and **Copy username and token** for the bearer value
   (`agent_username:<MCP token>`).
3. Ask the client to call `whoami` and check the returned username. **Back to agent tokens**
   shows each token's name, prefix, scope, creation, expiry and last use.

To refresh a credential, choose **Rotate** on its row. Review the prefilled name and
scope, choose a new expiry and select **Create replacement**. Update the client and
verify `whoami` before revoking the old token. The original remains valid until it
expires or is revoked. Compare the prefixes if the names match.

To disconnect a client, choose **Revoke**, check the agent and token prefix, then confirm
with **Revoke token**. Other clients keep working. McpServer allows 25 tokens per
account, so leave a slot for rotation or remove an unused token first.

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

Runs the plugin's PHPUnit suite against a Kanboard core checkout using SQLite `:memory:`.
The token integration tests use McpServer's real token store when the plugin is available
alongside Agents. Standalone runs skip those tests and check that the controls stay hidden.

## License

MIT © Carmelo Santana
