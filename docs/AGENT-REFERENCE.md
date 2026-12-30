# Core reference (on demand, paths from repository root)

## Decisions (see docs/PROJECT.md)
No consent checkbox this phase (opt-out link lives in modules); WhatsApp text only; backend and
frontend always `es_AR`; abandoned-cart AND pending/failed-order recovery are ONE module "Recovery".

## Commands
- `composer install`, then `composer check` (phpcs + phpstan level 8 with `phpstan-baseline.neon` + phpunit); `npm test` for
  the JS suite. `npm install` once adds the pinned esbuild that `bin/build-zip.sh` uses to minify JS. `git config
  core.hooksPath bin/hooks` turns on the pre-commit gate (phpcs on staged files + phpstan). CI: `.github/workflows/check.yml`.
  Never add to the baseline: fix new level-8 errors; shrink the baseline when touching a file it lists.
- `bin/build-zip.sh` — runtime-only `build/motored-core.zip` AND the paired theme's `build/flatsome.zip` (dev files
  stripped; `MOTORED_THEME_DIR` to point elsewhere, `MOTORED_SKIP_THEME=1` for the plugin only); `bin/i18n.sh` — regenerate `.pot`/`.po`/`.mo`

## Where to read
- `docs/ARCHITECTURE.md` layers, lifecycle, contexts, cache, queues
- `docs/PROJECT.md` decisions, roadmap, review log
- `docs/THEME-CONTRACT.md` the only plugin ↔ theme surface (tokens, markup, `Api`, JS, events)
- `docs/VERIFY.md` unverified assumptions · `docs/TESTING.md` · `docs/STAGING-CHECKLIST.md`
- `.claude/skills/`: `motored-core-overview`, `motored-add-module`, `motored-review`

## Agent workflow
Start the client in this repository. Codex invokes `$team` and reads roles from `.codex/agents/`.
OpenCode invokes `/team` and reads roles from `.opencode/agents/`. Both discover the shared skills in
`.agents/skills/` and use the active session model unless the client is configured to choose another.
Clients without skill discovery can read [the team skill](../.agents/skills/team/SKILL.md) and
the [role guide](AGENT-ROLES.md) directly.
Claude Code uses `/team` and the profiles and skills in `.claude/`.

## Modules
New/changed module: follow `motored-add-module`. Each module needs a `README.md`, a skill in `.claude/skills/`,
and a matching discovery entry under `.agents/skills/`. Admin menu, dashboard and toolbar changes belong to
`AdminExperience` (presentation only, never authorization); a module that wants a configurable menu entry uses its
`motored_admin_experience_menu_items` filter instead of removing menus itself. After any change run
`composer check`, then `motored-review` and log findings in `docs/PROJECT.md`.

## Graphify (structural map, optional, coexists with CodeGraph)
Pinned tool: PyPI `graphifyy==0.9.115` (repo `Graphify-Labs/graphify`, Apache-2.0), installed in the user venv
`~/.graphify-venv`, never inside this repo. Generated output lives in `graphify-out/` (git-ignored, `export-ignore`d,
excluded from release ZIPs); `.graphifyignore` (tracked) scopes what is mapped. CodeGraph (`.codegraph/`) stays the
first choice for symbol lookups; use Graphify for architecture questions and cross-module paths.
- Read `graphify-out/GRAPH_REPORT.md` for god nodes and communities before broad refactors.
- Query: `graphify explain "<Symbol>"`, `graphify path "<A>" "<B>"`, `graphify query "<question>"`
  (add `--graph graphify-out/graph.json` if run elsewhere). Treat results as hints; confirm in source.
- Refresh after code changes: `PYTHONUTF8=1 ~/.graphify-venv/Scripts/graphify update .` (local AST only, no LLM, no network).
- Do NOT run `graphify claude install` or `graphify hook install` (they edit CLAUDE.md/settings and git hooks), and do
  not run `/graphify` semantic extraction without owner approval (it sends file content to an LLM provider).
- Never commit `graphify-out/`; do not add it to the plugin/theme ZIP.
