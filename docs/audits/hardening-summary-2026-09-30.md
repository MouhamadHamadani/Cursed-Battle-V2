# Hardening pass — summary — 2026-09-30

The pre-playtest hardening and decision-preparation pass, 2026-09-29 to 2026-09-30. Brief: `Claude outputs/claude-code-prompt-hardening-pass.md`. **Nothing was deployed, nothing was pushed** (`origin/main` is six commits behind `main`), no tunable was changed, and no accepted ADR was edited. ADR-004 and ADR-005 are **Proposed**: the owner has not answered their forks.

## 1. Verdict

**Private, invite-only playtest: conditional GO.** It is safe to open when every item in §1.1 is done. The two reviews agree that nothing found is Critical, and that the High (F-01) is bounded by the registration gate.

**Open or public registration: NO-GO** (§1.2).

### 1.1 Blockers for the private playtest

| # | Blocker | Why | Where |
|---|---|---|---|
| 1 | **Run `docs/DEPLOY.md` on a real server.** It has never been executed: there is no server yet. | Everything below depends on it. | `docs/DEPLOY.md` |
| 2 | **Install the regen cron and prove it ticks.** | Without it energy and health never regenerate and nothing errors. | DEPLOY.md, "Regen cron verification" |
| 3 | **Secure cookies, HSTS and the HTTPS redirect.** `SESSION_SECURE_COOKIE=true`, the nginx headers, `certbot --redirect`. | Session and 400-day remember-me cookies otherwise travel over plain HTTP on the first request (security S-01). | DEPLOY.md, nginx + `.env` |
| 4 | **`chmod 600 .env`** after the recursive `chmod 755` step, and `APP_DEBUG=false`. | `.env` (APP_KEY, DB password) would be world-readable (S-04). | DEPLOY.md, release step 6 |
| 5 | **Gate registration**, one account per tester: nginx basic auth on `/register`, or `return 404` once every tester has an account, or an email allowlist in code. | Anyone can register any number of accounts, and email verification is a no-op (F-02, F-03). | DEPLOY.md, "Registration gate" |
| 6 | **Record the mail decision.** Real SMTP, or manual password resets with `MustVerifyEmail` left off. | With `MAIL_MAILER=log` and `LOG_LEVEL=info` every email is silently discarded (S-06). | DEPLOY.md, "Mail" |
| 7 | **A backup you have restored once**, with the backup log file created before the cron line. | An untested dump is not a backup; the un-created log file would have stopped nightly backups (S-13). | DEPLOY.md, "Backups and restore" |
| 8 | **Accept F-01 and F-04 as known playtest risks, or accept ADR-005 first.** | They are the High and the Medium. The registration gate bounds them only while it holds. | Owner decision |
| 9 | **Invite at least 11 testers, or accept a stalled or trapping Battle page.** | Below about 5 eligible marks a strong player is blocked. A player who attacks whatever is revealed is trapped below about 10 to 20 marks (balance §6c). ADR-004's gate proposes G = 10. | Owner decision |

Not blockers, but recommended before the first tester:
- **The first green CI run on GitHub.** The workflow's steps passed in a clean local checkout, but it has never run on GitHub.
- **S-02:** a cap on Livewire calls per request. Its config half is already in DEPLOY.md (`client_max_body_size`, `limit_req`, `request_terminate_timeout`); the code half is open.
- **An error-tracking choice** (DEPLOY.md, "Error tracking").

### 1.2 Why open registration stays NO-GO
ADR-005 (or an equivalent bound on the number of accounts), email verification with working SMTP **plus** Livewire persistent middleware in the same change (S-06, S-07), a registration throttle (F-03), the code-side cap on Livewire calls (S-02), S-09 to S-12, and the CSP enforced rather than report-only.

## 2. What was done, by phase

