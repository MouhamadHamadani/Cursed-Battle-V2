# Balance report — Cursed Battle V2 — 2026-09-29

Analyst: balance-analyst agent. Scope: progression pacing, combat fairness, gold flow, marginal value of stats and gear, and the alt-ring loop, measured by driving the real services.

> **Every number below comes from a simulation.** A simulated player follows a fixed, stated policy. Real players optimise differently, get bored, sleep, collude, and quit. Treat these figures as what the rules *allow*, not as what players *will do*.

Started 2026-09-29, completed 2026-09-30 on code revision `6b13759`.

## Summary

| # | finding | key number | § |
|---|---|---|---|
| 1 | Work-only levelling is slow and flat | L50 in 10,093 h (420.6 days) always-on, 529 days at 16 h/day; 12 XP/h at every level | 1a |
| 2 | A player who puts all energy into Train never levels (Train gives no XP) | still L1 after 30 days with 1,727 stat points; a 50/50 split takes 846 days to L50 | 1b |
| 3 | Losing costs nothing and the defender is paid, so attacking whatever is revealed is the fastest honest levelling once there are ≥ 20 marks, and a trap below that | naive: L50 in 747 h (N = 20) and 448 h (N = 100); N = 5 trapped 3/5 seeds (0–4 wins in about 3,030 fights) while the marks rose from L9 to L35–56 | 1c |
| 4 | Trained points dominate everything | Train + PvP ("trainer-fighter") reaches L50 in 151 h, 67× faster than Work-only; the whole best-in-slot catalogue is worth about 7.5 h of Train | 1c, 4 |
| 5 | Comparable characters never KO each other: the HP tiebreak decides, and one level is worth about 30 points of win rate | 0 KOs in 27,000 §2A fights; +1 level at equal stats: 78–82% win | 2 |
| 6 | Speed and dexterity are dominated per point; a shield's −1 speed is all-or-nothing | +4 DEX: 0.2–2 pp against +4 DEF: 16–49 pp; STR mirror with a shield: 5.9% in both roles | 2D, 4 |
| 7 | Gold has no recurring sink, and the honest PvP loop mints 2–3× Work's gold from L20 | re-rolls sink about 1% of the mint in sensible play; a Work-only L50 holds 1,408,535 gold against a 2,210-gold catalogue; the best loop nets 337–395 gold/h at L20, against Work's 168 | 3 |
| 8 | The audit's F-01 alt ring reproduces exactly, and halving does not stop it | k = 5 over 4 h: 40 wins, 935 gold (233.8/h), 2,250 XP (562.5/h); then 60 XP/h per alt (5× Work), L20 in 72 h | 5a |
| 9 | The audit's F-04 repeat victim reproduces exactly | the newcomer's combat window is 0 s; the griefer earns 24 gold/h and 60 XP/h | 5d |
| 10 | For Work to compete with a ring, a fix must cut the per-victim repeat-win yield by 80–98%, or bound k, or bound the attacker's total | k = 1: −80%; k = 5: −96%; k = 10: −98% | 5e |

Recommended tunable moves: `FARM_GAP` 5 → 2 (fairness; a small F-01 effect), and `XP_PER_ENERGY` 1 → 2 only if Work-only is meant to reach the cap in about 7 months. Everything else stays, for the reasons in §6. The structural problems (free losses, paid defenders, free unlimited attacks, repeat victims, no sinks) are rules and need an ADR. §6b–§6d give their effect sizes and the ADR-004/005 answers.

---

## 0. Question and setup

### Questions and hypotheses (stated before running)

| # | Question | Hypothesis going in |
|---|---|---|
| 1 | How long do Work-only, Train-heavy and PvP-heavy players take to reach levels 5, 10, 20, 42 and 50? | Work-only levels at about 12 XP/h, so level 50 takes more than a year. PvP levels an order of magnitude faster. |
| 2 | Is combat fair by stat gap and level gap? How often does a fight end at the round cap, and how do miss and dodge stack? | Small stat gaps swing results hard, because damage is `str − def ± level`. Level (HP) decides most round-cap fights. |
| 3 | How much gold does the best safe solo loop create per hour, and what does it sink? | Minted PvP gold beats Work at every level. Recurring sinks are close to zero. |
| 4 | Per gold and per energy, which stat and which slot is worth most? | Strength and defense dominate. Some catalogue items are strictly worse than others. |
| 5 | Do the audit's alt-ring and repeat-victim numbers hold? | Yes, they reproduce. |

### Code and runtime

- Code revision: **`6b13759`** (HEAD). The working tree differs from it only by this analysis's own untracked `docs/balance/` and `tests/Simulation/`. The draft's §1a and §2 were measured on `3b5b897`. Three code changes landed since the draft began, and none of them moves a balance number:
  - `MarketService::unequip` now refuses items the character does not own. No simulation unequips an unowned item.
  - `CombatService::resolve` now also settles the defender's due session before the fight (`CombatService.php:119-124`). Only §5b/§5c have defenders with sessions, and both were measured on `6b13759`.
  - Livewire was updated to 3.8.10. The UI layer is not exercised here.
- Runs: 2026-09-29/30. PHP 8.3.14, Laravel 12.64.0, Pest 4.7, SQLite 3.40.0 in memory (the default test DB). A subset was re-run on MySQL 8.0.42 at 127.0.0.1:33306, database `cb_scratch` (§7).
- Seeds: the combat RNG uses `Sim::SEEDS` = **101, 202, 303** (`new Randomizer(new Mt19937($seed))`, injected into `CombatService` and bound in the container). The §1c PvP runs use **101, 202, 303, 404, 505**. The reveal RNG uses seed + 1,000,003 (see harness note 1).
- Harness: `tests/Simulation/Sim.php` (clock, regen ticks, duel runner, stats helpers) and `tests/Simulation/Player.php` (policy runner). The measurement files are listed in §9, with the exact commands.

### What the harness does and does not do

The harness creates characters, decides what a simulated player clicks next, and moves the clock with `Carbon::setTestNow()`. It fires the real `RegenService::tick()` at every 5-minute boundary. Every rule is applied by the real service call: `CombatService::resolve()`, `OpponentService::find()`, `WorkService::start()`, `TrainingService::start()`, `ActivityService::resolvePending()`, `MarketService::buy()/equip()` and `LevelingService::awardXp()`. No combat, payout, XP or regen formula is re-implemented. Closed-form figures appear only as labelled cross-checks.

Deviations from production, and why none of them moves a number:

1. **Seeded reveals.** `OpponentService::find()` uses `inRandomOrder()`, which is SQLite `RANDOM()` and cannot be seeded from PHP. The harness overrides the SQL function `RANDOM()` with a seeded Mt19937 stream (`Sim::seedReveals`). The reveal procedure is unchanged; it only becomes reproducible. On MySQL, `RAND()` stays unseeded, so reveal-driven runs there match in distribution only.
2. **Outer test transaction committed.** RefreshDatabase wraps each test in one transaction, which turns every service `DB::transaction` into a SAVEPOINT. Over thousands of fights SQLite slowed from 2.3 ms to 9 ms per fight. The harness commits the outer transaction, so each service transaction is top-level, as in production. Laravel's own teardown notices this and re-migrates before the next test.
3. **Duel reset.** For the fairness and marginal-value grids, both rows are put back to their prepared state before each fight: level, full HP, stats, not hospitalized, no XP. That is setup, like `forceCreate`. `resolve()` does the rest.
4. **Event-granular player.** A policy acts at every event: a regen tick, a session ending, a hospital release. That makes it a player who is always watching, which is the upper bound. §1 adds a 16-hours-a-day variant.
5. **Exact tick boundaries.** Production cron can land up to 60 s late (`RegenService.php:34-49`). That shifts phase, not rate.
6. **Half-open windows.** `Player::run(T)` covers [0, T): nothing acts at the deadline itself. That is what "per hour" means in the exploit audit (8 laps of 30 minutes in 4 h), and it reproduces F-01 exactly (§5a).

Harness fixes made while finishing the draft (none affects a number the draft had already published):

- **Train policy.** The draft's `train` policy never trained (§1b).
- **End-of-run snapshot.** §3b and §5a read each run's final gold, XP and level after the next seed had deleted the world, and crashed. `run()` now snapshots them on return.
- **Population spread.** `Sim::population()` built levels round-robin, so N = 5 over 1..10 was really levels 1..5. It now spreads evenly (1, 3, 5, 7, 9).
- **Held marks.** A re-rolling player now keeps a still-usable held mark instead of paying to replace it on the next search, and the policy's `maxRerolls` is compared with the persisted per-search counter (`characters.opponent_rerolls`).

Pest's `--filter` mis-handles `=` (`--filter="s=0.5"` matched every sibling test), so no test name contains one. §9 lists filters that are safe.

Runtime note: `php artisan test` re-launches PHP without `-d` flags, so Xdebug (`xdebug.mode=develop` on this machine) stays on. Run the files with `php -dxdebug.mode=off vendor/bin/pest …`, which is about 4× faster and gives byte-identical output (verified).

### Rules modelled, with sources

| Rule (as coded) | Source |
|---|---|
| Damage per landed swing `= max(1, str − def + U(−attacker.level, +attacker.level))` | `CombatService.php:286-289`, `MIN_DAMAGE` `:28` |
| Miss `= min(floor(max(0, defSpd − atkSpd) / 4), 40)`; rolled only when > 0, before dodge | `CombatService.php:106-109`, `:260-271`, `MISS_CAP`/`MISS_DIVISOR` `:22,25` |
| Dodge `= min(max(0, floor(dex / 2)), 75)`; always rolled | `CombatService.php:95-98`, `:273-284`, `DODGE_CAP` `:16` |
| Turn order: higher effective speed first; a tie goes to the attacker | `CombatService.php:211-213` |
| At most 10 rounds of 2 swings; KO is checked after every swing; at the cap, higher HP wins and a tie goes to the defender | `CombatService.php:220-239`, `MAX_ROUNDS` `:13` |
| The loser is hospitalized for 30 min, whoever attacked | `CombatService.php:336`, `HOSPITAL_MINUTES` `:45` |
| Minted gold `20 + 5 × loser.level`; XP `50 + 10 × loser.level`; both halved (floored) when `winner.level > loser.level + 5`; paid to the winner **whichever side attacked**; the loser pays nothing | `CombatService.php:333-357`, constants `:40-53` |
| Attacking costs nothing; the attacker's search resets after every fight | `CombatService.php:144-167`, `:330-331` |
| Effective stats are base plus the sum of equipped deltas | `CombatService.php:70-82` |
| XP to leave level L `= 100L`; each level-up gives +10 max HP and +1 max energy, and refills HP and energy to the new max | `LevelingService.php:21-24`, `:34-55` |
| Work spends the whole bar at start; pays `energy × rate` gold and 1 XP per energy at completion; lasts `300 + 60(L−1)` s | `WorkService.php:24-27`, `:62-72`, `:114-144` |
| Train costs 5 energy, gives +1 stat at completion and no XP; lasts `300 + 30(L−1)` s | `TrainingService.php:10-12`, `:27-30`, `:56-65`, `:111-122` |
| Regen: +1 energy and +10 HP per tick, capped at max; every 5 min | `RegenService.php:17,25,57-72`; `routes/console.php:11` |
| Reveal: the first is free and uniform over non-hospitalized others; a re-roll costs `10 × 2^n` | `OpponentService.php:94-121`, `:127-130` |
| Busy blocks attacking, Market and a new session, not being attacked | `CombatService.php:156-158`, `MarketService.php:19-24`, `Character.php:97-100` |
| Occupations: Grave Digger L1–5 at 2 g/energy; Cursed Courier L3–10 at 4; Bone Merchant L8–20 at 7; Soul Broker L15+ at 12 | `OccupationSeeder.php:21-48` |
| Catalogue: 9 universal items plus one weapon per faction | `ItemSeeder.php:27-172` |
| New character: level 1, 100 gold, 100/100 HP, 10/10 energy, all four stats 5 | `2026_07_23_124510_create_characters_table.php:18-27`, `2026_09_01_100000_split_agility…php:19-20` |

---

## 1. Progression pacing

