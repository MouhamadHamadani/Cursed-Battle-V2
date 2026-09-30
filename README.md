# Cursed Battle

Text-based, browser-first persistent multiplayer RPG (PBBG). Solo passion/portfolio project — think Torn or OpenDominion, where battles resolve instantly against stored stats, not live real-time combat. Characters work jobs for gold, train for stat gains, equip gear, attack rivals, and heal over time. Losing a fight puts you in the hospital for 30 minutes; leveling up restores health.

## Stack

- **Laravel 12** — backend framework
- **Livewire 3** — reactive server-driven UI components
- **Alpine.js** — bundled with Livewire 3
- **MySQL** — persistent game state
- **Hetzner VPS** — production target (not yet deployed)

### Architecture principle (non-negotiable)

**All game logic lives in plain PHP service classes under `app/Services/` (the "brain"), fully decoupled from Livewire components.** Components call services and render results; they never contain calculation logic. This way the brain survives a future client swap (Livewire text UI → visual/mobile) without a rewrite.

## Local setup

### Requirements
- PHP 8.3 or higher (`composer.json` allows `^8.2`, but the dev dependency Pest 4 needs 8.3, and `docs/DEPLOY.md` and CI both target 8.3)
- Composer
- Node.js
- MySQL (via WAMP)

### Steps

1. **Clone and install dependencies:**
   ```bash
   composer install
   ```

