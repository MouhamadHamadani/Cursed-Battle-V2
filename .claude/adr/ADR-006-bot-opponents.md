# ADR-006: Passive Bot Opponents for the Launch Test

**Status:** Accepted (owner decision D3 in the launch-prep plan, 2026-12-12) for the decisions in §Decision, which are copied from the plan's Phase 0b as approved. **Open item 1 (level window) was resolved by the owner on 2026-12-12: option A, a ±2 level window** (see §Open item 1, Resolution). **Open item 2 (bot farm) was resolved by the owner on 2026-12-13: accept it for the closed test, no mitigation adopted** (see §Open item 2, Resolution). The per-level stat table was derived by simulation and the owner confirmed the "evasive" variant on 2026-12-13 (§Tunables, §Results). The owner also amended §6 the same day: bots are healed in hospital, and re-confirmed the bot-farm acceptance knowing the exploit audit's findings (§Exploit audit).
**Date:** 2026-12-12
**Deciders:** Mouhamad (project owner). D3 in `.claude/plans/launch-prep.md.md` approves the Phase 0b decisions. The open items are his to answer at Gate 1.
**Numbering note:** the launch-prep plan calls this "ADR-004 (bots)" and calls the catalogue ADR "ADR-005". Both numbers were already taken by Proposed ADRs on other topics, so this is **ADR-006** and the catalogue ADR is **ADR-007**. Wherever the plan says "ADR-004 (bots)", read ADR-006. Wherever it says "ADR-005 (catalogue)", read ADR-007.
**Related:** [ADR-004](ADR-004-population-and-opponent-pool.md) and [ADR-005](ADR-005-farming-and-reward-controls.md), both Proposed and unchanged (see §Relationship to ADR-004 and ADR-005). Also [ADR-001](ADR-001-combat-hospital-leveling.md) (§Hospital, the persistent HP pool in fork 1, the 2026-09-04 minted-reward addendum), [ADR-002](ADR-002-timed-sessions.md) fork 1 (being busy does not block being attacked) and [ADR-003](ADR-003-battle-stats-and-equipment-slots.md) (the four stats the bots carry).
**Supersedes:** nothing. ADR-001's decision text is not edited. ADR-001 gets a dated addendum when bots ship (Action Items).

---

## Context

### Where the opponent pool stands today (verified against the live tree, 2026-12-12)

- **The reveal.** `OpponentService::find()` (`OpponentService.php:77-125`) draws the mark with `inRandomOrder()->first()` (`:101-107`). It draws from **every other character** whose `hospitalized_until` is null or in the past. There is no level window, no health filter, no busy filter on the mark (correct per ADR-002 fork 1) and no bot/NPC concept. The first reveal is free. A re-roll costs `REROLL_BASE × 2^min(rerolls, 16)` = 10, 20, 40… gold (`:127-130`). When nobody is eligible, `find()` throws "There is no one else to face." before any write (`:110-112`).
- **The search reset.** `CombatService::persistOutcome()` resets only the attacker's `opponent_id` / `opponent_rerolls` (`CombatService.php:330-331`).
- **The payout.** `persistOutcome()` pays whoever won, attacker or defender (`:333-357`):
  - gold `GOLD_REWARD_BASE + loser.level × GOLD_REWARD_PER_LEVEL` = 20 + 5L, minted (`:343-347`);
  - XP `XP_BASE + loser.level × XP_PER_LEVEL` = 50 + 10L, via `LevelingService::awardXp()` (`:352-357`);
  - both halved when `winner.level > loser.level + FARM_GAP` (5) (`:340`);
  - the loser is hospitalized for `HOSPITAL_MINUTES` = 30 (`:336`).

  The `combat_logs` row records 0 / 0 for a defender win (`:359-362`), but **the defender is paid**. `CombatServiceTest.php:862` pins that behaviour. `$levelResult['leveled_up']` is read at `:385`.
- **No cost to fight.** `assertCanFight()` (`:144-167`) checks no resource. A player may fight as often as marks are available, so the loser's 30-minute stay is the only limit on repeats. One non-hospitalized bot can be beaten **at most twice an hour**, server-wide.
- **Regen.** `RegenService::tick()` (`RegenService.php:57-72`) gives +1 energy and +10 HP every 5 minutes to **every** character below max, hospitalized ones included. It runs as two set-based UPDATEs. Bots are covered with no change. Its schedule is `routes/console.php:11` (`everyFiveMinutes()`, no `withoutOverlapping()`).

### Code that assumes every character is a human

| Reader | What it does today |
|---|---|
| `characters.user_id`: NOT NULL, unique, FK, cascade on delete (`2026_07_23_124510_create_characters_table.php:16`) | Every bot needs its own `users` row |
| `Character::$fillable = ['user_id', 'faction']` (`Character.php:46`) with `Model::preventSilentlyDiscardingAttributes(! production)` (`AppServiceProvider.php:32`) | A seeder that mass-assigns stats throws outside production. It must use `forceCreate()` or explicit assignment. |
| `LandingStats::counts()` (`LandingStats.php:25-26`): `User::count()`, `Character::count()` | Would count bots as players and characters |
| `Home::render()` faction headcount (`Home.php:50-51`, behind `config('game.faction_headcount')`) | Would count bots as faction members |
| Battle opponent card (`battle.blade.php:130-133`; the name is at `:132`, `user->name ?? 'Unknown'`) | Where the "Mercenary" tag goes |
| `combat_logs.attacker_id` / `defender_id`: NOT NULL FKs, cascade on delete | Deleting a bot erases every player's fight history with it, so the seeder must never delete |

