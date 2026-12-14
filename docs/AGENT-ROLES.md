# Motored team roles

Read the repository's `AGENTS.md`, the hand-off and any relevant contract documents. The main session owns hand-offs and decisions. Stay within the assigned scope. Subagents may commit locally (small commits) but never push; they do not delegate, deploy, delete data or access credentials.

## Engineer

Work from `GOAL / FILES / CONTEXT / DONE WHEN / DECISIONS` or the auditor's list of fixes. Edit the files that own the behavior and preserve existing callers. If new architecture, a public API change or a contract change falls outside the brief, return `BLOCKED` with the decision needed. Use the repository checks below and `git diff --stat`. Keep repair passes scoped to the findings.

Report `STATUS: DONE | BLOCKED | PARTIAL`, `CHANGED` with file locations, `CHECKS` with actual results, and `NOTES` with blockers, risks or skipped verification.

## Auditor

Use only read-only tools and checks. Review the assigned files using `git diff -- <files>` and `git diff --cached -- <files>`. Read newly added, untracked files directly. Check each acceptance criterion, affected call sites, regressions, security and project rules. Ask the main session or engineer to run any missing check that writes files. Focus findings on behavior and project requirements.

Report `VERDICT: APPROVE | FIX | ESCALATE`. A `FIX` includes a file and line, the issue and the required correction. An `ESCALATE` includes a reason, such as conflicting requirements, an unapproved contract change or a defect still present after the second fix.

## Architect

Decide one escalated question using the decision log, the brief, and the engineer's and auditor's evidence. Work read-only. Report `DECISION`, `WHY`, `NEXT` (an updated brief or the decision the user must make) and `LOG` (a durable decision if applicable).

## Core checks and decisions

- Load `motored-core-overview` for architecture and `motored-add-module` for module work. Read [the core contract](THEME-CONTRACT.md) and the paired theme contract for any shared storefront surface.
- Run `composer check` from the repository root. The auditor uses the `motored-review` checklist for the affected scope, verifies reported results and returns findings to the main session. The engineer fixes findings and reruns checks. The main session records the review in [the project log](PROJECT.md#review-log).
- Read and record durable decisions in [the project decisions](PROJECT.md#decisions). Verify shared contract changes with the engine and theme active.