Each run starts one fresh level-1 character (migration defaults) and drives it with a `Player` policy through the real services, firing a regen tick every 5 simulated minutes. The runs go all the way to level 50, so nothing below is extrapolated: a Work-only run to L50 takes 81 s of wall time. "Always-on" means the policy acts at every event, 24 hours a day, which is the upper bound. "16 h/day" acts only between 08:00 and 24:00; sessions still finish overnight, but they are only settled at 08:00, and regen stops at the cap.

### 1a. Work-only

Policy: whenever it is idle with energy > 0, it works the whole bar at the best occupation its level allows. Deterministic, because Work draws no RNG, so one run per variant.

| variant | L5 | L10 | L20 | L30 | L42 | L50 |
|---|---|---|---|---|---|---|
| always-on | 80 h (3.3 d) | 366 h (15.2 d) | 1,558 h (64.9 d) | 3,577 h (149.0 d) | 7,090 h (295.4 d) | **10,093 h (420.6 d)** |
| 16 h/day | 116 h (4.9 d) | 518 h (21.6 d) | 2,128 h (88.7 d) | 4,746 h (197.7 d) | 9,111 h (379.6 d) | **12,705 h (529.4 d)** |

Per-level rates (always-on): XP runs at 13.2/h at L1 and settles at 12.1–12.3/h. Gold per hour is 26 (Grave Digger), 49 (Courier), 85 (Bone Merchant) and 145–146 (Soul Broker, L15+).

- **Cross-check (closed form, labelled):** reaching L50 takes Σ 100L for L = 1..49 = 122,500 XP. The run got 1,432 energy from level-up refills, which is 1,432 XP at 1 XP per energy. (122,500 − 1,432) / 12 = 10,089 h, against 10,093 h simulated. The refill amplifier is worth about 1.2% of Work-only levelling time.
- Work pays `rate × 12` gold/h at every level, as ADR-002 §1 says. The timer never binds (0 capped ticks when always-on).
- The 16 h/day player loses **31,314 regen ticks** to a full bar overnight. That is the whole difference between 420 and 529 days.
- A Work-only character reaches L50 holding **1,408,535 gold** it had nothing to spend on, against a catalogue that costs 2,210 (§3).

### 1b. Train-heavy

Deterministic, because neither Train nor Work draws RNG, so there is one run per variant and no percentiles. Data: `docs/balance/data/progression-train.md`.

> **Harness fix found while finishing this section.** The draft's `train` policy ("train if energy ≥ 5, else work whatever is left") never trained. At level 1 a Train session and a regen tick both last 5 minutes, so it worked every 1–2 energy the moment it arrived, and the bar never reached 5 again. In a 48 h probe it ran 6 Train sessions and 459 Work shifts, so 95% of its energy went to Work. The policy now acts in 5-energy chunks (`Player::trainOrWork`). No draft number depended on the old policy.

**The literal Train-heavy player never levels.** Policy: train every 5-energy chunk (rotating STR/DEF/SPD/DEX), and work only energy Train cannot absorb, meaning only when the bar is full. Below level 42 a Train session (5–25 min) is shorter than the 25 minutes of regen it costs, so the bar never fills and nothing is ever worked. Train gives no XP (`TrainingService.php:111-122`; ADR-001 §Leveling), so the only XP source is idle.

| fresh L1 character, 720 h (30 days) always-on | result |
|---|---|
| level | **1** |
| lifetime XP | 10 (the one full starting bar, worked at t = 0) |
| stat points | 1,727 (57.6 per day) |

So "time to L5/L10/L20/L42/L50" is **never** for this player. The level-42 crossover (ADR-002 §1) cannot bind for a pure trainer, because it never reaches L42. It binds only for a character that got there some other way. Measured on characters raised to each level through the real XP seam (24 h warm-up, then 7 days):

| level | Train session | stat points/day (sim) | closed form `min(57.6, 86400/dur)` | energy worked/day (Train cannot absorb it) |
|---|---|---|---|---|
| 1–41 | 5.0–25.0 min | 57.6 | 57.6 | 0 |
| 42 | 25.5 min | 56.3 | 56.5 | 7.3 |
| 43 | 26.0 min | 54.9 | 55.4 | 14.9 |
| 45 | 27.0 min | 52.6 | 53.3 | 23.1 |
| 50 | 29.5 min | 47.0 | 48.8 | 59.0 |

- The crossover is exactly where ADR-002 says: the timer overtakes the 25-minute energy cost at L42 (`300 + 30·41 = 1,530 s`). Past it, stat gain falls to 47/day at L50.
- The simulation is 0.2–1.8 points/day below the closed form, and that gap is the leftover Work. A full-bar shift blocks Train for its duration (54 min at L50, about 1.8 sessions a day).
- The brake is mild. Even at L50 a trainer banks 82% of the pre-crossover rate.

**Train-heavy that still levels (split policy).** Policy: act in 5-energy chunks, train while Train's share of spent energy is ≤ s, otherwise work the whole bar. Train-heavy is then a choice of s. Stat points shown are the points held on reaching each level.

| variant | L5 | L10 | L20 | L30 | L42 | L50 |
|---|---|---|---|---|---|---|
| Work-only (§1a, s = 0) | 80 h (3.3 d) | 366 h (15.2 d) | 1,558 h (64.9 d) | 3,577 h (149.0 d) | 7,090 h (295.4 d) | 10,093 h (420.6 d) |
| s = 0.5, always-on | 163 h (6.8 d) | 741 h (30.9 d) | 3,141 h (130.9 d) | 7,201 h (300.0 d) | 14,264 h (594.3 d) | **20,302 h (845.9 d)** |
| stat points held | 200 | 900 | 3,800 | 8,700 | 17,220 | 24,500 |
| s = 0.5, 16 h/day | 237 h (9.9 d) | 1,045 h (43.5 d) | 4,294 h (178.9 d) | 9,547 h (397.8 d) | 18,345 h (764.4 d) | **25,641 h (1,068.4 d)** |
| s = 0.75, always-on (stopped at L30) | 329 h (13.7 d) | 1,490 h (62.1 d) | 6,306 h (262.8 d) | 14,451 h (602.1 d) | not run | not run |
| stat points held | 598 | 2,698 | 11,398 | 26,100 | — | — |

- **Levelling time scales as 1/(1 − s).** s = 0.5 takes 2.01× the Work-only time at every level, and s = 0.75 takes 4.04× at L30. That follows from Work XP being the only XP here, at 1 XP per energy (`WorkService.php:116`). The 0.75 run was stopped at L30 to keep it under 4 minutes of wall time. By the same scaling, L50 would take about 40,400 h (4.6 years).
- Stat points accrue at 57.6 × s per day (29.0 at s = 0.5; 43.4 at s = 0.75), flat across levels, because both activities are energy-bound below L42.
- The 16 h/day variant loses 64,056 regen ticks to a full bar overnight, and levels 26% slower.
- **Stats dwarf level.** A 50/50 player reaching L10 holds 900 points (about 225 per stat). By §2A/§2B, one level is worth 10 HP and +1 in every stat is worth about 40 points of win rate at low level. Closed-form cross-check (labelled, not simulated): against an untrained level-50 character (590 HP, 5 in every stat), a hit lands for about `225 − 5 = 220`, so three hits end the fight. The reply is floored at 1 damage, and the level-50 character misses 40% of its swings (`(230 − 5)/4`, capped). No untrained character can beat this player. §1c's trainer-fighter measures the same effect in play. One point per stat is worth more than one level, and a day of Train gives 57.6 points. **Level is a weak axis of power and trained points are the strong one** (see §4).

### 1c. PvP-heavy

Setup (`tests/Simulation/PvpProgressionSimTest.php`; data `docs/balance/data/progression-pvp-*.md`): a fresh level-1 main against **N passive characters** with default 5/5/5/5 stats, spread evenly over a level band (1..10 unless stated). Five seeds per cell (101, 202, 303, 404, 505), a fresh world per seed, and runs capped at 2,000 simulated hours or level 50. Every stochastic figure is median (p10–p90) over the five runs, with [runs that reached it].

> **A passive population is a modelling assumption.** A real population logs in, trains, levels and attacks back. The marks here never act. They are not static, though. **A defender that wins is paid exactly like an attacker**: 20 + 5 × loser level gold and 50 + 10 × loser level XP (`CombatService.php:333-357` pays `$winner`, whatever its role). Every fight the main loses levels the marks. That is the real rule, not a harness artefact, and it is the mechanism behind the trap below.

**Policy ladder.** Each rung changes one thing:

| policy | rule |
|---|---|
| naive | attack whatever is revealed, at any HP > 0; never re-roll; work whenever it cannot fight |
| naive+hp | + attack only at full HP |
| selective | + re-roll a mark above its own level (≤ 3 re-rolls per search, real gold: 10, 20, 40); decline a mark still above it and work instead |
| best | + work only when the energy bar is full, so a shift never blocks a fight |
| trainer | naive+hp, but energy goes to Train (strength/defense alternating), never to Work |

**Time to level, N = 20, marks at levels 1..10** (hours; Work-only is deterministic):

| policy | L5 | L10 | L20 | L30 | L50 | level at 168 h, per seed | win % | marks' top level at end |
|---|---|---|---|---|---|---|---|---|
| Work-only (§1a) | 80 | 366 | 1,558 | 3,577 | 10,093 | 6 | — | — |
| naive | 23 (15–30) | 38 (32–46) | 89 (82–100) | 206 (183–211) | **747 (687–767)** | 29/27/28/27/27 | 63.1 | 31–35 |
| naive+hp | 23 (15–26) | 42 (37–48) | 113 (110–119) | 310 (305–315) | 1,231 (1,229–1,235) | 23 ×5 | 96.7 | 10–11 |
| selective | 80 (52–80) | 245 (148–323) | 316 (220–394) | 515 (418–591) | 1,438 (1,343–1,514) | 7/6/7/6/17 | 99.8 | 10 |
| best | 81 (52–81) | 176 (136–297) | 224 (182–344) | 322 (279–443) | **640 (599–763)** | 8/6/15/6/19 | 99.8 | 10 |
| **trainer** | 5 (4–5) | 8 (8–9) | 38 (38–39) | 86 (83–89) | **151 (149–156)** | 50 ×5 | 99.6 | 10 |

All 25 runs in this table reached L50 [5/5].

- **Losing costs nothing, so the naive player out-levels the careful ones.** A loss costs 30 minutes out of combat. Work stays open (ADR-001 §Hospital), and the loser's gold is never touched (ADR-001 addendum). Throwing fights at any HP gives the most fights, and the few wins among them are worth more than the time spent waiting. The HP guard alone (naive+hp) costs 65% more time to L50. The guard makes the main work whenever it cannot fight, and a shift blocks the next fight.
- **The selective policy is slow early because declining a mark is sticky.** The search's re-roll counter resets only on a committed fight (`CombatService.php:330-331`). A held mark stays the free reveal until someone hospitalizes it (`OpponentService.php:50-68`). After three paid re-rolls, a main that declines is stuck with that mark and an 80-gold next re-roll. It works until its own level reaches the mark's. So it reaches L5 at exactly the Work-only time (80 h) with 0% combat XP, and declines 1,000–2,000 times per run. In a live population other players would hospitalize the held mark and free the reveal, so this delay is partly an artefact of a passive model.
- **Trained points beat everything else by an order of magnitude.** The trainer reaches L50 in **151 h (6.3 days)**, against 747 h for naive and 10,093 h for Work-only, **67× faster than Work-only**. After a few hours of Train it wins 99.6% of fights, KOs its marks, and fights 15 times an hour, with the passive marks' 30-minute hospital cycle as the only limit. This is the "strong player pulls away" case. Energy put into stats compounds through free PvP XP. Energy put into Work buys gold that has no use (§3) plus 1 XP per energy.

**The naive trap, and why it depends on N** (naive and selective, marks at levels 1..10):

