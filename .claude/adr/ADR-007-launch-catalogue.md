# ADR-007: Launch Catalogue (80 V1 Items, 25 V1 Occupations)

**Status:** Accepted 2026-12-12. The owner replied "Approve ADR-007" at Gate 1, with the proposal summary in front of them. Resolution of the forks: every fork takes option **A** (the recommended option), with fork 6 taken literally as written, i.e. **A: Farmhand / Village Courier stay at 1**, because the approved tables show 1 and the fork was marked optional. Changing fork 6 to B is a two-number edit (both jobs to 2) plus a re-run of the time-to-afford sim; it needs no other change.
**Date:** 2026-12-12
**Deciders:** Mouhamad (project owner). This is the one approval at Gate 1 of `.claude/plans/launch-prep.md.md` (decision D4). Names and numbers need approval; flavour text does not.
**Numbering note:** the launch-prep plan calls this "ADR-005 (catalogue)". ADR-004 and ADR-005 already exist as Proposed ADRs on other topics and are not edited, and the bots ADR is ADR-006. Wherever the plan says "ADR-005 (catalogue)", read ADR-007.
**Related:** [ADR-003](ADR-003-battle-stats-and-equipment-slots.md) (the slot model and delta budgets every row here must respect; Accepted, not edited), [ADR-006](ADR-006-bot-opponents.md) (its per-level bot stat table is calibrated against this catalogue), [ADR-002](ADR-002-timed-sessions.md) (Work sessions snapshot `gold_per_energy` at start).
**Supersedes:** nothing. ADR-003 §5 is not edited; fork 1 decides how its range is read for the starter tier.

**Source of every number.** Every number in this ADR comes from the balance analyst's proposal, `docs/balance/launch-catalogue-proposal-2026-12-12.md` (cited as "report §n"), and its machine-readable twin `docs/balance/data/launch-catalogue-proposal-2026-12-12.json`. None was invented or altered here. Where a number looks inconsistent, it is listed under §Reviewer notes, not changed. The two large tables are injected from the JSON so they cannot drift.

---

## Context

### What exists today (verified against the tree, 2026-12-12)

- **Items.** `ItemSeeder` seeds 11 rows with `updateOrCreate` keyed on `name` (`ItemSeeder.php:175-176`): 5 weapons (Rusty Dagger, Iron Sword, Cursed Blade, and the faction pair Ashen Scimitar `faction_1` / Tidebound Axe `faction_2`), 2 shields, 2 head, 2 body. No row has art (`image` null). Tests reference them by name.
- **Occupations.** `OccupationSeeder` seeds 4 rows with `firstOrCreate` keyed on `name` (`OccupationSeeder.php:51-55`): it **never updates an existing row and never deletes**. Grave Digger L1-5 (2), Cursed Courier L3-10 (4), Bone Merchant L8-20 (7), Soul Broker L15+ `max_level` null (12).
- **No unique index on `items.name` or `occupations.name`** (`create_items_table.php:16`, `create_occupations_table.php:16`: plain `string('name')`). Both seeders key on name, so a duplicate name in seed data silently collapses into one row.
- **Foreign keys that shape seeding:** `character_items.item_id` is `cascadeOnDelete` (`create_character_items_table.php:17`), so deleting an item row deletes every player's copy. `characters.activity_occupation_id` is `nullOnDelete` (`add_activity_columns_to_characters_table.php:24`), so deleting an occupation is safe; a running shift keeps its snapshotted rate (`activity_gold_rate`).
- **`occupations.gold_per_energy` is `unsignedInteger`** (`create_occupations_table.php:20`): every rate is a whole number.
- **Level gate on Work.** `WorkService::start()` rejects a level outside `[min_level, max_level]`; `max_level` null means no upper cap (`WorkService.php:46-48`). The game has no level cap.
- **Market.** Slot tabs (`shopSlot` / `selectSlot()`) and per-slot fallback icons (`$iconOf`, `market.blade.php:53-57, 108-119`) **already exist**. The faction lock tag exists (`Item::factionName()`, `Item.php:37`, added in plan Phase 1). There is no `Item::imageUrl()` yet; the Blade computes art inline (`$artOf`, `market.blade.php:49`).
- **Tests that touch occupations.** Feature tests create their own occupation rows and do not depend on the seeder. Every `tests/Simulation/*SimTest.php` seeds the real `OccupationSeeder`, and `Sim::bestOccupation()` ends in `firstOrFail()` (`tests/Simulation/Sim.php:173-179`), so a level with no job throws. `tests/Exploits/AltRingFarmingTest.php:113-114` hard-codes Soul Broker 12 and Grave Digger 2 as its baseline.
- **The generator already exists.** `tests/Simulation/LaunchCatalogue.php` builds the 80 items and 25 jobs from `.claude/reference/v1-catalogue.json` and holds the guard functions (`budgetViolations`, `duplicateNames`, `dominatedUpgrades`, `badFactions`). `tests/Simulation/LaunchCatalogueSimTest.php` (tests A-E) runs it through the real services. Neither is in a `phpunit.xml` testsuite. Regeneration path: change a constant in `LaunchCatalogue.php`, re-run test A, which rewrites the JSON.

### What is missing

The 80 V1 items and 25 V1 jobs (D4), with V2 stats, levels, prices and pay assigned by formula, since V1 per-item stats are random noise and are not used (plan "What V1 gave us").

### Forces

- **Locked stack and layering.** This ADR is seed data plus a seeder behaviour change. No service math, no RNG draw, no schema change is required (the unique index in fork 11 is optional).
- **ADR-003 budgets.** Weapon deltas 0..10; head/body/shield 0..3; shield speed and dexterity both -3..-1 (ADR-003 §5).
- **Frozen starters** (plan ground rule): the 11 rows keep names, stats, levels and prices. Several findings below exist only because of them.
- **"A faction gives no stat bonus"** (plan Phase 1): faction wares must be equal in power, checked by simulation.
- **Combat rules as coded** (report §0): damage `max(1, str - def ± U(level))`; dodge `min(floor(dex/2), 75)`; miss from the speed deficit; speed decides turn order, tie to the attacker; 10 rounds then HP. One point of speed decides who swings first.
- **Work as coded** (report §0): whole bar spent, `energy × gold_per_energy`, `max_energy = 9 + L`, 12 energy/h regen.
- **Determinism.** Catalogue rows are data. Seeded combat sequences are unchanged; only which items a simulated loadout can buy changes.
- **Never delete item rows** (the `character_items` cascade). Occupation rows can be deleted safely.

