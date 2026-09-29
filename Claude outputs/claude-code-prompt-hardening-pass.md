# Claude Code prompt — Cursed Battle: hardening pass before playtest

Paste everything below the line into Claude Code, run from the repo root (`Cursed Battle/v2`).
Suggested flow: `/make-plan` on this prompt, review the plan, then `/do`.

---

You are working on Cursed Battle V2, a solo Laravel 12 + Livewire 3 + Alpine + MySQL text-based PBBG. Read `CLAUDE.md`, all of `.claude/adr/` (ADR-001 with its 2026-09-01 and 2026-09-04 addenda, ADR-002, ADR-003), `README.md`, `docs/DEPLOY.md` and `.claude/plans/` first. They encode decisions already made. Do not relitigate them, do not propose stack changes.

## Goal

The MVP is feature-complete and has never been played by anyone but the owner. Close the known weaknesses so a small private playtest is safe and informative. This is a hardening and decision-preparation pass, not a feature pass.

## Hard rules

1. **ADR gate.** Any change to a game rule, a tunable value, or the shape of the schema needs an ADR that the owner has accepted. You may write ADRs with status **Proposed** and then stop at that item. You never mark an ADR Accepted, never edit an accepted ADR's decision text (dated addenda only), and never change a tunable constant in `app/Services` or `ItemFactory`.
2. **No deploy.** Do not run anything against a server, DNS, or a remote host. `docs/DEPLOY.md` stays documentation. The standing no-deploy constraint holds.
3. **Scope.** Do not build quests, tournaments, clans, live combat, classes, localization or MENA theming, monetization, faction switching, the nation-vs-nation event, faction display names, or the win-streak multiplier. If a step seems to need one of these, flag it and stop that step.
4. **Architecture.** Game logic stays in `app/Services/`. Livewire components call services and render. RNG stays constructor-injected. Multi-writes stay atomic. Fixes are minimal and in the service layer.
5. **Tests.** Every bug fix starts as a failing Pest test in the existing idiom (seeded `Mt19937`, forced stats, `travel()`, existing factories). Full suite green before each commit.
6. **Git hygiene.** The working tree already has uncommitted edits from earlier sessions (ADR-003 wording, `qa-engineer.md`, two plan notes, `README.md`, `CLAUDE.md`). Run `git status` and `git diff` first, show me a summary, and commit those as one `docs:` commit before starting Phase 1. If `.git/index.lock` blocks you, confirm no git process is running before removing it. Then one commit per phase, no push, no merges of the design branches.
7. **Verify, do not assume.** Laravel 12 and Livewire 3 are recent enough that training data may be stale. Do a light Documentation Discovery against the installed versions and official docs before writing anything version-specific (GitHub Actions setup, throttling, Pest features).

## Known facts you must not get wrong

- Combat gold is **minted**, not stolen (ADR-001 addendum 2026-09-04): winner gets `GOLD_REWARD_BASE` 20 + loser.level × `GOLD_REWARD_PER_LEVEL` 5, halved past `FARM_GAP` 5. The loser's gold is never touched. Gold is deliberately not conserved across a fight; do not report the mint as a bug. The real defect would be a fight that changes the loser's gold, or a reward outside the formula.
- Intended mechanics, not bugs: Work/Train stay open while hospitalized; busy blocks attacking, Market and new sessions but not being attacked; a round-cap loss can leave HP high; hospital and sessions resolve lazily by timestamp; regen is scheduler-only.
- Opponents come only from other characters via `OpponentService` (first reveal free, re-rolls 10/20/40 gold, counter reset when a fight commits).
- `.claude/agents/qa-engineer.md` is the ADR-aware QA agent. `qa-team.md` overlaps it.

## Phase 0 — Baseline