| N | policy | L5 | L10 | L20 | L50 | level at 168 h, per seed | win % (median) | marks' top level at end, per seed | XP the main's losses minted to the marks |
|---|---|---|---|---|---|---|---|---|---|
| 5 | naive | 53 (32–77) | 339 (113–363) | 1,531 (458–1,555) | not reached [0/5] | 7/7/18/9/6 | **0.1** | **36/36/56/44/37** | 306,865–716,025 |
| 10 | naive | 36 (26–36) | 61 (56–63) | 116 (114–119) | not reached [0/5]; L44–47 at 2,000 h | 24/25/25/25/25 | 27.3 | **52–54** | 1,091,185–1,109,265 |
| 20 | naive | 23 (15–30) | 38 (32–46) | 89 (82–100) | 747 (687–767) | 29/27/28/27/27 | 63.1 | 31–35 | 368,980–424,915 |
| 100 | naive | 25 (22–29) | 47 (44–51) | 93 (92–98) | 448 (443–450) | 29/28/28/29/28 | 76.5 | 16–17 | 223,960–228,480 |
| 5 | selective | 80 (71–80) | 291 (207–296) | 365 (283–369) | 1,527 (1,438–1,530) | 13/7/6/7/6 | 99.7 | 9 | ≤ 820 |
| 20 | selective | 80 (52–80) | 245 (148–323) | 316 (220–394) | 1,438 (1,343–1,514) | 7/6/7/6/17 | 99.8 | 10 | ≤ 820 |
| 100 | selective | 80 (80–80) | 178 (149–232) | 250 (220–304) | 1,380 (1,344–1,427) | 6/17/6/6/6 | 99.8 | 10 | ≤ 940 |

- **At N = 5 the naive policy is a trap in 3 of 5 seeds** (101, 202, 505). Those mains won 0, 1 and 4 fights out of about 3,030. After the first week they levelled at exactly the Work-only rate (12.2 XP/h, 0% combat XP from L5 on) and ended at L22 at 2,000 h, the same as Work-only. Meanwhile their losses minted 306,865–310,905 XP and 144,298–146,338 gold to the five marks, which climbed from level 9 to 35–37. The mechanism: a loss pays the defender, so five marks absorb all the XP and pull ahead faster than the main can catch up. The other two seeds (303, 404) got enough early wins to keep pace for a while, ended at L34/L28, and still lost the race (marks at L56/L44). A fresh character is always behind: at L1 every landed swing does exactly 1 damage, so an equal-level fight is usually an HP tie, and ties go to the defender (`CombatService.php:236-239`).
- **At N = 10 the trap is delayed, not avoided.** The main escapes early (L20 at 116 h, far ahead of Work), but its losses mint about 1.1 M XP to ten marks, which reach L52–54. From L30 on its XP rate collapses to 50/h (25.6% wins), and it ends at L44–47 at the 2,000 h cap.
- **The trap disappears as N grows**, because the XP a loss mints is spread across more marks. At N = 20 the marks still reached L31–35 but the main kept ahead. At N = 100 they reached only L16–17. The **draft's 2-seed N = 5 run** (4 wins in 11,973 fights for seed 101) used a population built round-robin as levels 1..5, not spread over 1..10. The mechanism was the same.
- The selective policy never feeds the marks (≤ 940 XP in total), because it almost never loses. Its early game is Work-paced at every N.

**Sensitivity to the population's level band** (N = 20):

| band | policy | L5 | L10 | L20 | L50 | win % | marks' top level at end |
|---|---|---|---|---|---|---|---|
| 1..3 | naive | 8 (6–10) | 13 (12–17) | 54 (52–57) | 556 (538–581) | 73.7 | 30–35 |
| 1..10 | naive | 23 (15–30) | 38 (32–46) | 89 (82–100) | 747 (687–767) | 63.1 | 31–35 |
| 1..20 | naive | 46 (27–52) | 104 (71–111) | 189 (158–201) | 1,344 (1,298–1,488) | 41.8 | 40–44 |
| 1..3 | selective | 6 (3–9) | 17 (15–22) | 132 (130–137) | 1,722 (1,716–1,731) | 99.8 | 3 |
| 1..10 | selective | 80 (52–80) | 245 (148–323) | 316 (220–394) | 1,438 (1,343–1,514) | 99.8 | 10 |
| 1..20 | selective | 80 (76–80) | 366 (299–366) | 1,272 (924–1,393) | not reached by 2,000 h [1/5] | 99.3 | 20 |

A newbie server (marks at levels 1..3) is fastest for the first 10 levels (L10 in 13–17 h). A wide band slows both policies: the naive one because it feeds the high marks, the selective one because more marks sit above it. With marks up to level 20, the selective main is pure Work until about L15 (0% combat XP through L15) and matches Work-only to L10 exactly (366 h).

**Level-gap halving caps the PvP loop against a static population.** Once the main passes the top mark by more than `FARM_GAP` (5), every win pays half (`CombatService.php:340-357`). The reward is then fixed by the marks' levels, while each level costs 100L XP (`LevelingService.php:21-24`). So XP/h goes flat and hours per level grow linearly with level. Per level band, median over runs (N = 20, levels 1..10):

| band | best: XP/h (halved share of wins) | naive N = 100: XP/h | trainer: XP/h | Work-only XP/h |
|---|---|---|---|---|
| L5→L10 | 36.9 (22%) | 165.1 (22%) | 1,088 (12%) | 12.2 |
| L10→L15 | 432.7 (56%) | 312.0 (75%) | 626 (65%) | 12.2 |
| L15→L20 | 263.3 (99%) | 296.5 (98%) | 410 (99%) | 12.2 |
| L20→L30 | 252.3 (100%) | 290.0 (100%) | 525 (100%) | 12.1 |
| L30→L42 | 246.4 (100%) | 285.5 (100%) | 1,325 (100%) | 12.1 |
| L42→L50 | 248.6 (100%) | 306.3 (100%) | 1,080 (100%) | 12.1 |

- Closed-form ceiling (labelled): each mark can be beaten at most twice an hour (the 30-minute stay), and a halved win over a level-m mark pays `floor((50 + 10m)/2)` XP and `floor((20 + 5m)/2)` gold. For 20 marks at levels 1..10 that caps a main at **2,100 XP/h and 940 gold/h**. The HP-guarded best loop gets 12% of the XP cap: it is limited by its own HP regen and by Work shifts. The trainer, which KOs cleanly, gets up to 63%.
- So against a fixed population, halving does not stop PvP. It turns the curve linear in level instead of accelerating. Even fully halved, the best loop earns about 250 XP/h, **20× Work's 12 XP/h**.

**The level-up refill amplifier.** Each level-up refills HP and energy to the new maximum (`LevelingService.php:47-50`). Its size depends on how fast a player levels, not on how many levels are gained.

| player | refill energy | as % of regen energy over the run | refill HP | as % of regen HP |
|---|---|---|---|---|
| Work-only (§1a) | 1,432 | 1.2% | — | — |
| naive, N = 20 | 1,430 | 16.0% | 9,791 | 10.9% |
| naive, N = 100 | 1,431 | 26.6% | 10,760 | 20.0% |
| best, N = 20 | 762 (refills landing on an already-full bar are lost) | 9.9% | 1,341 | 1.7% |
| trainer, N = 20 | 617 | 34.1% | 601 | 3.3% |

Refill energy is about the same total on any path (about Σ max_energy over the levels gained), because the bar is usually low at a level-up. A PvP levels 13–67× faster, so the same refill is 16–34% extra energy, against 1.2% for Work-only. For the trainer that is a third more Train. The alt-assisted version is in §5c.

**Catalogue buy-out** (2,210 gold and level 8, the whole faction catalogue), per seed: Work-only 227 h; naive N = 20 27–40 h; naive N = 100 35–46 h; selective/best 124–227 h; **trainer 8–9 h**.

---

## 2. Combat fairness

All fights in this section go through the real `resolve()`, with both fighters at full HP. Each cell pools 3 seeds (101, 202, 303). Win rates show the pooled rate, a 95% Wilson interval, and the range across the three seeds.

### 2A. Win rate by uniform stat gap, at equal level

Setup: the attacker has 15 + gap in all four stats; the defender has 15/15/15/15. Same level, full HP, no gear. n = 1,500 fights per row.

**Level 5 (140 HP each)**

| gap | attacker win [95% CI] (seed range) | KO | round cap | attacker HP lost, median (p10–p90) |
|---|---|---|---|---|
| −8 | 0.0% [0.0–0.3] (0.0–0.0) | 0% | 100% | 78 (64–91) |
| −4 | 0.1% [0.0–0.4] (0.0–0.2) | 0% | 100% | 40 (28–53) |
| −2 | 0.9% [0.6–1.6] (0.2–1.8) | 0% | 100% | 27 (19–37) |
| −1 | 11.7% [10.2–13.5] (10.0–13.8) | 0% | 100% | 21 (15–29) |
| 0 | 45.9% [43.4–48.5] (44.2–48.0) | 0% | 100% | 17 (12–24) |
| +1 | 85.9% [84.0–87.5] (84.6–87.0) | 0% | 100% | 14 (10–19) |
| +2 | 98.8% [98.1–99.2] (98.2–99.4) | 0% | 100% | 12 (9–15) |
| +4 | 100.0% [99.7–100] (100–100) | 0% | 100% | 9 (8–10) |
| +8 | 100.0% [99.7–100] (100–100) | 0% | 100% | 9 (7–10) |

**Level 30 (390 HP each)**

| gap | attacker win [95% CI] (seed range) | KO | round cap | attacker HP lost, median (p10–p90) |
|---|---|---|---|---|
| −8 | 2.9% [2.1–3.8] (2.0–4.0) | 0% | 100% | 120 (73–172) |
| −4 | 18.1% [16.2–20.1] (15.4–20.0) | 0% | 100% | 94 (55–143) |
| −2 | 31.4% [29.1–33.8] (30.0–32.2) | 0% | 100% | 83 (46–128) |
| −1 | 40.9% [38.4–43.4] (39.0–44.0) | 0% | 100% | 78 (42–119) |
| 0 | 50.3% [47.8–52.9] (47.8–52.2) | 0% | 100% | 74 (37–115) |
| +1 | 60.6% [58.1–63.0] (59.6–61.6) | 0% | 100% | 69 (34–106) |
| +2 | 68.9% [66.5–71.2] (67.2–71.6) | 0% | 100% | 65 (32–101) |
| +4 | 81.2% [79.1–83.1] (79.0–83.6) | 0% | 100% | 54 (27–89) |
| +8 | 95.8% [94.7–96.7] (94.8–97.0) | 0% | 100% | 41 (18–67) |

Reading:
- **Not one of these 27,000 fights ended in a KO.** When `str − def` is 0 on both sides, a landed swing averages about L/4 damage (the ±level roll, floored at 1). Ten swings cannot empty a pool of `100 + 10(L−1)` HP. Every fight is decided by the round-cap HP comparison.
- **At low level a single stat point decides the fight.** At level 5, +1 in each stat takes the attacker from 46% to 86%, and +2 to 99%. The ±level variance is too small to overcome a deterministic 1-point damage edge over 10 rounds. At level 30 the same +1 is worth about 10 points of win rate, because the ±30 roll is noise that swamps it. So **low-level PvP is close to deterministic, and high-level PvP is mostly dice**, for the same stat gap.
- The equal-stat mirror is 46–50% for the attacker, not 50%. An exact HP tie goes to the defender (`CombatService.php:238`), and at level 5 ties are common.

### 2B. Win rate by level gap, at equal stats

Setup: the lower fighter is level 10; the higher is level 10 + gap. Both have identical stats, full HP (`100 + 10(L−1)`) and no gear. n = 1,200 fights per cell.

| gap | levels | higher wins as attacker, untrained 5/5/5/5 | as defender | higher wins as attacker, trained 20/20/20/20 | as defender | KO share |
|---|---|---|---|---|---|---|
| 0 | 10 v 10 | 48.5% [45.7–51.3] | 51.5% | 47.3% [44.5–50.2] | 52.7% | 0% |
| 1 | 11 v 10 | **78.3%** [75.9–80.6] | 81.5% | **80.3%** [78.0–82.5] | 82.3% | 0% |
| 2 | 12 v 10 | 94.2% [92.7–95.4] | 96.2% | 95.5% [94.2–96.5] | 96.3% | 0% |
| 3 | 13 v 10 | 99.2% [98.5–99.5] | 99.3% | 99.3% [98.7–99.7] | 99.8% | 0% |
| 5 | 15 v 10 | 100.0% [99.7–100] | 100.0% | 100.0% | 100.0% | 0% |
| 8, 12, 20 | — | 100.0% | 100.0% | 100.0% | 100.0% | 0% |

