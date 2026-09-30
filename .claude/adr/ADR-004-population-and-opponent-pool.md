# ADR-004: Population Floor and Opponent Pool

**Status:** Proposed
**Date:** 2026-09-30
**Deciders:** Mouhamad (project owner)
**Related:** [ADR-005](ADR-005-farming-and-reward-controls.md) is decided alongside this one. Part B here depends on ADR-005's per-victim cap, and ADR-005 fork 4 sets this ADR's gate threshold. Also related: [ADR-001](ADR-001-combat-hospital-leveling.md) (§Hospital, the 2026-09-04 minted-reward addendum, and the "Revisit post-MVP" list) and [ADR-002](ADR-002-timed-sessions.md) fork 1 (being busy does not block being attacked).
**Supersedes:** nothing. If this ADR is accepted, ADR-001 gets a dated addendum (Action Items). ADR-001's decision text is not edited.

---

## Context

### Where the opponent pool stands today

- **The reveal is the only way into a fight.** `Battle::attack()` fights only the mark returned by `OpponentService::current()` (`Battle.php:93-109`), and `CombatService::resolve()` has no other caller (exploit audit §3). `OpponentService::find()` (`OpponentService.php:77-125`) draws that mark with `inRandomOrder()` from every *other* character that is not hospitalized (`:101-107`). When there is no such character, it throws "There is no one else to face." before any write (`:110-112`).
- **The pool is exactly the human population.** Nothing else supplies opponents.
- **The winner is paid whichever side it was on** (`CombatService::persistOutcome()`, `CombatService.php:333-357`). So every fight a weak attacker loses pays the defender and moves it toward a level-up.

### What the balance report measured (`docs/balance/balance-report-2026-09-29.md`)

- **Stall.** Below about 5 eligible marks, even a strong solo player is blocked. At N = 20 the trainer-fighter still hit "There is no one else to face" 131–143 times in 151 h (§6c).
- **Trap.** Take passive marks at levels 1–10 and a player who attacks whatever is revealed:
  - At N = 5 it is a trap. 3 of 5 seeds won 0–4 of about 3,030 fights while the marks climbed from L9 to L35–56.
  - At N = 10 the trap is delayed. The player is caught around L30 by marks at L52–54.
  - At N = 20 the trap is gone: L50 in 747 h (§1c, §6c).
  - The mechanism is that every loss pays the defender.
- **NPC ceiling.** An NPC at level L, hospitalized server-wide like anyone else, puts at most 2(20+5L) gold and 2(50+10L) XP per hour into the whole server. At L10 that is 140 gold/h and 300 XP/h, which is 25× a Worker's XP (§6c).
- **Default-stat NPCs are free wins.** An NPC with default stats loses with certainty to anyone 3+ levels above it (§2B: 99.2%), or at L5 to anyone with +2 in every stat (§2A: 98.8%).

### Code that assumes every character is a human

| Reader | Assumption |
|---|---|
| `characters.user_id` NOT NULL, unique, FK with cascade (`2026_07_23_124510_create_characters_table.php:16`) | Every character has a user |
| `combat_logs.attacker_id` / `defender_id` NOT NULL FKs with cascade (`2026_07_24_105951_create_combat_logs_table.php:16-17`) | Both fighters are rows |
| `characters.opponent_id` self-FK, nullOnDelete (`2026_08_31_120000_add_opponent_search_to_characters_table.php:25`) | A mark is a row |
| `LandingStats::counts()` (`LandingStats.php:22-29`) | `User::count()` counts players; `Character::count()` counts characters |
| `Home::render()` faction headcount (`Home.php:50-52`) | Every character in a faction is a person |
| `RegenService::tick()` (`RegenService.php:57-72`) | Regenerates every row |
| `CombatResult::displayName()` (`CombatResult.php:59-62`), `battle.blade.php:132` | The name comes from `user->name`. Both are already null-safe. |

### Forces