2. **Configure environment:**
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```

3. **Important: MySQL engine note**
   This machine's WAMP defaults to MyISAM. The app forces InnoDB in `config/database.php` (required for utf8mb4 unique keys and foreign keys). Create the database:
   ```bash
   mysql -u root -e "CREATE DATABASE cursed_battle CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
   ```

4. **Run migrations and seed initial data:**
   ```bash
   php artisan migrate --seed
   ```
   Seeds 4 occupations (work jobs) and 11 items across the four equipment slots (9 universal, 2 faction-locked).

5. **Install and build frontend:**
   ```bash
   npm install
   npm run build
   ```

6. **Start the development server:**
   ```bash
   php artisan serve
   ```
   Open http://localhost:8000 in your browser.

7. **Start the scheduler (second terminal) — REQUIRED for regen:**
   ```bash
   php artisan schedule:work
   ```
   Without this, energy and health never regenerate. The regen ticks every 5 minutes. Production needs the equivalent cron line (see `docs/DEPLOY.md`, "The regen scheduler").

   On the Windows/WAMP dev box, `scripts/win-scheduler.vbs` is a **dev-only helper**: registered as a per-minute Windows Scheduled Task it runs `php artisan schedule:run` with no console window, standing in for `schedule:work`. It hard-codes this machine's project and PHP paths and is not a deployment artifact.

## How to play

1. **Register** — create a user account, then pick a faction at `/faction`. The pick is permanent and creates your character with default stats (level 1, 100 gold, 100 HP, 10 energy, and 5 in each of strength/defense/speed/dexterity). Your faction decides which faction-locked wares the market sells you.
2. **Work** — `/work` puts you on a *shift*. Your whole energy bar is spent the moment you clock on, and the gold plus a small XP trickle land when the shift ends (5 minutes at level 1, longer as you rise). The starting job, Grave Digger, pays 2 gold per energy; higher-tier jobs pay more but gate on level. This is the core economy loop.
3. **Train** — `/train` puts you in the yard for a *drill*. 5 energy is spent up front and the +1 to strength, defense, speed or dexterity lands when the drill finishes (5 minutes at level 1, longer as you rise). Permanent gains; no cap per level.
   - **While a shift or drill is running you are locked out of everything else** — no second session, no attacking, no market. Thou art at thy labours; come back when the work is done. A countdown shows in the status bar and on the Work/Train page.
   - Nothing needs collecting: the result lands on its own the next time a page paints. Walking away just means seeing it later.
   - Being *busy* does not protect you — others can still attack you mid-shift. Only the hospital blocks incoming attacks.
4. **Market** — `/market` browse and buy gear across four equipment slots — **weapon, shield, head, body** — and equip one item per slot. Click an item's art for the full details popup (all four stat deltas, flavour text, and the action that applies). Gear carries signed stat deltas that sum into your effective stats; a shield trades a little speed and dexterity for defense. Costs gold and has level requirements.
5. **Battle** — `/battle` reveals one mark at a time (you cannot pick a target). The first reveal is free; rejecting a mark for another costs 10, then 20, 40… gold, and the price resets when a fight is committed. Attack the revealed mark; the fight resolves instantly in up to 10 rounds. Win = a minted gold reward (scaled by the loser's level, not taken from their balance) + XP, lose = hospitalized for 30 minutes.
6. **Hospital** — `/hospital` view remaining cooldown. While hospitalized, you can't fight (both attacking and being attacked are blocked). Work and Train stay available, and a shift you were already on runs to completion normally.
7. **Level up** — accumulate XP via Work trickle and combat wins. Level thresholds are `level × 100` XP. Leveling up heals you fully, restores energy, and raises your max HP/energy caps.

## Game rules quick-reference

| Rule | Value |
|------|-------|
| Miss chance | min((defender speed − attacker speed) ÷ 4, **40%** cap); a faster-or-equal attacker never misses. Rolled **before** dodge |
| Dodge chance | min(dexterity ÷ 2, **75%** hard cap) |
| Turn order | higher effective **speed** acts first; exact tie → attacker |
| Combat rounds | max 10; resolve by remaining HP if no knockout |
| Hospital cooldown | 30 minutes (blocks combat both directions only) |
| Gold reward per win | Minted: `GOLD_REWARD_BASE`(20) + loser.level × `GOLD_REWARD_PER_LEVEL`(5) — never taken from the loser; halved past the anti-farming gap |
| XP per level-up | Level × 100 XP threshold |
| Anti-farming | XP **and** the gold reward are halved if winner's level > loser's level + 5 (`FARM_GAP`; a gap of exactly 5 is not halved) |
| Opponent search | First reveal free; each re-roll costs `REROLL_BASE`(10) × 2ⁿ gold (10, 20, 40…), counter resets when a fight commits |
| Train session | 5 min + 30s per level above 1 (5m at L1 → 29m30s at L50) |
| Work session | 5 min + 60s per level above 1 (5m at L1 → 54m at L50) |
| While busy | blocks Train, Work, Battle (as attacker) and Market — **not** being attacked |
| Equipment slots | weapon / shield / head / body — one equipped item per slot, deltas **sum** |
| Gear delta budget | weapons up to +10 per stat; shield/head/body up to +3, shields paying −1..−3 speed **and** dexterity |

For the full combat spec (damage formula, turn order, effective-stat aggregation, farming anti-cheat), see [.claude/adr/ADR-001-combat-hospital-leveling.md](.claude/adr/ADR-001-combat-hospital-leveling.md). For the session pacing model (duration formula, lazy resolution, the full lock), see [.claude/adr/ADR-002-timed-sessions.md](.claude/adr/ADR-002-timed-sessions.md). For the four-stat model and the four equipment slots (why agility became speed + dexterity, the miss formula, and the slot rebalance), see [.claude/adr/ADR-003-battle-stats-and-equipment-slots.md](.claude/adr/ADR-003-battle-stats-and-equipment-slots.md).

## Testing

Run the default test suite (230 Pest tests, 1,968 assertions, across `tests/Feature` and `tests/Unit`, focused on service-layer logic and economy edges):
```bash
php artisan test
```

The suite runs on in-memory SQLite by default (`phpunit.xml`). To run it against MySQL like production, set the `DB_*` variables in your shell (they override `phpunit.xml`), e.g. `DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=cursed_battle_test DB_USERNAME=root php artisan test` — against a scratch database, never the one you play on. It also passed on MySQL 8.0.42/InnoDB during the hardening pass. `tests/Exploits/` (6 proofs of audit findings that need an ADR, failing on purpose) and `tests/Simulation/` (the balance harness) are bound to the Pest base in `tests/Pest.php` but deliberately absent from `phpunit.xml`'s suites, so neither `php artisan test` nor CI runs them; run them by path, e.g. `php artisan test tests/Exploits`. The harness has its own commands in `docs/balance/balance-report-2026-09-29.md` §9.

**CI:** `.github/workflows/ci.yml` runs Pint and the Pest suite against MySQL 8.0 (PHP 8.3) on every push and pull request. Its steps were verified locally in a clean checkout, but it has not yet run on GitHub — nothing has been pushed from the hardening pass.

Tests cover combat math (dodge, damage floor, KO vs tiebreak, turn order, anti-farming), economy boundaries (level gates, exact-gold purchases, item swaps), regen atomicity, and the timed-session lifecycle (duration table, nothing paid before the timer, exactly-once payout under concurrent resolves, snapshot payouts that survive the occupation being retuned or deleted mid-shift, and the busy lock on every surface). The exploit audit's four pure defects (F-06 to F-09) and the unused-routes guard each have a regression test (`ExploitDefect*Test`, `ExploitGuardsTest`, `HardeningTest`). See `tests/Feature/` for specifics.

## Project status

*Last updated 2026-09-30.*

**MVP feature-complete** (Phases 0–9, plus the additions below):
- ✓ Auth + character creation
- ✓ Energy/health scheduler regen
- ✓ Work (gold economy)
- ✓ Train (stat gains)
- ✓ Market (buy/equip gear)
- ✓ Battle (instant-resolve PvP + combat logs)
- ✓ Hospital (30-min cooldown)
- ✓ Leveling (XP thresholds, pool scaling)
- ✓ Timed Train/Work sessions with the full busy lock (ADR-002)
- ✓ SPA navigation (`wire:navigate`) + persistent status bar
- ✓ Faction selection (required, permanent, filters the market)
- ✓ Opponent search: one revealed mark at a time, escalating re-roll price (`OpponentService`)
- ✓ Four battle stats and four equipment slots (ADR-003)
- ✓ Minted, level-scaled win reward instead of gold-steal (ADR-001 addendum, 2026-09-04)
- ✓ Hardening: mass-assignment protection tests, throttle on the Livewire update endpoint
- ✓ V1 dark-leather design pass across Home, Work, Train, Market, Hospital and Battle

**Not yet built** (deliberately deferred per project scope):
- Quests, tournaments, clans
- Live/real-time combat (current model is instant-resolve only)
- Class system, localization, monetization
- Pay-to-heal, energy cost per attack

**Not yet decided / deferred:** a win-streak reward multiplier, faction display names, MENA theming. **Proposed, not accepted** (the owner has not answered their forks; none of it is built): a population gate and then NPC opponents for low-population play ([ADR-004](.claude/adr/ADR-004-population-and-opponent-pool.md)), and farming and reward controls — who is paid, a per-victim cap, release protection, `FARM_GAP` ([ADR-005](.claude/adr/ADR-005-farming-and-reward-controls.md)). The win-streak multiplier stays deferred; ADR-005 only records constraints on it.

**Hardening pass (2026-09-29/30)** — verdict, blockers and open decisions are in [`docs/audits/hardening-summary-2026-09-30.md`](docs/audits/hardening-summary-2026-09-30.md):
- Exploit audit: 0 Critical, 1 High (F-01, alt-ring farming of the minted win reward), 1 Medium (F-04, repeat-victim grief), 8 Low. The four pure defects (F-06 to F-09) are fixed; F-01 and F-04 need an ADR (ADR-005, Proposed).
- Security review: 0 Critical, 0 High, 3 Medium, 12 Low, 2 Info. Livewire patched to 3.8.10 and the unused `/storage` routes switched off; most of the rest is applied as unexecuted steps in `docs/DEPLOY.md`, and the code-side items (S-02, S-07, S-10 to S-12) wait for an owner decision.
- Balance report and simulation harness, a CI workflow, and an extended `docs/DEPLOY.md` (backups and restore test, regen-cron verification, hardened nginx, registration gate).
- **Private, invite-only playtest: conditional go** — only with registration gated, F-01 and F-04 accepted as known risks (or ADR-005 accepted), the `docs/DEPLOY.md` steps executed on a real server, and the regen cron verified to tick. **Open registration: no-go.**

**Deployment** pending. A production runbook lives in `docs/DEPLOY.md` (for reference; not yet executed).

## Design record

- **CLAUDE.md** — project identity, stack lock, architecture principle, MVP scope
- `.claude/adr/ADR-001-*` — combat formula, hospital, leveling spec + tunables
- `.claude/adr/ADR-002-*` — timed Train/Work sessions: duration formula, storage shape, lazy resolution, the full lock
- `.claude/adr/ADR-003-*` — four battle stats, four equipment slots, miss roll, item rebalance
- ADR-001 also carries dated addenda (2026-09-01 stat split, 2026-09-04 minted gold reward)
- `.claude/adr/ADR-004-*` — **Proposed** (2026-09-30), awaiting the owner: population gate for the playtest, persisted NPC ladder later
- `.claude/adr/ADR-005-*` — **Proposed** (2026-09-30), awaiting the owner: attacker-only payout, per-victim cap, release protection, `FARM_GAP`
- `docs/audits/exploit-audit-2026-09-29.md` — exploit audit: findings F-01 to F-10, each with a proof test, and the playtest go/no-go
- `docs/audits/security-review-2026-09-29.md` — security review S-01 to S-17, dependency audit, and the nginx/DEPLOY corrections
- `docs/balance/balance-report-2026-09-29.md` — simulated progression, combat fairness, gold flow and ring loops (data in `docs/balance/data/`, harness in `tests/Simulation/`)
- `docs/audits/hardening-summary-2026-09-30.md` — the hardening pass in one place: verdict, playtest blockers, decisions for the owner
- `docs/DEPLOY.md` — production runbook: server, nginx, backups and restore test, regen cron and its verification, registration gate (not yet executed)
- `.claude/agents/` — specialist agents (QA, security, database, design, devops and others); roster and escalation paths in `.claude/agents/README.md`
- `.claude/plans/` — phase-by-phase build notes (Phases 0–9)

## Tech docs

- [Laravel 12](https://laravel.com/docs/12.x)
- [Livewire 3](https://livewire.laravel.com)
- [Pest](https://pestphp.com) — test framework
