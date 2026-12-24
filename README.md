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
   Seeds the launch catalogue ([ADR-007](.claude/adr/ADR-007-launch-catalogue.md)): 25 occupations (work jobs) and 91 items across the four equipment slots (the 11 frozen starters plus 80 items in tiers T1–T5; 63 universal, 14 per faction), and the 36 passive bot opponents ([ADR-006](.claude/adr/ADR-006-bot-opponents.md)). On a `local` environment it also creates a `test@example.com` login. The seeding is idempotent and production-safe: `php artisan db:seed --force` can be re-run on a live database without changing any player row.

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
   Without this, energy and health never regenerate, and wounded bots are never healed. Two jobs run every 5 minutes: `game:regen-tick` (energy and health regen for every character) and `game:restore-bots` (the approved second job, [ADR-006](.claude/adr/ADR-006-bot-opponents.md) §6: fully heals every hurt bot, hospitalized or not). One cron line drives both; production needs it (see `docs/DEPLOY.md`, "The regen scheduler").

   On the Windows/WAMP dev box, `scripts/win-scheduler.vbs` is a **dev-only helper**: registered as a per-minute Windows Scheduled Task it runs `php artisan schedule:run` with no console window, standing in for `schedule:work`. It hard-codes this machine's project and PHP paths and is not a deployment artifact.

### Environment keys of note

Set in `.env` (placeholders and comments are in `.env.example`; server values and operations are in `docs/DEPLOY.md`):

