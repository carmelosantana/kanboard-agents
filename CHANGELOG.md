# Changelog

## 0.8.0 — 2026-12-12

- My Agents: a **Projects** column per agent with an **All my projects** switch and a Viewer / Member / Manager dropdown. On, the agent gets every project you are on (private ones and group ones too) and every new one, never with a role above your own there; off, it keeps only projects shared with it by hand or that it made. Each row says in one line what the agent can reach and how many projects that is. Changes save as soon as you flip or pick.
- Shares made by hand are never touched by the switch, and a granted role changed by hand stops being managed by it (schema v4: `agents.all_projects`, `agents.all_projects_role`, table `agent_project_grants`).
- Projects an agent makes give its owner Manager right after the API call that made them, private ones included.
- Dashboard: a **Made by your agents** section lists those projects with the agent's harness icon, and project lists mark agent-made projects with the same icon.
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