- **Locked constraints (CLAUDE.md).** Laravel 12, Livewire 3, Alpine, MySQL. Logic lives in `app/Services`. The scheduler runs regen only; everything else is a lazy timestamp. Combat resolves instantly. MVP scope. Nothing below needs any of these to move.
- **Gold is minted, not conserved** (ADR-001 addendum 2026-09-04). This is deliberate, not a bug. Any new opponent supply is also a new mint source, and nothing takes gold back out: re-rolls sink about 1% of the mint (§3d).
- **An NPC is an infinite passive victim.** To the code it is the same thing as an alt (§5e). This ADR must not reopen F-01, so it relies on ADR-005's per-victim cap.
- **Determinism.** `CombatService` takes an injected `\Random\Randomizer`, and tests seed it. `OpponentService` draws no PHP randomness. Its `inRandomOrder()` becomes `RANDOM()` on SQLite and `RAND()` on MySQL. MySQL's cannot be seeded; the balance harness had to override SQLite's (§0 note 1, §7).
- **The playtest is private and invite-only** (`docs/DEPLOY.md`, "Registration gate"). The owner controls how many testers there are.
- **Every population in the report is passive.** Real players level and fight back (§8, §10 gap 1), which "likely raises" the trap threshold (§6c).

### Forks that need an explicit answer

**1. NPCs, a population gate, or both?**

- **Recommended:**
  - **Playtest:** the population gate only (Part A).
  - **Later:** NPCs as a persisted, fixed ladder (Part B). Build it only if the playtest shows real scarcity (§8, last row), and only once ADR-005's per-victim cap is accepted.
- **Why:**
  - The gate is one COUNT and one message, and it keeps Battle from opening into the tiny pool where §6c's stall and trap live.
  - NPCs bring three costs:
    - They are a new mint source, which the report only bounds in closed form.
    - They need a schema change on `characters` with an open identity question (DB-1).
    - They would muddy the thing the playtest exists to measure: how real players fight each other (§8).
  - If ADR-005 fork 4 is accepted, a loss no longer pays the defender. The trap's mechanism is then gone, and what remains is scarcity, which the invite count controls.
- **Cost of the alternatives:**
  - **NPCs now:** all of Part B before the first tester (migration, seeder, three exclusions, a balance run), plus a faucet in the playtest data.
  - **Both now:** the same, plus the gate.
  - **Gate only:** if fewer than G + 1 testers join, Battle never opens and combat goes untested. The owner then either lowers G (a config value) or triggers Part B.

**2. If NPCs: persisted `characters` rows, or virtual opponents generated per attacker?**

