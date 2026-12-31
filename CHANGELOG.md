# Changelog

## 0.13.1 — 2026-12-31

- Pages load faster. The flagged-work badge is counted once a minute for each person instead of on every page. The Work in progress page always shows, and updates, the current number.
- The copy buttons for a session appear only when its id is a plain one: letters, digits, dots, dashes and underscores.
- A new agent's API token stays out of Kanboard's debug log.
- Assigning a ticket or moving it to Done from the Work in progress page follows every restriction of a custom project role.
- A one-click fix stops when an automatic action of the project takes the ticket elsewhere or gives it to somebody else.

## 0.13.0 — 2026-12-27

**Install McpServer 0.9.0 first** to use machine keys. Agents still works without it, and MCP tokens are unchanged.

- Tells McpServer which agents one computer's key may act as: active agents that the key's owner owns and may manage. Never a person, an administrator or someone else's agent.
- My Agents links to **Profile → Machines**, where one key serves all the agents you tick on a computer.
- Revoking the credential that may create agents now says so first, because the permission goes with it.

## 0.12.0 — 2026-12-19

**Install McpServer 0.7.0 first.** Earlier versions refuse this release's tool list as a whole, so `agent_create` would disappear until McpServer is updated. Agents still works without McpServer, and existing creation grants carry over.

- New MCP tool `agent_roster` lists your own agents with their state and project counts. Read-only tokens can use it. An agent sees only itself unless its owner allowed that credential to create agents.
- New MCP tool `agent_disable` disables one agent. It needs the human owner's own credential and a repeated username. Agents can never call it.
- New MCP tool `wip_fix` applies the one-click fixes of the Work in progress page, with the same checks and comment.
- `agent_create` now also returns the My Agents link, lists the accepted harnesses in its schema, and refuses once the owner has 50 active agents. My Agents has no such limit.
- **Allow agent creation** now appears only with McpServer 0.7.0 or later.
- Fixed: an administrator's disable link could switch off a person's account. Only roster agents can be disabled or given project access from My Agents.
- Fixed: an agent signed in to the web could create agents of its own. An agent can no longer own agents.
- Fixed: My Agents and `disableAgent` reported success when disabling failed. The API now returns `disable_failed`.
- Replaying an upgrade skips existing columns and leaves newer task activity unchanged.

## 0.11.0 — 2026-12-18

- Owners can allow one named read-write credential per agent to use `agent_create` with McpServer 0.6.1. Schema 6 leaves all clients opted out. New accounts start without tokens or project grants.

## 0.10.0 — 2026-12-17

- Manage MCP tokens as the owner of a newly provisioned standard agent. Administrators can grant or withdraw management for a specific owner and agent role. Schema 5 leaves existing and adopted accounts awaiting approval. Existing tokens remain valid.

## 0.9.0 — 2026-12-17

- With McpServer 0.5.0 or later, administrators can manage named MCP tokens on each active agent's row in **My Agents**. The list shows token prefixes, scopes, expiry and last use.
- **Rotate** creates a replacement while the original keeps working. Verify the replacement with `whoami`, then confirm revocation of the old token.
- The agent creation page labels the one-time personal API token for JSON-RPC and links administrators to the agent's MCP tokens when available.

## 0.8.0 — 2026-12-12

- My Agents: a **Projects** column per agent with an **All my projects** switch and a Viewer / Member / Manager dropdown. On, the agent gets every project you are on (private ones and group ones too) and every new one, never with a role above your own there; off, it keeps only projects shared with it by hand or that it made. Each row says in one line what the agent can reach and how many projects that is. Changes save as soon as you flip or pick.
- Shares made by hand are never touched by the switch, and a granted role changed by hand stops being managed by it (schema v4: `agents.all_projects`, `agents.all_projects_role`, tables `agent_project_grants` and `agent_made_projects`, both cleared with their project or user).
- Projects an agent makes give its owner Manager right after the API call that made them, private ones included. Which agent made a project is recorded once, at creation, so changing a project's owner later doesn't make it agent-made, and the owner is added once, so removing them later sticks.
- Access follows the owner: if the owner is disabled, the switch's grants are removed and their agents' new projects stop reaching them. An agent is synced on every API call, web request, sign-in (remember-me included) and user-token RSS/iCal request, and that request is refused when its access can't be checked; each sync is all-or-nothing.
- Dashboard: a **Made by your agents** section lists those projects with the agent's harness icon, and project lists mark agent-made projects with the same icon (seen by the agent's owner and admins only).
- Kept in step by the JSON-RPC API (after authentication, and again after the call) and by the owner's web requests (at most once a minute; opening My Agents syncs at once).

## 0.7.1 — 2026-12-11

- With Harbor's app shell, the flagged-work badge sits in the header as a flag button with the count in a corner pill.
- My Agents shows the owner's name instead of a user id, and its forms and tables fit phones.
- Work in progress uses its own icon in menus and the app launcher.
- Removed a PHP 8.5 deprecation (`curl_close`).

## 0.7.0 — 2026-12-11

- My Agents: the Kind dropdown (Create and Adopt) offers 23 coding-agent harnesses grouped Coding agents / Other / Legacy, A to Z, Claude Code preselected; Adopt is a dropdown instead of free text, with an "In use" group for custom kinds already on the roster.
- Renamed products show as their successor (`cursor` → Grok Build, `windsurf` → Devin); existing `claude`/`codex`/`ollama` rows are unchanged.
- The Kind column shows each vendor's favicon, linked to its site, falling back to a monogram in the harness colour. Favicons come only from catalogued HTTPS URLs, without following redirects, capped at 256 KB while downloading, cached 30 days and served under a sandbox CSP.
- Disable is a red button that opens a confirmation warning the action is not reversible from My Agents.
## 0.6.0 — 2026-11-30

- Recommend Harbor 2.3.0 for suite theming.
- Guard the sitewide WIP badge stylesheet with a 512-byte limit and a badge-only selector allowlist.
