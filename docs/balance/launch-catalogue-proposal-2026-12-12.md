# Launch catalogue proposal: numbers for the catalogue ADR (2026-12-12)

Analyst: balance-analyst agent. Input to the launch-prep plan's Phase 0c ("ADR-005 launch catalogue"). The adr-architect formalises it; the owner approves or edits it at Gate 1. **Status: proposal. Nothing here is seeded, and no tunable, seeder, test or ADR was changed.**

> Every win rate below comes from a simulation through the real services (`CombatService`, `MarketService`, `WorkService`, `RegenService`, `LevelingService`). A simulated fighter wears a fixed loadout and a simulated worker follows a fixed policy. Real players optimise differently, log in irregularly and collude. Read these figures as what the rules allow, not as what players will do.

## 0. Question and setup

**Questions.** (1) Which formula turns the 80 V1 items into V2 `min_level`, `cost` and four deltas inside the ADR-003 budgets, spread over levels 1-15 next to the 11 frozen starter items? (2) What `gold_per_energy` should the 25 V1 jobs pay so that one tier-appropriate item costs about 3-5 full-energy shifts? (3) Are the faction-locked sets equal in power? (4) Do the stated design facts hold: gear defence saturates around L10, dodge is about dex/2 %, and speed/dexterity are worth much less per point than strength/defence?

**Hypotheses going in.** Defence from armour is already saturated by the starter tier, so later armour can only add strength and mobility. Mobility is near-worthless in round-cap fights and a threshold (initiative) in KO fights. A price tied to Work income keeps a tier at a fixed number of shifts at any level.

**Setup.**

- Code revision `a943ee8` (HEAD, 2026-12-12). No service constant has changed since the 2026-09-29 balance report (`6b13759`), so its baselines still apply.
- The formula is code, not a spreadsheet: `tests/Simulation/LaunchCatalogue.php` generates the 80 items and 25 jobs from `.claude/reference/v1-catalogue.json` and holds the four guards. `tests/Simulation/LaunchCatalogueSimTest.php` (tests A-E) inserts them into the in-memory SQLite test DB next to the starter items from the real `ItemSeeder`. It does not run `OccupationSeeder`, so the old four jobs are absent (this models the "replace" option, §8).
- Seeds: combat `Sim::SEEDS` = 101, 202, 303 (`new Randomizer(new Mt19937($seed))`). Work and the guards are deterministic.
- Trials: §5 dodge, 3 x 200 fights per row (6,000 swings); §6 marginal value, 3 seeds x 150 fights per role per row (900 fights per row); §7 parity, 3 seeds x 300 fights per role per row (1,800 per row). With paired seeds a difference under about +-4 pp is noise at 900 fights.
- Run: `php -dxdebug.mode=off vendor/bin/pest tests/Simulation/LaunchCatalogueSimTest.php` (test D can be split: `LC_LEVELS=3,6`). Raw tables: `docs/balance/data/launch-catalogue-2026-12-12-*.md`. Machine-readable proposal: `docs/balance/data/launch-catalogue-proposal-2026-12-12.json`.
- Rules as coded (unchanged): Work spends the whole bar, pays `energy x gold_per_energy` and 1 XP per energy, and lasts `300 + 60(L-1)` s; energy regenerates 1 per 5-minute tick (12/h); `max_energy` = 10 at L1, +1 per level (= 9 + L); dodge `min(floor(dex/2), 75)`; miss `min(floor(max(0, defSpd - atkSpd)/4), 40)`; damage `max(1, str - def +- U(level))`; 10 rounds, then higher HP wins.

## 1. The formula

### 1a. Tier assignment (ordering hint only)

1. Within each slot, sort the 20 V1 items by (V1 level, V1 cost, V1 id). Rank 0-19. Tier = floor(rank / 4) + 1, so tiers T1-T5 of four items each.
2. **Faction pairing.** Within each slot, list the faction_1 items and the faction_2 items in that same order and pair the k-th with the k-th. Both get tier = round((tier_a + tier_b) / 2). Universal items keep their rank tier. This guarantees that both factions get the **same multiset of tiers per slot**, so equal power by construction (§7 verifies it).
3. Tier to V2 level: **min_level = 3 x tier.**

| tier | min_level | weapon | shield | head | body |
|---|---|---|---|---|---|
| T0 starter (existing 11, frozen) | 1-8 | 5 | 2 | 2 | 2 |
| T1 | 3 | 4 (0 locked) | 3 (0 locked) | 3 (0 locked) | 3 (0 locked) |
| T2 | 6 | 3 (2 locked) | 6 (2 locked) | 5 (2 locked) | 5 (2 locked) |
| T3 | 9 | 5 (4 locked) | 3 (0 locked) | 3 (0 locked) | 3 (0 locked) |
| T4 | 12 | 4 (0 locked) | 3 (0 locked) | 5 (2 locked) | 5 (2 locked) |
| T5 | 15 | 4 (2 locked) | 5 (4 locked) | 4 (2 locked) | 4 (2 locked) |

Tiers are not exactly four items each because the faction pairing moves faction items. Every slot has something new at every tier.

### 1b. Stat budget per slot and tier

Two budgets per item: **core** = strength + defence, and **mobility** = speed + dexterity. Strength and defence are interchangeable point for point (`str - def` damage; 2026-09-29 report §4a), so they share one budget.

| slot | core | mobility | per-delta cap |
|---|---|---|---|
| weapon | 3t + 2 (5, 8, 11, 14, 17) | t (1-5) | 10 (ADR-003) |
| head, body | min(6, t + 2) (3, 4, 5, 6, 6) | t - 1 (0-4) | **2 below L8**, 3 from L8 (ADR-003 max 3) |
| shield | min(6, t + 2), same as armour | no positive mobility: total penalty speed+dex = -7 + t, clipped to -6..-2 (T1 -6 ... T5 -2) | 2 below L8, 3 from L8; penalty -3..-1 each (ADR-003) |