| Phase | Commit | Result |
|---|---|---|
| 0 Baseline | `90a8c30` | Suite 215 passing at start. The "uncommitted edits" the brief mentioned were already in `70307ff`. Installed the missing agent roster README; fixed README and CLAUDE.md drift (11 seeded items, faction step, opponent search, `FARM_GAP` halves gold as well as XP, the six `activity_*` columns). |
| 1 Test debt | `f6f9a2a` | 8 new tests, all mutation-checked. Most of the brief's 7 items already had tests. |
| 2 Exploit audit | `3b5b897` | `docs/audits/exploit-audit-2026-09-29.md`: 0 Critical, 1 High, 1 Medium, 8 Low. Four pure defects fixed. |
| 3 Security and production | `6b13759` | `docs/audits/security-review-2026-09-29.md`: 0 Critical, 0 High, 3 Medium, 12 Low, 2 Info. CI workflow. `docs/DEPLOY.md` extended. Livewire patched. |
| 4 Balance | `a1d45f1` | `docs/balance/balance-report-2026-09-29.md` and the `tests/Simulation/` harness. |
| 5 ADRs | `3cacec0` | ADR-004 and ADR-005, Proposed. **Stopped for the owner.** |
| 6 Design branches | no commit (report only) | See §6. |
| 7 Sync and report | see `git log` | README and CLAUDE.md synced; this summary. |

Default suite: **230 passing** (1,968 assertions) on in-memory SQLite and on MySQL 8.0.42/InnoDB. Pint is clean repo-wide. Six tests in `tests/Exploits/` fail on purpose (§3.2).

## 3. Found, fixed, deferred

### 3.1 Fixed, each failing before and passing after

| Finding | What it was | Test |
|---|---|---|
| F-06 | `MarketService::equip()` and `unequip()` checked "busy" before taking the row lock, so a session started from another tab could land in between. `unequip()` had no transaction. | `ExploitDefectMarketTest`: *equip is refused when a session starts between the busy pre-check and the row lock*; *unequip is refused when a session starts between the busy pre-check and the write* |
| F-07 | `unequip()` had no ownership check, and the component flashed the item's name, so walking ids listed the other faction's hidden wares. | `ExploitDefectMarketTest`: *unequipping an item the character does not own is refused and does not name the item* |
| F-08 | `CombatService::resolve()` settled only the attacker's due session, so a defender fought without a stat point it had already earned. | `ExploitDefectCombatTest`: *a defender whose drill finished before the fight fights with the stat it earned* |
| F-09 | A mark deleted between the reveal and the fight lock escaped as a 404 instead of a flash. | `ExploitDefectCombatTest`: *a mark whose account is deleted between the reveal read and the fight lock is refused cleanly* |
| S-15 | Unused `GET` and `PUT /storage/{path}` routes were registered. | `HardeningTest`: *the local disk registers no file-serving routes* |
| S-03 | Livewire 3.8.2 carried an advisory. Updated to 3.8.10 (lockfile diff: 6 lines). | `composer audit --locked` no longer lists it; suite green |
| S-17, Pint | `.gitignore` gaps; four files failed Pint on `main` (formatting only, no constant changed). | Pint passes repo-wide |

A guard test pins a refuted hypothesis: `ExploitGuardsTest`: *a double-submitted attack resolves exactly one fight and mints exactly one reward*.

The eight tests added in Phase 1 (`CombatServiceTest`, `MarketServiceTest`):
- the `FARM_GAP` boundary (a gap of exactly 5 pays in full, 6 halves), two cases;
- the attacker-loss log perspective;
- a 40-fight sweep: the loser's gold never moves and the winner gains exactly the formula reward;
- an equal-speed fight draws no miss roll;
- miss is drawn before dodge and a missed swing draws nothing more;
- a market purchase at exactly the minimum level with exactly the cost;
- a purchase one level below the minimum is rejected.

### 3.2 Proved, not fixed (they need an ADR or an owner decision)

Proof tests in `tests/Exploits/` (run by path; all six fail today by design):

| Finding | Severity | Test |
|---|---|---|
| F-01 alt-ring farming | **High** | `AltRingFarmingTest`: *a main with five passive alts out-earns the best Work rate in the game from its first hour* |
| F-02 email verification is a no-op | Low | `AltRingFarmingTest`: *an account that never verified its email is let into the game* |
| F-03 no registration throttle | Low | `AltRingFarmingTest`: *one address can register account after account with no registration throttle* |
| F-04 repeat-victim grief | **Medium** | `RepeatVictimGriefTest`: *a level-20 character can keep a level-1 newcomer hospitalized around the clock and is paid every lap* |
| F-05 unbounded calls per Livewire request | Low (security S-02: Medium) | `ThrottleBatchingTest`: *one livewire request can carry more game actions than the per-minute throttle allows* |
| F-10 auth forms reveal which emails exist | Low | `AccountEnumerationTest`: *the auth forms tell a stranger which emails have accounts* |