---

## Decision

### 1. Items: starter tier plus five elemental tiers

**The 11 existing rows stay untouched as the starter tier (T0):** names, stats, levels, prices, no art.

**The 80 V1 items become tiers T1..T5** (report §1a):

1. Within each slot, sort the 20 V1 items by (V1 level, V1 cost, V1 id); tier = floor(rank / 4) + 1. V1 level is an ordering hint only.
2. Faction pairing: within a slot, the k-th `faction_1` item pairs with the k-th `faction_2` item, and both take tier = round((tier_a + tier_b) / 2). Both factions therefore get the same multiset of tiers per slot.
3. **min_level = 3 × tier.**

**Tier-to-level mapping** (items per slot, faction-locked in brackets; report §1a):

| Tier | min_level | weapon | shield | head | body |
|---|---|---|---|---|---|
| T0 starter (existing 11, frozen) | 1-8 | 5 | 2 | 2 | 2 |
| T1 | 3 | 4 (0) | 3 (0) | 3 (0) | 3 (0) |
| T2 | 6 | 3 (2) | 6 (2) | 5 (2) | 5 (2) |
| T3 | 9 | 5 (4) | 3 (0) | 3 (0) | 3 (0) |
| T4 | 12 | 4 (0) | 3 (0) | 5 (2) | 5 (2) |
| T5 | 15 | 4 (2) | 5 (4) | 4 (2) | 4 (2) |

Every slot has something new at every tier.

**Stat budget per slot and tier t** (report §1b). Core = strength + defence (interchangeable point for point); mobility = speed + dexterity.

| Slot | Core | Mobility | Per-delta cap |
|---|---|---|---|
| weapon | 3t + 2 (5, 8, 11, 14, 17) | t (1-5) | 10 |
| head, body | min(6, t + 2) (3, 4, 5, 6, 6) | t − 1 (0-4) | **2 below L8**, 3 from L8 |
| shield | min(6, t + 2) | no positive mobility; total speed+dex penalty = −7 + t, clipped to −6..−2 | 2 below L8, 3 from L8; each penalty −3..−1 |