1. Run the full suite and record the real test count and result. The README's old figure of 133 is stale; the source has 200+ cases. Record PHP, Laravel, Livewire versions.
2. Install the five new agents from the project docs into `.claude/agents/`: `adr-architect`, `balance-analyst`, `exploit-auditor`, `playtest-coordinator`, `knowledge-sync`, plus the roster `README.md`. If they are already present, skip. Decide whether `qa-team.md` should be merged into `qa-engineer.md` or removed, and show me the proposal; do not delete it without my approval.
3. Confirm `CLAUDE.md` and `README.md` match the code (minted reward, four stats, four slots, faction, opponent search). Fix drift only in docs.

**Verify:** the suite result is pasted, the working tree is clean after the docs commit.

## Phase 1 — Close test debt

Write only genuine gaps. First check which already exist, since the suite grew.

1. A dodge event fires inside a real `resolve()` fight (seeded).
2. `FARM_GAP` halving fires in a real fight for both XP and the gold reward.
3. Attacker wins by the 10-round tiebreak, and the loser is still hospitalized with consequences applied.
4. Exact-boundary Work and Market levels and exact-cost purchases.
5. Equip-swap when a character owns two items in the same slot.
6. Loser's gold is unchanged by combat, win or lose (regression guard for the mint).
7. Miss-before-dodge ordering and the zero-chance RNG short-circuit are asserted in a full fight.

**Verify:** suite green; list each new test by file and name; no service code changed in this phase.

## Phase 2 — Exploit audit (use the `exploit-auditor` agent)

Hunt for ways to gain gold, XP, stats or safety the design does not intend. Prove each finding with a failing Pest test. Cover at least:

1. **Alt-account farming with minted gold.** A same-level pair of accounts trading wins: how much gold and XP per hour, what the loser side actually pays (HP, hospital time), and whether `FARM_GAP` stops it (it only fires when the winner is more than 5 levels above).
2. **Re-roll fishing.** Cost of finding a weak target versus the reward, given the counter resets after each fight.
3. **Race conditions.** Parallel `buy`, `equip`, `search`, `attack`, session start and resolve. Every gold or energy mutation must be a conditional UPDATE with an affected-count check or sit under `lockForUpdate` in a transaction.
4. **Client-controlled input.** Every public Livewire method argument and every public property. Item ids (faction and level re-checks), stat names (column-injection whitelist), opponent id (must be the revealed one).
5. **State bypasses.** Acting while busy or hospitalized through any path, including a stale in-memory model after a resolve, and a mark that becomes hospitalized between reveal and swing.
6. **Information leaks** through Livewire payloads or combat logs.

Fix only what is a pure defect (a bug that contradicts an accepted ADR) and only with a failing-then-passing test. Anything that would change a rule or a number (for example capping repeated fights against the same opponent, a level-range restriction, a reward change) is **not** fixed here: record it and carry it into Phase 5.

**Verify:** a findings report at `docs/audits/exploit-audit-YYYY-MM-DD.md` with severity, exact player action sequence, test name, fix or "needs ADR", and a go/no-go for opening a playtest.

## Phase 3 — Security and production readiness

1. Use the `security-team` agent for a Laravel review: authorization on every Livewire action, mass assignment (`$fillable`), registration abuse (email verification, invite-only option), the existing `game` throttle group and login throttle, session and cookie settings, `APP_DEBUG`, security headers, `composer audit` and `npm audit` with reachability notes.
2. Add CI: a GitHub Actions workflow that runs Pint and the Pest suite against MySQL (same major version as production, not SQLite) on push and pull request. Verify the current action versions and Laravel 12 requirements from documentation before writing it. Add a status note to the README only if the workflow actually exists and passes locally where possible.
3. Extend `docs/DEPLOY.md` (documentation only) with: backup and restore procedure for MySQL including a restore test step, log retention, error tracking option, a health check, `queue:restart` note, and the regen cron verification step. Do not run any of it.
4. Confirm the regen scheduler dependency is called out prominently and that `scripts/win-scheduler.vbs` is described accurately as a dev-only Windows helper.

