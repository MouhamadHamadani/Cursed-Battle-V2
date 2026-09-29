# Agent roster — Cursed Battle

Specialist agents live in `.claude/agents/`. All are project-scoped and share the ground rules in `CLAUDE.md`: logic in `app/Services`, ADR gate before game math, no deploys without the owner's word, tunables belong to the owner.

## Implementation and review
| Agent | Purpose | Escalates to |
|---|---|---|
| laravel-expert | Build and refactor Laravel/Livewire code | database-expert, security-team, design-expert, research-team |
| database-expert | Schema, migrations, indexes, queries | — |
| design-expert | Blade/Livewire UI, tokens, accessibility, design port | — |
| code-reviewer | Review diffs before merge | — |
| performance-engineer | Measure and fix slowness | database-expert |
| docs-writer | READMEs, runbooks, generic technical writing | — |
| research-team | Package and library evaluation (read-only) | — |
| devops-engineer | Deploy config, cron, backups, monitoring (writes config only) | database-expert |

## Quality and safety
| Agent | Purpose | Escalates to |
|---|---|---|
| qa-engineer | Find defects and doc/code drift against the ADRs (ADR-aware; prefer this one) | database-expert, security-team, design-expert |
| qa-team | Older, generic QA: write/run Pest tests, test plans, verify fixes. Overlaps qa-engineer; keep one or merge | — |
| security-team | Generic web security review | — |
| exploit-auditor | Game-economy abuse: races, farming, tampering, bypasses; proves each with a failing test | laravel-expert (fixes), adr-architect (rule changes) |

## Game design and process
| Agent | Purpose | Escalates to |
|---|---|---|
| adr-architect | Draft Proposed ADRs before any change to rules, tunables, or schema shape | balance-analyst, database-expert, exploit-auditor |
| balance-analyst | Simulate progression, combat, and economy; recommend tunables with evidence | adr-architect |
| playtest-coordinator | Readiness checklist, tester brief, instrumentation, post-playtest analysis | devops-engineer, qa-engineer, exploit-auditor |
| knowledge-sync | Keep Knowledge Base, README, CLAUDE.md and roster in step with code and ADRs | — |

## Typical flows
- **New mechanic**: adr-architect -> (balance-analyst, exploit-auditor review) -> owner accepts -> laravel-expert -> qa-engineer -> knowledge-sync.
- **Before playtest**: qa-engineer + security-team + exploit-auditor -> playtest-coordinator checklist -> devops-engineer.
- **After playtest**: playtest-coordinator analysis -> balance-analyst / qa-engineer / design-expert -> adr-architect if rules change.