- **Recommended:** persisted `characters` rows with an NPC flag.
- **Why:** every existing rule then applies with no combat-code change: the hospital (server-wide), lock ordering, the `combat_logs` FKs, `opponent_id`, and ADR-005's cap, which keys on the defender's id.
- **Cost of virtual opponents:**
  - `combat_logs.defender_id` is a NOT NULL FK. It would have to become nullable with an NPC descriptor, or NPC fights would go unlogged, which means no cap and no audit trail.
  - `opponent_id` cannot hold a virtual mark. A parallel column would be needed so that a refresh is not a free re-roll.
  - There is no row to hospitalize, so nothing limits how often one attacker beats a virtual NPC except its own HP. An attacker that one-shots loses no HP, so the only limit is the request throttle (120/min, and F-05's batching gets past even that). The mint would be unbounded.
- **Open for the database-expert** (not settled here): DB-1 to DB-4 in the Open questions.

**3. Scaled to whom?**

- **Recommended:** a **fixed ladder**. Each NPC has a fixed level and a fixed stat line from a seeder. NPCs are not scaled to the attacker.
- **Why:**
  - Shared rows cannot be scaled per attacker, and a ladder is deterministic and easy to read.
  - "Beatable but not free" can only hold within a level band:
    - Default stats are free wins for anyone 3+ levels above (§2B: 99.2%), or at L5 for anyone with +2 in every stat (§2A: 98.8%).
    - A stat line on the honest 50/50 curve H(L) (200 points at L5, 900 at L10, §1b) cannot be beaten by an untrained player of the same level (§3b: 0% wins from L10).
  - Anything between those two is a balance choice. Because trained points dominate (§1b, §4), every fixed line eventually becomes free. After that, FARM_GAP halving (ADR-005 fork 5) is what limits the pay from an outlevelled NPC.
- **Values:** owner to choose; evidence needed. The balance-analyst runs the §1c policies against the proposed ladder before Part B is built.
- **Cost of scaling to the attacker:**
  - It needs either per-attacker NPC rows, which give every player a private ring, or re-statting shared rows at each reveal, which races.
  - An NPC that is always at your level is a coin flip whose ties go to the defender (§2A), so it becomes a losing treadmill for a newcomer.

**4. Do NPCs mint gold and XP? Do they earn when they win?**

- **Recommended:**
  - Beating an NPC pays the **normal ADR-001 formula**, with no NPC multiplier.
  - **NPCs never earn.** With ADR-005 fork 4 (only the attacker is paid) this is automatic, because an NPC never attacks. If fork 4 is rejected, `persistOutcome()` needs an explicit guard that pays no NPC winner. Without that guard, NPCs level exactly like the §1c marks (L9 → L35–56).
- **Cost of the alternatives:**
  - **NPCs pay 0:** Battle is always available but gives no progression, which is not what the owner asked for.
  - **An NPC multiplier:** one more constant. Add it later if the ceiling in Decision §B turns out too generous.

**5. Does an NPC take the 30-minute hospital stay, and is it server-wide or per attacker?**

- **Recommended:** server-wide, on the same `hospitalized_until` column as everyone else, plus ADR-005's release protection.
- **What that bounds:**
  - One NPC puts at most 2(20+5L) gold and 2(50+10L) XP per hour into the whole server (§6c). ADR-005's protection window P lowers that to 60 / (30 + P) wins per hour.
  - For each attacker, ADR-005's cap allows R paid wins per NPC per 24 h. A roster of M NPCs is therefore at most an M-alt ring under that cap.
  - That is exactly why Part B requires ADR-005. Without the cap, M NPCs give every player F-01 at k = M.
- **Cost of the alternatives:**
  - **Per-attacker stay:** a new (attacker, NPC) state table, and every attacker gets 2 wins/h from each NPC. That is F-01 at k = M for everybody.
  - **No stay:** unbounded, as in fork 2.

**6. What is the gate threshold for the playtest, and what does Battle show below it?**

- **Recommended:**
  - G = **10 other characters** (the report's N), set in config as `game.battle_min_population`.
  - Below G, Battle shows a muster notice with the count and a disabled Seek button, and `find()` refuses server-side before any write.
- **Why 10:**
  - It is twice the ~5-mark stall floor (§6c).
  - It is the smallest measured N at which every naive seed escaped early (L20 in 116 h, §1c). At N = 10 the trap only closes in around L30. Even at N = 20 the naive policy needs 206 always-on hours to reach L30 (§1c), far longer than a short playtest.
  - With ADR-005 fork 4 accepted, the trap's mechanism is gone and 10 is simply a margin against scarcity.
  - With fork 4 rejected, N = 20 is where the model's trap disappears (§1c). The owner then chooses between 10 and 20.
- **Cost of the alternatives:**
  - **6:** exactly the stall floor, and prone to the trap if fork 4 is rejected.
  - **20:** probably more testers than a private playtest will have.

**7. How do NPC generation and selection stay reproducible under seeded `Randomizer` streams? Does the reveal need a seedable equivalent?**

- **Recommended:** **no new randomness.**
  - The gate is a count.
  - The ladder is fixed seeder values with no RNG.
  - Selection keeps `inRandomOrder()`. Tests keep the house idiom: one eligible mark, or "hospitalize whoever was revealed" (`OpponentServiceTest.php:132-153`).
- **Cost of a seedable reveal** (inject a `Randomizer` into `OpponentService` and pick from plucked ids):
  - It would make MySQL simulations reproducible and let a test assert which mark was drawn.
  - The price is O(eligible) ids per search.
  - It must be a **separate instance**, never a container singleton shared with `CombatService`: interleaved draws would shift every seeded combat test.
  - Nothing in this ADR needs it, so it is deferred.

**8. What happens to the minted-gold economy, the busy and hospital rules, and the search state?**

- **Recommended:** Part A has no economic effect: it removes fights and mints nothing. Part B:
  - **Economy.** Adds a mint source with no sink (§3), bounded by the ceilings in Decision §B.
  - **Busy.** NPCs never run sessions, so they are never busy. That would not matter anyway: busy does not block being attacked (ADR-002 fork 1).
  - **Hospital.** Unchanged, server-wide. The persistent HP pool applies (ADR-001 fork 1): an NPC leaves a 30-minute stay with +60 HP (6 ticks × 10), so it is easier to beat until regen tops it up. No special-casing.
  - **Search state.** NPCs never search, so their own `opponent_id` / `opponent_rerolls` stay null / 0. As marks they are ordinary ids in `opponent_id`. `persistOutcome()` resets only the attacker's search (`CombatService.php:330-331`).
- **Cost of the alternative** (full-heal NPCs on release): a lazy write on the fight path, and a second HP rule next to ADR-001's persistent pool.

---

## Decision

### A. Population gate (build for the playtest)

```php
// config/game.php: an ops switch, the same kind as faction_headcount / landing_stats
'battle_min_population' => (int) env('GAME_BATTLE_MIN_POPULATION', 10), // other characters; 0 disables

// OpponentService
public function musterCount(Character $c): int   // pure read: characters other than $c (humans only once Part B exists)
public function arenaOpen(Character $c): bool    // musterCount($c) >= config('game.battle_min_population')

// find(): after the hospital and busy checks, before pricing. Throws before any write,
// so a refused search costs nothing (same guarantee as the existing "no one else" path).
if (! $this->arenaOpen($fresh)) {
    throw new GameActionException(/* muster copy */);
}
```

- **Why the threshold is config, not a service constant.** It is a playtest switch that the owner will lower or zero without touching game math, like the two switches already in `config/game.php`. The combat constants stay constants.
- **What the Battle page shows below G** (a `#[Computed] arenaOpen` on the component):
  - An in-character notice with the count, for example: "The arena stands quiet: *n* of *G* warriors have mustered. Work and train while the ranks fill." Final wording is the owner's.
  - Seek disabled.
  - Work, Train, Market and Hospital are untouched.
  - The count reveals nothing that the landing page's `LandingStats` does not already show.
- **Where the gate is enforced.** Only in `find()`. `resolve()` is reachable only through a revealed mark, and no mark can be revealed while the gate is closed. If deletions later drop the population below G, a mark already revealed can still be fought. That is harmless and deliberate.
- **Tests (deterministic, no RNG):**
  - Below G, `find()` throws: no gold taken, `opponent_id` unwritten.
  - At exactly G it reveals.
  - `config(['game.battle_min_population' => 0])` disables the gate.
  - Battle renders the notice (`assertSee`, per the house flash idiom).
  - Existing `OpponentServiceTest` / `BattleTest` set the config to 0, or seed enough characters.

### B. NPC ladder (design recorded, not built now)

**Trigger.** Build Part B only when **both** conditions hold:
1. ADR-005's per-victim cap is Accepted.
2. Either the playtest has fewer than G + 1 testers, or its logs show "There is no one else to face" rising sharply below ~5 eligible marks (§8, last row).

**Schema** (shape only; DB-1 to DB-4 must be answered first):

```php
Schema::table('characters', fn (Blueprint $t) => $t->boolean('is_npc')->default(false));
// NPC identity (a users row per NPC, or a nullable characters.user_id plus a name) is DB-1.
```

**`NpcSeeder`**
- Upserts a fixed roster keyed on a stable identifier (DB-3). It **never deletes**: `combat_logs` cascade-deletes with the character, which would erase every player's history with that NPC.
- Each NPC gets:
  - a ladder level L;
  - `max_health = health = 100 + 10(L−1)` (the `LevelingService` curve);
  - the chosen stat line for L;
  - gold 0;
  - a faction (DB-4).

**Behaviour.** No code path ever makes an NPC act, and every rule below comes from existing code:

| Rule | How it applies to NPCs |
|---|---|
| Revealed | By the unchanged `find()`, uniformly alongside humans |
| Fought | By the unchanged `resolve()` (lock order, re-check, one transaction) |
| Hospitalized | On the same column, server-wide, plus ADR-005's release protection |
| HP | Persistent pool, regenerated by the existing tick |
| Paid wins | ADR-005's cap, keyed on the defender id |
| Earning | Never. Automatic under ADR-005 fork 4; otherwise one guard in `persistOutcome()` (fork 4 here) |

**Exclusions** (the only readers that change):

| Reader | Change |
|---|---|
| `LandingStats::counts()` | `characters` excludes NPCs; `players` excludes NPC users if DB-1 picks user rows; `battles` counts every fight, because they happened |
| `Home::render()` faction headcount | Excludes NPCs |
| The Part A gate | Counts humans only, and is normally set to 0 once NPCs ship |

**Mint ceilings.** Closed form, labelled; the balance-analyst confirms before the build.

- **Server-wide, per NPC:** ≤ 60 / (30 + P) wins/h, each paying (20+5L) gold and (50+10L) XP. With P = 0 that is §6c's 2(20+5L) / 2(50+10L) per hour.
- **Per attacker, per day:** ≤ R × Σ over the roster of the per-win reward. R is ADR-005's cap. Rewards are halved once the attacker passes an NPC by more than FARM_GAP.
- **Example, placeholder roster only (not a proposal):** 5 NPCs at levels 1/3/5/7/9 (the report's N = 5 spread), with ADR-005's R = 6.
  - A player who beats all five up to the cap earns ≤ 6 × (60+80+100+120+140) = 3,000 XP/day (125 XP/h, ~10× Work) and ≤ 6 × (25+35+45+55+65) = 1,350 gold/day.
  - These rates halve once the player is past L9 + FARM_GAP.
  - That is a newcomer's pace in a healthy population: §1c naive at N = 20 reaches L10 in 38 h, against Work-only's 366 h.
  - Whether that is the intended pace is the owner's call.

### Alternatives considered

| Option | Complexity | Verdict |
|---|---|---|
| **Population gate (config threshold)** | Low: one COUNT, one message | **Chosen for the playtest** |
| Operational only: invite ≥ G + 1 testers, no code | None | Viable fallback. It loses the first-days guard (the first few testers farming each other before the rest arrive) and the explanatory notice. |
| **Persisted fixed-ladder NPCs** | Medium: one column, one seeder, three exclusions, DB-1 | **Chosen for later**, conditional on ADR-005 |
| Virtual NPCs generated per attacker | High | Rejected: NOT NULL log FKs, no row for `opponent_id`, no hospital state, so an unbounded mint (fork 2) |
| NPCs scaled to the attacker's level | High | Rejected: a private ring per player or racy re-statting, and a coin-flip treadmill (fork 3) |
| NPC stay per attacker, or no stay | Medium / Low | Rejected: F-01 at k = M for everyone, or unbounded (fork 5) |
| NPC reward multiplier | Low | Deferred: add one constant if the §B ceiling is too generous |
| Prefer humans, or a level band, in the reveal | Medium | Deferred: changes the reveal procedure the report measured |
| Seedable reveal (injected `Randomizer`) | Low–Medium | Deferred: nothing here needs it (fork 7) |

## Trade-off Analysis

- **Gate vs NPCs for the playtest.** The gate prevents the bad state; NPCs replace it with a new state that must itself be balanced. For a playtest whose job is to measure real players (§8), preventing is better. The cost lands only if the owner cannot gather G + 1 testers.
- **Config vs constant for G.** The gate is a switch the owner will turn off, not a combat rule. Keeping it next to `faction_headcount` / `landing_stats` keeps game math in services and ops switches in config.
- **Counting all other characters vs eligible ones.** The eligible count swings every 30 minutes as marks go in and out of hospital, so the arena would open and close under a player's feet. The total is stable, and it is what §1c's N measures.
- **Persisted vs virtual NPCs.** Persisted costs a schema question (DB-1) once. Virtual costs a second implementation of hospital, logging and search state, and if any piece is missed the mint is unbounded.
- **Full formula vs NPC multiplier.** No new constant now. Roster size and levels are already the knobs, and ADR-005's cap bounds per-player intake.

## Consequences

**Easier:**
- The playtest never opens Battle into the §1c trap or the §6c stall.
- Players see why Battle is closed instead of a bare "There is no one else to face".
- The NPC design is ready and reuses every existing combat rule.
- NPC fights are logged like any other, so the audit's repeat-pair SQL keeps working.

**Harder:**
- Combat cannot be playtested until G + 1 testers exist, unless G is lowered.
- Battle renders gain one COUNT.
- Part B adds a column on the hottest table, an identity decision (DB-1), exclusions in three readers, and a mint source that has to be sized.
- NPC rows can never be deleted without erasing players' fight history (cascade).

**Revisit post-MVP:**
- Prefer humans in the reveal once the population is healthy.
- An NPC reward multiplier.
- NPC full-heal on release.
- A seedable reveal if a test ever needs to assert which mark is drawn.
- Removing the gate (G = 0) once the population sits well above 20.
- Preserving combat history across deletion (already on ADR-001's list), which would also free NPC rows from the never-delete rule.

## Tunables

| Constant | Proposed | Where | Effect |
|---|---|---|---|
| `game.battle_min_population` (G) | **10** (other characters) | `config/game.php` (env `GAME_BATTLE_MIN_POPULATION`) | Battle opens once 10 other characters exist. 6 is the stall floor (§6c). Use 20 if ADR-005 fork 4 is rejected and the owner wants the model's trap-free N (§1c). 0 disables the gate. |
| NPC roster: count M and levels | **owner to choose; evidence needed** | `NpcSeeder` (Part B) | Per-player intake ≤ R × Σ reward over the roster per day; server-wide ≤ M × 60/(30+P) wins/h. The report's band is levels 1–10 (§1c). |
| NPC stat line per level | **owner to choose; evidence needed** | `NpcSeeder` (Part B) | Between default 5s (free for anyone 3+ levels up, §2B) and H(L) (unbeatable for an untrained same-level player, §3b). The balance-analyst measures the chosen line. |
| NPC reward | **no new constant**: the ADR-001 formula | `CombatService` | NPCs pay what a human of that level pays, subject to ADR-005's cap and FARM_GAP |

Unchanged: every ADR-001, ADR-002 and ADR-003 constant, `REROLL_BASE`, and `RegenService`'s tick values and cadence.

## Action Items

1. [ ] Owner answers forks 1–8 and the tunables. Only the owner sets Status to Accepted.
2. [ ] **Part A.** Add `game.battle_min_population`; add `OpponentService::musterCount()` / `arenaOpen()` and the refusal in `find()`; add the Battle computed and the muster notice. Tests per Decision §A. Set existing opponent and battle tests' config to 0, or seed enough characters.
3. [ ] **Part A.** `docs/DEPLOY.md` pre-playtest checklist: "invite at least G + 1 testers, or lower `GAME_BATTLE_MIN_POPULATION` (then `config:cache`)".
4. [ ] **Part B (only on its trigger).** Database-expert answers DB-1 to DB-4. The balance-analyst runs the §1c policies and the §3b loop against the proposed ladder under ADR-005's cap. Then: migration, `NpcSeeder` (upsert, never delete), the three exclusions, and tests covering: reveal includes NPCs; an NPC never earns; the cap applies to NPC victims; the hospital is server-wide; NPC rows are excluded from the headcount and landing counts.
5. [ ] At acceptance, add a dated addendum to ADR-001 (not done by this ADR):
   - Part A: Battle is closed below the population gate.
   - Part B: NPC characters exist, never act, and never earn.
6. [ ] Docs: CLAUDE.md (the Battle gate in the MVP description; `is_npc` in the data model if Part B ships), README quick reference, and a note in the balance report's §8 table that the gate changes the "no one else to face" measurement.

## Open questions (not decided here)

- **DB-1 (database-expert). NPC identity.** Option (a): one `users` row per NPC. No schema change, but `users.email` is unique and NOT NULL, the password must never verify, and `LandingStats`' player count must filter them. Option (b): make `characters.user_id` nullable and add a display name for NPCs. MySQL allows repeated NULLs in the unique index. `CombatResult::displayName()` and `battle.blade.php:132` are already null-safe; `EnsureCharacterExists` and `FactionSelect::confirm()` resolve through `user->character` and are unaffected. Which one, and what else reads `character->user`?
- **DB-2 (database-expert).** `is_npc` type and default. Does filtering the headcount and landing counts on it need an index at playtest scale?
- **DB-3 (database-expert).** A stable upsert key for NPC rows, given the `combat_logs` cascade.
- **DB-4 (database-expert).** Should NPCs carry a faction (the column is NOT NULL, default `faction_1`), or should the column become nullable for them?
- **Owner.** How many testers will the private playtest have? If fewer than 11, Part A closes Battle at G = 10, and the choice is between a lower G and building Part B first.
- **Balance-analyst.** For Part B, the §1c policies against the chosen ladder and stat line under ADR-005's R and P. Also, re-measure §1c naive at N = 5/10 with defenders unpaid (ADR-005 fork 4) to confirm the trap is gone.