- **The early armour cap (2 below L8) exists because of the frozen starters.** Grave Warden Helm (L6, 0/3/0/-1) and Plate Armor (L8, 0/3/-1/-1) carry a -1. Any cheaper, lower-level piece with defence 3 and no penalty would make them strictly obsolete before their own level and fail the no-dominated-upgrade guard. With the cap, T1/T2 armour tops out at 2 per delta.
- Points that do not fit under the caps are dropped, not moved. That is why core stops growing at T4 on armour (6 = 3 + 3) and T5 armour differs from T4 only in mobility (shields: in a lighter penalty).
- **A weapon is strength-first and a shield is defence-first**: a defence lean on a weapon, or a strength lean on a shield, stops at an even split (the odd point goes to the slot's own stat). Without this rule a frost T2 "sword" would be 0 STR / 8 DEF.

### 1c. Theme leans

Exchange rate for the mobility themes: **1 core point buys 2 mobility points** (on a shield: 2 points of penalty relief). Every other theme keeps the full core.

| theme | core split | mobility split | core / mobility mod | price factor | used by |
|---|---|---|---|---|---|
| star | even (STR gets the odd point) | even | 0 / 0 | 1.0 | balanced |
| radiant | even (DEF gets the odd point) | even | 0 / 0 | 1.0 | balanced |
| thunder | strength first | speed first | 0 / 0 | 1.0 | strength-heavy |
| flame, blaze, blood (faction_1) | strength first | **even** (parity rule) | 0 / 0 | 1.0 | strength-heavy |
| storm (faction_2) | strength first | **even** (parity rule; the requested speed lean is dropped) | 0 / 0 | 1.0 | strength (+ speed requested) |
| frost, tide (faction_2) | defence first | **even** (parity rule; tide's requested dexterity lean is dropped) | 0 / 0 | 1.0 | defence-heavy (tide: + dexterity requested) |
| soul | even | even | 0 / 0 | 1.0 | mixed |
| spectre | even (DEF odd) | dexterity first | 0 / 0 | 1.0 | mixed |
| earth | defence first | even | 0 / 0 | 1.0 | defence-heavy |
| ivory | defence first | dexterity first | 0 / 0 | 1.0 | defence-heavy |
| raven | defence first | speed first | 0 / 0 | 1.0 | defence-heavy |
| sky | even (DEF odd) | speed first | -1 / +2 | 1.0 | speed |
| gale | even | speed first | -1 / +2 | 1.0 | speed |
| night | even (DEF odd) | dexterity first | -1 / +2 | 1.0 | dexterity |
| shadow | strength first | dexterity first | -1 / +2 | 1.0 | dexterity (striker) |
| silent | even | dexterity first | -1 / +2 | 1.0 | dexterity |
| verdant | even | even | -1 / 0 | **0.6** | balanced-light: a budget line at 0.6 of its tier's price. At T5 that puts it below T4 prices, which is what keeps it from failing the dominated-upgrade guard (at 0.75, Verdant Shell/Helm were dominated by Silentwrap/Silentshroud) |

All six faction themes (flame, blaze, blood / tide, frost, storm) have a 0/0 mod. So both factions get identical budgets at identical tiers. **They also all split mobility evenly (the parity rule).** Paired faction items therefore carry identical speed and dexterity, and only the core shape differs: Cinder Dominion leans strength, Tidebound Reach splits strength and defence. This rule came out of the first simulation pass. With the requested leans (storm speed-first, tide and blood dexterity-first, blaze speed-first), the faction loadouts differed by 1-3 speed at the same level. In KO fights, whoever acts first wins (speed decides turn order), so the faster faction won **70-77%** of faction-only mirrors, and which faction that was flipped by level (faction_2 at L9, faction_1 at L12 and L15). §7 shows both passes.

**Leans the budget cannot express** (stated, not hidden):

- **Strength-heavy helmet/body/shield.** The armour cap is 2-3 per delta. A thunder helm is 3/2 at best (T3), and from T4 every armour piece is 3/3 whatever its theme, so the lean survives only in mobility. Closest shape: strength 3, defence 3, speed first.
- **T2 armour (cap 2, core 4) is 2/2 for every theme.** Blazeguard, Starplate and Stormshell are stat-identical (2/2/1/0). Faction items there are clones of universal ones. The same happens at T4 (Flamebourne = Tidecaller = Aegislight, 3/3/2/1) and in the T3 weapons (Bloodmoon = Ebonfire = Stormheart, 10/1/2/1).
- **Storm's speed lean and tide's dexterity lean** are dropped by the parity rule above. Their only remaining lean is in core (storm strength-first, tide defence-first).
- **Defence-heavy weapon.** Clamped to an even split (frost T2 Frostbite 4/4, not 0/8).
- **Shield leans.** Shields are defence-first and the per-stat penalty window is narrow (-3..-1). The theme shows only in which stat takes the lighter penalty: all non-mobility T2 shields are 2/2/-2/-3.

### 1d. Price

```
cost = round_to_10( 4 shifts x max_energy(L) x gold_per_energy(L) x slot_factor x theme_factor )
       L = tier level, max_energy(L) = 9 + L, gold_per_energy(L) = L   (the §9 job table)
slot_factor: weapon 1.25, body 1.00, shield 0.85, head 0.75   (mean 0.96: about 4 shifts per item)
theme_factor: 1.0, verdant 0.6
```

So a head piece costs about 3 shifts at its level, a shield about 3.4, a body piece 4 and a weapon 5. Because price and pay both scale with the same `(9 + L) x L`, the shift count stays the same at every tier.

| tier (level) | gold per full shift | weapon | body | shield | head | verdant (w/b/s/h) |
|---|---|---|---|---|---|---|
| T1 (L3) | 36 | 180 | 140 | 120 | 110 | 110 / 90 / 70 / 60 |
| T2 (L6) | 90 | 450 | 360 | 310 | 270 | 270 / 220 / 180 / 160 |
| T3 (L9) | 162 | 810 | 650 | 550 | 490 | 490 / 390 / 330 / 290 |
| T4 (L12) | 252 | 1,260 | 1,010 | 860 | 760 | 760 / 600 / 510 / 450 |
| T5 (L15) | 360 | 1,800 | 1,440 | 1,220 | 1,080 | 1,080 / 860 / 730 / 650 |

(Only the verdant items that exist are seeded: Verdant Thorn T1, Serpentine T2, Verdant Shell/Helm/Bulwark T5.)

## 2. Per-item table (80 rows)

Deltas are str / def / spd / dex. "V1 name" is filled only for renamed rows. V1 level is shown as the ordering hint only, and V1 cost and stats were not used.

| name | V1 name | slot | theme | faction | tier | min_level | cost | str | def | spd | dex | V1 level |
|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Ancientspire |  | weapon | earth | — | T1 | 3 | 180 | 3 | 2 | 1 | 0 | 4 |
| Duskbringer |  | weapon | night | — | T1 | 3 | 180 | 2 | 2 | 0 | 3 | 3 |
| Starfall |  | weapon | star | — | T1 | 3 | 180 | 3 | 2 | 1 | 0 | 4 |
| Verdant Thorn |  | weapon | verdant | — | T1 | 3 | 110 | 2 | 2 | 1 | 0 | 2 |
| Ashenblade |  | weapon | flame | faction_1 | T2 | 6 | 450 | 8 | 0 | 1 | 1 | 5 |
| Frostbite |  | weapon | frost | faction_2 | T2 | 6 | 450 | 4 | 4 | 1 | 1 | 5 |
| Serpentine |  | weapon | verdant | — | T2 | 6 | 270 | 4 | 3 | 1 | 1 | 5 |
| Bloodmoon |  | weapon | blood | faction_1 | T3 | 9 | 810 | 10 | 1 | 2 | 1 | 6 |
| Ebonfire |  | weapon | flame | faction_1 | T3 | 9 | 810 | 10 | 1 | 2 | 1 | 6 |
| Echofrost |  | weapon | frost | faction_2 | T3 | 9 | 810 | 6 | 5 | 2 | 1 | 6 |
| Stormheart |  | weapon | storm | faction_2 | T3 | 9 | 810 | 10 | 1 | 2 | 1 | 6 |
| Vortexsteel |  | weapon | gale | — | T3 | 9 | 810 | 5 | 5 | 5 | 0 | 7 |
| Celestial Edge |  | weapon | star | — | T4 | 12 | 1260 | 7 | 7 | 2 | 2 | 7 |
| Grimtalon |  | weapon | raven | — | T4 | 12 | 1260 | 7 | 7 | 4 | 0 | 8 |
| Quicksilver |  | weapon | gale | — | T4 | 12 | 1260 | 7 | 6 | 6 | 0 | 7 |
| Shadowstrike |  | weapon | shadow | — | T4 | 12 | 1260 | 10 | 3 | 0 | 6 | 8 |
| Azuretide |  | weapon | tide | faction_2 | T5 | 15 | 1800 | 9 | 8 | 3 | 2 | 9 |
| Emberwing |  | weapon | flame | faction_1 | T5 | 15 | 1800 | 10 | 7 | 3 | 2 | 8 |
| Soulrender |  | weapon | soul | — | T5 | 15 | 1800 | 9 | 8 | 3 | 2 | 10 |
| Thunderclaw |  | weapon | thunder | — | T5 | 15 | 1800 | 10 | 7 | 5 | 0 | 9 |
| Silentward |  | shield | silent | — | T1 | 3 | 120 | 1 | 1 | -3 | -1 | 1 |
| Soulward |  | shield | soul | — | T1 | 3 | 120 | 1 | 2 | -3 | -3 | 3 |
| Spectrewall |  | shield | spectre | — | T1 | 3 | 120 | 1 | 2 | -3 | -3 | 3 |
| Blazebarrier |  | shield | blaze | faction_1 | T2 | 6 | 310 | 2 | 2 | -2 | -3 | 5 |
| Frostbarrier |  | shield | frost | faction_2 | T2 | 6 | 310 | 2 | 2 | -2 | -3 | 2 |
| Ravenwall |  | shield | raven | — | T2 | 6 | 310 | 2 | 2 | -2 | -3 | 4 |
| Shadowbuckler |  | shield | shadow | — | T2 | 6 | 310 | 1 | 2 | -2 | -1 | 4 |
| Starshield |  | shield | star | — | T2 | 6 | 310 | 2 | 2 | -2 | -3 | 4 |
| Thunderguard |  | shield | thunder | — | T2 | 6 | 310 | 2 | 2 | -2 | -3 | 5 |
| Galeward |  | shield | gale | — | T3 | 9 | 550 | 2 | 2 | -1 | -1 | 5 |
| Nightward | Nightveil | shield | night | — | T3 | 9 | 550 | 2 | 2 | -1 | -1 | 5 |
| Skyward |  | shield | sky | — | T3 | 9 | 550 | 2 | 2 | -1 | -1 | 6 |
| Earthbulwark |  | shield | earth | — | T4 | 12 | 860 | 3 | 3 | -1 | -2 | 6 |
| Ivory Bastion |  | shield | ivory | — | T4 | 12 | 860 | 3 | 3 | -2 | -1 | 6 |
| Lightaegis |  | shield | radiant | — | T4 | 12 | 860 | 3 | 3 | -1 | -2 | 7 |
| Bloodwarden |  | shield | blood | faction_1 | T5 | 15 | 1220 | 3 | 3 | -1 | -1 | 7 |
| Flameguard |  | shield | flame | faction_1 | T5 | 15 | 1220 | 3 | 3 | -1 | -1 | 9 |
| Stormwall |  | shield | storm | faction_2 | T5 | 15 | 1220 | 3 | 3 | -1 | -1 | 8 |
| Tidebreaker |  | shield | tide | faction_2 | T5 | 15 | 1220 | 3 | 3 | -1 | -1 | 9 |
| Verdant Bulwark |  | shield | verdant | — | T5 | 15 | 730 | 2 | 3 | -1 | -1 | 8 |
| Galeforce |  | head | gale | — | T1 | 3 | 110 | 1 | 1 | 2 | 0 | 1 |
| Soulwarden |  | head | soul | — | T1 | 3 | 110 | 2 | 1 | 0 | 0 | 2 |
| Spectregaze |  | head | spectre | — | T1 | 3 | 110 | 1 | 2 | 0 | 0 | 2 |
| Blazecrest | Blazeguard | head | blaze | faction_1 | T2 | 6 | 270 | 2 | 2 | 1 | 0 | 3 |
| Ivory Crown |  | head | ivory | — | T2 | 6 | 270 | 2 | 2 | 0 | 1 | 2 |
| Shadowmask |  | head | shadow | — | T2 | 6 | 270 | 2 | 1 | 1 | 2 | 3 |
| Starhelm | Starshield | head | star | — | T2 | 6 | 270 | 2 | 2 | 1 | 0 | 3 |
| Stormcrest |  | head | storm | faction_2 | T2 | 6 | 270 | 2 | 2 | 1 | 0 | 2 |
| Earthstone |  | head | earth | — | T3 | 9 | 490 | 2 | 3 | 1 | 1 | 4 |
| Nightveil |  | head | night | — | T3 | 9 | 490 | 2 | 2 | 1 | 3 | 4 |
| Thunderhelm | Thunderguard | head | thunder | — | T3 | 9 | 490 | 3 | 2 | 2 | 0 | 4 |
| Aegislight |  | head | radiant | — | T4 | 12 | 760 | 3 | 3 | 2 | 1 | 5 |
| Flamebourne |  | head | flame | faction_1 | T4 | 12 | 760 | 3 | 3 | 2 | 1 | 5 |
| Silentshroud |  | head | silent | — | T4 | 12 | 760 | 3 | 2 | 2 | 3 | 5 |
| Skycrest | Skyward | head | sky | — | T4 | 12 | 760 | 2 | 3 | 3 | 2 | 5 |
| Tidecaller |  | head | tide | faction_2 | T4 | 12 | 760 | 3 | 3 | 2 | 1 | 4 |
| Bloodhelm | Bloodguard | head | blood | faction_1 | T5 | 15 | 1080 | 3 | 3 | 2 | 2 | 6 |
| Frostpeak |  | head | frost | faction_2 | T5 | 15 | 1080 | 3 | 3 | 2 | 2 | 6 |
| Ravencrest |  | head | raven | — | T5 | 15 | 1080 | 3 | 3 | 3 | 1 | 6 |
| Verdant Helm |  | head | verdant | — | T5 | 15 | 650 | 3 | 2 | 2 | 2 | 6 |
| Galemail |  | body | gale | — | T1 | 3 | 140 | 1 | 1 | 2 | 0 | 1 |
| Soulguard |  | body | soul | — | T1 | 3 | 140 | 2 | 1 | 0 | 0 | 2 |
| Spectreweave |  | body | spectre | — | T1 | 3 | 140 | 1 | 2 | 0 | 0 | 2 |
| Blazeguard |  | body | blaze | faction_1 | T2 | 6 | 360 | 2 | 2 | 1 | 0 | 3 |
| Ivory Aegis |  | body | ivory | — | T2 | 6 | 360 | 2 | 2 | 0 | 1 | 2 |
| Shadowcloak |  | body | shadow | — | T2 | 6 | 360 | 2 | 1 | 1 | 2 | 3 |
| Starplate |  | body | star | — | T2 | 6 | 360 | 2 | 2 | 1 | 0 | 3 |
| Stormshell |  | body | storm | faction_2 | T2 | 6 | 360 | 2 | 2 | 1 | 0 | 2 |
| Earthplate |  | body | earth | — | T3 | 9 | 650 | 2 | 3 | 1 | 1 | 4 |
| Nightmantle | Nightveil | body | night | — | T3 | 9 | 650 | 2 | 2 | 1 | 3 | 4 |
| Thundermail |  | body | thunder | — | T3 | 9 | 650 | 3 | 2 | 2 | 0 | 4 |
| Flameheart |  | body | flame | faction_1 | T4 | 12 | 1010 | 3 | 3 | 2 | 1 | 5 |
| Radiantscale |  | body | radiant | — | T4 | 12 | 1010 | 3 | 3 | 2 | 1 | 5 |
| Silentwrap |  | body | silent | — | T4 | 12 | 1010 | 3 | 2 | 2 | 3 | 5 |
| Skyplate |  | body | sky | — | T4 | 12 | 1010 | 2 | 3 | 3 | 2 | 5 |
| Tideplate |  | body | tide | faction_2 | T4 | 12 | 1010 | 3 | 3 | 2 | 1 | 4 |
| Bloodguard |  | body | blood | faction_1 | T5 | 15 | 1440 | 3 | 3 | 2 | 2 | 6 |
| Frostplate |  | body | frost | faction_2 | T5 | 15 | 1440 | 3 | 3 | 2 | 2 | 6 |
| Ravenplate |  | body | raven | — | T5 | 15 | 1440 | 3 | 3 | 3 | 1 | 6 |
| Verdant Shell |  | body | verdant | — | T5 | 15 | 860 | 3 | 2 | 2 | 2 | 6 |

The 11 starter items are not in this table and are unchanged (names, stats, levels and costs as in `ItemSeeder.php`).

## 3. Renames (name collisions)

Six V1 names appear on 13 rows. The V1 name stays on the slot it reads most naturally for, and the other **7 rows** get new names. The new names follow V1's own patterns (-helm, -crest, -ward, -mantle).

| V1 name | kept on | renamed rows |
|---|---|---|
| Bloodguard | body | head → **Bloodhelm** |
| Nightveil | head (a veil is worn on the head) | body → **Nightmantle**; shield → **Nightward** (cf. Soulward, Galeward, Silentward) |
| Blazeguard | body | head → **Blazecrest** (cf. Ravencrest, Stormcrest) |
| Starshield | shield (it is a shield) | head → **Starhelm** |
| Thunderguard | shield | head → **Thunderhelm** |
| Skyward | shield (the -ward pattern) | head → **Skycrest** |

Uniqueness was checked by script across all 91 names (80 + 11), case- and whitespace-insensitive: **no collision**. No new name names a real person or a religious term. Each renamed row keeps its V1 `art_file` (for example `weapons/Helmets/Bloodguard.png` for Bloodhelm), which the JSON records.

## 4. Faction locks and power parity

| lock | items | per slot (b/h/s/w) | tiers | Σstr | Σdef | Σspd | Σdex | Σcore | Σcost |
|---|---|---|---|---|---|---|---|---|---|
| universal | 54 | 14/14/14/12 | T1 ×13, T2 ×11, T3 ×10, T4 ×13, T5 ×7 | 158 | 143 | 44 | 20 | 301 | 32,330 |
| faction_1 Cinder Dominion (flame, blaze, blood) | 13 | 3/3/3/4 | 2,2,2,2,3,3,4,4,5,5,5,5,5 | 62 | 33 | 14 | 6 | **95** | **11,540** |
| faction_2 Tidebound Reach (tide, frost, storm) | 13 | 3/3/3/4 | 2,2,2,2,3,3,4,4,5,5,5,5,5 | 53 | 42 | 14 | 6 | **95** | **11,540** |

Counts match the JSON (13 / 13 / 54). The two faction sets have identical slots, tiers, summed core and summed cost. They differ only in shape: Cinder Dominion is strength-led, Tidebound Reach splits strength and defence. The simulated head-to-head is §7.

A faction gives **no** stat bonus. It only adds 13 wares to the 54 + 10 universal ones, and those wares are no stronger than universal items of the same tier: at T2 and T4 armour several are exact stat clones (§1c).

## 5. Guards (scripted; these become the Phase 3 tests)

| guard | result |
|---|---|
| Every proposed item inside the ADR-003 budgets (weapon 0..10; head/body 0..3; shield str/def 0..3, spd/dex -3..-1) | **PASS** (80/80) |
| Names globally unique (91 rows, case/space-insensitive) | **PASS** |
| No dominated upgrade: within a slot, no item with a higher level AND a higher cost is <= a lower item in all four deltas (faction-aware: two items locked to different factions are never compared) | **PASS** for every pair that touches a proposed item. 0 pairs even with "same or higher level" |
| Faction locks only `faction_1` / `faction_2` / NULL | **PASS** |
| *Info:* starter vs starter (frozen, cannot be fixed here) | Iron Sword (L3, 200) <= Tidebound Axe (L2, 180) for faction_2 buyers. This was already known (2026-09-29 report §4) |
| *Info:* starters against the literal ADR-003 budget | **Grave Warden Helm (head 0/3/0/-1) and Plate Armor (body 0/3/-1/-1) carry a negative delta outside "head/body 0..3"** |

For Phase 3: the budget test must either exempt the starter tier or read ADR-003 §5 as "positive range 0..3, penalties allowed". As written, a strict test fails on two frozen items. The guard functions are in `LaunchCatalogue.php` (`budgetViolations`, `duplicateNames`, `dominatedUpgrades`, `badFactions`), ready to lift into a Feature test.

## 6. Design facts: defence saturation, dodge, and marginal value

### 6a. Gear ceiling by level (best-in-slot by str+def, then speed; deterministic)

| level | faction_1 BiS str/def/spd/dex | faction_2 BiS | max DEF from the 3 armour slots | max DEF incl. weapon |
|---|---|---|---|---|
| 1 | 2/4/1/0 | 2/4/1/0 | 4 | 4 |
| 2 | 4/6/0/1 | 5/6/-1/0 | 6 | 6 |
| 3-5 | 7/7/-1/-1 | 7/7/-1/-1 | 7 | 9 |
| 6-7 | 14/6/1/-2 | 10/10/1/-2 | 8 | 12 |
| 8 | 15/6/2/-3 | 15/6/2/-3 | **9** | 13 |
| 9-11 | 18/7/5/0 | 14/11/5/0 | 9 | 14 |
| 12-14 | 16/16/7/0 | 16/16/7/0 | 9 | 16 |
| 15+ | 19/16/10/1 | 19/16/10/1 | 9 | 17 |

- **Confirmed, and earlier than stated: armour defence saturates at L8, not L10.** The frozen starters already give 3 + 3 + 3 by L8 (Bone Shield L2, Grave Warden Helm L6, Plate Armor L8). No elemental armour piece can add defence after that. Armour progresses past L8 only through strength (up to 3 per slot) and mobility.
- **But a weapon may carry defence (ADR-003 allows 0..10 on every weapon delta).** Under this formula, total gear defence keeps rising to 17 at L15 through the weapon, and total core goes from 14 (L3) to 35 (L15). If the owner wants weapons to be offence-only, that is a rule change (a weapon-defence cap), not a number: *needs ADR*.

### 6b. Dodge ≈ dex/2 % — confirmed exactly

L10, attacker 15/15/15/15, defender 15/15/15/dex, equal speed (so no miss roll), 3 seeds x 200 fights (6,000 swings per row):

| defender dex | min(floor(dex/2), 75) | observed dodge |
|---|---|---|
| 5 | 2% | 2.0% |
| 10 | 5% | 5.0% |
| 11 | 5% | 5.0% (the odd point is worth nothing) |
| 20 | 10% | 10.4% |
| 40 | 20% | 20.2% |
| 60 | 30% | 30.3% |
| 150 | 75% | 75.1% (cap) |
| 200 | 75% | 75.1% |

The largest dexterity delta in the catalogue is +6 (Shadowstrike), which is 3% dodge. Odd dexterity points are lost to `intdiv`.

### 6c. Marginal value per item and per stat point

Setup (`MarginalValueSimTest` model): at each tier level L, a variant (the reference plus one item bought and equipped through `MarketService`, or plus k trained points) fights the bare reference in both roles at full HP. Two references:

- **balanced**: (L+5) in every stat. All of these fights went to the round cap (0% KO).
- **striker**: 4(L+5) - 15 strength and 5 elsewhere, the same total points. KO share 66% at L3 and 100% from L6.

Value = Δ mean win rate (pp) over both roles. The ceiling is +50 pp. 900 fights per row per reference (3 seeds x 150 x 2 roles). Training cost = 5 energy x gold_per_energy(L) = 5L gold-equivalent. Data: `launch-catalogue-2026-12-12-marginal-L*.md`.

**One trained point (Δ mean, pp; balanced / striker reference):**

| level | +1 STR | +1 DEF | +1 SPD | +1 DEX | +4 SPD | +4 DEX |
|---|---|---|---|---|---|---|
| 3 | 32.7 / 23.4 | 33.1 / 28.6 | -3.0 / 8.3 | 0.0 / 3.7 | 3.8 / 13.1 | 3.7 / 8.1 |
| 6 | 18.6 / 10.7 | 19.1 / 10.7 | -2.1 / **21.3** | 6.1 / 3.6 | 2.0 / 24.2 | 6.4 / 6.0 |
| 9 | 14.1 / 6.9 | 15.3 / 7.9 | 1.3 / **20.4** | 0.0 / 3.4 | 0.7 / 26.0 | 0.4 / 6.4 |
| 12 | 9.3 / 4.0 | 9.4 / 3.9 | -0.1 / **32.0** | 3.0 / 2.3 | -4.0 / 32.2 | 4.4 / 4.8 |
| 15 | 7.2 / 2.2 | 7.4 / 3.3 | 2.7 / **23.1** | 0.0 / 1.7 | -1.0 / 20.0 | 1.4 / 1.9 |

- **Confirmed: strength and defence are equal per point** at every level and in both fight types.
- **Confirmed: dexterity is worth almost nothing per point** (0-6 pp). An odd point is worth exactly 0, because dodge is `floor(dex/2)`: the L6 reference sits at dex 11, so +1 completes a pair, which is why the L6 row shows 6.1.
- **Speed is a threshold, not a scale.** It is worth about 0 in round-cap fights. In a KO fight one point is worth +20 to +32 pp, because whoever has more speed swings first. Extra points beyond the first add nothing.
- So mobility-themed items need their core. Under the 1-core-for-2-mobility exchange they land **2-6 pp behind the same-tier core themes in round-cap fights**: L9 Nightmantle 42.3 against Earthplate 46.9; L12 Silentwrap 39.9 and Skyplate 40.1 against Radiantscale 43.1; L6 Shadowcloak 44.2 against Ivory Aegis 48.1. Against a striker they draw level when they carry speed (L12 Skyplate 43.3 against Radiantscale 43.1). The worst case is Shadowbuckler: 6 pp behind the other T2 shields in round-cap fights and 11 pp behind against a striker. **If the owner wants the mobility themes to be equal picks rather than slight side-grades, the exchange rate would need to be 1 core for 3+ mobility, and the caps leave no room for that from T3 on.**

**Items (Δ mean pp, balanced / striker):**

| item group | L | Δ pp | per 100 g | same budget as trained points |
|---|---|---|---|---|
| T1 head/body (core 3) | 3 | 46.9-49.6 / 46.8-48.8 | 33-45 | ≈ 3 STR/DEF points (15 energy) |
| T1 shields | 3 | 46.2-49.0 / 42.4-49.2 | 35-41 | |
| T1 and starter weapons | 3 | 45.9-50.0 (ceiling) / 46.2-50.0 | 25-92 | Rusty Dagger is the only one under the ceiling |
| T2 head/body (core 4) | 6 | 44.2-48.1 / 37.1-46.4 | 12-18 | |
| T2 shields | 6 | 41.4-47.7 / **12.2-23.6** | 4-15 | |
| T3 head/body (core 5) | 9 | 42.3-46.9 / 43.1-45.8 | 6-10 | |
| T3 shields (-1/-1) | 9 | 40.3 / **16.9** | 3-7 | |
| Plate Armor (starter) | 9 | 35.6 / **-1.3** | -0.3-7 | |
| T4 head/body (core 6) | 12 | 39.9-43.1 / 41.3-43.3 | 4-6 | |
| T4 shields | 12 | 43.4-44.4 / **-9.1 to -2.2** | -1-5 | |
| T5 head/body | 15 | 33.1-37.6 / 38.4-40.9 | 2.6-5.9 | |
| T5 shields | 15 | 35.7-39.4 / **1.8-8.0** | 0.2-4.9 | |
| T2-T5 weapons | 6-15 | 49.7-50.0 (ceiling) / 43.6-50.0 | 2.7-18.5 | |

- **Train beats every item per gold at every level**, by 2-5x: L3 +1 STR = 218 pp per 100 g against at most 92 (Rusty Dagger); L9 31-34 against 6-10; L15 9.6-9.9 against 2.5-5.9. That is the 2026-09-29 finding again: gear matters only between lightly trained, otherwise identical characters.
- **Every proposed item is a real upgrade for a balanced build** (+33 to +50 pp against the bare mirror, about three or more trained points), so nothing in the catalogue is junk for the build most players end up with.
- **Shields are a trap for strength builds, and the trap gets worse with tier** (T4 shields are net negative against a striker). This is the speed-initiative rule (ADR-003 §3 with ADR-003 §5's mandatory shield penalty), not a catalogue number. Cutting the shield penalty to 0 is not allowed by ADR-003; changing it needs an ADR.
- **Limitation:** one item against a bare mirror saturates the +50 pp ceiling for every weapon, so this grid cannot rank weapons against each other. §7's loadout-vs-loadout runs are the sharper test of the strongest items.

## 7. Faction parity, simulated

Setup: two characters with the same level and base stats. One wears faction_1 gear and the other faction_2 gear: either the faction's own items only (best per slot by str+def, then speed), or the best of universal + own faction. Each attacks the other. 3 seeds x 300 fights per role (1,800 fights per row). "Balanced" base = (L+5) in all four stats, which ends at the round cap. "Striker" = 4(L+5) - 15 / 5 / 5 / 5, which ends by KO. Data: `launch-catalogue-2026-12-12-parity.md`.

**Final proposal (faction themes split mobility evenly)**, faction_1's mean win rate over both roles:

| level | balanced, faction-only | balanced, + universal BiS | striker, faction-only | striker, + universal BiS |
|---|---|---|---|---|
| L3 (starter faction weapons only) | **17.0%** | 50.0% | 55.4% | 50.0% |
| L6 | 50.0% | 50.0% | 50.0% | 50.0% |
| L9 | 50.0% (50.2 / 49.8 by role) | 50.0% | 50.0% | 50.0% |
| L12 | 50.0% (51.2 / 48.8) | 50.0% | 50.0% | 50.0% |
| L15 | 50.0% (50.0 / 50.0) | 50.0% | 50.0% | 50.0% |

- **Parity holds at every tier level from L6 to L15**, within noise in each role. In striker mirrors the attacker wins 72-88% in both directions (equal speed, so the tie goes to the attacker, who swings first), and the faction does not matter.
- **The L3 row is the frozen starter tier, not this proposal.** Ashen Scimitar (+4/0/+1/+1) against Tidebound Axe (+5/0/0/0): in round-cap fights the Axe's extra strength point wins 83%; in KO fights the Scimitar's speed point wins 55%. Together with Iron Sword being dominated for faction_2, this is the one faction imbalance left, and only the owner can change a starter item.
- With universal items available, both factions' best-in-slot loadouts are nearly identical (often the very same universal pieces). The faction choice changes which shapes you can buy, not how strong you can get.

**First pass, with the requested leans** (storm speed-first, tide/blood dexterity-first, blaze speed-first; superseded):

| level | faction-only loadouts (Σ str/def/spd/dex) | balanced: f1 mean | striker: f1 mean |
|---|---|---|---|
| L9 | f1 +16/+7/+2/-2 vs f2 +16/+7/+3/-3 | 48.8% | **28.9%** |
| L12 | f1 +18/+9/+4/0 vs f2 +18/+9/+1/+3 | 46.7% | **77.3%** |
| L15 | f1 +19/+16/+6/+3 vs f2 +18/+17/+3/+8 | 45.1% | **69.6%** |

One to three points of speed decided 70-77% of KO fights, and the favoured faction changed with level. In round-cap fights, faction_2's extra dexterity (+5 at L15, 2.5% dodge) was worth 3-5 pp. That is why the proposal gives faction wares an even mobility split. If the owner prefers the requested leans, accept faction gaps of this size in KO fights; it is a flavour-against-parity call.

## 8. Occupations

### 8a. Proposed `gold_per_energy`

The column is `unsignedInteger` (`2026_07_23_180846_create_occupations_table.php:20`), so every rate is a whole number. **Formula: `gold_per_energy = min_level`.** V1's 10-250 coins are not used for the rate: inside each same-level pair they differ (Farmhand 15 vs Village Courier 10), and a lower rate in a pair would be a job nobody should ever take. Equal rates make each pair a flavour choice instead of a trap.

| name | min | max | gold/energy | gold/h (regen-bound, 12 energy/h) | gold per full shift at min level |
|---|---|---|---|---|---|
| Farmhand | 1 | 2 | 1 | 12 | 10 |
| Village Courier | 1 | 2 | 1 | 12 | 10 |
| Apprentice Herbalist | 2 | 3 | 2 | 24 | 22 |
| Fisher's Apprentice | 2 | 3 | 2 | 24 | 22 |
| Squire | 3 | 4 | 3 | 36 | 36 |
| Tavern Server | 3 | 4 | 3 | 36 | 36 |
| Novice Hunter | 4 | 5 | 4 | 48 | 52 |
| Miner's Assistant | 4 | 5 | 4 | 48 | 52 |
| Blacksmith's Apprentice | 5 | 6 | 5 | 60 | 70 |
| Mercenary Recruit | 5 | 6 | 5 | 60 | 70 |
| Journeyman Mage | 6 | 7 | 6 | 72 | 90 |
| Appraiser | 6 | 7 | 6 | 72 | 90 |
| Bardic Performer | 7 | 8 | 7 | 84 | 112 |
| Zookeeper's Aide | 7 | 8 | 7 | 84 | 112 |
| Experienced Alchemist | 8 | 9 | 8 | 96 | 136 |
| Cartographer's Apprentice | 8 | 9 | 8 | 96 | 136 |
| Master Thief | 9 | 10 | 9 | 108 | 162 |
| Master Brewer | 9 | 10 | 9 | 108 | 162 |
| Knight Commander | 10 | 10 | 10 | 120 | 190 |
| Royal Guard | 10 | 11 | 10 | 120 | 190 |
| Wizard Scholar | 11 | 12 | 11 | 132 | 220 |
| Royal Advisor | 12 | 13 | 12 | 144 | 252 |
| Legendary Artisan | 13 | 14 | 13 | 156 | 286 |
| Master Healer | 14 | 15 | 14 | 168 | 322 |
| High Warlord | 15 | **none (was 15)** | 15 | 180 | 360 |

Every level from 1 to 15 has exactly one best rate, which equals the level. With the V1 ranges, the best job at level L always has min_level L.

### 8b. Time to afford (real `WorkService` + `RegenService` ticks)

Policy: start from 0 gold at level L. Work the whole bar at the best job as soon as the bar is full, settle the shift, and wait for a full bar again. "Tier on sale" is the newest tier at that level (the starter tier at L1-2). Hours are simulated clock time, regen-bound.

| level | best job (gold/energy) | gold per full shift | tier on sale | cheapest → to afford | dearest → to afford |
|---|---|---|---|---|---|
| 1 | Farmhand (1) | 10 | starter | Rusty Dagger 50 → 5 shifts / 3.4 h | Leather Vest 80 → 8 shifts / 5.9 h |
| 2 | Apprentice Herbalist (2) | 22 | starter | Rusty Dagger 50 → 3 / 1.9 h | Ashen Scimitar 180 → 9 / 7.4 h |
| 3 | Squire (3) | 36 | T1 | Galeforce 110 → 4 / 3.1 h | Ancientspire 180 → 5 / 4.1 h |
| 4 | Novice Hunter (4) | 52 | T1 | 110 → 3 / 2.3 h | 180 → 4 / 3.3 h |
| 5 | Blacksmith's Apprentice (5) | 70 | T1 | 110 → 2 / 1.3 h | 180 → 3 / 2.4 h |
| 6 | Journeyman Mage (6) | 90 | T2 | Blazecrest 270 → 3 / 2.6 h | Ashenblade 450 → 5 / 5.2 h |
| 7 | Bardic Performer (7) | 112 | T2 | 270 → 3 / 2.9 h | 450 → 5 / 5.5 h |
| 8 | Experienced Alchemist (8) | 136 | T2 | 270 → 2 / 1.6 h | 450 → 4 / 4.4 h |
| 9 | Master Thief (9) | 162 | T3 | Earthstone 490 → 4 / 4.7 h | Bloodmoon 810 → 5 / 6.2 h |
| 10 | Knight Commander (10) | 190 | T3 | 490 → 3 / 3.4 h | 810 → 5 / 6.5 h |
| 11 | Wizard Scholar (11) | 220 | T3 | 490 → 3 / 3.5 h | 810 → 4 / 5.3 h |
| 12 | Royal Advisor (12) | 252 | T4 | Aegislight 760 → 4 / 5.5 h | Celestial Edge 1,260 → 5 / 7.3 h |
| 13 | Legendary Artisan (13) | 286 | T4 | 760 → 3 / 3.9 h | 1,260 → 5 / 7.6 h |
| 14 | Master Healer (14) | 322 | T4 | 760 → 3 / 4.1 h | 1,260 → 4 / 6.0 h |
| 15 | High Warlord (15) | 360 | T5 | Verdant Helm 650 → 2 / 2.3 h | Azuretide 1,800 → 5 / 8.3 h |
| 16 | High Warlord (15) | 400 | T5 | 650 → 2 / 2.4 h | 1,800 → 5 / 8.7 h |

The cheapest complete 4-slot set of each tier (one faction), from 0 gold at the tier level: T1 480 g in 14 shifts / 13.1 h; T2 1,210 g in 14 / 16.4 h; T3 2,500 g in 16 / 22.7 h; T4 3,890 g in 16 / 26.5 h; T5 4,040 g in 12 / 22.3 h. No run levelled up before it could afford its item.

**Target met from L3 on:** a single item costs 2-5 shifts (median 4) at every level from 3 to 16. **L1-2 miss it.** Starter prices are frozen and the L1 job pays 1 gold per energy (today's Grave Digger pays 2), so the Leather Vest takes 8 shifts and the Ashen Scimitar 9. New characters start with 100 gold, so one starter item is free on day one. If L1-2 should feel faster, set Farmhand and Village Courier to 2. That is one number, and no price moves, because the item formula starts at L3. *Tunable-only, owner's call.*

### 8c. The old four occupations: resolve, then replace vs keep

Facts (verified in the code):

- The existing four are Grave Digger L1-5 (2), Cursed Courier L3-10 (4), Bone Merchant L8-20 (7) and Soul Broker L15+ with `max_level` NULL (12). `OccupationSeeder` uses `firstOrCreate` keyed on name and never deletes, and an existing row's rate is never updated.
- **No V1 job name equals any of the four.** "Village Courier" and "Cursed Courier" are close but distinct.
- Feature tests create their own occupation rows (`WorkServiceTest`, `ActivityFlowTest`, `HospitalTest`, `MarketServiceTest`, `CombatServiceTest` use the names "Grave Digger" and "Cursed Courier" as local fixtures, not seeded rows). They do not depend on the seeder.
- Every `tests/Simulation/*SimTest.php` seeds the real `OccupationSeeder`, and `Sim::bestOccupation()` calls `firstOrFail()`, so a level with no job throws. `tests/Exploits/AltRingFarmingTest.php:113-114` hard-codes Soul Broker 12 and Grave Digger 2 as its comparison baseline.
- **(b) Level 16+.** `WorkService::start()` rejects a level outside the job's range, and the game has no level cap. With V1's High Warlord `max_level` 15, a level-16 character could not work at all, and `Sim::bestOccupation(16)` would throw. **Proposal: High Warlord `max_level` NULL (open-ended, 15 gold/energy).** Gold past L15 has nothing new to buy, so a flat rate is enough. The alternative, keeping Soul Broker as the open-ended job, is option C below.
- Nothing is deployed yet (the launch-prep plan says no deploy), so no live character holds a running shift on an old job. If one did, it would be safe anyway: the rate is snapshotted at start, and `activity_occupation_id` is nulled on delete.

| option | what it means | consequence |
|---|---|---|
| **A. Replace (recommended)** | The ADR retires the four. The seeder becomes `updateOrCreate` on name and explicitly deletes the four retired names, or a one-off data migration does it. Seed only the 25 V1 jobs, with High Warlord open-ended. | Clean ladder: one best job per level, rate = level. Local dev DBs converge on re-seed. **Every prior balance-report baseline that used the old rates (Work-only gold/h, F-01 "Soul Broker 144 g/h" comparison) changes** and needs re-running; XP pacing does not change. `AltRingFarmingTest`'s hard-coded 12 x 12 baseline goes stale and should be updated in the same phase. |
| B. Keep and add (status quo seeder) | The 25 join the 4. | **The ladder breaks.** Grave Digger (2) beats Farmhand (1) at L1. Cursed Courier (4) beats Squire (3) at L3 and Hunter/Miner (4) tie it. Bone Merchant (7) sits under the V1 jobs at L8+. At L16+ Soul Broker (12) is the only job, a 20% pay cut from High Warlord's 15 at L15. Four V1 jobs become dominated, and the old names keep the gothic voice while the V1 ones do not. Not recommended. |
| C. Replace, but keep Soul Broker as the L16+ job | Retire three; retune Soul Broker to L16+ at 16, and leave High Warlord at 15-15. | It works, but needs `updateOrCreate` too (`firstOrCreate` would leave Soul Broker at 12 on any existing DB). It also keeps one old-voice name next to 25 V1 names. Choose it only if the owner prefers the name. |

## 9. Things that surprised me / open questions for the owner

1. **The ADR numbers are already taken.** `.claude/adr/` already holds ADR-004 (population and opponent pool, Proposed) and ADR-005 (farming and reward controls, Proposed). The launch-prep plan calls the bots ADR "ADR-004-bot-opponents" and this catalogue "ADR-005-launch-catalogue". While this ran, an untracked `.claude/adr/ADR-006-bot-opponents.md` appeared (another agent's work, not read here), so the catalogue presumably becomes ADR-007. The owner should still say whether the old Proposed ADR-004/005 are superseded. CLAUDE.md still says ADR-004/005 are not to be implemented, and the bots plan overlaps ADR-004's NPC opponents.
2. **Two frozen starter items break ADR-003's literal budget.** Grave Warden Helm (head, dex -1) and Plate Armor (body, spd -1 / dex -1) carry a negative delta on a slot that ADR-003 §5 gives 0..3. Phase 3's budget test has to exempt the starters, or the new ADR has to restate the rule. *Owner: which?*
3. **Armour defence saturates at L8, not L10, and the frozen starters do it** (Bone Shield L2, Grave Warden Helm L6, Plate Armor L8 = 9). But ADR-003 allows a weapon 0..10 defence, so total gear defence keeps climbing to 17 at L15 through the weapon. *Owner: should weapons be offence-only?* That would be a new rule (needs ADR); the formula would put the weapon's core into strength up to 10 and drop the rest.
4. **The faction requested leans broke parity through initiative** (§7). One point of speed decides a KO fight, so mobility leans cannot differ between paired faction items without one side winning 70-77% of KO mirrors. The proposal drops storm's speed lean and tide's dexterity lean. *Owner: parity (proposal) or leans?*
5. **Faction wares are never stronger than universal ones, and are often exact clones** (Blazeguard = Starplate = Stormshell; Flamebourne = Tidecaller = Aegislight; Bloodmoon = Ebonfire = Stormheart). That follows from "a faction gives no stat bonus", plus the armour caps. Faction markets are identity, not advantage. If the owner wants faction wares to feel special without being stronger, that is a design question (unique shapes need more budget room than ADR-003's 0..3).
6. **Gear is still a rounding error next to Train** (confirms the 2026-09-29 report §4). Per 100 gold-equivalent, a trained strength or defence point beats every item at every tested level. See §6c for the numbers.
7. **Mobility is still near-worthless per point except as a speed threshold.** Dexterity: 0 to +6 pp per point anywhere, 0 for an odd point. Speed: about 0 in round-cap fights, but +20 to +32 pp from a single point when the fight ends by KO. Mobility themes pay 1 core for 2 mobility, and the sim shows them 2-6 pp behind same-tier core themes in round-cap fights (Shadowbuckler: 11 pp behind against a striker) (§6c). *Owner: are slight side-grades acceptable for sky/gale/night/shadow/silent?*
8. **Shields hurt strength builds.** Plate Armor's -1 speed makes it worse than nothing against a striker at L9 (-1.3 pp), and the T3 shields fall from +40 pp (balanced) to +17 pp (striker). Confirms the 2026-09-29 report §4c. It is a combat rule (initiative by speed), not a catalogue number.
9. **T1 shields (-3/-3) are side-grades to the frozen Bone Shield** (0/3/-2/-1, L2, 150 g). They are cheaper (120 g) and the guard does not flag them, but a defence-minded buyer keeps the Bone Shield until T2.
10. **L1-2 Work is slower than today**: the L1 rate is 1 (Grave Digger pays 2 today), so 12 gold/h instead of 24. Optional fix: L1 jobs at 2 (§8b). *Owner's call.*
11. **V1 job text needs an editorial pass, not a balance pass.** "Mercenary Recruit" has a typo in V1 ("oin a band of mercenaries"). Its name also collides in wording with ADR-004's planned "Mercenary" tag on bot cards. The V1 jobs are generic fantasy (Farmhand, Zookeeper's Aide, chivalry, the monarch), not V2's gothic, deadpan voice. Nothing religious was found.
12. **The top of the catalogue sits 875 always-on hours of Work-only play away** (L15: Σ 100L / 12 XP/h; 2026-09-29 report §1a), against well under 100 h for a PvP-heavy player. If a closed test is short, T4-T5 (34 items) may never be seen.
13. **Gold still has no recurring sink.** Work-only earns about 101,500 gold by L15 at these rates, against about 46,000 for a faction's whole catalogue, and minted combat gold adds more. Prices are tuned for a player buying their way up at about 4 shifts per item, not for scarcity.
14. **The price formula depends on the job rate.** If the owner edits `gold_per_energy`, regenerate prices from the formula (test A rewrites the JSON); do not hand-edit one side.
15. **Changing High Warlord's `max_level` from 15 to NULL edits a V1 value.** It is the smallest fix for "a level-16 character cannot work".

## 10. Recommendation summary

| what | value | type |
|---|---|---|
| Elemental tiers | 5 tiers, min_level = 3 x tier (3, 6, 9, 12, 15) | needs ADR (new catalogue) |
| Item deltas | §1b budgets + §1c theme table + the strength-first weapon / defence-first shield rule + the early armour cap (2 below L8) | needs ADR |
| Item cost | 4 shifts x (9 + L) x L x slot factor (1.25 / 1.0 / 0.85 / 0.75), verdant x 0.6 | needs ADR (numbers editable later as content) |
| Renames | 7 rows, §3 | needs ADR (names approved at Gate 1) |
| Occupations | 25 V1 jobs, gold_per_energy = min_level, High Warlord open-ended; retire the old four (option A) | needs ADR (replaces seeded content and a seeder behaviour) |
| L1-2 jobs at 2 instead of 1 | optional | tunable-only |
| Budget guard for the starter tier | exempt the starters, or restate ADR-003 §5 as "positive 0..3, penalties allowed" | needs ADR wording (ADR-003 is Accepted and is not edited; the new ADR states it) |

## 11. What playtest data would confirm or overturn this

- **Shifts per purchase.** Log gold at each `MarketService::buy()` together with the number of Work shifts since the previous buy. The 3-5 target is a Work-only model. Players who also fight earn minted combat gold (20 + 5 x loser level per win), so they will buy faster, and that would argue for higher prices, not lower pay.
- **What people actually equip at each level.** If the faction items, or the mobility themes, are never equipped where a same-tier universal or core-heavy item exists, the 1-core-for-2-mobility exchange is too stingy. The win-rate data in §6c predicts this for round-cap fights.
- **Shield adoption by build.** §6c (striker reference) and the 2026-09-29 report §4c predict that strength builds never wear a shield, because one point of speed decides a KO fight. If playtesters with strength builds still buy shields, the model overstates how many fights end by KO.
- **Time to L15.** The catalogue tops out at L15. If most testers sit at L5-8 for the whole test, T4-T5 (34 items) are never seen. That would argue for compressing the tier levels (for example 2/4/6/9/12).
- **Gold at L15.** Work-only earns about 101,500 gold by L15 with these rates (100 x Σ L² for L = 1..14), against about 46,000 for one faction's entire catalogue including the starters. Idle gold piles up, as the 2026-09-29 report found. Real balances will show whether a sink is needed (an ADR topic, out of scope here).

## 12. Art status (stated plainly; not processed here)

- **Body, head and shield: 60 items have usable art.** V1's `Armors/`, `Helmets/` and `Shields/` are 1080x1080 transparent PNGs. Each JSON row carries its V1 `art_file`, and the 7 renamed rows keep their V1 file (for example Bloodhelm → `weapons/Helmets/Bloodguard.png`, Nightward → `weapons/Shields/Nightveil.png`). The plain-named helmet files are the ones referenced, not the "2" alternates.
- **Weapons: 20 items need the Phase 3 script check.** `art_file` points at `Swords/` (workshop photos, unusable). `art_alt_cutout` points at `Swords_old/` (transparent, but some are cropped off-canvas). Expect most or all swords to ship with the fallback icon until new art exists.
- **The 11 starter items have no art** and use the slot fallback icon.
- File existence was not re-checked in this pass. V1 paths have capitalised folders and some names with spaces or a trailing space, so Phase 3 normalises them to lowercase slugs.