**F-01 measured twice, by two independent harnesses:** 5 idle alts over 4 hours give 40 wins, 935 gold (233.8/h) and 2,250 XP (562.5/h); a level-1 Work player earns 24 gold/h and 12 XP/h. After `FARM_GAP` halving each alt still pays 60 XP/h (5x Work). I re-ran the balance harness myself and all data files were byte-identical, on SQLite and on MySQL.

### 3.3 Code changes recommended by the security review, not applied
They change session or Livewire request handling and cannot be exercised by `Livewire::test()`, so each needs an owner decision and a real-browser check. S-02 is the one to schedule first.

| ID | Change |
|---|---|
| S-02 | Cap the number of calls in one `/livewire/update` request (one POST can carry about 45,000 actions and can hold all 20 php-fpm workers) |
| S-07 | `Livewire::addPersistentMiddleware([...])` for `verified` and `EnsureCharacterExists`, in the same change as F-02 |
| S-10 | `AuthenticateSession`, so a password change ends other sessions |
| S-11 | `password.confirm` on `PATCH /profile` |
| S-12 | Throttles on the password-check routes, and `Password::defaults()` |

The other security findings (S-01, S-04, S-05, S-06, S-08, S-09, S-13, S-14, S-16) were applied as documentation in `docs/DEPLOY.md`, and S-14 also in `ci.yml`.

### 3.4 What the balance report says
Full detail in `docs/balance/balance-report-2026-09-29.md`. The ten findings that matter:

1. **Work-only levelling is slow and flat:** level 50 in 10,093 h (420.6 days) always-on, 529 days at 16 h/day; 12 XP/h at every level.
2. **A player who puts all energy into Train never levels** (Train gives no XP): still level 1 after 30 days with 1,727 stat points.
3. **Losing costs nothing and the winner is paid whichever side it was on.** Passive marks that lose to a naive attacker level up (L9 to L35-56 at 5 marks). Attacking whatever is revealed is the fastest honest levelling at 20 or more marks, and a trap below about 10 to 20.
4. **Trained points dominate everything:** Train plus PvP reaches level 50 in 151 h; the whole best-in-slot catalogue is worth about 7.5 h of Train.
5. **Comparable characters never KO each other.** The round-cap HP comparison decides every fight, and one level at equal stats is worth about 30 points of win rate.
6. **Speed and dexterity are dominated per point**, and pure-evasion builds lose.
7. **Gold has no recurring sink:** re-rolls take about 1% of the mint; a Work-only level-50 character holds 1.4M gold against a 2,210-gold catalogue.
8. **F-01 reproduces exactly** (above).
9. **F-04 reproduces exactly:** the newcomer's combat window is 0 s; the griefer earns 24 gold/h and 60 XP/h.
10. **A fix must cut the per-victim repeat-win yield by 80 to 98%**, or bound the number of accounts, or bound the attacker's total.

Two tunable moves are recommended and **not applied**: `FARM_GAP` 5 to 2 (a fairness fix, small effect on F-01) and, only if Work-only should be a road to the cap, `XP_PER_ENERGY` 1 to 2. `ENERGY_COST` is flagged as the master knob (needs an ADR). The item delta-max constants are inert (only `ItemFactory` uses them), and the Iron Sword is strictly dominated for faction_2.

## 4. Decisions you need to make