**Verify:** report at `docs/audits/security-review-YYYY-MM-DD.md` with severity counts and a go/no-go; the CI workflow file; DEPLOY.md diff.

## Phase 4 — Balance simulation (use the `balance-analyst` agent)

Read-only with respect to game code. Put simulation code under `tests/Simulation/` (excluded from the normal suite) or a throwaway artisan command, on the test database, with fixed seeds. Call the real services; do not reimplement the math.

Measure and report medians with p10/p90 and trial counts:

1. Time-to-level for Work-only, Train-heavy and PvP-heavy players (levels 5, 10, 20, 42, 50), using the real regen rate and timed session durations.
2. Combat win rate by stat gap and level gap; share of KO versus round-cap outcomes; the combined effect of miss and dodge (ADR-003 flagged `MISS_CAP` 40 and the 85% stacked worst case as the likeliest number to be wrong).
3. Gold flow: minted combat reward and Work payouts versus sinks (market prices, re-rolls). Report gold created per player-hour under the best safe loop.
4. Marginal value per gold and per energy of each stat and each slot; flag dominated choices.
5. The alt-pair farming loop from Phase 2, quantified.

Recommend tunable changes with evidence, each marked *tunable-only* or *needs ADR*. Do not apply any.

**Verify:** report at `docs/balance/balance-report-YYYY-MM-DD.md` with seeds and the exact command to reproduce.

## Phase 5 — Decision ADRs (use the `adr-architect` agent) — STOP AT APPROVAL

Write ADR drafts with status **Proposed**, in the house format (Context, Forces, forks with a recommended answer each, Decision, alternatives table, consequences, tunables, action items). Recommended default for each fork, with the cost of the alternative. Numbers proposed only if Phase 4 supports them.

1. **ADR-004: population and opponent pool.** With few players Battle stalls ("There is no one else to face"). Options: NPC opponents (how generated, scaled to whom, rewards, do they mint gold and XP), minimum-population gating for the playtest, or both. Must specify effects on the minted-gold economy and on determinism of seeded tests.
2. **ADR-005: farming and reward controls.** Based on Phases 2 and 4: options such as repeat-opponent decay, level-range limits, reward caps, re-roll pricing, and how the deferred win-streak multiplier interacts. Recommend the smallest change that closes the measured loop.

Do not implement either. Stop after writing them and present the forks I must answer.

**Verify:** two files in `.claude/adr/`, status Proposed, plus a short list of the exact questions for me.

## Phase 6 — Design branches and loose ends

1. List `design/home-phase10`, `design/home-visual-pass` and `feat/propagate-home-vocabulary`: how far each is from `main`, whether their changes are already on `main`, and any conflicts. Report only. Do not merge or delete.
2. Verify the design pass on `main` covers Home, Work, Train, Market, Hospital and Battle, and note any page still on the old styling (auth pages, faction select, profile). Report only.

**Verify:** a short table in the final report.

## Phase 7 — Sync and report (use the `knowledge-sync` agent)

1. Update `README.md` (test count from the real run, CI status, audit and balance report links, ADR-004/005 as Proposed) and `CLAUDE.md` only as needed, surgically.
2. Produce a final report at `docs/audits/hardening-summary-YYYY-MM-DD.md`:
   - what was found, fixed, and deferred, with test names;
   - the go/no-go for a private playtest and what blocks it;
   - the decisions I need to make (ADR-004, ADR-005, `qa-team` merge, design branches);
   - a list of anything that should be added to the project Knowledge Base, stated explicitly so I can add it.

**Verify:** suite green, working tree clean, one commit per phase, nothing pushed, no tunable or accepted ADR text changed.

## Out of scope for this pass

Implementing NPC opponents or any reward change, deploying, merging design branches, theming, faction names, new features of any kind.

## How to work

State a short plan before each phase. Keep messages concise and technical. If a step depends on an open decision, flag it instead of assuming an answer. When a phase finishes, give me the verify output and wait only at Phase 5; otherwise continue to the next phase.