Seeders are idempotent and keyed on `name`: `ItemSeeder` uses `updateOrCreate` (`:175`), `OccupationSeeder` uses `firstOrCreate` (`:52`). Bots hold no `character_items`.

### Forces

- **Locked constraints (CLAUDE.md).** Laravel 12, Livewire 3, Alpine, MySQL. Logic lives in `app/Services`. Combat resolves instantly. Nothing below moves any of these.
- **Scheduler is for regen only (CLAUDE.md, ADR-002 §Forces).** `game:restore-bots` is a **second scheduled job**. The owner approved it in D3, and it is HP restoration, the same family as regen. It is still an exception to the written rule, stated here rather than worked around. CLAUDE.md's Regen section is updated to name it (Action Items).
- **A second HP rule.** ADR-001 fork 1 makes HP a persistent pool restored only by the tick. ADR-004 fork 8 recommended against a full heal for NPCs for exactly this reason. D3 approves the full heal for bots, so bots alone follow a second rule: full HP every 5 minutes while not hospitalized.
- **Minted economy (ADR-001 addendum, 2026-09-04).** Every bot is a new mint source with no matching sink. Re-rolls sink about 1% of the mint (balance report §3d), and a large bot pool makes paid re-rolls rarer still.
- **Determinism.** `CombatService` takes an injected `\Random\Randomizer`, and tests seed `Mt19937`. The reward guard runs after `simulate()`, so it draws nothing and every seeded sequence stays byte-identical. `find()` keeps `inRandomOrder()`, which is unseedable on MySQL. Bot tests use the house idiom: exactly one eligible mark (`OpponentServiceTest.php`).
- **Atomicity.** The guard lives inside `resolve()`'s transaction, after `lockBoth()` and the re-check. `game:restore-bots` is one UPDATE.
- **Busy and hospital.** Bots never run sessions, so they are never busy. Being busy would not protect them anyway (ADR-002 fork 1). Hospital applies to them server-wide, on the same column as everyone else, for 30 minutes.
- **The CLAUDE.md gate.** CLAUDE.md forbids implementing "who is paid, the per-victim cap, release protection, `FARM_GAP`, the population gate or NPC opponents" until the owner accepts the relevant ADR. D3 accepts this ADR's decisions. The open items below touch ADR-005's territory and are **not** accepted.

---

## Relationship to ADR-004 and ADR-005

- **ADR-004 Part B (the NPC ladder).** This ADR **realises Part B's idea for the launch test**, under the column name **`is_bot`** (not `is_npc`). It answers Part B's open questions the way D3 decided them:
  - persisted `characters` rows (ADR-004 fork 2);
  - a fixed ladder of levels and stats, not scaled to the attacker (fork 3);
  - one `users` row per bot (DB-1 option a);
  - a faction on every bot, alternating (DB-4);
  - server-wide hospital (fork 5).

  It does **not** adopt Part B's trigger, which waited for ADR-005's per-victim cap to be Accepted (ADR-004 §B "Trigger"). That gap is open item 2.
- **ADR-004 Part A (the population gate)** stays **Proposed and untouched**. Nothing here builds it. If it is ever accepted, `musterCount()` must exclude bots (ADR-004 §B "Exclusions").
- **ADR-005** stays **Proposed and untouched**, every fork included. This ADR's reward guard is **narrower** than ADR-005 fork 4 ("pay only the attacker"): it stops payment only when the winner is a bot. A human defender that wins is still paid, exactly as today. The per-victim cap (fork 1), release protection (fork 2) and the `FARM_GAP` move (fork 5) are not adopted. If ADR-005 fork 4 is later accepted, it makes this guard redundant but harmless.
- **No edits to ADR-004 or ADR-005.** If the owner accepts any of their forks later, that is recorded on those ADRs, not here.

---

## Decision

Approved under D3. Restated from Phase 0b without additions, except for implementation notes marked as such.

### 1. Representation