| # | Decision | My recommendation |
|---|---|---|
| 1 | **ADR-004** (population and opponent pool), 8 forks | Gate only for the playtest (G = 10, a config value); persisted fixed-ladder NPCs later, only on a trigger and only after ADR-005 |
| 2 | **ADR-005** (farming and reward controls), 9 forks | Pay only the attacker; per-victim step cap from `combat_logs` (24 h window, 6 paid wins, one index); release protection (you choose the minutes); `FARM_GAP` 5 to 2 as a separate change; defer attacker-total caps, a cost for losing and the win-streak multiplier |
| 3 | Accept F-01 and F-04 as playtest risks, or accept ADR-005 first | Accept for an invite-only playtest with the registration gate; implement ADR-005 before any wider opening |
| 4 | **`qa-team.md`**: merge into or delete in favour of `qa-engineer.md` | Delete; fold the two notes in `.claude/agent-memory/qa-team/` into qa-engineer's memory. qa-engineer covers everything it does, and its "never use SQLite" rule contradicts this project |
| 5 | **Registration gate** for the playtest | nginx basic auth on `/register`, or close it once everyone is in (documented, no code); an email allowlist in code if you want it enforced by the app |
| 6 | **Mail** | Manual password resets with `MustVerifyEmail` off, unless you configure SMTP |
| 7 | The security code items S-02, S-07, S-10, S-11, S-12 | Schedule S-02 first; do S-07 together with any verification change |
| 8 | The two balance tunables | `FARM_GAP` 5 to 2 is cheap and safe; leave `XP_PER_ENERGY` unless you want Work-only to be a real route to the cap |
| 9 | The three design branches | Delete them (§6): they are fully merged |
| 10 | `Claude outputs/` | It holds committed duplicates of the agent files; keep it only if you use it as an inbox |
| 11 | Push, and the first GitHub CI run | Yours to decide; CI has never run remotely |

The exact ADR fork questions, with recommended answers and the cost of each alternative, are in the ADR files' "Forks that need an explicit answer" sections.

## 5. Not verified, and known gaps
- **Nothing was run on a server.** `docs/DEPLOY.md` is documentation only; every hardening step in it is unexecuted.
- **CI has never run on GitHub.** Its steps passed locally in a clean checkout: `npm run build`, Pint, and Pest (229 tests at the time) on MySQL 8.0.42.
- **The balance numbers come from passive populations.** A real population levels up, fights back and logs off; that is the thing most likely to move the PvP results (balance §10).
- **Race conditions** were proved by injecting the competing action at the exact point InnoDB allows, in one connection, not with two real processes. The account-deletion versus fight deadlock is reasoned, not reproduced.
- **Not covered:** browser and Alpine behaviour, production error pages, mail-dependent flows, a reverse proxy in front of nginx.
- The CSP is proposed as Report-Only and was not tried in a real browser.

## 6. Design branches and design-pass coverage (Phase 6, report only; nothing merged or deleted)

| Branch | Tip | Commits ahead of `main` | Behind `main` | In `main` already? | Merge into `main` |
|---|---|---|---|---|---|
| `design/home-phase10` | `a9fdc00` (2026-09-02) | 0 | 26 | Yes (tip is an ancestor) | Clean |
| `design/home-visual-pass` | `c79850c` (2026-09-02) | 0 | 33 | Yes | Clean |
| `feat/propagate-home-vocabulary` | `a6fac70` (2026-09-02) | 0 | 10 | Yes | Clean |

All three are stale and safe to delete; nothing on them is missing from `main`.

The design pass on `main` covers **Home, Work, Train, Market, Hospital and Battle**, and the status bar and navigation. The auth pages, faction select and profile are themed too (guest layout, gothic arch, themed wrappers around the Breeze components). Two small leftovers:
- `resources/views/profile/partials/update-profile-information-form.blade.php:42` uses stock `text-green-600 dark:text-green-400` for the saved-status line.
- `resources/views/auth/reset-password.blade.php` lacks the arch heading that login and register have.

## 7. Knowledge Base additions

For you to add to the project Knowledge Base by hand. Each item was checked against the repo or names the document it comes from. Simulation results are of passive populations, not player behaviour.

