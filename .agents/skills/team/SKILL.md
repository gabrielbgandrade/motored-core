---
name: team
description: Coordinate multi-step Motored implementation through engineer, auditor and architect. Use for multi-step implementation or when the user invokes the team workflow.
---

# Motored team

The main session plans the task, routes hand-offs, resolves escalations and reports the outcome. The engineer builds, the auditor reviews and the architect advises on escalations. Read the local [role instructions](../../../docs/AGENT-ROLES.md) for the decision log, checks and report formats.

## Triage and brief

- Handle read-only questions and one-line fixes in the main session. Use the team for multi-step implementation, or when explicitly requested.
- Read the local decision log before planning. If the task touches the plugin/theme contract, read the applicable sections of both contract documents and brief the agents on the approved scope.
- Assign each engineer a disjoint set of files. Parallelize independent tasks and group related edits into one brief.
- Send `GOAL`, `FILES`, factual `CONTEXT`, verifiable `DONE WHEN`, and any settled `DECISIONS`. Ask for `STATUS / CHANGED / CHECKS / NOTES`.

## Build and review

1. Send the brief to `engineer`. Resolve blockers or escalate them before review.
2. Send the `auditor` the criteria, changed files, check results, and the current round. Review technical configuration as well as code. Skip the team audit for prose-only or comment-only changes and follow any project review requirement in `AGENTS.md`.
3. On `APPROVE`, close the task. On `FIX`, send the findings back to the same engineer, then ask the same auditor to verify the fix when the host supports resuming agents. Allow up to two fix rounds. Escalate recurring findings after the second fix or any `ESCALATE` verdict.
4. The main session decides escalations. Use `architect` when a separate architectural decision is needed. If a new engineering brief is warranted, restart the fix count once. Escalate to the user when the decision requires their authorization or remains unresolved.

The main session routes all delegation. Agents may not commit, push, deploy, delete data or access credentials. Follow the host's tool permissions. If named subagents or delegation are unavailable, apply the role checks inline and report that the review was a self-review.

## Close

Run the local checks required by `AGENTS.md`, record durable decisions in the local log, and report changes, results and any verification still pending.
