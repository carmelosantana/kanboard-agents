# Changelog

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
