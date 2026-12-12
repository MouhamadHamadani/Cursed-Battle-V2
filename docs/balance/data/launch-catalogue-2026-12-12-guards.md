## A Generated catalogue, guards, saturation and occupation tables (deterministic)

### Guards

| guard | result | offenders |
|---|---|---|
| proposed 80 inside ADR-003 budgets | PASS |  |
| starter 11 inside ADR-003 budgets (literal 0..3 on head/body) | FAIL (2) | Grave Warden Helm [head 0/3/0/-1]; Plate Armor [body 0/3/-1/-1] |
| names unique across 91 (case/space-insensitive) | PASS |  |
| no dominated upgrade (higher level AND higher cost, <= in all 4 deltas), any pair touching a proposed item | PASS |  |
| faction locks only faction_1 / faction_2 / null | PASS |  |
| info: starter-vs-starter dominated pairs (pre-existing, frozen) | FAIL (1) | Iron Sword (L3, 200 g) <= Tidebound Axe (L2, 180 g) |
| info: same-level-or-higher AND dearer, <= in all deltas | 0 pairs |  |

### Items (80)

| name | V1 name | slot | theme | faction | tier | min_level | cost | str | def | spd | dex | V1 level (hint) |
|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Galemail |  | body | gale | — | T1 | 3 | 140 | 1 | 1 | 2 | 0 | L1 |
| Soulguard |  | body | soul | — | T1 | 3 | 140 | 2 | 1 | 0 | 0 | L2 |
| Spectreweave |  | body | spectre | — | T1 | 3 | 140 | 1 | 2 | 0 | 0 | L2 |
| Blazeguard |  | body | blaze | faction_1 | T2 | 6 | 360 | 2 | 2 | 1 | 0 | L3 |
| Ivory Aegis |  | body | ivory | — | T2 | 6 | 360 | 2 | 2 | 0 | 1 | L2 |
| Shadowcloak |  | body | shadow | — | T2 | 6 | 360 | 2 | 1 | 1 | 2 | L3 |
| Starplate |  | body | star | — | T2 | 6 | 360 | 2 | 2 | 1 | 0 | L3 |
| Stormshell |  | body | storm | faction_2 | T2 | 6 | 360 | 2 | 2 | 1 | 0 | L2 |
| Earthplate |  | body | earth | — | T3 | 9 | 650 | 2 | 3 | 1 | 1 | L4 |
| Nightmantle | Nightveil | body | night | — | T3 | 9 | 650 | 2 | 2 | 1 | 3 | L4 |
| Thundermail |  | body | thunder | — | T3 | 9 | 650 | 3 | 2 | 2 | 0 | L4 |
| Flameheart |  | body | flame | faction_1 | T4 | 12 | 1010 | 3 | 3 | 2 | 1 | L5 |
| Radiantscale |  | body | radiant | — | T4 | 12 | 1010 | 3 | 3 | 2 | 1 | L5 |
| Silentwrap |  | body | silent | — | T4 | 12 | 1010 | 3 | 2 | 2 | 3 | L5 |
| Skyplate |  | body | sky | — | T4 | 12 | 1010 | 2 | 3 | 3 | 2 | L5 |
| Tideplate |  | body | tide | faction_2 | T4 | 12 | 1010 | 3 | 3 | 2 | 1 | L4 |
| Bloodguard |  | body | blood | faction_1 | T5 | 15 | 1440 | 3 | 3 | 2 | 2 | L6 |
| Frostplate |  | body | frost | faction_2 | T5 | 15 | 1440 | 3 | 3 | 2 | 2 | L6 |
| Ravenplate |  | body | raven | — | T5 | 15 | 1440 | 3 | 3 | 3 | 1 | L6 |
| Verdant Shell |  | body | verdant | — | T5 | 15 | 860 | 3 | 2 | 2 | 2 | L6 |
| Galeforce |  | head | gale | — | T1 | 3 | 110 | 1 | 1 | 2 | 0 | L1 |
| Soulwarden |  | head | soul | — | T1 | 3 | 110 | 2 | 1 | 0 | 0 | L2 |
| Spectregaze |  | head | spectre | — | T1 | 3 | 110 | 1 | 2 | 0 | 0 | L2 |
| Blazecrest | Blazeguard | head | blaze | faction_1 | T2 | 6 | 270 | 2 | 2 | 1 | 0 | L3 |
| Ivory Crown |  | head | ivory | — | T2 | 6 | 270 | 2 | 2 | 0 | 1 | L2 |
| Shadowmask |  | head | shadow | — | T2 | 6 | 270 | 2 | 1 | 1 | 2 | L3 |
| Starhelm | Starshield | head | star | — | T2 | 6 | 270 | 2 | 2 | 1 | 0 | L3 |
| Stormcrest |  | head | storm | faction_2 | T2 | 6 | 270 | 2 | 2 | 1 | 0 | L2 |
| Earthstone |  | head | earth | — | T3 | 9 | 490 | 2 | 3 | 1 | 1 | L4 |
| Nightveil |  | head | night | — | T3 | 9 | 490 | 2 | 2 | 1 | 3 | L4 |
| Thunderhelm | Thunderguard | head | thunder | — | T3 | 9 | 490 | 3 | 2 | 2 | 0 | L4 |
| Aegislight |  | head | radiant | — | T4 | 12 | 760 | 3 | 3 | 2 | 1 | L5 |
| Flamebourne |  | head | flame | faction_1 | T4 | 12 | 760 | 3 | 3 | 2 | 1 | L5 |
| Silentshroud |  | head | silent | — | T4 | 12 | 760 | 3 | 2 | 2 | 3 | L5 |
| Skycrest | Skyward | head | sky | — | T4 | 12 | 760 | 2 | 3 | 3 | 2 | L5 |
| Tidecaller |  | head | tide | faction_2 | T4 | 12 | 760 | 3 | 3 | 2 | 1 | L4 |
| Bloodhelm | Bloodguard | head | blood | faction_1 | T5 | 15 | 1080 | 3 | 3 | 2 | 2 | L6 |
| Frostpeak |  | head | frost | faction_2 | T5 | 15 | 1080 | 3 | 3 | 2 | 2 | L6 |
| Ravencrest |  | head | raven | — | T5 | 15 | 1080 | 3 | 3 | 3 | 1 | L6 |
| Verdant Helm |  | head | verdant | — | T5 | 15 | 650 | 3 | 2 | 2 | 2 | L6 |
| Silentward |  | shield | silent | — | T1 | 3 | 120 | 1 | 1 | -3 | -1 | L1 |
| Soulward |  | shield | soul | — | T1 | 3 | 120 | 1 | 2 | -3 | -3 | L3 |
| Spectrewall |  | shield | spectre | — | T1 | 3 | 120 | 1 | 2 | -3 | -3 | L3 |
| Blazebarrier |  | shield | blaze | faction_1 | T2 | 6 | 310 | 2 | 2 | -2 | -3 | L5 |
| Frostbarrier |  | shield | frost | faction_2 | T2 | 6 | 310 | 2 | 2 | -2 | -3 | L2 |
| Ravenwall |  | shield | raven | — | T2 | 6 | 310 | 2 | 2 | -2 | -3 | L4 |
| Shadowbuckler |  | shield | shadow | — | T2 | 6 | 310 | 1 | 2 | -2 | -1 | L4 |
| Starshield |  | shield | star | — | T2 | 6 | 310 | 2 | 2 | -2 | -3 | L4 |
| Thunderguard |  | shield | thunder | — | T2 | 6 | 310 | 2 | 2 | -2 | -3 | L5 |
| Galeward |  | shield | gale | — | T3 | 9 | 550 | 2 | 2 | -1 | -1 | L5 |
| Nightward | Nightveil | shield | night | — | T3 | 9 | 550 | 2 | 2 | -1 | -1 | L5 |
| Skyward |  | shield | sky | — | T3 | 9 | 550 | 2 | 2 | -1 | -1 | L6 |
| Earthbulwark |  | shield | earth | — | T4 | 12 | 860 | 3 | 3 | -1 | -2 | L6 |
| Ivory Bastion |  | shield | ivory | — | T4 | 12 | 860 | 3 | 3 | -2 | -1 | L6 |
| Lightaegis |  | shield | radiant | — | T4 | 12 | 860 | 3 | 3 | -1 | -2 | L7 |
| Bloodwarden |  | shield | blood | faction_1 | T5 | 15 | 1220 | 3 | 3 | -1 | -1 | L7 |
| Flameguard |  | shield | flame | faction_1 | T5 | 15 | 1220 | 3 | 3 | -1 | -1 | L9 |
| Stormwall |  | shield | storm | faction_2 | T5 | 15 | 1220 | 3 | 3 | -1 | -1 | L8 |
| Tidebreaker |  | shield | tide | faction_2 | T5 | 15 | 1220 | 3 | 3 | -1 | -1 | L9 |
| Verdant Bulwark |  | shield | verdant | — | T5 | 15 | 730 | 2 | 3 | -1 | -1 | L8 |
| Ancientspire |  | weapon | earth | — | T1 | 3 | 180 | 3 | 2 | 1 | 0 | L4 |
| Duskbringer |  | weapon | night | — | T1 | 3 | 180 | 2 | 2 | 0 | 3 | L3 |
| Starfall |  | weapon | star | — | T1 | 3 | 180 | 3 | 2 | 1 | 0 | L4 |
| Verdant Thorn |  | weapon | verdant | — | T1 | 3 | 110 | 2 | 2 | 1 | 0 | L2 |
| Ashenblade |  | weapon | flame | faction_1 | T2 | 6 | 450 | 8 | 0 | 1 | 1 | L5 |
| Frostbite |  | weapon | frost | faction_2 | T2 | 6 | 450 | 4 | 4 | 1 | 1 | L5 |
| Serpentine |  | weapon | verdant | — | T2 | 6 | 270 | 4 | 3 | 1 | 1 | L5 |
| Bloodmoon |  | weapon | blood | faction_1 | T3 | 9 | 810 | 10 | 1 | 2 | 1 | L6 |
| Ebonfire |  | weapon | flame | faction_1 | T3 | 9 | 810 | 10 | 1 | 2 | 1 | L6 |
| Echofrost |  | weapon | frost | faction_2 | T3 | 9 | 810 | 6 | 5 | 2 | 1 | L6 |
| Stormheart |  | weapon | storm | faction_2 | T3 | 9 | 810 | 10 | 1 | 2 | 1 | L6 |
| Vortexsteel |  | weapon | gale | — | T3 | 9 | 810 | 5 | 5 | 5 | 0 | L7 |
| Celestial Edge |  | weapon | star | — | T4 | 12 | 1260 | 7 | 7 | 2 | 2 | L7 |
| Grimtalon |  | weapon | raven | — | T4 | 12 | 1260 | 7 | 7 | 4 | 0 | L8 |
| Quicksilver |  | weapon | gale | — | T4 | 12 | 1260 | 7 | 6 | 6 | 0 | L7 |
| Shadowstrike |  | weapon | shadow | — | T4 | 12 | 1260 | 10 | 3 | 0 | 6 | L8 |
| Azuretide |  | weapon | tide | faction_2 | T5 | 15 | 1800 | 9 | 8 | 3 | 2 | L9 |
| Emberwing |  | weapon | flame | faction_1 | T5 | 15 | 1800 | 10 | 7 | 3 | 2 | L8 |
| Soulrender |  | weapon | soul | — | T5 | 15 | 1800 | 9 | 8 | 3 | 2 | L10 |
| Thunderclaw |  | weapon | thunder | — | T5 | 15 | 1800 | 10 | 7 | 5 | 0 | L9 |