**Status and tooling**
1. The default suite is 230 tests / 1,968 assertions. `tests/Exploits/` (6 tests that fail on purpose) and `tests/Simulation/` (balance harness) are bound to the Pest base but sit outside `phpunit.xml`, so `php artisan test` and CI never run them; run them by path.
2. CI (`.github/workflows/ci.yml`) runs Pint and Pest on MySQL 8.0 with PHP 8.3, because the services rely on `lockForUpdate` and MySQL's left-to-right `SET` evaluation (`WorkService::start`). `public/build` is gitignored and every layout-rendering test throws `ViteManifestNotFoundException` without it, so CI runs `npm run build` first. CI has never run on GitHub.
3. PHP floor: `composer.json` allows `^8.2`, but the locked dev dependencies (Pest 4.7.5, PHPUnit 12.5.30) need 8.3, and DEPLOY.md and CI target 8.3.
4. Simulation tooling: `php '-dxdebug.mode=off' vendor/bin/pest <path>` is about 4x faster than `artisan test` with identical output (quote the flag in PowerShell). Never put `=` in a Pest `--filter`. The reveal uses `inRandomOrder()`, which MySQL cannot seed, so reveal-driven simulations match on MySQL only in distribution; the harness overrides SQLite's `RANDOM()` to make them reproducible.

**Measured game behaviour (balance report)**
5. The winner is paid whichever side it was on (`CombatService::persistOutcome` pays `$winner`). A passive mark that wins as defender levels up.
6. Small-pool trap: attacking whatever is revealed is a trap at 5 marks (3 of 5 seeds won 0 to 4 of about 3,030 fights while the marks went from L9 to L35-56), delayed to about L30 at 10 marks, gone at 20 or more, where it is the fastest honest levelling (L50 in 747 h at 20 marks).
7. Comparable characters never KO each other (0 KOs in 27,000 fights): the round-cap HP comparison decides, and an exact HP tie goes to the defender. At equal stats +1 level wins about 78-82% and +3 levels about 99%. Low-level PvP is near-deterministic; high-level PvP is mostly dice.
8. Work-only reaches L50 in about 10,093 h (420.6 days always-on, 529 days at 16 h/day) at a flat 12 XP/h. Train gives no XP, so a train-only player is still L1 after 30 days with 1,727 stat points. Train plus PvP reaches L50 in 151 h (67x faster). Trained points dominate level and gear: the whole best-in-slot catalogue is about 7.5 h of Train.
9. Gold has no real recurring sink (re-rolls take about 1% of the mint). The faction catalogue costs 2,210 gold and a Work-only L50 character holds about 1.4M. Any future sink or trade will meet characters already holding 10^5 to 10^6 gold.
10. Speed and dexterity are dominated per point (+4 DEX gains 0.2-2 pp; +4 DEF gains 16-49 pp). A shield's -1 speed is all-or-nothing: it turns a 50% strength-build mirror into 5.9%. Content flag: the Iron Sword is strictly dominated for faction_2 by the Tidebound Axe.
11. Re-roll fishing has no net-positive loop on one account; the expected cost diverges when good/(N-1) is at most one half.
12. `WEAPON_DELTA_MAX`, `ARMOR_DELTA_MAX` and `SHIELD_PENALTY_MIN/MAX` exist only in `ItemFactory`; they are inert for the live catalogue, which is hard-coded in `ItemSeeder`.
13. Recommended tunable moves, none applied: `FARM_GAP` 5 to 2 (fairness fix, small F-01 effect); `XP_PER_ENERGY` 1 to 2 (only if Work-only should be a road to the cap); `ENERGY_COST` is the master knob and needs an ADR.

**Exploit findings**
14. F-01 alt ring: 5 idle alts over 4 h give 40 wins, 935 gold (233.8/h) and 2,250 XP (562.5/h), L1 to L7; after halving each alt still pays 60 XP/h (5x Work); L20 in 72 h. Two independent harnesses reproduced it, identical on SQLite and MySQL. The root cause is that losing costs nothing. Mitigation without a rule change: invite-only plus the repeat-pair SQL on `combat_logs` (exploit audit §5).
15. F-04: a level-20 player against a level-1 newcomer gets 24 laps in 12 h; the newcomer's combat window is 0 s; the griefer earns 24 gold/h and 60 XP/h.
16. A fix must cut the repeat-win yield by 80% (k=1), 96% (k=5) or 98% (k=10) for Work to compete, or bound k, or bound the attacker's total. Trading pairs earn 12-16x Work's XP and drift out of lockstep (whoever gets ahead wins everything).