| Key | Meaning |
|---|---|
| `REGISTRATION_INVITE_CODE` | Non-empty: the register form asks for this code and rejects any other (compared in constant time, `POST /register` throttled to 6 a minute). Empty: registration is open and the field is not shown |
| `REQUIRE_VERIFIED_EMAIL` | Default `false`. `true`: game routes (and Livewire's update endpoint) demand a verified email and registration sends the verification mail. Needs a working `MAIL_*` configuration; password reset needs mail too and does not work while mail is dropped |
| `GAME_FACTION_HEADCOUNT` | Default `true`. Whether Home shows how many (human) characters share your faction |
| `GAME_LANDING_STATS` | Default `true`. Whether the public landing page shows the player / character / battle counts (bots are not counted as players or characters) |
| `MAIL_*` | Mailer settings. Placeholders only in `.env.example`; mail is dropped for the first closed test |

## How to play

1. **Register** — create a user account (during the closed test the register form also asks for the invite code), then pick a faction at `/faction`: **Cinder Dominion** or **Tidebound Reach**. The pick is permanent and creates your character with default stats (level 1, 100 gold, 100 HP, 10 energy, and 5 in each of strength/defense/speed/dexterity). A faction gives no stat bonus; it only decides which faction-locked wares the market sells you.
2. **Work** — `/work` puts you on a *shift*. Your whole energy bar is spent the moment you clock on, and the gold plus a small XP trickle land when the shift ends (5 minutes at level 1, longer as you rise). There are 25 jobs. The starting jobs, Farmhand and Village Courier, pay 1 gold per energy; each job pays its minimum level in gold per energy (15 at High Warlord, which has no upper level cap) but gates on level. This is the core economy loop.
3. **Train** — `/train` puts you in the yard for a *drill*. 5 energy is spent up front and the +1 to strength, defense, speed or dexterity lands when the drill finishes (5 minutes at level 1, longer as you rise). Permanent gains; no cap per level.
   - **While a shift or drill is running you are locked out of everything else** — no second session, no attacking, no market. Thou art at thy labours; come back when the work is done. A countdown shows in the status bar and on the Work/Train page.
   - Nothing needs collecting: the result lands on its own the next time a page paints. Walking away just means seeing it later.
   - Being *busy* does not protect you — others can still attack you mid-shift. Only the hospital blocks incoming attacks.
4. **Market** — `/market` browse and buy gear across four equipment slots — **weapon, shield, head, body** (one tab per slot) — and equip one item per slot. You see the universal wares plus your own faction's, and faction-locked items carry a "<faction> only" tag. The catalogue is 91 items: 11 starters plus five tiers that unlock at levels 3, 6, 9, 12 and 15. Click an item's art for the full details popup (all four stat deltas, flavour text, and the action that applies); 76 items have art, the rest show a per-slot icon. Gear carries signed stat deltas that sum into your effective stats; a shield trades a little speed and dexterity for defense. Costs gold and has level requirements.
5. **Battle** — `/battle` reveals one mark at a time (you cannot pick a target). Marks come from characters within 2 levels of you; if fewer than 5 eligible marks are in reach, the window widens a level at a time. The first reveal is free; rejecting a mark for another costs 10, then 20, 40… gold, and the price resets when a fight is committed. Attack the revealed mark; the fight resolves instantly in up to 10 rounds. Win as the attacker = a minted gold reward (scaled by the loser's level, not taken from their balance) + XP; a defender that wins is paid nothing. Only 6 wins over the same mark pay in any 24 hours, and later ones still count as fights. Lose = hospitalized for 30 minutes, followed (for humans) by 10 minutes in which you can be neither revealed nor attacked. For the closed test the arena also holds 36 passive **Mercenary** bots (levels 1–12): they never attack, are paid nothing when they win, and are healed back to full every 5 minutes (even in hospital, where they still cannot be fought).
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
| Release protection | 10 minutes after leaving hospital a human cannot be revealed or attacked, but can attack. **Bots are exempt** |
| Who is paid | Only a winning **attacker**. Gold and XP: nothing for a defender that wins |
| Per-victim cap | An attacker is paid for at most 6 wins over the same defender in a trailing 24 hours; later fights happen and pay 0 |
| Gold reward per win | Minted: `GOLD_REWARD_BASE`(20) + loser.level × `GOLD_REWARD_PER_LEVEL`(5) — never taken from the loser; halved past the anti-farming gap |
| XP per level-up | Level × 100 XP threshold |
| Anti-farming | XP **and** the gold reward are halved if winner's level > loser's level + 2 (`FARM_GAP`; a gap of exactly 2 is not halved) |
| Opponent search | First reveal free; each re-roll costs `REROLL_BASE`(10) × 2ⁿ gold (10, 20, 40…), counter resets when a fight commits |
| Opponent level window | Marks within **±2 levels** (`LEVEL_WINDOW`); widens one level at a time while fewer than **5** eligible marks (`MIN_ELIGIBLE_MARKS`) are in reach; "no one else to face" only when nobody is eligible at any distance |
| Bots | 36 passive, 3 per level L1–12, alternating factions, raw stats only (no gear), `is_bot`. They never act, so they are never paid; the 6-a-day cap applies to them, release protection does not. `game:restore-bots` (every 5 min) heals every hurt bot to full, hospitalized or not |
| Scheduled jobs | Two, both every 5 minutes behind one cron line: `game:regen-tick` (+1 energy, +10 HP for every character) and `game:restore-bots` (`withoutOverlapping(10)`) |
| Catalogue | 91 items: 11 starters + 80 in tiers T1–T5 (`min_level` 3/6/9/12/15); cost = 4 full shifts at the tier level × a slot factor (formula in ADR-007; the generator is `tests/Simulation/LaunchCatalogue.php`, the seed data is `database/seeders/data/items.php`); 25 occupations paying `gold_per_energy` = `min_level` |
| Train session | 5 min + 30s per level above 1 (5m at L1 → 29m30s at L50) |
| Work session | 5 min + 60s per level above 1 (5m at L1 → 54m at L50) |
| While busy | blocks Train, Work, Battle (as attacker) and Market — **not** being attacked |
| Equipment slots | weapon / shield / head / body — one equipped item per slot, deltas **sum** |
| Gear delta budget | weapons up to +10 per stat; shield/head/body up to +3, shields paying −1..−3 speed **and** dexterity |

For the full combat spec (damage formula, turn order, effective-stat aggregation, farming anti-cheat), see [.claude/adr/ADR-001-combat-hospital-leveling.md](.claude/adr/ADR-001-combat-hospital-leveling.md). For the session pacing model (duration formula, lazy resolution, the full lock), see [.claude/adr/ADR-002-timed-sessions.md](.claude/adr/ADR-002-timed-sessions.md). For the four-stat model and the four equipment slots (why agility became speed + dexterity, the miss formula, and the slot rebalance), see [.claude/adr/ADR-003-battle-stats-and-equipment-slots.md](.claude/adr/ADR-003-battle-stats-and-equipment-slots.md). For the bot opponents, their stat table and the level window, see [.claude/adr/ADR-006-bot-opponents.md](.claude/adr/ADR-006-bot-opponents.md). For the catalogue tiers, the per-item numbers, the price formula and the occupation ladder, see [.claude/adr/ADR-007-launch-catalogue.md](.claude/adr/ADR-007-launch-catalogue.md); item art conventions are in [docs/ITEM-IMAGES.md](docs/ITEM-IMAGES.md).

## Testing

Run the default test suite (321 Pest tests, 3,912 assertions as of 2026-12-13, across `tests/Feature` and `tests/Unit`, focused on service-layer logic and economy edges; ~20 s):
```bash
php artisan test
```

The suite runs on in-memory SQLite by default (`phpunit.xml`). To run it against MySQL like production, set the `DB_*` variables in your shell (they override `phpunit.xml`), e.g. `DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=cursed_battle_test DB_USERNAME=root php artisan test` — against a scratch database, never the one you play on. It passed on MySQL 8.0.42/InnoDB during the hardening pass (2026-09-30); that run has not been repeated on the launch-prep changes. `tests/Exploits/` (proofs of audit findings, including the bot-loop audit, `BotLoopTest.php`; the "flag:" ones fail on purpose until the owner decides them) and `tests/Simulation/` (the balance, catalogue and bot-curve harnesses) are bound to the Pest base in `tests/Pest.php` but deliberately absent from `phpunit.xml`'s suites, so neither `php artisan test` nor CI runs them; run them by path, e.g. `php artisan test tests/Exploits`. The balance harness has its own commands in `docs/balance/balance-report-2026-09-29.md` §9; the bot-curve and catalogue simulations are described in `docs/balance/bot-curve-2026-12-13.md` and `docs/balance/launch-catalogue-proposal-2026-12-12.md`.

**CI:** `.github/workflows/ci.yml` runs Pint and the Pest suite against MySQL 8.0 (PHP 8.3) on every push and pull request. Its steps were verified locally in a clean checkout, but it has not yet run on GitHub — the workflow is not on `origin/main` yet (the local `main` is 18 commits ahead of it).

Tests cover combat math (dodge, damage floor, KO vs tiebreak, turn order, anti-farming), economy boundaries (level gates, exact-gold purchases, item swaps), regen atomicity, and the timed-session lifecycle (duration table, nothing paid before the timer, exactly-once payout under concurrent resolves, snapshot payouts that survive the occupation being retuned or deleted mid-shift, and the busy lock on every surface). The exploit audit's four pure defects (F-06 to F-09) and the unused-routes guard each have a regression test (`ExploitDefect*Test`, `ExploitGuardsTest`, `HardeningTest`). The launch-prep work adds tests for the faction names (`FactionNamesTest`), the registration gate and verification toggle (`tests/Feature/Auth`), the catalogue guards (`CatalogueGuardsTest`: ADR-003 budgets, unique names, no dominated upgrades, faction locks, the seeded rows tied to the ADR-007 proposal), Market art (`MarketArtTest`), the level window (`OpponentServiceTest`), the bots (`BotTest`: reveal, the bot-winner reward guard, `game:restore-bots`, the schedule, no login, `.invalid` emails, the Mercenary tag, count exclusions) and production-safe seeding (`ProductionSeedingTest`). See `tests/Feature/` for specifics.

## Project status

*Last updated 2026-12-13.*

**MVP feature-complete** (Phases 0–9, plus the additions below). The launch-prep work for a first closed online test (faction names, registration gate, catalogue, bots) is built; nothing has been deployed:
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
- ✓ Faction display names via `config/factions.php`: Cinder Dominion (`faction_1`) and Tidebound Reach (`faction_2`)
- ✓ Invite-code registration gate (`REGISTRATION_INVITE_CODE`) and the `REQUIRE_VERIFIED_EMAIL` toggle (off by default)
- ✓ Launch catalogue ([ADR-007](.claude/adr/ADR-007-launch-catalogue.md)): 91 items, 25 occupations, 76 optimised item images, Market slot tabs
- ✓ Opponent level window, ±2 levels (ADR-006 open item 1)
- ✓ 36 passive Mercenary bots and the `game:restore-bots` job ([ADR-006](.claude/adr/ADR-006-bot-opponents.md))
- ✓ Production-safe, idempotent `db:seed --force` (occupations, items, bots)

**Not yet built** (deliberately deferred per project scope):
- Quests, tournaments, clans
- Live/real-time combat (current model is instant-resolve only)
- Class system, localization, monetization
- Pay-to-heal, energy cost per attack

**Not yet decided / deferred:** a win-streak reward multiplier, MENA theming. **Proposed, not accepted** (the owner has not answered its forks; none of it is built): a population gate and then NPC opponents for low-population play ([ADR-004](.claude/adr/ADR-004-population-and-opponent-pool.md)). Farming and reward controls ([ADR-005](.claude/adr/ADR-005-farming-and-reward-controls.md)) were **accepted on 2026-12-25 and are built**. The win-streak multiplier stays deferred; ADR-005 only records constraints on it. [ADR-006](.claude/adr/ADR-006-bot-opponents.md) realises the NPC idea for the closed test as `is_bot` bots; its bot-farm exposure was **accepted for the invite-only closed test only**. The per-victim cap now limits what each bot pays (6 wins a day), but one strong player can still keep many bots hospitalized (finding B-01): revisit that before registration opens beyond invited testers.

**Hardening pass (2026-09-29/30)** — verdict, blockers and open decisions are in [`docs/audits/hardening-summary-2026-09-30.md`](docs/audits/hardening-summary-2026-09-30.md):
- Exploit audit: 0 Critical, 1 High (F-01, alt-ring farming of the minted win reward), 1 Medium (F-04, repeat-victim grief), 8 Low. The four pure defects (F-06 to F-09) are fixed. F-01 and F-04 were decided by ADR-005 on 2026-12-25: the pay is capped, but a ring of several accounts still out-earns Work's XP.
- Security review: 0 Critical, 0 High, 3 Medium, 12 Low, 2 Info. Livewire patched to 3.8.10 and the unused `/storage` routes switched off; most of the rest is applied as unexecuted steps in `docs/DEPLOY.md`, and the code-side items (S-02, S-07, S-10 to S-12) wait for an owner decision.
- Balance report and simulation harness, a CI workflow, and an extended `docs/DEPLOY.md` (backups and restore test, regen-cron verification, hardened nginx, registration gate).
- **Private, invite-only playtest: conditional go** — only with registration gated, F-01 and F-04 accepted as known risks (or ADR-005 accepted), the `docs/DEPLOY.md` steps executed on a real server, and the regen cron verified to tick. **Open registration: no-go.**
- Since then (2026-12-12/13): registration is also gated in the app (`REGISTRATION_INVITE_CODE`), and the owner accepted the bot farm, a related exposure, for the closed test only (ADR-006 open item 2). F-01 and F-04 themselves were decided later (ADR-005, 2026-12-25; numbers in `docs/balance/adr-005-rerun-2026-12-25.md`). The bot-loop audit is `tests/Exploits/BotLoopTest.php`, with its numbers in `docs/balance/bot-curve-2026-12-13.md`. The "open registration: no-go" verdict stands.

**Deployment** pending. A production runbook lives in `docs/DEPLOY.md` (for reference; not yet executed).

## Design record

- **CLAUDE.md** — project identity, stack lock, architecture principle, MVP scope
- `.claude/adr/ADR-001-*` — combat formula, hospital, leveling spec + tunables
- `.claude/adr/ADR-002-*` — timed Train/Work sessions: duration formula, storage shape, lazy resolution, the full lock
- `.claude/adr/ADR-003-*` — four battle stats, four equipment slots, miss roll, item rebalance
- ADR-001 also carries dated addenda (2026-09-01 stat split, 2026-09-04 minted gold reward, 2026-12-13 bots and the level window; the last one is at the end of the file)
- `.claude/adr/ADR-004-*` — **Proposed** (2026-09-30), awaiting the owner: population gate for the playtest, persisted NPC ladder later
- `.claude/adr/ADR-005-*` — **Accepted** (2026-12-25): attacker-only payout, the per-victim cap, release protection for humans, `FARM_GAP` 2
- `.claude/adr/ADR-006-*` — **Accepted** (2026-12-12; open items resolved 2026-12-12 and 2026-12-13): passive `is_bot` opponents, the bot-winner reward guard, `game:restore-bots`, the ±2 level window, the evasive stat table
- `.claude/adr/ADR-007-*` — **Accepted** (2026-12-12): the launch catalogue (91 items in tiers T0–T5, faction locks, price formula) and the 25 occupations
- `docs/audits/exploit-audit-2026-09-29.md` — exploit audit: findings F-01 to F-10, each with a proof test, and the playtest go/no-go
- `docs/audits/security-review-2026-09-29.md` — security review S-01 to S-17, dependency audit, and the nginx/DEPLOY corrections
- `docs/balance/balance-report-2026-09-29.md` — simulated progression, combat fairness, gold flow and ring loops (data in `docs/balance/data/`, harness in `tests/Simulation/`)
- `docs/audits/hardening-summary-2026-09-30.md` — the hardening pass in one place: verdict, playtest blockers, decisions for the owner
- `docs/balance/launch-catalogue-proposal-2026-12-12.md` — the catalogue proposal ADR-007 was accepted from (numbers, parity and time-to-afford simulations)
- `docs/balance/bot-curve-2026-12-13.md` — the bot stat-curve simulation behind ADR-006's table, with the level-window and newcomer findings
- `docs/ITEM-IMAGES.md` — item art convention, which items have art, which show the fallback icon, how to regenerate
- `docs/KNOWLEDGE-BASE-UPDATE-2026-12-13.md` — the new and changed knowledge since the last Knowledge Base upload, for the owner to paste into the external doc
- `docs/DEPLOY.md` — production runbook: server, nginx, backups and restore test, regen cron and its verification, registration gate (not yet executed)
- `.claude/agents/` — specialist agents (QA, security, database, design, devops and others); roster and escalation paths in `.claude/agents/README.md`
- `.claude/plans/` — phase-by-phase build notes (Phases 0–9) and the launch-prep plan (`launch-prep.md.md`)

## Tech docs

- [Laravel 12](https://laravel.com/docs/12.x)
- [Livewire 3](https://livewire.laravel.com)
- [Pest](https://pestphp.com) — test framework