Seed ranges are within ±3 points of the pooled rate in every cell (full table: `docs/balance/data/fairness-2B.md`). The lower fighter's HP loss grows with the gap, from a median of 30 at gap 0 to 79 at gap 20 (untrained). The higher fighter's ±level roll hits harder, because rolls below 1 are floored.

Reading: **at equal stats, one level is worth 30 points of win rate and three levels make the fight a certainty.** The cause is the round-cap tiebreak (`CombatService.php:236-239`). When `str − def` is equal on both sides, no fight ends in a KO, so the winner is whoever has more HP left after 10 rounds. Each level adds 10 max HP (`LevelingService.php:13`), which is more than the round-to-round spread in damage taken. Stats do not grow with level, but in the tiebreak HP matters just as much. Together with §2A, this means **level beats a stat gap of about 1 point per level at level 10**. It is also why a higher-level player can farm anyone below them with certainty (§5).

### 2C. Miss and dodge stacking

Setup: level 10. The attacker is 20/15/5/5 (str/def/spd/dex). The defender is 20/15/SPD/DEX. The grid adds points to the defender only, so it measures the mechanic, not a fair build; §2D compares builds at equal points. n = 1,500 fights per cell.

Share of the **attacker's** swings that whiff (miss or dodge):

| defender | dex 5 (2%) | dex 40 (20%) | dex 80 (40%) | dex 120 (60%) | dex 150 (75% cap) |
|---|---|---|---|---|---|
| spd 5 (miss 0%) | 2.0% | 19.7% | 39.9% | 60.3% | 74.9% |
| spd 45 (10%) | 11.6% | 28.4% | 46.4% | 64.8% | 78.1% |
| spd 85 (20%) | 21.6% | 36.1% | 52.4% | 68.5% | 80.2% |
| spd 125 (30%) | 31.5% | 44.0% | 58.1% | 72.5% | 82.5% |
| spd 165 (40% cap) | 41.7% | 52.2% | 64.3% | 76.2% | **84.8%** |

Attacker win rate (seed range):

| defender | dex 5 | dex 40 | dex 80 | dex 120 | dex 150 |
|---|---|---|---|---|---|
| spd 5 | 49.3% (48.0–50.6) | 28.9% (24.6–32.4) | 14.0% (13.6–14.4) | 4.1% (4.0–4.2) | 1.1% (0.8–1.4) |
| spd 45 | 38.5% (37.4–39.6) | 23.8% (21.4–25.8) | 11.7% (10.4–13.0) | 2.7% (1.8–3.6) | 0.7% (0.2–1.2) |
| spd 85 | 27.5% (25.2–30.2) | 16.0% (14.2–19.0) | 8.2% (6.2–9.8) | 2.6% (2.4–3.0) | 0.8% (0.6–1.0) |
| spd 125 | 18.9% (16.6–20.8) | 11.3% (9.6–13.6) | 5.3% (3.6–6.8) | 1.1% (1.0–1.2) | 0.1% (0.0–0.2) |
| spd 165 | 13.5% (11.6–15.0) | 8.1% (7.0–9.4) | 3.9% (3.0–4.6) | 0.7% (0.6–0.8) | 0.5% (0.2–0.8) |

- The measured whiff share matches the closed-form cross-check `1 − (1 − miss)(1 − dodge)` in every cell, to within 0.8 points. That gap is sampling noise at about 30,000 swings per cell. The two rolls stack multiplicatively, and the worst case is **84.8%**, the 85% that ADR-003 §2 designed for. The code does what the ADR says.
- **Every cell ended at the round cap (100%).** With `str − def = 5` and 190 HP, no fight reaches a KO even with zero evasion. So evasion does not stall fights. The round cap already ends all of them, and evasion only changes who has more HP left. The defender's median HP loss falls from 58 (p10–p90: 39–80) with no evasion to 7 (0–22) at the stacked cap.
- The 40% miss cap is **not** what makes evasion strong; dexterity is. 35 extra points of dexterity (dex 40) cut the attacker from 49% to 29%. 40 extra points of speed (spd 45) cut it only to 39%. That is because speed buys 1% miss per 4 points of deficit, while dexterity buys 1% dodge per 2 points.

### 2D. Builds at equal stat points

Setup: level 10, no gear, base 5/5/5/5 plus P trained points. STR puts all P into strength; BRUISER splits P between str and def; EVASION splits P between spd and dex; DEX puts all P into dex; BALANCED puts P/4 into each stat. Each build fought every build in both roles, n = 900 per ordered pair. Win rates below are averaged over the 10 pairings (5 opponents × 2 roles).

| build | P = 20 (≈ 8 h of Train) | P = 80 (≈ 1.4 days) | P = 320 (≈ 5.6 days) |
|---|---|---|---|
| STR | 80.0% | 80.0% | 69.4% |
| BRUISER (str+def) | 80.0% | 80.0% | **74.9%** |
| BALANCED | 49.9% | 50.0% | 52.5% |
| EVASION (spd+dex) | **19.5%** | **17.5%** | 33.5% |
| DEX | 20.6% | 22.5% | 19.7% |

(Days of Train assume 57.6 points a day, the always-on cap of 288 energy a day at 5 energy per point.)

- **Pure evasion is dominated at every tested budget.** At P = 20 and P = 80, EVASION and DEX lose 100% of fights to STR, BRUISER and BALANCED in both roles (full matrices in `docs/balance/data/fairness-2D.md`). At P = 80, an EVASION build has 22% dodge and 10% miss (about 30% whiff), while STR hits for `85 − 5 ± 10` = about 80 and KOs a 190-HP target in 3 landed swings.
- **Strength decides who KOs.** A STR mirror at P = 80 is 94.3% for the attacker and 0% round cap: the attacker strikes first on a speed tie (`CombatService.php:211`), and 3 hits end it. Initiative is worth about 45 points of win rate in a glass-cannon mirror.
- **The attacker/defender asymmetry flips with the build.** In round-cap mirrors (BRUISER, EVASION, DEX, BALANCED) the defender wins about 50–55%, because an exact HP tie goes to the defender. In KO mirrors the attacker wins up to 98%, because a speed tie lets the attacker swing first.
- Evasion only becomes competitive when stats are very high (P = 320: dodge 42%, miss vs a 5-speed attacker 40%). Even there DEX-only stays at 20%, because dodge caps at 75% only at dex 150 and gives no damage.

---

## 3. Gold flow

Data: `docs/balance/data/economy-3a.md`, `economy-3b.md`, plus the per-seed lines of §1c and §5.

### 3a. Sources and sinks, as coded

| flow | rule | size |
|---|---|---|
| **Work** (source) | pays `energy × rate` when the shift ends (`WorkService.php:114-144`); energy-bound, so the timer never binds (§1a) | 24 / 48 / 84 / 144 gold/h (Grave Digger / Cursed Courier / Bone Merchant / Soul Broker; ADR-002 §1) |
| **Combat mint** (source) | **every fight mints** `20 + 5 × loser.level` to the winner, whichever side attacked. It is halved past `FARM_GAP`, and the loser pays nothing (`CombatService.php:333-357`). | 25 gold (level-1 loser) to 270 (level-50 loser) per fight |
| **Market** (one-time sink) | one copy of each item, level- and faction-gated, no resale (`MarketService.php:32-68`) | 10 items per faction, **2,210 gold**, highest gate L8 (`ItemSeeder.php`) |
| **Re-rolls** (the only recurring sink) | `10 × 2^n` within a search; a committed fight resets it (`OpponentService.php:127-130`, `CombatService.php:330-331`) | 10 + 20 + 40 = 70 gold for three |
| anything else | none: no repairs, consumables, hospital fees or player trade | 0 |

Because a fight mints whoever wins, gold enters the world even when the attacker loses. The naive N = 5 player's losses alone minted 144,298–346,305 gold into its passive marks' balances (§1c).

### 3b. Gold and XP per player-hour: the best safe solo loop against Work

Setup: a main starts at level L with the gold a Work-only character holds on reaching L (G(L): 100 / 3,500 / 22,597 / 166,623 / 460,623 at L1 / 5 / 10 / 20 / 30). It plays 12 hours against N passive peers spread evenly over L−5..L+5. Each peer carries the honest stat curve H(level), the points a 50/50 Train/Work player holds (200 / 900 / 3,800 / 8,700 at L5 / 10 / 20 / 30; §1b). **Best loop** = the §1c "best" policy: fight at full HP, re-roll a mark above its own level while one re-roll costs no more than a win pays (`20 + 5L`), decline one still above, and work only when the bar is full. Three seeds, median (p10–p90). **Ceiling** = a main that one-shots every peer and is never hurt, i.e. what the pool allows. Every window starts with a full bar (the level-up refill), which lifts all rows by the same small amount; the Work-only reference shows it. Net = minted + Work − re-roll spend.

| start level | Work-only: net gold/h · XP/h | best loop, N = 20: net gold/h · minted · XP/h | best loop, N = 100: net gold/h · minted · XP/h | ceiling, N = 20: net gold/h · XP/h |
|---|---|---|---|---|
| 1 | 27.0 · 13.5 | 24.8 (23.6–32.4) · 2.1 · 18.4 | 23.3 (21.3–23.3) · 0.0 · 12.9 | 1,088.8 · 1,915 |
| 5 | 52.0 · 13.0 | 51.3 (51.0–81.4) · 9.2 · 33.7 (31.7–121.0) | 52.2 (49.8–52.5) · 9.6 · 34.5 | 1,463.8 · 2,449 |
| 10 | 92.8 · 13.3 | 104.1 (95.4–156.8) · 23.8 · 64.3 (45.7–195.5) | 104.9 (96.6–190.7) · 22.1 · 61.0 (44.3–254.0) | 2,075.1 · 3,427 |
| 20 | 168.0 · 14.0 | **337.3 (323.7–353.3) · 196.3 · 426.3** (403.1–447.1) | 175.4 (160.4–184.1) · 42.9 · 102.1 | 3,061.8 · 5,107 |
| 30 | 175.0 · 14.6 | **484.6 (466.1–504.7) · 320.3 · 678.0** (646.3–723.7) | 291.9 (240.9–412.5) · 129.6 · 284.1 | 3,563.6 · 5,988 |

**Price-blind variant.** Same loop, but a rich main keeps re-rolling up to 10 times a search whatever the price. Gold is idle, so this is a plausible player.

| start level | N = 20: net gold/h · XP/h | N = 100: net gold/h · XP/h | N = 5: net gold/h |
|---|---|---|---|
| 10 | 169.9 (146.1–193.0) · 229.9 | 190.3 (161.0–207.7) · 302.3 | −755.9 |
| 20 | 337.3 (323.7–353.3) · 426.3 | 395.1 (370.3–416.6) · 492.3 | −687.1 |
| 30 | 484.6 (466.1–504.7) · 678.0 | 442.6 (434.5–459.5) · 756.8 | −633.6 |

It escapes the sticky decline and earns **2.0–2.5× Work's gold and 23–52× its XP** from L10 up. In a 5-peer pool it is a disaster. Once the two or three peers at or below its level are in hospital, every reveal is ineligible, and it pays all ten escalating re-rolls (10,230 gold) for a search that finds nothing. So the honest loop's income sits between Work (floor) and roughly 2.5–3× Work's gold and 50× its XP (L20–L30). The re-roll pricing, not the fight, decides where in that band a player lands.

- **At levels 1–10 the honest solo loop is barely better than Work.** Against peers on the same stat curve, a level-L main beats only those below it, and an equal-level fight is close to a coin flip that ties go to the defender (§2A). At L1 every hit does exactly 1 damage, so an equal fight is an HP tie. Once a search's cheap re-rolls are spent on marks above it, the main is stuck with a mark it cannot beat until Work lifts its level (the sticky-decline effect of §1c). The p90 cells show what an unstuck run earns: 81–191 gold/h and 121–254 XP/h at L5–L10.
- **From level 20 the loop mints real money:** 2.0–2.8× Work's gold and 30–46× its XP at N = 20. The N = 100 runs earn less only because they got stuck earlier in the window; their p90 shows the same scale.
- **The pool is the ceiling.** A main that wins everything is capped at 2 wins per peer per hour, so it mints 824–2,875 gold/h at N = 20 and 3,324–8,964 at N = 100. The alt ring (§5) is this ceiling with the peers owned by the player.
- **An untrained main among trained peers earns nothing from PvP** (0% wins from L10 up in every seed). It is a Worker who wastes 1–13 gold/h on re-rolls.