**ADRs (both Proposed 2026-09-30; forks unanswered; nothing built)**
17. ADR-004 Part A: a population gate, `game.battle_min_population` (env `GAME_BATTLE_MIN_POPULATION`), proposed 10 other characters, refused in `OpponentService::find()`, 0 disables it. Part B: persisted fixed-ladder NPC roster with an NPC flag, only on a trigger and only after ADR-005's cap; virtual NPCs rejected. Open questions DB-1 to DB-4.
18. ADR-005 proposes: pay only the attacker; a per-victim step cap counted from `combat_logs` that unpays rather than refuses (24 h window, 6 paid wins, one composite index); release protection of P minutes (owner to choose) derived from `hospitalized_until`; `FARM_GAP` 5 to 2 as a separate tunable-only commit. Deferred, constraints only: attacker-total cap, energy cost, cost of losing, win-streak multiplier.
19. ADR-005 does not close k=5 (3-6x Work), trading pairs, or trainer-fighters farming idle accounts; account controls are its stated precondition. On acceptance two `CombatServiceTest` cases change meaning and the `tests/Exploits` placeholders must be rewritten over at least 24 h.

**Security and operations**
20. Livewire persistent middleware: on `/livewire/update` only `Authenticate` and `SubstituteBindings` re-run from this app's stack. `verified` and `EnsureCharacterExists` do not, and snapshots are not bound to a user. It matters once email verification is enabled; fix with `Livewire::addPersistentMiddleware([...])` in the same change. `Livewire::test()` cannot exercise it; it needs a raw POST.
21. Email verification is a no-op today (`User` lacks `MustVerifyEmail`). With `MAIL_MAILER=log` and `LOG_LEVEL=info` every email is silently discarded, so do not enable verification and never set `LOG_LEVEL=debug`.
22. One Livewire POST can carry about 45,000 calls under a 2 MB body limit and hold all 20 php-fpm workers (S-02). DEPLOY.md has the config half (`client_max_body_size 128k`, `limit_req`, `request_terminate_timeout`); the code-side cap is open.
23. Registration-gate options, none in code: nginx basic auth on `/register`; `return 404` once everyone is in; an email allowlist (`GAME_INVITE_EMAILS`, security review F-03 option A); signed links; a shared code (weakest).
24. Regen cron: install exactly one entry (`routes/console.php` has no `withoutOverlapping()`, so two entries double-tick). Create the `/var/log` file before the cron redirect, because a failed redirect silently skips the command.
25. Dependencies: Livewire 3.8.2 to 3.8.10 (GHSA-g3hc-697w-wm82). 14 composer advisories remain, all judged not reachable, so `composer audit` fails by design and is a manual pre-release step. The backup restore test must use a throwaway database, because `DB_DATABASE=... migrate:status` is ignored after `config:cache` and reads the live database.
26. `characters.faction` is NOT NULL with a database default of `faction_1`, so a character created outside `FactionSelect` silently lands in faction_1 (ADR-004's DB-4 question depends on this).

**Stale wording noticed and left alone (yours to decide)**
- CLAUDE.md still has the heading "Combat — draft formula, NOT yet finalized" with "Run `/architecture` ... before Phase 6", and "Data model (decided this session — add to knowledge doc ...)". The blockquote under the first already says SUPERSEDED, so they mislead only a skim reader.
- `composer.json` says `"php": "^8.2"` while the locked dev dependencies need 8.3; only you can change the constraint.
- The exploit audit and the security review quote 229 tests and "5 failed, 224 passed"; they are dated records written before `HardeningTest` was added (the suite is now 230).
- `Claude outputs/` tracks a second copy of the agent files (a drift risk, decision 10).

## 8. Where everything is

| What | Path |
|---|---|
| Exploit audit | `docs/audits/exploit-audit-2026-09-29.md` |
| Security review | `docs/audits/security-review-2026-09-29.md` |
| Balance report and data | `docs/balance/balance-report-2026-09-29.md`, `docs/balance/data/` |
| Simulation harness | `tests/Simulation/` (run by path; see the report's section 9) |
| Proofs that fail on purpose | `tests/Exploits/` |
| Production runbook | `docs/DEPLOY.md` |
| CI | `.github/workflows/ci.yml` |
| Proposed ADRs | `.claude/adr/ADR-004-population-and-opponent-pool.md`, `.claude/adr/ADR-005-farming-and-reward-controls.md` |