### Items per tier and slot

| tier | min_level | weapon | shield | head | body |
|---|---|---|---|---|---|
| T1 | 3 | 4 (0 locked) | 3 (0 locked) | 3 (0 locked) | 3 (0 locked) |
| T2 | 6 | 3 (2 locked) | 6 (2 locked) | 5 (2 locked) | 5 (2 locked) |
| T3 | 9 | 5 (4 locked) | 3 (0 locked) | 3 (0 locked) | 3 (0 locked) |
| T4 | 12 | 4 (0 locked) | 3 (0 locked) | 5 (2 locked) | 5 (2 locked) |
| T5 | 15 | 4 (2 locked) | 5 (4 locked) | 4 (2 locked) | 4 (2 locked) |

### Faction locks and summed power

| lock | items | per slot | tiers | Σstr | Σdef | Σspd | Σdex | Σcore (str+def) | Σcost |
|---|---|---|---|---|---|---|---|---|---|
| universal | 54 | {"body":14,"head":14,"shield":14,"weapon":12} | 1,1,1,1,1,1,1,1,1,1,1,1,1,2,2,2,2,2,2,2,2,2,2,2,3,3,3,3,3,3,3,3,3,3,4,4,4,4,4,4,4,4,4,4,4,4,4,5,5,5,5,5,5,5 | 158 | 143 | 44 | 20 | 301 | 32330 |
| faction_1 | 13 | {"body":3,"head":3,"shield":3,"weapon":4} | 2,2,2,2,3,3,4,4,5,5,5,5,5 | 62 | 33 | 14 | 6 | 95 | 11540 |
| faction_2 | 13 | {"body":3,"head":3,"shield":3,"weapon":4} | 2,2,2,2,3,3,4,4,5,5,5,5,5 | 53 | 42 | 14 | 6 | 95 | 11540 |