### 3c. What a player can buy with it: the catalogue buy-out, by route

| route | owns the whole faction catalogue (2,210 gold and L8) after |
|---|---|
| Work-only (§3a data, always-on) | 227 h (9.5 days) |
| naive PvP, N = 20 / N = 100 (§1c) | 27–40 h / 35–46 h |
| selective or best PvP, N = 20 (§1c) | 124–227 h |
| trainer-fighter, N = 20 (§1c) | 8–9 h |
| 5-alt ring / 10-alt ring (§5a) | 7.8–8.4 h / 4.5–4.8 h |

Against the §3b rates, the single most expensive item (Cursed Blade, 600) is under 2 hours of the level-20 honest loop, and the whole catalogue is about 6.5 hours.

### 3d. Recurring sink against the mint

| measurement | minted | re-roll spend | ratio |
|---|---|---|---|
| §3b runs without the price-blind main (the preceding run of the same file; its rows are byte-identical to the final run's) | 1,491,088 | 12,970 | **0.87%** |
| all final §3b runs, including the price-blind main | 1,547,727 | 134,760 | 8.7% (90% of it is the price-blind main's futile 10-re-roll searches in 5-peer pools) |
| §1c selective and best runs (35 runs, each to L50 or 2,000 h) | 35,263–51,406 per run | 70–890 per run | 0.15–1.9% |
| §5 alt ring | any | 0 (a closed ring never re-rolls) | 0 |
| §5d griefer fishing for a newcomer among 4 bystanders | 9,228 per 12 h | 1,930–2,810 per 12 h | 21–30% (the one case where the sink bites, and still 0.1% of a level-20's idle gold) |

**For sensible play the recurring-sink-to-mint ratio is about 1%.** It rises only when a player pays escalating re-rolls in a pool with nothing to find. The market is a one-time 2,210-gold sink. Nothing else destroys gold.

### 3e. Idle gold, and what it means

- A Work-only character holds 3,500 gold at L5, 22,597 at L10, 166,623 at L20, 460,623 at L30, and **1,408,535 at L50** (§1a), against a catalogue of 2,210. That is 0.16% of its lifetime income spent on everything the game sells. PvP players reach L50 holding less, because they get there in weeks rather than a year. From the §1c per-seed lines: best loop 130,000–142,000, naive 126,000–173,000, trainer-fighter 55,000. That is still 25–64× the catalogue.
- Past the catalogue, which is reached somewhere between 4.5 hours (10-alt ring) and 9.5 days (Work-only) depending on the route, **gold has zero marginal use**. Its only remaining use is re-rolls, which are priced in tens of gold. Minted combat gold therefore changes nothing a player can do. It does not inflate prices either, because market prices are fixed and there is no player trade.
- **The real risk is the overhang, not the flow.** Any future player-to-player trade or scalable sink (repairs, fees, consumables, a bank) will meet characters already holding 10⁵–10⁶ gold. A sink sized for the flow (§3b: roughly 150–500 gold per player-hour for honest play at L20–L30, and up to thousands for rings) will not touch the stock. That sizing belongs in whichever ADR introduces the sink.
- **Every fight is net-positive for the world, and no PvP loop risks gold.** A loss costs only 30 minutes and regenerating HP. The only way to lose gold is to pay for re-rolls. The price-blind main in a 5-peer pool nets −155 to −756 gold/h. At L1 the honest loop earns slightly less than Work (22–25 against 27 gold/h), because its re-rolls outspend its few wins.

---

## 4. Marginal value of stats and gear

Setup: a variant fights an unmodified mirror reference in both roles, at full HP, through the real `resolve()`. The variant is the reference plus k trained points, or plus one catalogue item bought and equipped through `MarketService`. Three seeds are pooled. n per role per row is 1,200 at L5/L10 (`marginal-4a.md`) and 900 at L20/L30 (`marginal-4c.md`). Value is Δ mean win rate in percentage points (pp), averaged over the two roles. The ceiling is +50 pp, because the mirror sits at 50%. **Cost:** a trained point is 5 energy (`TrainingService::ENERGY_COST`). Its gold-equivalent is 5 × the best gold/energy the level can Work: 4 at L5, 7 at L10, 12 at L20 and L30. An item's energy-equivalent is its cost divided by the same rate. **Noise floor:** with paired seeds, a difference under about ±3 pp is noise.

### 4a. One stat point, by level (Δ mean win, pp)

| stat | L5 (ref 10s) | L10 (ref 15s) | L20 (ref 25s) | L30 (ref 40s) | +4 points at L5 / L10 / L20 / L30 |
|---|---|---|---|---|---|
| strength | +21.0 | +10.8 | +6.8 | +4.6 | +48.8 / +37.7 / +21.3 / +15.7 |
| defense | +21.8 | +11.3 | +6.8 | +4.3 | +48.7 / +38.9 / +23.0 / +16.2 |
| speed | −0.5 | −2.8 | +0.4 | −0.5 | +4.0 / +0.1 / −0.2 / +0.2 |
| dexterity | 0.0 | +2.2 | −3.1 | 0.0 | +0.9 / +0.5 / +0.2 / +2.0 |
| per 10 energy, +1 STR or DEF | 42–44 pp | 22–23 pp | 14 pp | 9 pp | |

- **Strength and defense are interchangeable point for point.** Damage is `str − def ± level` (`CombatService.php:286-289`), so +1 on either side moves the same number. Defense also cuts HP lost. With +4 DEF the attacker's median HP lost falls from 29 to 16 at L10, and from 48 to 33 at L20. Strength does not change HP lost, because every fight here runs to the round cap.
- **A point is worth less at higher level:** 21 → 11 → 7 → 5 pp from L5 to L30. The ±level roll grows while a point stays one point.
- **Speed is worth nothing in a round-cap fight.** Miss needs a 4-point deficit (`MISS_DIVISOR`). Initiative only matters when a fight can end by KO, and none of these did (100% round cap in every row).
- **Dexterity is worth close to nothing per point.** It gives 1% dodge per 2 points (`CombatService.php:95-98`), so +1 from an even base changes nothing at all (L5, L30: exactly 0.0). +4 dexterity (+2% dodge) gains 0.2–2 pp, where +4 defense gains 16–49 pp. Dexterity only matters in bulk: dex 40 cuts a mirror from 49% to 29% (§2C).

### 4b. Catalogue items (Δ mean win, pp; pp per 100 gold in brackets)

| item [slot str/def/spd/dex] | cost, min level | L5 | L10 | L20 | L30 |
|---|---|---|---|---|---|
| Rusty Dagger [weapon +2/0/+1/0] | 50, L1 | 36.9 (73.8) | 19.6 (39.2) | 11.8 (23.7) | 7.6 (15.1) |
| Iron Sword [weapon +5/0/0/0] | 200, L3 | 49.8 (24.9) | 42.5 (21.3) | 25.9 (13.0) | 18.3 (9.2) |
| Ashen Scimitar, faction_1 [weapon +4/0/+1/+1] | 180, L2 | 48.9 (27.2) | 37.4 (20.8) | 20.7 (11.5) | 16.4 (9.1) |
| Tidebound Axe, faction_2 [weapon +5/0/0/0] | 180, L2 | 49.8 (27.7) | 42.5 (23.6) | 25.9 (14.4) | 18.3 (10.2) |
| Cursed Blade [weapon +9/0/+2/0] | 600, L8 | — | 49.6 (8.3) | 41.0 (6.8) | 31.8 (5.3) |
| Oaken Buckler [shield 0/+1/−1/−1] | 70, L1 | 21.1 (30.1) | 13.7 (19.5) | 6.4 (9.1) | 3.2 (4.6) |
| Bone Shield [shield 0/+3/−2/−1] | 150, L2 | 46.8 (31.2) | 34.8 (23.2) | 17.6 (11.7) | 10.9 (7.3) |
| Padded Coif [head 0/+1/0/0] | 60, L1 | 21.8 (36.3) | 11.3 (18.8) | 6.8 (11.4) | 4.3 (7.2) |
| Grave Warden Helm [head 0/+3/0/−1] | 320, L6 | — | 32.4 (10.1) | 18.0 (5.6) | 10.7 (3.3) |
| Leather Vest [body 0/+2/+1/+1] | 80, L1 | 38.3 (47.9) | 24.8 (31.0) | 10.0 (12.5) | 7.8 (9.7) |
| Plate Armor [body 0/+3/−1/−1] | 500, L8 | — | 34.8 (7.0) | 17.6 (3.5) | 10.9 (2.2) |
| *for comparison: +1 STR by Train* | 5 energy | 21.0 (105.0) | 10.8 (30.8) | 6.8 (11.4) | 4.6 (7.6) |

### 4c. Shield and armour penalties depend on whether the fight ends in a KO

Level 10, 80 trained points, each build against the same build without the item (`marginal-4b.md`, n = 1,200 per role per row):

| worn | STR 85/5/5/5 (100% KO) | EVASION 5/5/45/45 (0% KO) | BALANCED 25/25/25/25 (0% KO) |
|---|---|---|---|
| nothing (mirror) | 50.0% | 50.0% | 50.0% |
| Oaken Buckler (spd −1) | **5.9%** | 60.9% | 62.5% |
| Bone Shield (spd −2) | **5.9%** | 79.2% | 82.4% |
| Padded Coif (spd 0) | 50.0% | 59.6% | 62.0% |
| Leather Vest (spd +1) | **93.6%** | 70.7% | 71.2% |
| Plate Armor (spd −1) | **5.9%** | 79.2% | 82.4% |

- **In a KO fight, one point of speed decides the fight.** STR 85 against def 5 lands about 80 per hit, and 190 HP falls in three hits. Whoever swings first wins, and speed decides that (`CombatService.php:211-213`). A shield's −1 speed turns a 50% mirror into 5.9% in *both* roles. The Leather Vest's +1 turns it into 93.6%. The shield penalty ADR-003 §5 designed as a small trade is therefore all-or-nothing for strength builds and free for everyone else. For the round-cap builds, Bone Shield and Plate Armor are exactly equal, because their speed penalty never matters.
- In round-cap builds a +3 defense item is worth about +30 pp. That is the same as three trained points, which matches 4a.

### Dominated choices

| choice | verdict | evidence |
|---|---|---|
| **Dexterity (training)** | Never the best use of a point at any tested level. | +4 DEX gains 0.2–2.0 pp; +4 DEF gains 16–49 pp (4a). Even pure-evasion builds lose at least 99.6% of fights to STR, BRUISER and BALANCED at 20 and 80 points (§2D). |
| **Speed (training)** | Worth 0 in round-cap fights, and decisive by a single point in KO fights. It is a threshold stat, not a scaling one. | 4a speed row; 4c STR column. |
| **Iron Sword**, for faction_2 | Strictly dominated. | Tidebound Axe has the same +5 STR, costs 20 gold less and unlocks one level earlier (`ItemSeeder.php`). |
| **Iron Sword vs Ashen Scimitar**, for faction_1 | The Sword wins round-cap fights (42.5 vs 37.4 pp at L10). The Scimitar's +1 SPD wins only a KO speed tie. | 4b. |
| **Every weapon from level 8** | Obsoleted by the Cursed Blade (more STR, more SPD, no penalty). | 4b. |
| **Oaken Buckler** | Dominated by the Bone Shield from level 2 in round-cap fights. In KO builds both are a net loss. | 4b, 4c. |
| **Padded Coif** | Dominated by the Grave Warden Helm from level 6 in every tested build. | 4b, 4c. |
| **Plate Armor vs Leather Vest** | Neither dominates. Plate is +8–11 pp for round-cap builds; the Vest is +88 pp for KO builds. | 4c. |
| **Any shield on a strength build** | A loss in the mirror. | 4c. |

**Are the 0..3 armour deltas worth their gold?** In win-rate terms yes: a +3 item is worth about three trained points in every build that does not rely on initiative. In price terms gold is not a real constraint. The whole best-in-slot loadout costs 1,570 gold: Cursed Blade, Bone Shield, Grave Warden Helm and Plate Armor, netting +9 STR / +9 DEF / −1 SPD / −3 DEX. A Work-only character earns that in about 11 hours at Soul Broker, and ends the game with 1.4 M unspendable gold (§3). The real comparison is with training. The entire loadout is about 18 useful points, which is 90 energy or **7.5 hours of Train** (57.6 points a day, §1b). **Between two trained players, gear is a rounding error**: a 50/50 player holds 900 points at L10. Gear only decides fights between nearly identical, lightly trained characters.

**Per gold vs per energy.** At L5 Train beats every item per unit of cost: 105 pp per 100 gold-equivalent, against 74 for the best item. From L15 upward, cheap items beat Train per cost (Rusty Dagger 23.7 vs 11.4 pp per 100 g at L20). Because gold has no competing use, the practical rule for a player is to buy every item as soon as the level gate allows and to put all energy into strength and defense.

---

## 5. Alt-ring and repeat-victim loops

Re-measured with this harness (`tests/Simulation/AltRingSimTest.php`; data `docs/balance/data/ring-5a.md` … `ring-5d.md`), not copied from the audit. Alts are fresh level-1 characters at default stats that never log in.

### 5a. A ring of k passive alts

**The audit's exact setup:** the forced main (level 1, 1,000 STR/HP, 50 DEF/SPD), no Work, 4 simulated hours with real regen ticks:

| alts k | wins | minted gold/h | XP/h | end level | vs Work at L1 (24 gold/h, 12 XP/h) |
|---|---|---|---|---|---|
| 1 | 8/8 | 50.0 | 120.0 | L3 | 2.1× gold, 10× XP |
| 2 | 16/16 | 100.0 | 240.0 | L4 | 4.2×, 20× |
| **5** | **40/40** | **233.8** | **562.5** | **L7** | **9.7×, 47×** |
| 10 | 80/80 | 353.8 | 862.5 | L8 | 14.7×, 72× |

**F-01 reproduces exactly:** 40 wins, 935 gold (233.8/h), 2,250 XP (562.5/h), L1 → L7, with 5 of the 40 wins halved (the main passes alt level + `FARM_GAP` at L7). It is also identical on MySQL (§7). One definitional note: the harness measures the half-open window [0 h, 4 h), which is how the audit counts 8 laps of 30 minutes. A closed window would count a ninth lap at exactly 4:00 (45 wins). The ring is deterministic in effect: every fight is a certain win and the alts are identical, so all seeds give the same numbers (p10 = p90 below).

**Longer windows**, main working whenever it cannot fight (`+work`); the forced main and a modest main (15/10/10/5, about 8 h of Train) give identical totals, because both win every fight:

| k | 24 h: minted gold/h · work gold/h · XP/h · end level · halved share | 72 h: minted gold/h · work gold/h · XP/h · end level · halved share | reaches L7 (reward halves) at | catalogue buy-out at |
|---|---|---|---|---|
| 1 | 39.3 · 57.5 · 110.3 · L7 · 31% | 25.4 · 78.4 · 76.2 · L10 · 74% | 16.2 h | 26.7 h |
| 2 | 59.9 · 80.2 · 162.2 · L9 · 61% | 47.6 · 91.6 · 132.5 · L14 · 87% | 8.7 h | 14.6–15.4 h |
| 5 | 123.4 · 109.2 · 322.9 · L12 · 84% | 100.3 · 149.4 · 265.9 · **L20** · 94% | 3.3 h | 7.8–8.4 h |
| 10 | 219.0 · 157.8 · 564.3 · L16 · 91% | 169.7 · 186.3 · 440.9 · **L25** · 96% | 1.6 h | 4.5–4.8 h |

- **Halving slows the ring but does not stop it.** Once the main is level 7, each level-1 alt still pays 2 wins/h × 30 XP = **60 XP/h per alt, 5× Work**, plus 24 gold/h. Nothing caps k.
- A 5-alt ring reaches **L20 in 72 hours**. Work-only takes 1,558 h (65 days), so the ring is 21.6× faster. It buys the whole catalogue in about 8 h; Work-only takes 227 h.

### 5b. Two same-level accounts trading wins

Both accounts are 10/10/10/10 and each owns an Iron Sword. The designated winner equips it and the loser unequips it (Market equip is free), then the winner attacks every 30 minutes. Both work in the gaps without letting a shift overlap the next fight. 48 hours, per seed:

| start level | designated winner won | player A: minted gold/h · XP/h · end level | player B: minted gold/h · XP/h · end level | the pair together: minted gold/h · XP/h |
|---|---|---|---|---|
| 5 | 79–81 of 96 laps | 57–63 · 174–201 · L14–15 | 40–49 · 100–134 · L11–12 | 102–106 · 301–308 |
| 10 | 54–66 of 96 | 60–77 · 253–279 · L18–19 | 10–35 · 33–98 · L11–14 | 70–112 · 287–377 |
| 20 | 49–50 of 96 | 94–95 · 396–398 · L28 | 3–5 · 18–23 · L20 | 96–100 · 416–419 |

- **The pair does not level in lockstep.** The audit assumed it would. A +5 STR sword swap beats the ±5 roll at level 5, but not a one-level HP lead at level 10 or above (§2B: +1 level ≈ 80% win at equal stats). Whoever gets ahead wins the "designated losses" too and runs away. Only 49–81 of the 96 laps end with the designated winner winning. In the rest, either the other account won, or no fight could happen because the designated winner was still in hospital. The harness does not count the two cases separately.
- **The pair's combined output still matches the audit's order of magnitude.** The audit estimated +70 gold/h and +150 XP/h each at L10 (140 gold/h and 300 XP/h per pair). Measured: 70–112 gold/h and 287–377 XP/h per pair. That is **12–16× the XP two Workers earn (24 XP/h)**, on top of their Work income. A better-coordinated pair, for example swapping the whole loadout or letting the laggard catch up, would get closer to an even split. That variant was not measured.

### 5c. The level-up refill amplifier (an alt attacks the main mid-shift)

Forced main plus 5 passive level-1 alts, 24 h, seed 101 (deterministic in effect):

| mode | wins | minted gold/h | combat XP/h | refill energy | energy worked | end level |
|---|---|---|---|---|---|---|
| attack-mode (the main attacks; its own shifts block it) | 210/210 | 123.4 | 305.0 | 136 | 433 | L12 |
| defend-mode (the main works whenever idle; every alt out of hospital attacks it) | 240/240 | 138.4 | 342.5 | 171 | 457 | L13 |
| change | +14% | +12% | +12% | **+26%** | +6% | +1 level |

Being busy blocks attacking but not being attacked (ADR-002 fork 1; `CombatService.php:154-158`), and the winner is paid whatever its role. So a ring can keep feeding the main while it works, and the level-up refills land on a bar the shift has just emptied. The amplifier is real but small: +12% on the ring's income, and +26% on refill energy, which on its own is worth about 35 energy a day.

### 5d. Repeat victim: a level-20 griefer and a level-1 newcomer (12 h)

The griefer is the audit's forced level-20 character; the newcomer is a fresh level-1.

| world | newcomer losses | newcomer's combat-free time | griefer minted gold/h | griefer XP/h | griefer re-roll spend |
|---|---|---|---|---|---|
| alone (2 characters), 3 seeds | 24 in every seed | **0 s** | 24.0 | 60.0 | 0 |
| plus 4 strong level-20 bystanders; griefer re-rolls up to 5 times for the newcomer | 24 in every seed | **0 s** | 769.0 (mostly from beating the bystanders) | 1,612.1 | 1,930–2,810 gold (80–117 gold per hit on the newcomer) |

- **Reproduces the audit exactly:** 24 laps, 288 gold (24/h) and 720 XP (60/h) at the FARM_GAP-halved rate, with the newcomer's gold untouched (still 100). The harness's tick-sampled "hospitalized" share reads 83.3%. That figure is a sampling artefact: one of the six samples per 30-minute cycle lands on the release instant, and the griefer re-attacks in that same instant. So the newcomer has **no combat window at all**. The audit's 100% is the correct reading.
- A crowd does not protect the newcomer: with four strong bystanders the griefer pays 80–117 gold a hit in re-rolls, which is 0.1% of the idle gold a level-20 Work-only character holds (§3), and still lands all 24.

### 5e. Against the honest loops, and the size of reduction a fix needs

| loop | gold/h (minted + work) | XP/h | source |
|---|---|---|---|
| Work-only, L1 / L10 / L15+ | 24 / 84 / 144 | 12 | §1a |
| best honest loop vs honest peers, L20, N = 20–100 | 337–395 net (196–228 minted) | 426–492 | §3b |
| honest trainer-fighter vs 20 passive marks, L30→L42 | 593 minted | 1,325 | §1c |
| 5-alt ring, first 4 h (L1→L7) | 233.8 minted | 562.5 | 5a |
| 5-alt ring, 72 h (L1→L20) | 100.3 + 149.4 | 265.9 | 5a |
| trading pair at L10, per player | 35–56 minted + 88–148 work | 143–189 | 5b |

- **An alt ring and a population of idle accounts are the same thing to the code.** The honest trainer-fighter in §1c farms 20 inactive characters it does not own. It earns 1,325 XP/h in its L30→L42 band, against 441 XP/h for a 10-alt ring over its first 72 hours. Any fix aimed at F-01 therefore also changes how every strong player farms inactive players. That is a design question for ADR-005, not a reason to hold back a fix.
- **Required effect size, not a design.** Ring income is linear in k, 2 wins/h per alt, with no ceiling in code. For a k-alt ring to pay no more XP than Work (12 XP/h), the XP from repeat wins over the same passive loser must fall by at least `1 − 12/(60k)` of today's halved yield: **80% for k = 1, 96% for k = 5, 98% for k = 10**. Before the halving (the first hours) the figure is `1 − 12/(120k)`: 90% for k = 1, 98% for k = 5. For gold the bar is lower, since gold is idle anyway (§3). A per-victim reduction alone therefore has to be steep, **or** k must be bounded (account-level controls, F-02/F-03), **or** the attacker's total must be bounded. For F-04 the effect needed is simply a combat window above 0 s for the victim: today the griefer can re-hospitalize the newcomer in the same instant it walks out.

---

## 6. Recommendations

The owner holds every tunable. Nothing below has been applied. **Tunable-only** means a constant change inside a range an accepted ADR calls adjustable: ADR-001 §Tunables ("sign off or adjust"), ADR-002 §Tunables, and ADR-003 §Tunables ("adjustable defaults"). **Needs ADR** means it changes a rule, adds persisted state, exceeds a stated range, or touches a constant no accepted ADR covers.

### 6a. Tunables

| tunable | current | recommended | evidence | expected effect | class |
|---|---|---|---|---|---|
| `FARM_GAP` | 5 | **2** (range 2–3) | §2B: at equal stats a 3-level gap already wins 99.2%, and 2 levels win 94%. Today gaps of 3–5 are near-certain wins paid in full. | Halving starts where §2B says the fight became a certainty. Closed-form estimate (labelled, from the §5a sequence): the first-4 h 5-alt ring falls from 935 gold / 2,250 XP to about 610 / 1,500 (−35% / −33%). Long rings barely change (already 94% halved at 72 h). Near-level honest PvP is unchanged. **A fairness fix, not an F-01 fix.** | tunable-only (ADR-001) |
| `XP_PER_ENERGY` (Work trickle) | 1 | **2**, *only if* Work-only is meant to be a viable road to the cap; otherwise keep 1 | §1a: Work-only reaches L50 in 420.6 d always-on, 529 d at 16 h/day. §1b: a 50/50 trainer takes 846 d. The best PvP loop takes 27 d, and the trainer-fighter 6.3 d. | Work-only levelling time scales as 1/`XP_PER_ENERGY` (closed form, 1a cross-check): about 210 d at 2 and 140 d at 3. The PvP loops are untouched (their Work XP is 5–16% of total). Narrows the gap between the trainer-fighter and a solo Work-only player from 67× to about 33× at 2. | tunable-only (ADR-001) |
| `HOSPITAL_MINUTES` | 30 | no change | It sets the per-victim cap of 2 wins/h, which is the rate F-01 and F-04 exploit. Bringing one alt down to Work's 12 XP/h would take about 150 min; k = 5 would take about 750 min. | A blunt instrument: it lengthens every honest loser's lockout as much as it slows a ring. | tunable-only (ADR-001) |
| `GOLD_REWARD_BASE` / `GOLD_REWARD_PER_LEVEL` | 20 / 5 | no change until a sink exists | §3: gold is idle. Work-only ends at L50 with 1.4 M unspendable gold against a 2,210-gold catalogue, and re-rolls sink about 1–2% of the mint. | Lowering the mint changes nothing a player can buy. It only matters once there is a sink or player trade, which must then be sized to §3b's mint rates. | tunable-only (ADR-001 addendum: "starting balance knobs") |
| `XP_BASE` / `XP_PER_LEVEL` | 50 / 10 | no change | The PvP/Work XP gap (20–110×) is driven by attack frequency and repeat victims, both rules. Lowering win XP slows honest PvP exactly as much as a ring. | — | tunable-only (ADR-001) |
| `HP_PER_LEVEL` | 10 | no change | +1 level ≈ +30 pp at equal stats (§2B), but it is noise between trained players (§1b, §4). | — | tunable-only (ADR-001) |
| `MISS_CAP` / `MISS_DIVISOR` / `DODGE_CAP` | 40 / 4 / 75 | no change | §2C matches ADR-003's 85% stacked worst case (84.8% measured). Evasion builds are dominated structurally, not numerically (§2D, §4). Closed form: even at an 85% whiff, a STR build lands about 1.5 hits × 80 = 120 HP in 10 rounds, against about 20 from an evasion build. No miss or dodge value changes the winner of the round-cap HP comparison. | — | tunable-only (ADR-003); **making evasion viable needs ADR** |
| `TRAIN_BASE_SECONDS` / `TRAIN_SECONDS_PER_LEVEL` | 300 / 30 | no change (the brake option exists) | §1b: the crossover is exactly L42, and it keeps 82% of the stat rate at L50. The trainer-fighter reaches L42 in 117 h, so for fast levellers the brake is nearly the whole late game. | At 60 s/level the crossover moves to L21 (ADR-002 §1), and L50 stat gain falls to 26.7/day (closed form `86400 / (300 + 60·49)`). That is the lever if the owner wants stat inflation braked earlier. | tunable-only (ADR-002) |
| `WORK_BASE_SECONDS` / `WORK_SECONDS_PER_LEVEL` | 300 / 60 | no change | §1a: Work is energy-bound at every level (0 capped ticks). The timer never binds. | — | tunable-only (ADR-002) |
| `REROLL_BASE` | 10 | no change | §3: re-roll spend is about 1–2% of the mint. §5d: a griefer pays 80–117 gold a hit, 0.1% of a level-20's idle gold. §1c: a higher base would only deepen the sticky-decline trap. | — | no ADR covers it (owner's call) |
| `ENERGY_COST` / `STAT_GAIN` | 5 / 1 | no change on this evidence, but flagged | Stats accrue at 57.6 points/day. The whole best-in-slot loadout equals 7.5 h of Train (§4), and a 50/50 player holds 900 points at L10 (§1b). This is the master knob of "stats dominate level and gear". | Doubling `ENERGY_COST` would halve stat growth. Nothing here says the current rate is wrong, only that it dwarfs every other power source. | **needs ADR** (no ADR states a range; ADR-002/003 list it as out of scope) |
| `WEAPON_DELTA_MAX` / `ARMOR_DELTA_MAX` / `SHIELD_PENALTY_MIN/MAX` | 10 / 3 / −3..−1 | no change; **these are inert** | They exist only on `database/factories/ItemFactory.php:14-32` and shape test items. The live catalogue is hard-coded in `ItemSeeder.php`, so changing them changes no item in the game. | Live gear power is a content edit to `ItemSeeder`, not a tunable. | tunable-only (ADR-003), but no in-game effect |
| Occupation rates (`gold_per_energy` 2 / 4 / 7 / 12) | seeded | no change | Gold has no sink (§3). The rates only set the Work-only catalogue buy-out (227 h). | — | content (seeder); no ADR |
| `MAX_ROUNDS` / `MIN_DAMAGE` | 10 / 1 | no change, but note | 100% of the fights in §2A/§2B/§4a/§4c between comparable characters end at the round cap. At L1 every landed hit does exactly 1 damage, so an equal-level fight is an HP tie and the defender wins it. No value of these two makes equal-stat fights end in a KO at low level (L5: about 1.9 damage per landed hit against 140 HP). | If KOs between equals are wanted, the damage formula needs an ADR. | tunable-only; **the alternative needs ADR** |

**Content flag (not a tunable).** The Iron Sword is strictly dominated for faction_2 by the Tidebound Axe: same +5 STR, 20 gold cheaper, one level earlier (§4). A seeder edit fixes it.

### 6b. Rule problems these numbers quantify (all need an ADR; effect sizes only, no design)

1. **Losing costs nothing, and the defender is paid.** A loss costs 30 minutes out of combat. Work stays open and no gold moves. So attacking whatever is revealed is the fastest honest levelling policy in any population of 20 or more (§1c: naive 747 h to L50 against 1,438 h for the careful policy). In small populations the same rule levels the marks instead: at N = 5 the marks went from L9 to L35–56. Anything that makes a loss cost something, or stops passive defenders being paid, changes the §1c ranking.
2. **Attacking is free and unlimited except by the victim's 30-minute stay.** Ring income is linear in the number of available victims (2 wins/h each), capped only by N. Required effect for F-01: §5e (the per-victim yield must fall by 80–98% for Work to match), or bound k, or bound the attacker's total.
3. **FARM_GAP only halves.** Fully halved, a passive population still pays 20× Work's XP (§1c: about 250 XP/h for the best loop, about 1,300 for the trainer). F-04: the victim's combat window is 0 s, and anything above 0 s is an improvement.
4. **Gold has no recurring sink.** The recurring-sink-to-mint ratio is about 1–2% (§3). A sink must be sized to §3b's mint rates to matter.
5. **The win-streak multiplier (deferred, not modelled).** Ring wins are 100% consecutive (§5a: 40/40, 565/565), the honest best loop wins 99.8% and the trainer 99.6%, while the naive player wins 63%. Any streak multiplier therefore applies almost in full to exactly the loops ADR-005 must contain. For example, a multiplier that reached ×2 after 10 straight wins would double a 5-alt ring's income after its first hour, and would barely touch the naive player.

### 6c. Questions for ADR-004 (population / opponent pool) this report can answer

| question | answer from the measurements |
|---|---|
| At what population size does "no one else to face" block a solo player? | A player who wins everything is capped at **2N fights/h** by the 30-minute stay, less any time its own Work shifts block it (§3b ceiling: exactly 10/h at N = 5 and 40/h at N = 20 from L1–L10; 28–35/h at L20–L30, where shifts are longer). An HP-guarded winner fights about 3–10/h (§1c best 3.3/h; §3b honest at N = 5: 8–10/h). So the pool starts to bind a strong solo player **below about N = 5 eligible marks**, and it bites episodically well above that. The trainer-fighter at N = 20 hit "There is no one else to face" 131–143 times in its 151 h, about once an hour, and every other §1c policy hit it 0 times. A weak player is never blocked: it loses before it runs out of marks. |
| How many players does PvP need before the naive policy stops being a trap? | With passive marks at levels 1..10, **between 10 and 20.** At N = 5, 3 of 5 seeds are trapped from the start. At N = 10 every seed escapes early but is caught around L30, when the marks it fed (L52–54) outrun it. At N = 20 the main reaches L50 in all 5 seeds (747 h), and at N = 100 in 448 h. Real players level and fight back, which likely raises the threshold. The mechanism is XP concentration: a loss pays the defender, so a few marks absorb it all. |
| What does an NPC at level L (default stats) pay, and cost the economy? | Closed form from `CombatService.php:340-357` (labelled): each win pays `20 + 5L` gold and `50 + 10L` XP, halved once the winner is more than 5 levels above. The 30-minute stay applies to the NPC server-wide, so **one NPC injects at most `2(20 + 5L)` gold/h and `2(50 + 10L)` XP/h into the whole server**. At L10 that is 140 gold/h and 300 XP/h (70 / 150 halved), or 1.7× a level-10 Worker's gold and 25× a Worker's XP, per always-available NPC. **Under today's rules an NPC that wins as defender is paid and levels up** (§1c: passive marks went L9 → L35–56). ADR-004 must decide whether NPCs earn. A default-stat NPC loses with certainty to anyone 3+ levels above it or with a few trained points (§2A/§2B). |
| How often does an honest player hit the same victim? | Best loop at N = 20: 3.3 fights/h over 20 marks, **about once per mark every 6 h**. Trainer-fighter: once per mark every 80 min. A ring: twice an hour per alt, the maximum. This is the gap a per-victim control would work in (ADR-005). |

### 6d. Questions for ADR-005 (farming / reward controls)

| question | answer |
|---|---|
| How much does a ring earn, and does halving stop it? | 5 alts: 233.8 gold/h and 562.5 XP/h for 4 h. Fully halved afterwards: 60 XP/h per alt (5× Work). No ceiling on k (§5a). |
| What reduction must a fix achieve? | Per-victim XP yield down 80% (k = 1) to 98% (k = 10) for Work to be competitive (§5e), or bound k, or bound the attacker's total. |
| Do collusion pairs work? | Yes, at 12–16× Work's XP per pair, but they run away from lockstep: whoever gets ahead wins everything (§5b). |
| How big is the busy-defender refill amplifier? | +12% income, +26% refill energy (§5c). Small. |
| What does a loss cost today? | 30 min of combat lockout, HP that regenerates at 10 per 5 min, and 0 gold. And it pays the other side (6b.1). |
| How much does a newcomer suffer from a griefer? | 100% of the time hospitalized with no combat window; the griefer is paid 24 gold/h and 60 XP/h (§5d). |

---

## 7. MySQL cross-check

`tests/Simulation/CrossCheckSimTest.php` runs one small subset on in-memory SQLite and on MySQL 8.0.42/InnoDB at 127.0.0.1:33306, database `cb_scratch`. That is the private scratch server; no other database was touched. It writes `docs/balance/data/crosscheck-sqlite.md` and `crosscheck-mysql.md`, and the two are **identical line for line** apart from the header:

| item | result (both engines) |
|---|---|
| Work-only to L10 (§1a policy) | L5 at 79.9000 h, L10 at 365.8167 h; 22,497 work gold; 2,244 shifts; 120 refill energy |
| §2A cell: level 5, gap +1, 3 × 500 fights | attacker wins 1,288/1,500 (seeds 84.6 / 87.0 / 86.0%); 0 KOs; summed HP lost 21,292 / 32,807 |
| Exploit audit F-01 window: forced main, 5 passive L1 alts, 4 h, no Work | 40/40 wins, 935 minted gold, 2,250 XP, end level 7, 5 halved wins |

- The F-01 row reproduces the audit **exactly** (40 wins, 935 gold, 2,250 XP, L1 → L7; `docs/audits/exploit-audit-2026-09-29.md` §F-01), on both engines.
- Why these three are exact on MySQL: Work draws no RNG; the duel draws only the seeded combat RNG; and in the ring every alt is identical, so the unseeded reveal order cannot change a total. MySQL's `RAND()` in `inRandomOrder()` cannot be seeded, so **every reveal-driven run in §1c, §3 and §5 matches only in distribution on MySQL**, not bit for bit. The SQLite runs are reproducible because the harness overrides SQLite's `RANDOM()` with a seeded stream (§0, harness note 1).
- This also exercises `WorkService`'s load-bearing `SET` order on MySQL (`WorkService.php:58-72`): the payouts match, so the energy spent is snapshotted before the bar is zeroed on both engines.
- Runtime: SQLite 18 s, MySQL 80 s.

---

## 8. What playtest data would confirm or overturn each finding

Everything here is a simulated policy, not player behaviour. Real players sleep, get bored, collude, and optimise differently. The data below is what a private playtest would need to log. Most of it is already in `combat_logs`, which holds both fighters' levels and stat snapshots, the round-by-round events and the winner.

| finding | confirmed if the playtest shows | overturned if it shows |
|---|---|---|
| Losing costs nothing, so attacking everything is the fastest honest levelling (§1c) | Players with low win rates who attack several times an hour still out-level Work-only players. Attacks per player-hour stay high after losses. | Players stop attacking after a few losses, or losers level no faster than Workers. That would mean the 30-minute lockout or the HP loss is felt as a real cost. |
| The defender is paid, so idle accounts absorb XP from a weak attacker (§1c trap) | Accounts that rarely log in gain levels over the playtest; `combat_logs` rows with `winner_id = defender_id` carry high XP totals. | Inactive accounts stay at their starting level. That would mean few players attack upward, and so the trap never forms. |
| Trained points dominate level and gear (§1b, §4) | In `combat_logs`, the difference in summed stats predicts the winner better than the level difference, once both fighters have trained. | Level difference predicts outcomes better among trained players. That would mean HP per level matters more than modelled. |
| Train + PvP is the dominant meta, 67× faster than Work-only (§1c trainer) | Top players' stat totals grow near 57.6 a day while their Work income stays low, and they reach high level within days. | Top players keep a large Work share. That could mean they value gold for reasons the model lacks, or they find it too hard to find beatable marks. |
| Gold is idle, and sinks are about 1–2% of the mint (§3) | Median gold per level grows without bound. Re-roll spend stays a tiny fraction of gold earned. | Players run out of gold, or re-roll heavily. That would mean re-roll pricing is felt as a real cost. |
| Rings and trading pairs pay 12–47× Work's XP (§5) | Repeated (attacker, defender) pairs recur at about 2 an hour in `combat_logs` (the audit's SQL), and the attacker levels fast. | No repeated pairs appear. The risk would then be latent, not realised, which is still an ADR question. |
| A newcomer can be kept hospitalized indefinitely (§5d) | New accounts' first days show chains of losses 30 minutes apart to the same attacker. | Newcomers' losses are spread over many attackers. |
| Speed and dexterity are dominated per point (§2D, §4) | Players who invest in speed or dexterity lose more than strength/defense players at equal totals. | Evasion builds win in play. That would mean the damage-roll noise or real HP states behave differently from full-HP duels. |
| Shield penalties are all-or-nothing in KO fights (§4c) | Real fights between high-strength builds end in KOs, and the faster fighter wins them. | Real fights rarely end by KO. The penalty would then be free, as in the round-cap builds. |
| Equal-stat fights never end in a KO at low level (§2A, §2B) | The KO share of low-level fights in `combat_logs` is near 0%. | KOs are common. That would mean stats diverge faster than modelled. |
| "No one else to face" binds a strong player below about 5 eligible marks (§6c) | The rate of that error per player rises sharply as online players drop below about 5. | The error is rare even with few players. |

Real populations are not passive. They level, attack back and log off at night, so the §1c and §3 population results are the parts most likely to move.

---

## 9. Reproduce

Run from the repository root. `tests/Simulation` is bound to `TestCase` + `RefreshDatabase` in `tests/Pest.php` and is deliberately absent from `phpunit.xml`'s suites, so `php artisan test` and CI never run it. Use `php -dxdebug.mode=off vendor/bin/pest …`: `artisan test` re-launches PHP with Xdebug on and is about 4× slower, with byte-identical output. Each test resets the `docs/balance/data/` file it owns, prints its tables to stdout, and appends them as it goes, so an interrupted run keeps what it finished.

```bash
# §1a, §1b (deterministic)
php -dxdebug.mode=off vendor/bin/pest tests/Simulation/ProgressionSimTest.php
# §1c (5 seeds per group; one data file per test, so these can run in parallel)
php -dxdebug.mode=off vendor/bin/pest tests/Simulation/PvpProgressionSimTest.php --filter="1c naive pop5"
php -dxdebug.mode=off vendor/bin/pest tests/Simulation/PvpProgressionSimTest.php --filter="1c naive pop20"
php -dxdebug.mode=off vendor/bin/pest tests/Simulation/PvpProgressionSimTest.php --filter="1c naive pop10"   # also runs pop100 (substring match)
php -dxdebug.mode=off vendor/bin/pest tests/Simulation/PvpProgressionSimTest.php --filter="1c selective"
php -dxdebug.mode=off vendor/bin/pest tests/Simulation/PvpProgressionSimTest.php --filter="1c ladder"
php -dxdebug.mode=off vendor/bin/pest tests/Simulation/PvpProgressionSimTest.php --filter="1c spread"
# §2 (combat fairness)
php -dxdebug.mode=off vendor/bin/pest tests/Simulation/CombatFairnessSimTest.php
# §3 (gold flow)
php -dxdebug.mode=off vendor/bin/pest tests/Simulation/EconomySimTest.php
# §4 (marginal value)
php -dxdebug.mode=off vendor/bin/pest tests/Simulation/MarginalValueSimTest.php
# §5 (alt ring, trading pair, amplifier, repeat victim)
php -dxdebug.mode=off vendor/bin/pest tests/Simulation/AltRingSimTest.php
# §7 on SQLite, then on the private scratch MySQL ONLY (RefreshDatabase runs migrate:fresh on whatever DB_* points to)
php -dxdebug.mode=off vendor/bin/pest tests/Simulation/CrossCheckSimTest.php
DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=33306 DB_DATABASE=cb_scratch DB_USERNAME=root DB_PASSWORD= \
  php -dxdebug.mode=off vendor/bin/pest tests/Simulation/CrossCheckSimTest.php
```

PowerShell equivalent for the MySQL line: `$env:DB_CONNECTION="mysql"; $env:DB_HOST="127.0.0.1"; $env:DB_PORT="33306"; $env:DB_DATABASE="cb_scratch"; $env:DB_USERNAME="root"; $env:DB_PASSWORD=""; php -dxdebug.mode=off vendor/bin/pest tests/Simulation/CrossCheckSimTest.php`.

| file | tests | seeds | writes (`docs/balance/data/`) | wall time here (single process, Xdebug off) |
|---|---|---|---|---|
| `ProgressionSimTest.php` | 1a; 1b literal; 1b split half always-on; 1b split half 16h; 1b split three-quarters always-on | none drawn: Work and Train use no RNG | `progression-work.md`, `progression-train.md` (1b literal resets it and the split tests append, so run them in file order) | 166 s; 30 s; 277 s; 309 s; 230 s |
| `PvpProgressionSimTest.php` | 1c naive pop5 / pop10 / pop20 / pop100; 1c selective pop5 / pop20 / pop100; 1c ladder pop20; 1c spread pop20 | 101, 202, 303, 404, 505 | `progression-pvp-*.md` (per-seed lines + summary) | 371; 276; 227; 208 (177 on re-run); 270; 260; 259; 460; 893 s |
| `CombatFairnessSimTest.php` | 2A, 2B, 2C, 2D | 101, 202, 303 | `fairness-2A.md` … `2D.md` | about 1–2 min; 91 s; 97 s; 171 s |
| `EconomySimTest.php` | 3a, 3b | 101 (3a; Work-only), 101/202/303 (3b) | `economy-3a.md`, `economy-3b.md` | 7 s; 442 s |
| `MarginalValueSimTest.php` | 4a, 4c, 4b | 101, 202, 303 | `marginal-4a.md`, `marginal-4c.md`, `marginal-4b.md` | about 7 min; 334 s; 209 s |
| `AltRingSimTest.php` | 5a, 5b, 5c, 5d | 101 (5a 4 h, 5c), 101/202/303 (the rest) | `ring-5a.md` … `ring-5d.md` | 168 s; 24 s; 5 s; 6 s |
| `CrossCheckSimTest.php` | 7 | 101 (Work, ring), 101/202/303 (duel) | `crosscheck-sqlite.md` / `crosscheck-mysql.md` | 18 s SQLite; 80 s MySQL |

Filters: never put `=` in a `--filter` (Pest mis-matches it). `pop10` also matches `pop100`. The whole directory runs in about 1.5–2 h serially, and the files can run in parallel because each owns its data files.

---

## 10. Confidence, known gaps, sources

### Confidence

| result | confidence | why |
|---|---|---|
| §1a Work-only, §1b Train-heavy, the L42 crossover | high | Deterministic, run to the end (no extrapolation), and matches the closed forms (122,500 XP; `min(57.6, 86400/dur)`) within 1–2%. |
| §2 combat fairness | high | 1,200–1,500 fights per cell over 3 seeds, Wilson intervals, seed ranges within ±3 pp. Matches ADR-003's 85% whiff bound (84.8%). |
| §5a F-01, §5d F-04 | high | Deterministic in effect (every fight a certain win). Reproduces the audit exactly, on SQLite and MySQL (§7). |
| §1c PvP pacing | medium-high as a measurement, low as a prediction | 5 seeds per cell with narrow p10–p90, except naive N = 5, which is bimodal (trapped vs escaped seeds). Every population in it is passive. |
| §3b gold per player-hour | medium | 12-hour windows over 3 seeds. It depends on the peer stat curve H(L) (a 50/50 Train/Work player) and on the policy's re-roll valuation. |
| §4 marginal values | high for sign and rank; ±3 pp per cell | Paired seeds against a mirror at full HP. Real fights start at current HP. |
| §6 tunable effects | medium | FARM_GAP, XP_PER_ENERGY, HOSPITAL_MINUTES and TRAIN_SECONDS effects are **labelled closed-form estimates**. The game code is read-only for this analysis, so no changed constant was simulated. |

### Known gaps

1. **No acting population.** Every mark is passive: it never trains, attacks, or logs off. It does level from defensive wins, which is a real rule (§1c). A live-agent simulation is the next step, and the one most likely to move §1c and §3.
2. Players are always-on, except the 16 h/day variants of Work-only and the 50/50 Train split.
3. The 0.75 Train split was stopped at L30 to keep runs under 4 minutes; L42/L50 are extrapolated by the measured 1/(1 − s) scaling.
4. The trading pair (§5b) models only the Iron-Sword swap. A loadout swap, or a pair that lets the laggard catch up, was not measured.
5. The win-streak multiplier is deferred and not modelled (§6b.5 is one paragraph of reasoning).
6. Reveal-driven runs were not re-run on MySQL. They match in distribution only, because `RAND()` is unseedable (§7).
7. The selective policy's early stall is partly an artefact of passive marks: nobody else hospitalizes the held mark, so the free reveal never comes back.
8. Duel grids (§2, §4) start both fighters at full HP. §1c and §5 use the real persistent HP pool.
9. Cron lateness (up to 60 s) is ignored. It shifts phase, not rate.

### Sources (every modelled rule)

- `app/Services/CombatService.php`:
  - constants `:13-53`
  - effective stats `:70-82`
  - dodge `:95-98`, miss `:106-109`
  - settle both sides' due sessions `:119-124`
  - pre-checks (busy blocks attacking only) `:144-167`
  - turn order `:211-213`
  - round loop and HP tiebreak `:220-239`
  - miss before dodge `:260-284`
  - damage `:286-289`
  - search reset on a committed fight `:330-331`
  - winner paid whichever side attacked `:333-357`
  - hospital `:336`
  - FARM_GAP halving `:340-355`
- `app/Services/LevelingService.php`: constants `:10-15`; threshold `:21-24`; level-up with the HP/energy refill `:34-55`.
- `app/Services/WorkService.php`: constants `:12-18`; duration `:24-27`; start (whole bar, SET-order note) `:36-93`; payout at resolution `:103-157`.
- `app/Services/TrainingService.php`: constants `:10-18`; duration `:27-30`; start `:37-86`; stat gain at resolution `:95-136`.
- `app/Services/RegenService.php`: tick values `:17`, `:25`, `:32`; the tick `:57-72`; `routes/console.php:11`.
- `app/Services/OpponentService.php`: `REROLL_BASE` `:22`; held mark `current()` `:50-59`; `cost()` `:65-68`; `find()` `:77-125`; price curve `:127-130`.
- `app/Services/MarketService.php`: one of each item, level and faction gate `:32-68`; equip by slot `:77-108`.
- `database/seeders/OccupationSeeder.php:20-48`; `database/seeders/ItemSeeder.php:27-172`; `database/factories/ItemFactory.php:14-32` (delta maxes, inert for the live catalogue).
- Character defaults: `database/migrations/2026_07_23_124510_create_characters_table.php:18-27`, `2026_09_01_100000_split_agility…php:19-20`.
- ADR-001 (§Hospital, §Leveling, §Tunables, addendum 2026-09-04); ADR-002 (§1 crossover, fork 1, §Tunables); ADR-003 (§2 miss/dodge, §5 deltas, §Tunables); `docs/audits/exploit-audit-2026-09-29.md` F-01, F-04.