- **Early armour cap (2 below L8)** exists because of the frozen Grave Warden Helm (L6, 0/3/0/−1) and Plate Armor (L8, 0/3/−1/−1): any cheaper, earlier piece with defence 3 and no penalty would make them obsolete and fail the dominated-upgrade guard.
- Points that do not fit under a cap are dropped, not moved.
- **A weapon is strength-first and a shield is defence-first:** a defence lean on a weapon or a strength lean on a shield stops at an even split (odd point to the slot's own stat).

**Theme leans actually used** (report §1c). Mobility themes trade **1 core point for 2 mobility points** (on a shield: 2 points of penalty relief).

| Theme | Core split | Mobility split | Core / mobility mod | Price factor |
|---|---|---|---|---|
| star | even (STR odd) | even | 0 / 0 | 1.0 |
| radiant | even (DEF odd) | even | 0 / 0 | 1.0 |
| thunder | strength first | speed first | 0 / 0 | 1.0 |
| flame, blaze, blood (`faction_1`) | strength first | **even** | 0 / 0 | 1.0 |
| storm (`faction_2`) | strength first | **even** | 0 / 0 | 1.0 |
| frost, tide (`faction_2`) | defence first | **even** | 0 / 0 | 1.0 |
| soul | even | even | 0 / 0 | 1.0 |
| spectre | even (DEF odd) | dexterity first | 0 / 0 | 1.0 |
| earth | defence first | even | 0 / 0 | 1.0 |
| ivory | defence first | dexterity first | 0 / 0 | 1.0 |
| raven | defence first | speed first | 0 / 0 | 1.0 |
| sky | even (DEF odd) | speed first | −1 / +2 | 1.0 |
| gale | even | speed first | −1 / +2 | 1.0 |
| night | even (DEF odd) | dexterity first | −1 / +2 | 1.0 |
| shadow | strength first | dexterity first | −1 / +2 | 1.0 |
| silent | even | dexterity first | −1 / +2 | 1.0 |
| verdant | even | even | −1 / 0 | **0.6** |

> **The plan's mobility leans for storm (speed), tide (dexterity), blood (dexterity) and blaze (speed) were DROPPED.** In the first simulation pass they left the faction loadouts 1-3 speed apart at the same level, and because speed decides who swings first, **the faster faction won 70-77% of knockout mirrors**, with the favoured faction flipping by level (report §7 first-pass table: `faction_1` 28.9% at L9, 77.3% at L12, 69.6% at L15). All six faction themes now split mobility evenly. **The faction lean lives only in strength-vs-defence:** Cinder Dominion leans strength, Tidebound Reach splits strength and defence. Restoring the leans is fork 3.

Leans the budget cannot express (report §1c): strength-heavy armour (from T4 every armour piece is 3/3); T2 armour is 2/2 for every theme; a defence-heavy weapon (Frostbite is 4/4, not 0/8); shield leans show only in which stat takes the lighter penalty.

**Price** (report §1d):

```
cost = round_to_10( SHIFTS_PER_ITEM × max_energy(L) × gold_per_energy(L) × slot_factor × theme_factor )
       SHIFTS_PER_ITEM = 4; L = tier level; max_energy(L) = 9 + L; gold_per_energy(L) = L
       slot_factor: weapon 1.25, body 1.00, shield 0.85, head 0.75   (mean ≈ 0.96)
       theme_factor: 1.0, verdant 0.6
```

Price and pay both scale with (9 + L) × L, so the shift count per item is the same at every tier: about 3 shifts for a head piece, 3.4 for a shield, 4 for body, 5 for a weapon.

| Tier (level) | Gold per full shift | weapon | body | shield | head | verdant (w / b / s / h) |
|---|---|---|---|---|---|---|
| T1 (L3) | 36 | 180 | 140 | 120 | 110 | 110 / 90 / 70 / 60 |
| T2 (L6) | 90 | 450 | 360 | 310 | 270 | 270 / 220 / 180 / 160 |
| T3 (L9) | 162 | 810 | 650 | 550 | 490 | 490 / 390 / 330 / 290 |
| T4 (L12) | 252 | 1,260 | 1,010 | 860 | 760 | 760 / 600 / 510 / 450 |
| T5 (L15) | 360 | 1,800 | 1,440 | 1,220 | 1,080 | 1,080 / 860 / 730 / 650 |

Only the verdant items that exist are seeded (Verdant Thorn T1, Serpentine T2, Verdant Shell / Helm / Bulwark T5).

**Per-item table** (80 rows, generated from the JSON; the 11 starters are not in it):

| Name | Slot | Theme | Faction lock | Tier | Min lvl | Cost | STR | DEF | SPD | DEX |
|---|---|---|---|---|---|---|---|---|---|---|
| Verdant Thorn | weapon | verdant | - | T1 | 3 | 110 | +2 | +2 | +1 | 0 |
| Ancientspire | weapon | earth | - | T1 | 3 | 180 | +3 | +2 | +1 | 0 |
| Duskbringer | weapon | night | - | T1 | 3 | 180 | +2 | +2 | 0 | +3 |
| Starfall | weapon | star | - | T1 | 3 | 180 | +3 | +2 | +1 | 0 |
| Serpentine | weapon | verdant | - | T2 | 6 | 270 | +4 | +3 | +1 | +1 |
| Ashenblade | weapon | flame | Cinder (faction_1) | T2 | 6 | 450 | +8 | 0 | +1 | +1 |
| Frostbite | weapon | frost | Tidebound (faction_2) | T2 | 6 | 450 | +4 | +4 | +1 | +1 |
| Bloodmoon | weapon | blood | Cinder (faction_1) | T3 | 9 | 810 | +10 | +1 | +2 | +1 |
| Ebonfire | weapon | flame | Cinder (faction_1) | T3 | 9 | 810 | +10 | +1 | +2 | +1 |
| Echofrost | weapon | frost | Tidebound (faction_2) | T3 | 9 | 810 | +6 | +5 | +2 | +1 |
| Stormheart | weapon | storm | Tidebound (faction_2) | T3 | 9 | 810 | +10 | +1 | +2 | +1 |
| Vortexsteel | weapon | gale | - | T3 | 9 | 810 | +5 | +5 | +5 | 0 |
| Celestial Edge | weapon | star | - | T4 | 12 | 1260 | +7 | +7 | +2 | +2 |
| Grimtalon | weapon | raven | - | T4 | 12 | 1260 | +7 | +7 | +4 | 0 |
| Quicksilver | weapon | gale | - | T4 | 12 | 1260 | +7 | +6 | +6 | 0 |
| Shadowstrike | weapon | shadow | - | T4 | 12 | 1260 | +10 | +3 | 0 | +6 |
| Azuretide | weapon | tide | Tidebound (faction_2) | T5 | 15 | 1800 | +9 | +8 | +3 | +2 |
| Emberwing | weapon | flame | Cinder (faction_1) | T5 | 15 | 1800 | +10 | +7 | +3 | +2 |
| Soulrender | weapon | soul | - | T5 | 15 | 1800 | +9 | +8 | +3 | +2 |
| Thunderclaw | weapon | thunder | - | T5 | 15 | 1800 | +10 | +7 | +5 | 0 |
| Silentward | shield | silent | - | T1 | 3 | 120 | +1 | +1 | -3 | -1 |
| Soulward | shield | soul | - | T1 | 3 | 120 | +1 | +2 | -3 | -3 |
| Spectrewall | shield | spectre | - | T1 | 3 | 120 | +1 | +2 | -3 | -3 |
| Blazebarrier | shield | blaze | Cinder (faction_1) | T2 | 6 | 310 | +2 | +2 | -2 | -3 |
| Frostbarrier | shield | frost | Tidebound (faction_2) | T2 | 6 | 310 | +2 | +2 | -2 | -3 |
| Ravenwall | shield | raven | - | T2 | 6 | 310 | +2 | +2 | -2 | -3 |
| Shadowbuckler | shield | shadow | - | T2 | 6 | 310 | +1 | +2 | -2 | -1 |
| Starshield | shield | star | - | T2 | 6 | 310 | +2 | +2 | -2 | -3 |
| Thunderguard | shield | thunder | - | T2 | 6 | 310 | +2 | +2 | -2 | -3 |
| Galeward | shield | gale | - | T3 | 9 | 550 | +2 | +2 | -1 | -1 |
| Nightward | shield | night | - | T3 | 9 | 550 | +2 | +2 | -1 | -1 |
| Skyward | shield | sky | - | T3 | 9 | 550 | +2 | +2 | -1 | -1 |
| Earthbulwark | shield | earth | - | T4 | 12 | 860 | +3 | +3 | -1 | -2 |
| Ivory Bastion | shield | ivory | - | T4 | 12 | 860 | +3 | +3 | -2 | -1 |
| Lightaegis | shield | radiant | - | T4 | 12 | 860 | +3 | +3 | -1 | -2 |
| Verdant Bulwark | shield | verdant | - | T5 | 15 | 730 | +2 | +3 | -1 | -1 |
| Bloodwarden | shield | blood | Cinder (faction_1) | T5 | 15 | 1220 | +3 | +3 | -1 | -1 |
| Flameguard | shield | flame | Cinder (faction_1) | T5 | 15 | 1220 | +3 | +3 | -1 | -1 |
| Stormwall | shield | storm | Tidebound (faction_2) | T5 | 15 | 1220 | +3 | +3 | -1 | -1 |
| Tidebreaker | shield | tide | Tidebound (faction_2) | T5 | 15 | 1220 | +3 | +3 | -1 | -1 |
| Galeforce | head | gale | - | T1 | 3 | 110 | +1 | +1 | +2 | 0 |
| Soulwarden | head | soul | - | T1 | 3 | 110 | +2 | +1 | 0 | 0 |
| Spectregaze | head | spectre | - | T1 | 3 | 110 | +1 | +2 | 0 | 0 |
| Blazecrest | head | blaze | Cinder (faction_1) | T2 | 6 | 270 | +2 | +2 | +1 | 0 |
| Ivory Crown | head | ivory | - | T2 | 6 | 270 | +2 | +2 | 0 | +1 |
| Shadowmask | head | shadow | - | T2 | 6 | 270 | +2 | +1 | +1 | +2 |
| Starhelm | head | star | - | T2 | 6 | 270 | +2 | +2 | +1 | 0 |
| Stormcrest | head | storm | Tidebound (faction_2) | T2 | 6 | 270 | +2 | +2 | +1 | 0 |
| Earthstone | head | earth | - | T3 | 9 | 490 | +2 | +3 | +1 | +1 |
| Nightveil | head | night | - | T3 | 9 | 490 | +2 | +2 | +1 | +3 |
| Thunderhelm | head | thunder | - | T3 | 9 | 490 | +3 | +2 | +2 | 0 |
| Aegislight | head | radiant | - | T4 | 12 | 760 | +3 | +3 | +2 | +1 |
| Flamebourne | head | flame | Cinder (faction_1) | T4 | 12 | 760 | +3 | +3 | +2 | +1 |
| Silentshroud | head | silent | - | T4 | 12 | 760 | +3 | +2 | +2 | +3 |
| Skycrest | head | sky | - | T4 | 12 | 760 | +2 | +3 | +3 | +2 |
| Tidecaller | head | tide | Tidebound (faction_2) | T4 | 12 | 760 | +3 | +3 | +2 | +1 |
| Verdant Helm | head | verdant | - | T5 | 15 | 650 | +3 | +2 | +2 | +2 |
| Bloodhelm | head | blood | Cinder (faction_1) | T5 | 15 | 1080 | +3 | +3 | +2 | +2 |
| Frostpeak | head | frost | Tidebound (faction_2) | T5 | 15 | 1080 | +3 | +3 | +2 | +2 |
| Ravencrest | head | raven | - | T5 | 15 | 1080 | +3 | +3 | +3 | +1 |
| Galemail | body | gale | - | T1 | 3 | 140 | +1 | +1 | +2 | 0 |
| Soulguard | body | soul | - | T1 | 3 | 140 | +2 | +1 | 0 | 0 |
| Spectreweave | body | spectre | - | T1 | 3 | 140 | +1 | +2 | 0 | 0 |
| Blazeguard | body | blaze | Cinder (faction_1) | T2 | 6 | 360 | +2 | +2 | +1 | 0 |
| Ivory Aegis | body | ivory | - | T2 | 6 | 360 | +2 | +2 | 0 | +1 |
| Shadowcloak | body | shadow | - | T2 | 6 | 360 | +2 | +1 | +1 | +2 |
| Starplate | body | star | - | T2 | 6 | 360 | +2 | +2 | +1 | 0 |
| Stormshell | body | storm | Tidebound (faction_2) | T2 | 6 | 360 | +2 | +2 | +1 | 0 |
| Earthplate | body | earth | - | T3 | 9 | 650 | +2 | +3 | +1 | +1 |
| Nightmantle | body | night | - | T3 | 9 | 650 | +2 | +2 | +1 | +3 |
| Thundermail | body | thunder | - | T3 | 9 | 650 | +3 | +2 | +2 | 0 |
| Flameheart | body | flame | Cinder (faction_1) | T4 | 12 | 1010 | +3 | +3 | +2 | +1 |
| Radiantscale | body | radiant | - | T4 | 12 | 1010 | +3 | +3 | +2 | +1 |
| Silentwrap | body | silent | - | T4 | 12 | 1010 | +3 | +2 | +2 | +3 |
| Skyplate | body | sky | - | T4 | 12 | 1010 | +2 | +3 | +3 | +2 |
| Tideplate | body | tide | Tidebound (faction_2) | T4 | 12 | 1010 | +3 | +3 | +2 | +1 |
| Verdant Shell | body | verdant | - | T5 | 15 | 860 | +3 | +2 | +2 | +2 |
| Bloodguard | body | blood | Cinder (faction_1) | T5 | 15 | 1440 | +3 | +3 | +2 | +2 |
| Frostplate | body | frost | Tidebound (faction_2) | T5 | 15 | 1440 | +3 | +3 | +2 | +2 |
| Ravenplate | body | raven | - | T5 | 15 | 1440 | +3 | +3 | +3 | +1 |

### 2. Faction locks

Taken from `faction_hint` in the V1 JSON (report §4):

| Lock | Themes | Items | Per slot (b / h / s / w) | Σ core | Σ cost |
|---|---|---|---|---|---|
| `faction_1` Cinder Dominion | flame, blaze, blood | **13** | 3 / 3 / 3 / 4 | 95 (Σstr 62, Σdef 33) | 11,540 |
| `faction_2` Tidebound Reach | tide, frost, storm | **13** | 3 / 3 / 3 / 4 | 95 (Σstr 53, Σdef 42) | 11,540 |
| universal (NULL) | all others | **54** | 14 / 14 / 14 / 12 | 301 | 32,330 |

The two faction sets have identical slots, identical tier multisets (2,2,2,2,3,3,4,4,5,5,5,5,5), the same Σ core 95, the same Σ speed 14 and Σ dexterity 6, and the same total cost 11,540.

**Parity, simulated** (report §7; 1,800 fights per row, seeds 101/202/303): `faction_1`'s mean win rate is **50.0% at L6, L9, L12 and L15**, in balanced (round-cap) and striker (knockout) mirrors, faction-only and with universal best-in-slot. The one imbalance left is at L3 and comes from the frozen starter weapons (fork 8).

### 3. Renames

Six V1 names appear on 13 rows. The V1 name stays on the slot it reads most naturally for; **7 rows are renamed** (report §3):

| V1 name | Kept on | Renamed rows |
|---|---|---|
| Bloodguard | body | head → **Bloodhelm** |
| Nightveil | head | body → **Nightmantle**; shield → **Nightward** |
| Blazeguard | body | head → **Blazecrest** |
| Starshield | shield | head → **Starhelm** |
| Thunderguard | shield | head → **Thunderhelm** |
| Skyward | shield | head → **Skycrest** |

- Names are **globally unique across all 91 rows** (80 + 11 starters), checked case- and whitespace-insensitive.
- Each renamed row **keeps its V1 art file** (for example Bloodhelm → `weapons/Helmets/Bloodguard.png`, Nightward → `weapons/Shields/Nightveil.png`), as recorded in the JSON.
- No new name names a real person or a religious term.

### 4. Guards (become automated Feature tests in Phase 3)

All pass on the proposal (report §5):

1. **ADR-003 budgets.** Weapon 0..10; head/body 0..3; shield str/def 0..3, speed and dexterity −3..−1. 80/80 pass. **Two frozen starters sit outside the literal head/body 0..3 range:** Grave Warden Helm (dex −1) and Plate Armor (spd −1, dex −1). The test must either exempt the starter tier or read ADR-003 §5 as "positive range 0..3, penalties allowed" (fork 1).
2. **Names globally unique**, case- and whitespace-insensitive, across the whole `items` table.
3. **No dominated upgrade.** Within a slot, no item with a higher `min_level` AND a higher `cost` is ≤ a lower item in all four deltas. Faction-aware: two items locked to different factions are never compared. Zero pairs flagged even with "same or higher level". The known starter-vs-starter case (Iron Sword ≤ Tidebound Axe for `faction_2`) is frozen and must be passed in as an explicit exemption (the `$frozen` parameter of `dominatedUpgrades()`), not silently skipped.
4. **Faction locks** are only `faction_1`, `faction_2` or NULL.
5. **Seeders idempotent:** run twice, row counts unchanged, existing rows unmodified.

### 5. Occupations

**The 25 V1 jobs** (names, descriptions, V1 min/max levels) with **`gold_per_energy = min_level`** (report §8a). V1's 10-250 coin values are not used: within each same-level V1 pair they differ, which would make the lower-paid job a trap. Equal rates make each pair a flavour choice. Every level 1-15 has exactly one best rate, equal to the level. All rates are whole numbers, as the `unsignedInteger` column requires.

**High Warlord `max_level` becomes NULL** (V1: 15). The game has no level cap and `WorkService::start()` rejects a level above a job's `max_level`, so with V1's value a level-16 character could not work at all and `Sim::bestOccupation(16)` would throw. Gold past L15 has nothing new to buy, so a flat 15 is enough. This edits one V1 value.

**Occupation table** (generated from the JSON):

| Job (V1 name) | Min lvl | Max lvl | gold_per_energy |
|---|---|---|---|
| Farmhand | 1 | 2 | 1 |
| Village Courier | 1 | 2 | 1 |
| Apprentice Herbalist | 2 | 3 | 2 |
| Fisher's Apprentice | 2 | 3 | 2 |
| Squire | 3 | 4 | 3 |
| Tavern Server | 3 | 4 | 3 |
| Miner's Assistant | 4 | 5 | 4 |
| Novice Hunter | 4 | 5 | 4 |
| Blacksmith's Apprentice | 5 | 6 | 5 |
| Mercenary Recruit | 5 | 6 | 5 |
| Appraiser | 6 | 7 | 6 |
| Journeyman Mage | 6 | 7 | 6 |
| Bardic Performer | 7 | 8 | 7 |
| Zookeeper's Aide | 7 | 8 | 7 |
| Cartographer's Apprentice | 8 | 9 | 8 |
| Experienced Alchemist | 8 | 9 | 8 |
| Master Brewer | 9 | 10 | 9 |
| Master Thief | 9 | 10 | 9 |
| Knight Commander | 10 | 10 | 10 |
| Royal Guard | 10 | 11 | 10 |
| Wizard Scholar | 11 | 12 | 11 |
| Royal Advisor | 12 | 13 | 12 |
| Legendary Artisan | 13 | 14 | 13 |
| Master Healer | 14 | 15 | 14 |
| High Warlord | 15 | none (open-ended) | 15 |

**Time to afford** (real `WorkService` + `RegenService` ticks, from 0 gold, best job, full bar each shift; report §8b):

| Level | Best job (rate) | Gold per full shift | On sale | Cheapest | Dearest |
|---|---|---|---|---|---|
| 1 | Farmhand (1) | 10 | starter | Rusty Dagger 50: 5 shifts / 3.4 h | Leather Vest 80: **8 shifts** / 5.9 h |
| 2 | Apprentice Herbalist (2) | 22 | starter | Rusty Dagger 50: 3 / 1.9 h | Ashen Scimitar 180: **9 shifts** / 7.4 h |
| 3 | Squire (3) | 36 | T1 | 110: 4 / 3.1 h | 180: 5 / 4.1 h |
| 6 | Journeyman Mage (6) | 90 | T2 | 270: 3 / 2.6 h | 450: 5 / 5.2 h |
| 9 | Master Thief (9) | 162 | T3 | 490: 4 / 4.7 h | 810: 5 / 6.2 h |
| 12 | Royal Advisor (12) | 252 | T4 | 760: 4 / 5.5 h | 1,260: 5 / 7.3 h |
| 15 | High Warlord (15) | 360 | T5 | 650: 2 / 2.3 h | 1,800: 5 / 8.3 h |

- **From L3 to L16 a single item costs 2-5 shifts (median 4).** Full per-level rows are in report §8b.
- **L1-2 miss the target:** starter prices are frozen and the L1 job pays 1, so the Leather Vest takes 8 shifts and the Ashen Scimitar 9. New characters start with 100 gold, so one starter item is affordable on day one. Raising L1 pay is fork 6.
- Cheapest complete 4-slot set per tier, from 0 gold at the tier level: T1 480 g (14 shifts / 13.1 h), T2 1,210 g (14 / 16.4 h), T3 2,500 g (16 / 22.7 h), T4 3,890 g (16 / 26.5 h), T5 4,040 g (12 / 22.3 h).

**The old four occupations** (Grave Digger, Cursed Courier, Bone Merchant, Soul Broker) are fork 7. No V1 name equals any of them ("Village Courier" and "Cursed Courier" are distinct). The analyst recommends **A, replace**. Facts that bind the implementation:

- `OccupationSeeder` is `firstOrCreate` by name and never updates or deletes. Replacing requires `updateOrCreate` keyed on name **plus an explicit delete of the four retired names** (`LaunchCatalogue::RETIRED_OCCUPATIONS`).
- `activity_occupation_id` is `nullOnDelete`, so deleting an occupation is safe. Nothing is deployed, so no live shift exists anyway.
- Feature tests use their own occupation fixtures and are unaffected. Simulation tests seed the real seeder and use `Sim::bestOccupation()` (`firstOrFail`). `AltRingFarmingTest.php:113-114` hard-codes Soul Broker 12 / Grave Digger 2 and goes stale under A or C.

### 6. Data-layer facts the seeding relies on

- **There is no unique index on `items.name` or `occupations.name`.** Seeders key on name, so a duplicate silently collapses. Uniqueness is enforced by guard 2, and optionally by a unique-index migration (fork 11).
- **The item seeder never deletes items.** `character_items.item_id` is `cascadeOnDelete`: deleting an item row erases it from every inventory. Any future retirement of an item must make it unsellable, never delete it.
- Starter rows are matched by their existing names, so `updateOrCreate` leaves them byte-for-byte as they are.

### 7. Design facts confirmed by the simulation

- **Armour defence saturates at L8, not ~L10** (report §6a): the frozen Bone Shield (L2), Grave Warden Helm (L6) and Plate Armor (L8) already give 3 + 3 + 3. **Total gear defence still climbs to 17 at L15** because ADR-003 lets a weapon carry up to 10 defence (fork 2). Total gear core goes from 14 (L3) to 35 (L15).
- **Dodge ≈ dex/2 % confirmed exactly** (report §6b, 6,000 swings per row: dex 20 → 10.4%, dex 40 → 20.2%, cap 75.1%). **Odd dexterity points are worth nothing** (dex 11 dodges 5.0%, same as 10).
- **Strength and defence are equal per point** at every level, in both fight types (report §6c). **Speed and dexterity are not:** dexterity is worth 0-6 pp per point; speed is ~0 in round-cap fights and a threshold worth +20 to +32 pp from one point in knockout fights.
- **Mobility themes land 2-6 pp behind same-tier core themes in round-cap fights** (L9 Nightmantle 42.3 vs Earthplate 46.9; L12 Silentwrap 39.9 / Skyplate 40.1 vs Radiantscale 43.1; L6 Shadowcloak 44.2 vs Ivory Aegis 48.1). Worst case Shadowbuckler: 6 pp behind other T2 shields, 11 pp against a striker (fork 4).
- **Train beats every item per gold by 2-5×** at every level (L3: +1 STR 218 pp per 100 g vs at most 92; L15: 9.6-9.9 vs 2.5-5.9). Every item is still a real upgrade for a balanced build (+33 to +50 pp against the bare mirror).
- **Shields hurt strength builds at some tiers** (report §6c): T4 shields are net negative against a striker (−9.1 to −2.2 pp); Plate Armor is −1.3 pp against a striker at L9. This is ADR-003's speed initiative plus its mandatory shield penalty, not a catalogue number; changing it needs its own ADR.

### 8. Art status (stated plainly; not processed in this ADR)

- **Armour, helmets, shields: 60 items have usable 1080 px transparent PNG art.** The 7 renamed rows keep their V1 files. The plain-named helmet files are used, not the "2" alternates.
- **The 20 swords' primary art (`Swords/`) is unusable** (workshop photos). Transparent cutouts in `Swords_old/` are an alternate and need the Phase 3 script check (real alpha, touches at most one edge, fills at least 40%). **Most swords will probably ship with the fallback icon.**
- **The 11 starters have no art** and use the slot fallback icon.
- From the Phase 0 art audit (not re-checked by the analyst, report §12): the Emberwing and Serpentine alternate cutouts are **byte-identical**, so at most one of them can use it; `Helmets/Soulwarden.png` has an **unclean background**, and the "Soulwarden 2" alternate may be cleaner. Phase 3b decides per file.
- V1 paths have capitalised folders and some spaces / trailing spaces; Phase 3b normalises to lowercase slugs.

### Flavour text (not in this ADR)

Descriptions are not part of the approval. Phase 3 writes one line per item in the existing gothic deadpan voice (see the `ItemSeeder` starters) into `database/seeders/data/items.php`, and rewrites the 25 V1 job descriptions the same way. No real people, no religious references.

---

## Forks that need the owner

Each has options, the analyst's recommendation (or the architect's where the analyst gave none), and the cost of the alternative.