### Gear ceiling by level (best-in-slot by str+def, then spd)

| level | faction_1 BiS str/def/spd/dex | faction_2 BiS str/def/spd/dex | max DEF from 3 armour slots | max DEF incl. weapon |
|---|---|---|---|---|
| 1 | 2/4/1/0 | 2/4/1/0 | 4 | 4 |
| 2 | 4/6/0/1 | 5/6/-1/0 | 6 | 6 |
| 3 | 7/7/-1/-1 | 7/7/-1/-1 | 7 | 9 |
| 4 | 7/7/-1/-1 | 7/7/-1/-1 | 7 | 9 |
| 5 | 7/7/-1/-1 | 7/7/-1/-1 | 7 | 9 |
| 6 | 14/6/1/-2 | 10/10/1/-2 | 8 | 12 |
| 7 | 14/6/1/-2 | 10/10/1/-2 | 8 | 12 |
| 8 | 15/6/2/-3 | 15/6/2/-3 | 9 | 13 |
| 9 | 18/7/5/0 | 14/11/5/0 | 9 | 14 |
| 10 | 18/7/5/0 | 14/11/5/0 | 9 | 14 |
| 11 | 18/7/5/0 | 14/11/5/0 | 9 | 14 |
| 12 | 16/16/7/0 | 16/16/7/0 | 9 | 16 |
| 13 | 16/16/7/0 | 16/16/7/0 | 9 | 16 |
| 14 | 16/16/7/0 | 16/16/7/0 | 9 | 16 |
| 15 | 19/16/10/1 | 19/16/10/1 | 9 | 17 |
| 16 | 19/16/10/1 | 19/16/10/1 | 9 | 17 |

