## 1b Train-heavy (deterministic: Train and Work draw no RNG)

Literal policy: train every 5-energy chunk (rotating STR/DEF/SPD/DEX); work only when the bar is full, i.e. energy Train cannot absorb.

Fresh level-1 character, 720 h (30 d) always-on: level 1, lifetime XP 10 (all from Work: 10 energy worked), stat points 1727 (57.6/day), trains 1727, capped ticks 0 · wall 10s

Steady state by level (character raised to L through the real XP seam, 24 h warm-up, then 7 days measured):

| level | Train session, min | stat points/day (sim) | closed form min(57.6, 86400/dur) | energy worked/day | capped ticks/day | level after |
|---|---|---|---|---|---|---|
| L1 | 5.0 | 57.6 | 57.6 | 0.0 | 0.0 | L1 |
| L10 | 9.5 | 57.6 | 57.6 | 0.0 | 0.0 | L10 |
| L20 | 14.5 | 57.6 | 57.6 | 0.0 | 0.0 | L20 |
| L30 | 19.5 | 57.6 | 57.6 | 0.0 | 0.0 | L30 |
| L41 | 25.0 | 57.6 | 57.6 | 0.0 | 0.0 | L41 |
| L42 | 25.5 | 56.3 | 56.5 | 7.3 | 0.0 | L42 |
| L43 | 26.0 | 54.9 | 55.4 | 14.9 | 0.0 | L43 |
| L45 | 27.0 | 52.6 | 53.3 | 23.1 | 0.0 | L45 |
| L50 | 29.5 | 47.0 | 48.8 | 59.0 | 0.0 | L50 |


| run | L5 | L10 | L20 | L30 | L42 | L50 |
|---|---|---|---|---|---|---|
| train share 0.5, always-on | 163 h (6.8 d) | 741 h (30.9 d) | 3,141 h (130.9 d) | 7,201 h (300.0 d) | 14,264 h (594.3 d) | 20,302 h (845.9 d) |

stat points held at L5/L10/L20/L30/L42/L50: 200/900/3800/8700/17220/24500 · train share of spent energy: 50.0% · shifts 17783, trains 24501 · work gold 1408611, combat gold 0 · level-up refill 1443 energy · capped ticks 9 · 20302 simulated h · wall 276s

Bands (train share 0.5, always-on):

| band | hours | train share | stat points | points/day |
|---|---|---|---|---|
| L1→L5 | 163 | 50.0% | 200 | 29.4 |
| L5→L10 | 578 | 50.0% | 700 | 29.1 |
| L10→L20 | 2400 | 50.0% | 2900 | 29.0 |
| L20→L30 | 4060 | 50.0% | 4900 | 29.0 |
| L30→L42 | 7063 | 50.0% | 8520 | 28.9 |
| L42→L50 | 6038 | 50.0% | 7280 | 28.9 |

| run | L5 | L10 | L20 | L30 | L42 | L50 |
|---|---|---|---|---|---|---|
| train share 0.5, 16 h/day (08-24) | 237 h (9.9 d) | 1,045 h (43.5 d) | 4,294 h (178.9 d) | 9,547 h (397.8 d) | 18,345 h (764.4 d) | 25,641 h (1,068.4 d) |

stat points held at L5/L10/L20/L30/L42/L50: 200/900/3800/8700/17219/24497 · train share of spent energy: 50.0% · shifts 12946, trains 24498 · work gold 1408883, combat gold 0 · level-up refill 1439 energy · capped ticks 64056 · 25641 simulated h · wall 309s

Bands (train share 0.5, 16 h/day (08-24)):

| band | hours | train share | stat points | points/day |
|---|---|---|---|---|
| L1→L5 | 237 | 50.0% | 200 | 20.3 |
| L5→L10 | 808 | 50.0% | 700 | 20.8 |
| L10→L20 | 3249 | 50.0% | 2900 | 21.4 |
| L20→L30 | 5253 | 50.0% | 4900 | 22.4 |
| L30→L42 | 8798 | 50.0% | 8519 | 23.2 |
| L42→L50 | 7296 | 50.0% | 7278 | 23.9 |

| run | L5 | L10 | L20 | L30 | L42 | L50 |
|---|---|---|---|---|---|---|
| train share 0.75, always-on (stopped at L30) | 329 h (13.7 d) | 1,490 h (62.1 d) | 6,306 h (262.8 d) | 14,451 h (602.1 d) | not reached | not reached |

stat points held at L5/L10/L20/L30/L42/L50: 598/2698/11398/26100/—/— · train share of spent energy: 75.0% · shifts 8632, trains 26101 · work gold 460533, combat gold 0 · level-up refill 626 energy · capped ticks 0 · 14451 simulated h · wall 230s

Bands (train share 0.75, always-on (stopped at L30)):

| band | hours | train share | stat points | points/day |
|---|---|---|---|---|
| L1→L5 | 329 | 74.9% | 598 | 43.6 |
| L5→L10 | 1161 | 75.0% | 2100 | 43.4 |
| L10→L20 | 4816 | 75.0% | 8700 | 43.4 |
| L20→L30 | 8144 | 75.0% | 14702 | 43.3 |

