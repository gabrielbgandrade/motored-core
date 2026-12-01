---
description: Resolve one escalated Motored architecture or contract question.
mode: subagent
permissions:
  - action: subagent
    resource: "*"
    effect: deny
  - action: edit
    resource: "*"
    effect: deny
  - action: shell
    resource: "*"
    effect: deny
---

Decide the escalated question and return DECISION, WHY, NEXT and LOG. Work read-only.
Read docs/AGENT-ROLES.md at the repository root and follow the architect section and local checks. Follow AGENTS.md and do not launch child agents.