### Occupations

| name | min | max | gold/energy | V1 coins | gold/h at regen cap (12 energy/h) | gold per full shift at min level |
|---|---|---|---|---|---|---|
| Farmhand | 1 | 2 | 1 | 15 | 12 | 10 |
| Village Courier | 1 | 2 | 1 | 10 | 12 | 10 |
| Apprentice Herbalist | 2 | 3 | 2 | 25 | 24 | 22 |
| Fisher's Apprentice | 2 | 3 | 2 | 15 | 24 | 22 |
| Squire | 3 | 4 | 3 | 35 | 36 | 36 |
| Tavern Server | 3 | 4 | 3 | 20 | 36 | 36 |
| Novice Hunter | 4 | 5 | 4 | 45 | 48 | 52 |
| Miner's Assistant | 4 | 5 | 4 | 60 | 48 | 52 |
| Blacksmith's Apprentice | 5 | 6 | 5 | 60 | 60 | 70 |
| Mercenary Recruit | 5 | 6 | 5 | 70 | 60 | 70 |
| Journeyman Mage | 6 | 7 | 6 | 75 | 72 | 90 |
| Appraiser | 6 | 7 | 6 | 80 | 72 | 90 |
| Bardic Performer | 7 | 8 | 7 | 90 | 84 | 112 |
| Zookeeper's Aide | 7 | 8 | 7 | 90 | 84 | 112 |
| Experienced Alchemist | 8 | 9 | 8 | 110 | 96 | 136 |
| Cartographer's Apprentice | 8 | 9 | 8 | 100 | 96 | 136 |
| Master Thief | 9 | 10 | 9 | 130 | 108 | 162 |
| Master Brewer | 9 | 10 | 9 | 110 | 108 | 162 |
| Knight Commander | 10 | 10 | 10 | 150 | 120 | 190 |
| Royal Guard | 10 | 11 | 10 | 120 | 120 | 190 |
| Wizard Scholar | 11 | 12 | 11 | 170 | 132 | 220 |
| Royal Advisor | 12 | 13 | 12 | 190 | 144 | 252 |
| Legendary Artisan | 13 | 14 | 13 | 210 | 156 | 286 |
| Master Healer | 14 | 15 | 14 | 230 | 168 | 322 |
| High Warlord | 15 | none | 15 | 250 | 180 | 360 |