1. **Starter budget exemption.** Grave Warden Helm and Plate Armor carry negative deltas on head/body.
   - A. The budget test exempts the starter tier by name. **(Analyst: either is fine; architect recommends A.)** ADR-003 stays literally true for everything generated.
   - B. Read ADR-003 §5 as "positive range 0..3, penalties allowed" for head/body. Wider rule; a future generated helm could carry a penalty.
   - Cost of neither: a strict test fails on two frozen items.

2. **Weapons carrying defence.** ADR-003 allows 0..10 on every weapon delta, so gear defence keeps rising to 17 at L15.
   - A. Keep (as proposed). **(Analyst recommends.)**
   - B. Offence-only weapons. A rule change, not a number: **needs its own ADR**, then the formula puts weapon core into strength up to 10 and drops the rest, and every weapon row and price-to-power ratio changes.

3. **Faction parity vs flavour.**
   - A. Even mobility split for all faction themes (as proposed). 50.0% parity L6-L15. **(Analyst recommends.)**
   - B. Restore the plan's leans (storm speed, tide/blood dexterity, blaze speed). Accept a 70-77% knockout-mirror gap whose favoured faction flips by level.

4. **Mobility themes as side-grades** (sky, gale, night, shadow, silent at 1 core : 2 mobility, 2-6 pp behind).
   - A. Accept slight side-grades. **(Analyst's proposal.)**
   - B. Make them equal picks: needs 1 core : 3+ mobility, and the ADR-003 caps leave no room for that from T3 on. Not achievable inside current budgets.

5. **Faction items as stat-identical clones of universal items.** Examples: Blazeguard = Starplate = Stormshell (2/2/1/0); Flamebourne = Tidecaller = Aegislight (3/3/2/1); Bloodmoon = Ebonfire = Stormheart (10/1/2/1); Blazebarrier = Frostbarrier = Ravenwall = Starshield = Thunderguard (2/2/−2/−3).
   - A. Accept: faction is identity, not advantage. **(Analyst's reading.)**
   - B. Give faction wares unique shapes: needs more budget room than ADR-003's 0..3, so an ADR-003 change.

6. **L1-2 job pay.**
   - A. Keep Farmhand / Village Courier at 1: Work at L1 earns 12 gold/h, against 24 today (Grave Digger 2). Leather Vest 8 shifts.
   - B. Raise both to 2 (tunable only; no price moves, since the item formula starts at L3). **(Analyst: optional, owner's call; architect leans B so a new player is no worse off than today.)**

7. **The old four occupations.**
   - **A. Replace (analyst recommends).** `updateOrCreate` + delete the four names; 25 V1 jobs, High Warlord open-ended. Clean ladder. Every earlier balance baseline that used the old rates (Work gold/h, the "Soul Broker 144 g/h" comparison) must be re-run; XP pacing is unchanged. `AltRingFarmingTest` baseline updated in the same phase.
   - B. Keep and add (today's seeder). The ladder breaks: Grave Digger (2) beats Farmhand (1) at L1, Cursed Courier (4) beats Squire (3) at L3, Bone Merchant (7) sits under the V1 jobs at L8+, and at L16+ Soul Broker (12) is a 20% cut from High Warlord's 15. Four V1 jobs become dominated.
   - C. Replace three; keep Soul Broker as the L16+ job retuned to 16; High Warlord stays 15-15. Needs `updateOrCreate` too, and keeps one old-voice name. Only if the owner prefers the name.

8. **Starter weapon gap (frozen; only the owner can change a starter).** Ashen Scimitar (4/0/1/1) vs Tidebound Axe (5/0/0/0): the Axe wins 83% of round-cap fights, the Scimitar 55% of knockout fights. Iron Sword is strictly worse than the Axe for `faction_2` buyers.
   - A. Leave as is for the closed test. **(Default: starters are frozen by the plan.)**
   - B. Owner retunes a starter. Tests that pin starter stats change with it.

9. **V1 job text.** Mercenary Recruit has a V1 typo ("oin a band of mercenaries"), and its name echoes ADR-006's "Mercenary" tag on bot cards. V1 jobs read generic fantasy, not gothic deadpan.
   - A. Keep the 25 V1 names; Phase 3 fixes the typo and rewrites descriptions (needs no approval). **(Architect recommends; the analyst made no name call.)**
   - B. Rename Mercenary Recruit (a name change, so approve it here).

10. **Content ceiling.** Reaching L15 takes about 875 always-on hours of Work-only play (well under 100 h for a PvP-heavy player). If the closed test is short, T4-T5 (34 items) may never be seen.
    - A. Keep tiers at 3/6/9/12/15. **(Analyst's proposal.)**
    - B. Compress, for example 2/4/6/9/12. One constant (`TIER_LEVEL`) in the generator; prices regenerate from the formula (re-run test A); the parity and afford sims must be re-run.

11. **Unique index on `items.name` / `occupations.name`** (architect, from §6).
    - A. Test guard only. **(Architect recommends for the closed test.)** No migration.
    - B. Also add unique indexes. Stronger, enforced by MySQL. Risk: if any database already holds a duplicate, the migration fails, and a "dedupe by delete" fix on `items` would cascade through `character_items` and erase inventories. Escalate to database-expert before choosing B.

---

## Alternatives considered

| Option | Complexity | Verdict |
|---|---|---|
| **Formula by slot and tier, generated in code, prices tied to Work pay** | Medium (already written: `LaunchCatalogue.php`) | **Proposed.** Reproducible; one constant regenerates everything. |
| Use V1 stats and costs | Low | Rejected: V1 stats are random noise (−10..+10, no relation to level). |
| Hand-pick 80 rows | High, unreviewable | Rejected by the plan: "a formula by slot and tier, not hand-picked". |
| Plan's faction mobility leans | Low | Rejected by simulation: 70-77% knockout gap (fork 3). |
| V1 coin values as `gold_per_energy` | Low | Rejected: unequal same-level pairs create trap jobs. |
| Keep the old occupations alongside | Trivial | Not recommended: breaks the one-best-job-per-level ladder (fork 7 B). |
| Unique index migration | Low | Optional (fork 11). |

## Trade-off Analysis

- **Parity over flavour.** One speed point decides knockout fights, so any mobility difference between paired faction items becomes a win-rate gap. The proposal spends the faction flavour on core shape and art instead.
- **Shift-tied prices over scarcity.** Price and pay share (9 + L) × L, so a tier always costs ~4 shifts. Gold still has no recurring sink: Work-only earns about 101,500 gold by L15 against about 46,000 for a faction's whole catalogue (report §9 item 13). That is a known gap, out of scope here.
- **Frozen starters over a clean T0.** Keeping the 11 rows forces the early armour cap and leaves the L3 starter weapon gap; both are stated, not hidden.

## Consequences

**Easier:**
- Every level 3-15 has new gear in every slot, at ~4 shifts per item.
- Factions are provably equal from L6 to L15.
- One best job per level (option A), so Work needs no thought beyond "take the top one".
- Regeneration is mechanical: change a constant, re-run test A.

**Harder:**
- Earlier balance-report baselines tied to the old occupation rates go stale (option A).
- The item table can only grow: rows are never deleted.
- The catalogue does not change the finding that Train beats gear per gold by 2-5×.
- Several faction items are clones of universal items (fork 5); within a faction, Bloodmoon = Ebonfire, Bloodwarden = Flameguard and Stormwall = Tidebreaker are identical pairs.

**Revisit post-launch:**
- Shifts per purchase and what players equip per level (report §11).
- Shield adoption by strength builds.
- Time to L15 in real play (fork 10).
- A gold sink (own ADR).

---

## Tunables

All are the owner's. The values live as constants in `tests/Simulation/LaunchCatalogue.php`, which generates the seed data. Runtime code holds none of them except the seeded column values.

| Constant | Proposed | Where | Effect |
|---|---|---|---|
| `TIER_LEVEL` (min_level per tier) | T1 3, T2 6, T3 9, T4 12, T5 15 | `LaunchCatalogue::TIER_LEVEL` | Content pacing; compressing it (fork 10) brings T4-T5 into reach |
| `SHIFTS_PER_ITEM` | 4 | `LaunchCatalogue::SHIFTS_PER_ITEM` | Every price scales linearly |
| Slot factors | weapon 1.25, body 1.00, shield 0.85, head 0.75 | `LaunchCatalogue::SLOT_PRICE` | Shifts per item by slot (~5 / 4 / 3.4 / 3) |
| Theme price factor | 1.0; verdant 0.6 | `LaunchCatalogue::THEMES` | Verdant below its tier; at 0.75 Verdant Shell/Helm were dominated |
| Mobility exchange rate | 1 core : 2 mobility | `LaunchCatalogue::THEMES` (mods −1 / +2) | Mobility themes' gap to core themes (2-6 pp) |
| Weapon budget | core 3t + 2, mobility t, cap 10 | `LaunchCatalogue::budget()`, `WEAPON_CAP` | Weapon power curve |
| Armour budget | core min(6, t + 2), mobility t − 1 | `LaunchCatalogue::budget()` | Armour power curve |
| Early armour cap | 2 per delta below L8, then 3 | `EARLY_ARMOR_CAP`, `EARLY_ARMOR_CAP_BELOW`, `ARMOR_CAP` | Protects the frozen L6/L8 starters from domination |
| Shield penalty | −7 + t total, clipped −6..−2, each −3..−1 | `SHIELD_PENALTY_BASE` | Shield mobility cost per tier |
| `gold_per_energy` rule | = job's min_level (L1-2 jobs: fork 6) | `LaunchCatalogue::occupations()` | Work income; prices depend on it, so regenerate both together |
| High Warlord `max_level` | NULL (open-ended) | occupation seed data | L16+ can work |
| Starter prices and stats | frozen (11 rows as in `ItemSeeder`) | `ItemSeeder` | Owner-only change (fork 8) |

Unchanged: every ADR-001/002/003 constant, including the ADR-003 delta ranges.

## Action Items

1. [ ] **Gate 1:** the owner answers forks 1-11 (or accepts the recommendations) and approves names and numbers. If any number changes, regenerate via the generator (change the constant, re-run test A) and re-inject both tables; never hand-edit one side.
2. [ ] **Phase 3a, items:** `database/seeders/data/items.php` holds the 80 generated rows (name, slot, faction, min_level, cost, four deltas, image, description). `ItemSeeder` stays `updateOrCreate` keyed on `name`, never deletes, and leaves the 11 starters' values unchanged.
3. [ ] **Phase 3a, occupations:** `OccupationSeeder` per fork 7. Under A: `updateOrCreate` keyed on `name` for the 25 V1 jobs, then delete the four retired names. Idempotent either way.
4. [ ] **Phase 3a, guard tests** (Feature, lifted from `LaunchCatalogue::budgetViolations`, `duplicateNames`, `dominatedUpgrades`, `badFactions`) run against the seeded DB: budgets (starter handling per fork 1), unique names, no dominated upgrades (Iron Sword / Tidebound Axe as an explicit frozen exemption), faction values, seeder idempotency for both seeders.
5. [ ] **Phase 3a, test upkeep:** update `AltRingFarmingTest.php:113-114` to the new rates (under A or C); confirm `Sim::bestOccupation()` resolves for L1-16+.
6. [ ] **Phase 3b, art pipeline** per the plan (512×512 transparent WebP, lowercase slugs, sword acceptance check), including the Emberwing/Serpentine duplicate and the Soulwarden background; `docs/ITEM-IMAGES.md` lists shipped and fallback items.
7. [ ] **Phase 3c, Market:** add `Item::imageUrl()` (asset URL or null) and have the card and modal use it. Slot tabs, per-slot fallback icons and the faction tag already exist and are not rebuilt.
8. [ ] **Re-run the simulation against the seeded rows** (`LaunchCatalogueSimTest` tests A-E, or a variant reading the DB) and confirm parity and time-to-afford match this ADR; record any drift as a dated addendum here.
9. [ ] **ADR-006:** the balance-analyst finalises the per-level bot stat table against the seeded catalogue (ADR-006 Action Item 2).
10. [ ] **Docs:** CLAUDE.md data model (occupations list, catalogue tiers, the "never delete item rows" rule, ADR-007 in the ADR list); README quick reference; knowledge base per plan Phase 6.

## Reviewer notes

Numbers in the report that look inconsistent with another. Not changed here.

1. **Report §8b, L16 row: "gold per full shift 400".** High Warlord pays 15 per energy and `max_energy` at L16 is 9 + 16 = 25, so a shift pays 375. 400 is 16 × 25. The shift counts in that row (650 → 2, 1,800 → 5) hold either way.
2. **Report §8b says a single item costs "2-5 shifts (median 4)" from L3 to L16;** the plan's target and the Gate 1 brief say 3-5. The 2-shift cases are the cheapest item a few levels into a tier (L5, L8, L15, L16), which is cheaper than the target, not a breach.
3. **Report §4: "adds 13 wares to the 54 + 10 universal ones".** The starter tier has 9 universal rows plus 1 faction row per side (Ashen Scimitar / Tidebound Axe), so a character sees 54 + 9 universal and 13 + 1 faction items.
4. **Report §9 item 11 calls the bot tag "ADR-004's planned Mercenary tag".** It is ADR-006 §7.
5. **Identical pairs inside one faction:** Bloodmoon = Ebonfire (`faction_1` T3 weapons, 10/1/2/1, 810), Bloodwarden = Flameguard (`faction_1` T5 shields, 3/3/−1/−1, 1,220), Stormwall = Tidebreaker (`faction_2` T5 shields). The dominated-upgrade guard passes (equal, not worse), but a buyer sees two identical items in one slot. This follows from the formula; it is not a number error (see fork 5).
6. **Report §9 item 1** raises whether ADR-004/005 are superseded by ADR-006. That is outside this ADR's scope and is left to the owner and ADR-006.