- Bots are normal `characters` rows, so `CombatService`, `OpponentService`, `combat_logs` and regen work unchanged.
- They are flagged by a new column `characters.is_bot`, boolean, default `false`. No new tables.
- Each bot has a `users` row that **cannot log in**: a random 64-character password, stored hashed (the `User` model's `'password' => 'hashed'` cast, `User.php:47`), and an email on the reserved **`.invalid`** TLD (RFC 2606), so no mail is ever sent.
- *Implementation notes:*
  - The bot's email doubles as the stable upsert key, since `users.email` is already unique. That avoids a new identifier column.
  - `is_bot` is not added to `$fillable`. The seeder sets it explicitly.
  - No index on `is_bot`: at this scale (about 36 bots plus testers) the filtered counts are trivial. The database-expert confirms this in Phase 4.

### 2. Behaviour

Bots are **passive**. They never attack, work, train or buy, and no code path makes one act. They exist only as targets. Their own `opponent_id` / `opponent_rerolls` stay null / 0.

### 3. Roster

- **About 3 bots per level for levels 1–12, about 36 in total**, with alternating factions (`faction_1` Cinder Dominion, `faction_2` Tidebound Reach).
- Phase 0b says to adjust the count to the eligibility window found in Phase 0. Phase 0 found **no window**, so the count stays at about 36 unless the owner answers open item 1 with a window.
- The aim is that a player is never left with nobody to fight while some bots are in hospital.
- **Naming rule** (for the seeder, not decided here):
  - Cinder Dominion bots take brass, ash and sun names.
  - Tidebound Reach bots take salt, iron and sea names.
  - No real people and no religious references.

### 4. Stat curve

- The curve is derived by **simulation, not guesswork**. The balance-analyst runs the real `CombatService` with seeded `Mt19937` against reference players.
- A **reference player** is:
  - level N;
  - the best gear it can afford from the **final ADR-007 catalogue**;
  - a plausible number of Train sessions.
- **Targets:**
  - the reference player beats a same-level bot **60–65%** of the time;
  - it beats a bot one level lower about **75%** of the time.
- **Raw stats only.** Bots hold no `character_items`.
- The table depends on the catalogue, so it was **finalised after Phase 3** and written into §Tunables (the evasive table, confirmed by the owner 2026-12-13). No numbers are proposed in this section.

### 5. Rewards policy

When a **bot wins** a fight, skip `awardXp()` and any gold payout, so bots never level up or drift. This is one guard in `CombatService::persistOutcome()`, with tests.

*Implementation notes (shape only):*

```php
// persistOutcome(), after $winner/$loser are known (:333-334)
$loser->hospitalized_until = now()->addMinutes(self::HOSPITAL_MINUTES);   // unchanged, always runs

$payWinner = ! $winner->is_bot;

if ($payWinner) {
    // :340-347 unchanged: $isFarmGap, $goldReward, $winner->gold += $goldReward
}

$attacker->save();   // always runs: HP, hospital stay, search reset
$defender->save();   // always runs

$levelResult = ['leveled_up' => false];
if ($payWinner) {
    // :352-357 unchanged: $xp, $levelResult = awardXp($winner, $xp)
}
```

- `$goldReward` and `$xp` need defaults (0) so that `$goldChange` / `$xpChange` (`:361-362`) stay defined.
- Bots never attack, so a bot winner is always the defender, and the log already records 0 / 0 for that side. The `combat_logs` row and `CombatResult` therefore look the same as today. The only thing that changes is that the bot's own `gold` / `xp` / `level` columns stay put.
- `simulate()` is not touched, so no seeded RNG sequence changes.

### 6. Restoration

- A scheduled command, **`game:restore-bots`**, runs every **5 minutes** with `withoutOverlapping()`, registered in `routes/console.php`.
- It sets `health = max_health` for bots that are **not hospitalized**, in a **single UPDATE with no per-row loop**.
- The 30-minute hospital stay after a loss stays as it is.
- *Implementation notes:*
  - The UPDATE lives in a service method (for example `RegenService::restoreBots()`), and the command only calls it (logic stays in services).
  - It compares against PHP `now()`, never SQL `NOW()`, so `travel()` works in tests: `is_bot = true AND (hospitalized_until IS NULL OR hospitalized_until <= ?)` and `health < max_health`.
  - `RegenService::tick()` still applies +10 HP to bots as well. That is harmless.
- **Amendment (owner, 2026-12-13): heal in hospital.** The restore heals every hurt bot to `max_health` **whether or not it is hospitalized**. The `hospitalized_until` condition above is dropped, and with it the PHP `now()` comparison: the UPDATE is `is_bot = true AND health < max_health`. Reason, from the exploit audit (finding B-02): the 30-minute stay is an exact multiple of the 5-minute cadence, so a bot beaten at any minute off the cron mark is released at about 60 HP (6 regen ticks of +10) and is re-revealed before the next run. Against the placeholder curve that was a near-certain win on every lap. Hospital itself is untouched: a hospitalized bot still cannot be revealed or attacked, it just leaves hospital at full HP. The one limitation left is a bot that **wins** as defender: it keeps its chip damage until the next run (at most 5 minutes plus cron lateness), which §8 already covers.

### 7. UI

Bot opponent cards show a small **"Mercenary"** tag next to the name (`battle.blade.php:130-133`). This is presentational only: the component reads `$this->opponent->is_bot`.

### 8. Exploit review

After the build, the exploit-auditor reviews the bot loop: XP and gold farming, the `FARM_GAP` interaction, the re-roll price sink and hospital timing. That includes the window between a bot's release and the next restore, when it is attackable with partial HP.

### 9. Revisit post-launch (NOT built now)

- Keep a handful of low-level bots permanently.
- Make `find()` prefer real players once enough exist.
- Retire the rest. A retired bot must be made unrevealable, not deleted, because of the `combat_logs` cascade.

---

## Open items flagged to owner at Gate 1

> These are **discoveries made against the live code after D3 was written**. They are **not** owner decisions, and nothing in §Decision has been changed to resolve them. Both need an answer before Phase 4 builds bots. Neither re-asks D3: they are about what D3 assumed.

### Open item 1: there is no level window, so the tuned stat curve only applies to a small share of fights

**Finding.** Phase 0b assumes "about 3 bots per level" per eligibility band, and a curve tuned so that a reference player beats a same-level bot 60–65% of the time and a bot one level lower about 75%. But `OpponentService::find()` (`:101-107`) draws **uniformly from the whole pool**. With 36 bots across levels 1–12:

- A **level-1 player** draws a bot of its own level 3 times in 36 (8%), and a bot above its level 33 times in 36 (92%). At equal stats one level is worth about 30 points of win rate, and three levels make the fight a certainty (balance report §2B: 78–82% at +1, 99.2% at +3). So a newcomer loses most reveals unless it pays escalating re-rolls (10, 20, 40… gold, against a starting purse of 100).
- A **level-15 player** draws a level-1 bot as often as a level-12 one. It wins almost every fight, and every bot at level 9 or below pays it half (`FARM_GAP` 5), but it is still paid.
- The 60–65% / 75% targets describe at most the 1/12 of reveals that land on the player's own level, plus the 1/12 one level below. **The curve is tuned, but most fights never meet it.**

**Options:**

| Option | What it changes | Effect on bots per level | Cost |
|---|---|---|---|
| **A. Add a level window to `find()`**: reveal only marks within ±N levels of the seeker, and widen the window step by step (for example ±N, then ±2N, then the whole pool) when fewer than about **5** eligible marks remain (the stall floor, balance report §6c) | One `whereBetween('level', …)` plus the fallback, inside `find()`. No new RNG and no schema change. `current()` and re-roll pricing are unchanged. | Per-level count becomes load-bearing. At ±2 a mid-level player sees 5 levels × 3 = 15 bots, and a player at the L1 or L12 edge sees 9. That stays above the floor of 5 even with several in hospital, so about 3 per level holds. At ±1 a player sees 6–9 bots, so about 4 per level would be safer. Players above L12 + N reach bots only through the fallback. | **A game-rule change that needs its own owner approval.** It changes the reveal the balance report measured. ADR-004 deferred "prefer humans, or a level band, in the reveal", and ADR-005 fork 2 rejected a level-range restriction for the playtest because of pool scarcity. With about 36 bots, that scarcity argument is much weaker. It also narrows the farm in open item 2. |
| **B. Keep the uniform draw** and accept that the curve is nominal | Nothing | Per-level spacing stops mattering. Only the total pool size does (36 is far above the stall floor). The roster could even shrink. | New players face mostly stronger bots and lose most reveals. High-level players farm low bots at half pay. The Phase 3/4 simulation then has to be run under the uniform draw to say what players actually experience. |
| **C. Shape the roster instead of the reveal**: skew it toward low levels (for example more L1–4 bots) so a uniform draw favours newcomers | Seeder data only | It changes D3's "about 3 per level" | It only shifts the odds, and every level still draws from the whole band. It still changes an approved number. |

**Recommendation: A**, as a **separate owner-approved rule**: a dated addendum to this ADR, or its own ADR if the owner prefers. Suggested starting point: **±2 levels, widening when fewer than 5 marks are eligible**, with N confirmed by the balance-analyst in the same Phase 3 run that sets the stat table. A is the only option under which the approved 60–65% / 75% targets describe what players actually meet. It also caps the farm in open item 2. If the owner prefers B for the closed test, the Phase 3/4 simulation should report the uniform-draw win rates alongside the tuned ones.

**Resolution (owner, 2026-12-12): A.** The owner agreed with the recommendation in chat: opponents are revealed only within **±2 levels** of the seeker, so "a level-1 player must not face a level-12 bot". The owner's words did not mention widening; the recommendation that they agreed to included it, so the rule recorded here is: reveal only marks within ±2 levels; if fewer than about 5 eligible marks fall inside the window, widen it one level at a time until 5 are in reach or the whole pool is covered; "There is no one else to face." only when nobody at all is eligible. This is a game-rule change to `OpponentService::find()` and it applies to every character, not only bots. It supersedes, for the launch test, ADR-004's deferral of "a level band in the reveal" and ADR-005 fork 2's rejection of a level-range restriction (both stay Proposed and unedited). `current()` (a pure read of the stored mark) and the re-roll price are unchanged. The ±2 and the floor of 5 are tunables to be confirmed by the balance-analyst in the same run that sets the stat table (Action Item 2). It is implemented as its own change, "Phase 4a", ahead of the bots, because it needs no bots to be correct.

### Open item 2: bots are a farm without ADR-005's per-victim cap

**Finding.** Bots never earn (approved, §5). But **players who beat bots are paid in full** by today's formula, and fights cost nothing. ADR-004 itself warns: *"Without the cap, M NPCs give every player F-01 at k = M."* With M ≈ 36 this is an **exposure of the approved design**, stated here rather than worked around.

**Closed-form arithmetic** (labelled, not simulated; constants from `CombatService.php:40-53`). Pay per win over a bot of level L is 20 + 5L gold and 50 + 10L XP, halved (floored) when the winner is more than 5 levels above. Each bot pays at most twice an hour, server-wide.

| Bot level | Gold per win (full / halved) | XP per win (full / halved) | One bot's ceiling per hour, 2 wins (gold · XP, full pay) |
|---|---|---|---|
| 1 | 25 / 12 | 60 / 30 | 50 · 120 |
| 3 | 35 / 17 | 80 / 40 | 70 · 160 |
| 6 | 50 / 25 | 110 / 55 | 100 · 220 |
| 9 | 65 / 32 | 140 / 70 | 130 · 280 |
| 12 | 80 / 40 | 170 / 85 | 160 · 340 |

- **Whole roster** (3 bots per level, L1–12, 2 wins an hour each): at most **72 wins/h**, minting **3,780 gold/h and 8,280 XP/h** at full pay, or 1,872 gold/h and 4,140 XP/h fully halved (a winner at L18 or above). The hospital is server-wide, so this ceiling is shared by all players. In a small closed test, one active player can take most of it.
- **What one player can take.** These are illustrative upper bounds that assume the player wins; Phase 4 measures the real rates.
  - A player that wins cleanly at the §1c trainer-fighter's rate (about 15 fights/h, 99.6% wins) against a uniform draw (mean pay 52.5 gold / 115 XP at full pay) takes about **790 gold/h and 1,700 XP/h**.
  - An HP-guarded honest player at §1c "best" (3.3 fights/h) winning about 62% of near-level fights at L6 takes about **100 gold/h and 225 XP/h**.
- **Against Work** (balance report §1a/§3a): Work pays **about 12 XP/h** at every level, and 24 / 48 / 84 / 144 gold/h at the four current occupations (measured 26 / 49 / 85 / 145).
  - So the honest bot loop is about **19× Work's XP** and about 2× its gold at L6.
  - The clean-winning player is about **140× Work's XP**.
  - For comparison, the audit's 5-alt ring (F-01) is 562.5 XP/h. Bots give every player a ring of up to 36 with no accounts to create.
- **ADR-005's cap alone would bind little at this size.** At R = 6 paid wins per (attacker, bot) per 24 h, one player could still collect up to 6 × 36 wins a day: 6 × (3 × 630) = **11,340 gold/day and 6 × (3 × 1,380) = 24,840 XP/day** (about 1,035 XP/h averaged), before FARM_GAP halving. The cap bounds repeats on one victim, and 36 victims is a lot of victims.

**Candidate mitigations.** All already exist as Proposed or as open item 1. **None is chosen here.** This ADR does not change who is paid.

| Candidate | Where it lives | What it does to the bot farm |
|---|---|---|
| Per-victim cap, R = 6 per 24 h | ADR-005 fork 1 (Proposed) | Bounds repeats per bot. At M = 36 the daily ceiling stays high (above). |
| Level window | Open item 1, option A | Cuts the bots any player can reach to about 9–15, and stops high-level players reaching low bots except through the fallback |
| `FARM_GAP` 5 → 2 | ADR-005 fork 5 (Proposed) | Halves pay sooner for out-levelled bots. A fairness fix, not a farm fix. |
| Fewer bots, or a longer hospital stay for bots only | Changes D3's roster, or adds a new bot-only constant (D3 keeps 30 min) | Lowers the server-wide ceiling linearly (fewer bots) or by 30 / stay length (longer stay) |
| Accept it for the closed test | Owner's call: the test is invite-only (D2) | None. The owner watches the audit's repeat-pair SQL. |

**Where it gets measured.** The exploit-auditor pass in plan Phase 4 measures the real rates through the services.

**Dependency.** CLAUDE.md forbids implementing any change to who is paid, the per-victim cap, `FARM_GAP`, the population gate or NPC opponents until the owner marks the relevant ADR Accepted. Choosing any ADR-005 candidate above means accepting that fork of ADR-005 first. **Plan Phase 4 (building bots) therefore depends on the owner's answer to this item at Gate 1**, even though D3 has already accepted the bot design itself. If the owner chooses "accept it for the closed test", Phase 4 proceeds exactly as written.

**Resolution (owner, 2026-12-13): accept it for the closed test.** The owner was asked "Bot farm (ADR-006 item 2): how should Phase 4 handle it?" with the choices "Accept for test" and "Fewer bots", and answered **"Accept for test"**. The rule recorded here:
- No mitigation is adopted. No ADR-005 fork is accepted (per-victim cap, `FARM_GAP` move, "pay only the attacker" all stay Proposed and unbuilt), who is paid is unchanged, the roster stays about 36, and the bot hospital stay stays 30 minutes.
- Phase 4 proceeds exactly as written in §Decision. The ±2 level window (open item 1, built as Phase 4a) already narrows the bots any one player can reach to about 9–15.
- The closed test is invite-only (D2). The owner watches the audit's repeat-pair SQL, and the exploit-auditor pass (Action Item 11) measures the real rates through the services instead of the closed-form bounds above.
- This answer covers the **closed test only**. It is not a decision for an open registration launch: revisit open item 2 (and ADR-005 forks 1 and 5) before registration is opened beyond invited testers.

---

### Alternatives considered

The decisions in §Decision are already approved under D3, so this table records the alternatives those decisions displaced. It does not reopen them.

| Option | Complexity | Verdict |
|---|---|---|
| **Persisted `characters` rows flagged `is_bot`** | Low: one column, one seeder, two exclusions | **Approved (D3)**. Every combat rule applies unchanged (ADR-004 fork 2). |
| Virtual opponents generated per attacker | High | Rejected in ADR-004 fork 2: NOT NULL log FKs, no row for `opponent_id`, no hospital state, so an unbounded mint |
| Nullable `characters.user_id` plus a bot name, instead of `users` rows | Medium: schema change, null-safety audit | Not chosen. D3 picks `users` rows (ADR-004 DB-1 option a). |
| Bots earn when they win (today's code) | None | Rejected (D3). Bots would level like the §1c marks (L9 → L35–56). |
| Pay only the attacker (ADR-005 fork 4) | Trivial | Not adopted here. Broader than D3, and stays Proposed in ADR-005. |
| Rely on the regen tick alone to heal bots | None | Not chosen (D3). A beaten bot would leave hospital at +60 HP and stay a soft target. |
| Full heal on release, written lazily on the fight path | Low–Medium | Not chosen. D3 picks the scheduled single UPDATE. |

## Trade-off Analysis

- **`users` rows vs nullable `user_id`.** `users` rows need no schema change on an existing NOT NULL unique FK, and every `character->user` reader keeps working. They cost two count exclusions and an unusable-login guarantee, which the random hashed password and the `.invalid` email provide.
- **Guard on the bot winner vs pay only the attacker.** The guard is the smallest change that stops bot drift. It leaves human defenders' pay, and ADR-005's open fork, exactly where they are.
- **Scheduled full heal vs the regen tick only.** The full heal keeps every bot at its tuned strength, so the simulated win rates hold. It costs a second scheduled job and a second HP rule for one class of row (§Forces).
- **Tuning against a uniform draw.** The curve can be tuned perfectly and still not describe play. That is open item 1, not a flaw in the tuning method.

## Consequences

**Easier:**
- A small closed test always has someone to fight. 36 bots sit far above the stall floor of about 5 (§6c).
- Bots never level, so the small-pool trap (balance report §1c: marks fed by the main's losses) cannot form around them.
- Every bot fight is logged like any other, so the audit's repeat-pair SQL sees it.
- No combat math, no RNG order and no hospital rule changes.

**Harder:**
- Bots are a mint source with no per-player bound until open item 2 is answered.
- The tuned curve only describes play under a level window (open item 1).
- A second scheduled job and a second HP rule now exist.
- Bot rows can never be deleted without erasing players' history (the `combat_logs` cascade).
- Two readers must filter bots, and any future headcount must remember to.
- Bot users sit in the `users` table and must stay unusable for login if auth ever changes (for example social login or password reset once mail returns).

**Revisit post-launch:** see §Decision 9 (keep a few low-level bots, make `find()` prefer humans, retire the rest without deleting them). Also: whether bots need a reward multiplier below 1 (ADR-004's deferred "NPC multiplier"), and whether the bot hospital stay should differ from the human one.

---

## Tunables

| Constant | Proposed | Where | Effect |
|---|---|---|---|
| Roster size and spread | **About 3 bots per level, levels 1–12, about 36**, alternating `faction_1` / `faction_2` | `BotSeeder` data | Server-wide mint ceiling is linear in the count: 72 wins/h, 3,780 gold/h, 8,280 XP/h at full pay (open item 2). With no level window, only the total matters. With a ±2 window, the 9–15 bots in reach keep each player above the stall floor of 5. |
| Restore interval | **5 min** | `routes/console.php` schedule of `game:restore-bots` (`withoutOverlapping()`) | How long a released bot stays below full HP: at most 5 minutes, plus up to 60 s of cron lateness |
| Bot-winner reward guard | **On** | `CombatService::persistOutcome()` | Off means bots earn gold and XP and level up when they win as defenders, like the §1c marks (L9 → L35–56) |
| Bot hospital stay | **30 min (unchanged: `HOSPITAL_MINUTES`)** | `CombatService` | Each bot pays at most twice an hour. A bot-only value would be a new constant and is not approved. |
| Target win rate, same level | **60–65%** (reference player against the bot) | Balance-analyst simulation | Calibrates the per-level stat table |
| Target win rate, bot one level lower | **About 75%** | Balance-analyst simulation | Calibrates the per-level stat table |
| Reference player | **Level N, the best gear it can afford from the final ADR-007 catalogue, a plausible number of Train sessions** | Balance-analyst simulation | What the targets are measured against. The analyst states the exact Train count and gear set in the results. |

**Per-level stat table: FINALISE after Phase 3 via balance-analyst simulation against the final ADR-007 catalogue.**

Method:
- Fights run through the real `CombatService::resolve()` with a seeded `Mt19937` `Randomizer`.
- Reference players at each level N = 1–12 carry the best affordable ADR-007 gear and a plausible number of Train sessions.
- Bots carry **raw stats only** (no `character_items`).
- Search per level for the stat line that hits 60–65% (same level) and about 75% (one level lower), and report the seeds, n per cell and the Wilson intervals.
- If open item 1 is answered with a window, also report win rates under that window. If not, report them under the uniform draw.

Results of the 2026-12-13 run (see the Results addendum below). This is the **"evasive" table, confirmed by the owner on 2026-12-13**. It is the only raw-stat line found that meets both targets. Its look is the accepted trade-off: 6–41 HP on the battle card, 75% dodge, every fight a KO. The "natural" alternative (bots that look like players; misses the one-lower target) is in the addendum and was not chosen. Formula: strength = round(35 + 1.45(L−1)), defense 0, speed = round(6 + 0.36(L−1)), dexterity 150; max_health solved per level for 62.5% against the same-level reference.

| Level | strength | defense | speed | dexterity | max_health |
|---|---|---|---|---|---|
| 1 | 35 | 0 | 6 | 150 | 6 |
| 2 | 36 | 0 | 6 | 150 | 7 |
| 3 | 38 | 0 | 7 | 150 | 9 |
| 4 | 39 | 0 | 7 | 150 | 9 |
| 5 | 41 | 0 | 7 | 150 | 12 |
| 6 | 42 | 0 | 8 | 150 | 14 |
| 7 | 44 | 0 | 8 | 150 | 20 |
| 8 | 45 | 0 | 9 | 150 | 23 |
| 9 | 47 | 0 | 9 | 150 | 27 |
| 10 | 48 | 0 | 9 | 150 | 29 |
| 11 | 50 | 0 | 10 | 150 | 33 |
| 12 | 51 | 0 | 10 | 150 | 41 |

Unchanged: every ADR-001, ADR-002 and ADR-003 constant (`GOLD_REWARD_*`, `XP_*`, `FARM_GAP`, `HOSPITAL_MINUTES`, `MAX_ROUNDS`, the caps), `REROLL_BASE`, and `RegenService`'s tick values and cadence.

## Action Items

1. [x] **Gate 1:** open item 1 answered (A, ±2 window, 2026-12-12; built as Phase 4a). Open item 2 answered (accept for the closed test, no mitigation, 2026-12-13). Phase 4 may build the bots.
1a. [x] **Phase 4a, level window in `OpponentService::find()`:** ±2 levels, widen one level at a time below 5 eligible marks, tests for the window, the widening, the empty pool and the unchanged re-roll price; tunables as constants beside `REROLL_BASE`. Built in commit `fe8aa05` (`LEVEL_WINDOW = 2`, `MIN_ELIGIBLE_MARKS = 5`, both still awaiting balance-analyst confirmation under Action Item 2).
2. [x] **Phase 3 (after ADR-007 is approved and seeded):** the balance-analyst runs the stat-curve simulation per §Tunables and writes the per-level table into this ADR. *2026-12-13: run done; the owner confirmed the evasive table the same day. `LEVEL_WINDOW = 2` and `MIN_ELIGIBLE_MARKS = 5` are kept (recommendation in the Results addendum).*
3. [x] **Migration:** `characters.is_bot` boolean, default `false`. Add an `is_bot` boolean cast on `Character`, and do not add it to `$fillable`.
4. [x] **`BotSeeder`:**
   - idempotent, keyed on a stable bot identifier (suggested: the bot's `.invalid` email);
   - creates one `users` row per bot, with `name` from the naming rule, an email on `.invalid`, and the password set to a random 64-character string through the hashed cast (do not regenerate it on re-seed);
   - creates the character with `forceCreate()` or explicit assignment: `is_bot = true`, the faction alternating, level, stats and HP from the final table;
   - **never deletes** (the `combat_logs` cascade).
5. [x] **Restore:** a service method (one UPDATE: bots with `health < max_health`, set to `max_health`, hospitalized or not per the 2026-12-13 amendment to §6); an artisan command `game:restore-bots` that calls it; `Schedule::command('game:restore-bots')->everyFiveMinutes()->withoutOverlapping(10)` in `routes/console.php` (the overlap lock expires after 10 minutes instead of the 1440 default, so a killed run cannot stop healing for a day).
6. [x] **`CombatService` guard** per §Decision 5: the reward blocks are skipped when `$winner->is_bot`; `$goldReward` / `$xp` default to 0; `$levelResult` falls back to `['leveled_up' => false]`; hospitalization and both saves always run.
7. [x] **UI:** "Mercenary" tag on the bot opponent card (`battle.blade.php:130-133`). Presentational only.
8. [x] **Exclusions:** bots are left out of `LandingStats::counts()` `players` (users whose character is a bot) and `characters`, and out of the `Home` faction headcount (`Home.php:50-51`). `battles` keeps counting every fight. If ADR-004 Part A is ever built, `musterCount()` excludes bots too.
9. [x] **Tests** (seeded `Mt19937`, `travel()` for time, one eligible mark for reveals):
   - bots appear as opponents (`find()` reveals a bot);
   - a player can fight and beat a bot;
   - **a bot never gains XP or gold on a win**: its gold, xp and level are unchanged, the loser is still hospitalized, both rows are saved, and `leveledUp` is false;
   - a bot-win fight's `events` match a human-defender mirror under the same seed;
   - `game:restore-bots` heals only non-hospitalized bots: hospitalized bots and humans are untouched, and after `travel()` past release the bot is healed;
   - the seeder is idempotent: run it twice, row counts are unchanged and existing bots are not modified;
   - bots cannot authenticate (a login attempt fails);
   - every bot email ends in `.invalid`;
   - the Mercenary tag renders for bots and not for humans;
   - landing and Home counts exclude bots.
10. [x] **Phase 4 sim re-run:** the balance-analyst re-runs the curve against the seeded catalogue and records the results in this ADR (a dated "Results" addendum). *2026-12-13: run against the real `ItemSeeder` catalogue and recorded below.*
11. [x] **Exploit-auditor pass** on the bot loop: farming rates (open item 2, measured rather than closed form), the `FARM_GAP` interaction, the re-roll sink, hospital timing and the post-release window before the next restore. Fix only clear bugs; flag the rest. *2026-12-13: see the Exploit audit addendum below. No bug in the bot code; the released-at-60-HP finding (B-02) and the 24-hour overlap lock (B-03) were fixed on the owner's decision.*
12. [x] **When bots ship,** add a dated addendum to ADR-001: bot characters exist, never act, never earn, and are fully healed every 5 minutes, in hospital or not (§6 amendment, 2026-12-13). ADR-001's decision text is not edited. *Done 2026-12-13: addendum appended to ADR-001.*
13. [x] **Docs** (done 2026-12-13):
    - CLAUDE.md: `is_bot` in the data model; the Regen section names `game:restore-bots` as the approved second scheduled job; the "Proposed ADRs" paragraph notes that ADR-006 covers bots while ADR-004/005 stay Proposed.
    - README quick reference.
    - `docs/DEPLOY.md`: the restore schedule, covered by the same `schedule:run` cron.

---

## Results (2026-12-13): stat-curve simulation (Action Items 2 and 10)

Balance-analyst run. Report: `docs/balance/bot-curve-2026-12-13.md`. Data: `docs/balance/data/bot-curve-2026-12-13-*.md`. Code: `tests/Simulation/BotCurveSimTest.php` and `tests/Simulation/BotCurve.php` (outside the default suite). No game constant was changed.

**Method.**
- **Reference player at level N:** 2(N−1) Train sessions, alternating strength and defense. That is 22 at L12, from a 20-energy-per-level budget split half Train and half Work.
- **Reference gear:** bought greedily from the real seeded ADR-007 catalogue with 100 starting gold, plus 50L gold of bot wins and 10L gold of Work per level. Primary faction is faction_1; faction_2 differs only at L9–10 and is reported separately.
- **Bots:** raw stats only, level set directly, attacked at full HP.
- **Fights:** the real `CombatService::resolve()` with seeded `Mt19937` (seeds 101/202/303), 2,100 fights per cell, Wilson 95% intervals.
- **Search and sensitivity:** run on the real `simulate()` through reflection. It gives the same winner count per seed as `resolve()` (pinned by test 0).
- **Reveals:** the real `OpponentService::find()`.

**Finding.**
- **The two targets conflict for bots that look like players.** Each level makes the reference player stronger: +10 HP, Train, gear, and a wider damage roll. Against a matched, low-variance bot that is worth 30–40 points of win rate, not 12.5.
- **"Natural" table** (stats tracking the reference, HP within −9..+14 of `100 + 10(L−1)`):
  - same-level 59.8–66.0%, so in or within 1 point of the band;
  - one-lower **93–100%**;
  - N+1 0–18% and N+2 0–1%;
  - a knife edge: ±25% Train moves same-level to 13–33% or 91–97%.
- **"Evasive" table** (above; glass cannon at the 75% dodge cap):
  - same-level 60.5–64.6% at L2–12 (L1 69.9%, HP granularity);
  - one-lower 66.5–79.6%, mostly 70–77%;
  - N+1 44–60% and N+2 13–44%;
  - ±25% Train moves same-level only to 53–72%.
- Natural alternative, `[str, def, spd, dex, max_health]` for L1–12: 7/5/6/5/98, 9/6/6/5/114, 11/8/7/5/122, 14/9/7/5/127, 16/11/7/5/136, 18/12/8/5/152, 20/14/8/5/174, 22/15/9/5/183, 25/17/9/5/180, 27/18/9/5/190, 29/20/10/5/192, 31/21/10/5/201.

**Newcomer.** A fresh L1 character (5/5/5/5, no gear) wins 0.1% against the natural L1 bot and 29.9% against the evasive one. Both are below the ~40% flag. The Rusty Dagger (50 of the 100 starting gold) lifts it to 65% / 70%. This is flagged to the owner; the target was not moved.

**Window and floor (`LEVEL_WINDOW` = 2, `MIN_ELIGIBLE_MARKS` = 5, not changed).**
- **Reveal shares:** 1/5 per gap at L3–10; 1/3 at each of 0/+1/+2 for L1; 1/4 at L2 and L11; 1/3 at L12. L13–16 always meet L11–12 bots, with the window widening to ±3..±5 above L13. These are full-pay wins until L17.
- **Stalls:** the floor never left anyone without marks.
- **L1 problem:** the window opens upward only at L1, so expected win per reveal is 22.6% (natural) or 46.1% (evasive). With the three L1 bots in hospital it is 0.0% or 33.9%.
- **Recommendation:** keep 2 and 5 with the evasive table. With the natural table, the L1–2 upward-only reveal needs a rule decision (for example a narrower upward window, or a "tutorial" L1 row tuned to the fresh character). That is an ADR change, not a tunable.

**Owner decision (2026-12-13): the evasive table.** It meets both approved targets and holds for a band of players, at the cost of looking unlike players. The natural table (looks like players, but misses the one-lower target by 18–25 points and holds only for near-reference players) was not chosen. The table is in `database/seeders/data/bots.php`.

---

## Exploit audit (2026-12-13): the bot loop (Action Item 11)

Exploit-auditor run through the real services, seeded `Mt19937`, one-minute steps. Test file: `tests/Exploits/BotLoopTest.php` (outside the default suite). No clear bug in the bot code was found and `app/` was not edited by the audit. The farm-rate measurements were taken with a placeholder stat table that preceded the final one, so the win-probability figures move with the table; the structural findings below (the window widening, the 72 wins/h ceiling, the pool exhaustion, the races) do not.

| Finding | What it is | Status |
|---|---|---|
| **B-01** | **The ±2 window does not bound one strong player.** The window radius counts only bots that are out of hospital, so every bot a farmer hospitalizes drops out of the count and the window widens until it covers the roster. A player who always wins took all 36 bots within the first hour: the server ceiling of 72 bot wins an hour, about 2,230 gold and 4,900 XP an hour over 6 hours (about 1,960 and 4,330 over 24, as FARM_GAP halving bites). Re-hitting each bot as it is released keeps the whole pool in hospital, so other players find no bot to fight. Players above L12 reach the L11–12 bots through the floor of 5, at full pay until L17. | **Owner re-confirmed the acceptance on 2026-12-13** for the invite-only test, knowing this. Revisit open item 2 (and ADR-005 forks 1 and 5, or ADR-004 Part A) before registration opens beyond invited testers. Watch the repeat-pair SQL for one attacker at about 72 fights an hour. |
| **B-02** | A bot released from hospital was at about 60 HP and could be re-revealed before the next restore, because the 30-minute stay is a multiple of the 5-minute cadence. | **Fixed by the owner's amendment to §6 (heal in hospital).** Regression test in `BotLoopTest.php`. |
| **B-03** | `withoutOverlapping()` holds its lock for 1440 minutes, so a killed restore run would stop bot healing for a day. | **Fixed:** `withoutOverlapping(10)`. |
| **B-04** | Registration accepts `*@bots.invalid`. A human who takes a roster email before the first seed makes `BotSeeder` skip that bot (it is create-only and keyed on email). The invite gate and the deploy order (seed before any registration) make it unlikely. | **Flagged, not built.** If the roster grows later, seed it before anyone can register, or reject `.invalid` addresses at registration. |

Checked and found clean: the restore racing a fight (proved on a scratch MySQL: the UPDATE waits on the fight's row locks and re-checks its WHERE afterwards, no lost update, no double payment, no deadlock); the reward guard (it keys on the winner, no path avoids it, and a bot can only become an attacker through code); landing and Home counts; and a bot account cannot be used to log in.

Also recorded by the audit: an honest L6 player earns about 1–2.5× Work's gold and 8–22× its XP from bots. An always-winning player earns about 400× Work's XP. The old five-alt ring (F-01) made 233.8 gold/h and 562.5 XP/h; one strong account now earns about 10× that with no alts. The bound is hospital time (36 bots × 2 wins an hour), not the window.
