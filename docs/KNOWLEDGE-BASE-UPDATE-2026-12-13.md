# Knowledge Base update — 2026-12-13

*Last updated 2026-12-13.*

**What this is.** The repository contains no Knowledge Base document (the project doc `Knowledge Base` lives outside it), so this file holds the new and changed knowledge as sections you can paste into that doc. It replaces every statement in the old upload that contradicts it; the "Corrections" section lists the likeliest stale ones. ADR detail is summarised here with a pointer, not copied: the ADR is the record.

**How it was verified.** Every figure below was read this session from the repo tree at commit `790df48` (`git log --oneline -12`; it includes the "heal bots in hospital" change and the ADR-006 updates), the accepted ADRs as they stand in that commit, and one run of `php -dxdebug.mode=off vendor/bin/pest`. Items marked **unverified** could not be checked from this environment.

---

## 1. Project status (2026-12-13)

- **MVP feature-complete**, plus the launch-prep work for a first closed online test: faction display names, invite-code registration gate with an email-verification toggle, the launch catalogue and its art, the opponent level window, 36 passive bots, production-safe seeding. All built locally.
- **Not deployed.** No server exists yet. `docs/DEPLOY.md` is a runbook that has never been executed (a devops pass is editing it in parallel with this sync).
- **Tests:** 321 passed, 3,912 assertions (default suite, in-memory SQLite, ~18 s, run 2026-12-13). `tests/Exploits/` (audit proofs, including `BotLoopTest.php`, whose "flag:" tests fail on purpose) and `tests/Simulation/` (balance, catalogue and bot-curve harnesses) sit outside `phpunit.xml` and are run by path; they were **not** run this session. **Unverified:** the suite on MySQL since the launch-prep changes (last verified on MySQL 8.0.42 on 2026-09-30).
- **CI:** `.github/workflows/ci.yml` exists but has never run on GitHub: it is not on `origin/main`, and local `main` is 18 commits ahead.
- **Deferred, unchanged:** quests, tournaments, clans, live combat, class system, localization/Arabic and MENA theming, monetization, faction switching, the nation-vs-nation event, durability/weight, two-handed weapons, pay-to-heal, energy cost per attack, win-streak multiplier, leaderboards, food items, bots that attack or act.

## 2. ADR register

| ADR | Topic | Status | Date |
|---|---|---|---|
| 001 | Combat, hospital, leveling | Accepted; addenda 2026-09-01 (stat split), 2026-09-04 (minted gold reward), **2026-12-13 (bots and the level window, new)** | 2026-07-24 |
| 002 | Timed Train/Work sessions, the full busy lock | Accepted | 2026-08-30 |
| 003 | Four stats (speed + dexterity), four equipment slots, miss roll | Accepted | 2026-09-01 |
| 004 | Population gate and NPC opponents | **Proposed**, owner has not answered the forks | 2026-09-30 |
| 005 | Farming and reward controls | **Proposed**, owner has not answered the forks | 2026-09-30 |
| 006 | Passive bot opponents for the launch test | **Accepted** (decisions 2026-12-12; open item 1 resolved 2026-12-12, open item 2 resolved 2026-12-13) | 2026-12-12 |
| 007 | Launch catalogue: 80 V1 items, 25 V1 occupations | **Accepted** (all forks A) | 2026-12-12 |

ADR-006 and ADR-007 took their numbers because the launch-prep plan's "ADR-004 (bots)" and "ADR-005 (catalogue)" collided with the existing Proposed ADR-004/005. Wherever the plan says ADR-004 (bots) read ADR-006; ADR-005 (catalogue) read ADR-007.

## 3. ADR-004 (Proposed): population floor and opponent pool

Part A is a **population gate**: Battle stays closed until G other characters exist (recommended G = 10, config `game.battle_min_population`), with a muster notice and `find()` refusing server-side. Part B is a **persisted NPC ladder** (`is_npc`, a fixed ladder of levels and stats, never earning), designed but built only on a trigger. **Not built.** ADR-006 realises the NPC idea for the launch test as `is_bot`, under a different column name, and does not adopt Part A or ADR-004's trigger. Open forks, one line each:

1. NPCs, a gate, or both? (recommended: gate for the playtest, NPCs later and only once ADR-005's per-victim cap is accepted)
2. Persisted `characters` rows or virtual opponents? (recommended: persisted with a flag)
3. Scaled to whom? (recommended: a fixed ladder, not scaled to the attacker)
4. Do NPCs mint, and do they earn when they win? (recommended: normal formula for the player, NPCs never earn)
5. Hospital stay server-wide or per attacker? (recommended: server-wide, plus ADR-005's release protection)
6. Gate threshold and what Battle shows below it? (recommended: G = 10, muster notice, disabled Seek)
7. Seedable reveal? (recommended: no new randomness)
8. Effect on the minted economy, busy and hospital rules, search state? (recommended: none for Part A; Part B changes nothing in the rules)

Open to the database-expert: DB-1 NPC identity (users row or nullable `user_id`), DB-2 `is_npc` type and index, DB-3 stable upsert key, DB-4 NPC faction. Open to the owner: how many testers the playtest will have.

## 4. ADR-005 (Proposed): farming and reward controls

Closes the exploit audit's F-01 (alt-ring farming of the minted win reward, High) and F-04 (repeat-victim grief, Medium). **Not built.** Open forks, one line each:

1. Per-victim cap: at most R = 6 paid wins per (attacker, defender) per 24 h, counted from `combat_logs`; a composite index is the only schema change.
2. Protect newcomers with release protection: unhittable for P minutes after leaving hospital (P is the owner's to choose, no new column).
3. Daily reward cap or energy cost per attack? (recommended: neither for now)
4. Pay only the attacker, so a defender that wins is no longer paid; losing costing something stays deferred.
5. `FARM_GAP` 5 to 2 (tunable-only).
6. Re-roll pricing: no change.
7. Win-streak multiplier: constraints on a future ADR, not a design.
8. Account controls (alt prevention) stay out of scope; the invite gate bounds the number of accounts for the playtest.
9. Interactions with ADR-004's NPCs: the cap keys on the defender id and so would cover persisted NPCs.

## 5. ADR-006 (Accepted): passive bot opponents

Decisions, as built (detail and the full stat table are in the ADR and in `database/seeders/data/bots.php`):

- **Representation.** A bot is a normal `characters` row flagged `is_bot` (boolean, default false, not mass-assignable) plus its own `users` row that cannot log in: random 64-character password, stored hashed, email on the reserved `.invalid` TLD. No new tables. Combat, the opponent search, `combat_logs` and regen work on them unchanged.
- **Behaviour.** Passive: bots never attack, work, train or buy; they are targets only. Their `opponent_id` / `opponent_rerolls` stay null / 0.
- **Roster.** 36 bots, 3 per level for levels 1 to 12, factions alternating (18 each), faction-themed invented names (Cinder Dominion: brass, ash, sun; Tidebound Reach: salt, iron, sea). A "Mercenary" tag shows on their opponent card.
- **Stat table: the "evasive" line, confirmed by the owner.** Raw stats only (bots hold no items): strength = round(35 + 1.45(L-1)), defense 0, speed = round(6 + 0.36(L-1)), dexterity 150 (the 75% dodge cap), max HP solved per level (6 HP at L1 to 41 HP at L12). It is the only line found that meets both approved targets (a reference player beats a same-level bot 60-65% of the time and a bot one level lower about 75%). Glass cannons: three of four player swings are dodged and every fight is a knockout. Source: `docs/balance/bot-curve-2026-12-13.md`.
- **They never earn.** `CombatService::persistOutcome()` skips the gold reward and the XP award when the winner is a bot; the loser is still hospitalized and both rows are saved. A human defender that wins is still paid. This guard is narrower than ADR-005 fork 4 and adopts none of its forks.
- **Restoration.** `game:restore-bots`, every 5 minutes, one set-based UPDATE that sets `health = max_health` for every hurt bot **including while hospitalized** (owner decision 2026-12-13, recorded as an amendment in ADR-006 §6; the UPDATE is `is_bot = true AND health < max_health`, nothing time-based). It exists because the 30-minute stay is a multiple of the 5-minute cadence, so a beaten bot used to be released at about 60 HP and re-hit before the next run. `hospitalized_until` is never touched, so a hospitalized bot still cannot be revealed or attacked; it leaves hospital at full HP. The 30-minute stay is unchanged. A bot that wins as a defender keeps its chip damage for up to 5 minutes.
- **Exclusions.** Bots are left out of the landing-page player and character counts and out of the Home faction headcount; the battle count includes every fight. Bot rows are never deleted (`combat_logs` cascades on delete).
- **Level window (open item 1, owner-approved 2026-12-12).** See §9.
- **Bot farm (open item 2, accepted 2026-12-13 for the invite-only closed test only, re-confirmed by the owner the same day with the exploit audit's findings in hand).** Players who beat bots are paid in full and fights cost nothing, so bots are a mint source with no per-player bound. Ceiling: at most 72 bot wins an hour server-wide (36 bots x 2 wins an hour, bound by hospital time), and one strong player can take all of it. The audit (finding B-01) found that the ±2 window does not stop this: the window radius counts only bots that are out of hospital, so every bot a farmer hospitalizes drops out of the count and the window widens to the whole roster; a player who always wins took all 36 bots in the first hour and, by re-hitting each at release, can keep the whole pool in hospital so other players find no bot (about 2,230 gold and 4,900 XP an hour over 6 hours; the audit's rates predate the final stat table, the structure does not). No mitigation is adopted; no ADR-005 fork is accepted. **Revisit before registration opens beyond invited testers** (open item 2, ADR-005 forks 1 and 5, or ADR-004 Part A); until then watch the repeat-pair SQL for one attacker at about 72 fights an hour. Measured numbers: ADR-006 §Exploit audit, `tests/Exploits/BotLoopTest.php`, `docs/balance/bot-curve-2026-12-13.md`.
- **Revisit post-launch (not built):** keep a handful of low-level bots, make `find()` prefer humans, retire bots by making them unrevealable rather than deleting.

## 6. ADR-007 (Accepted): the launch catalogue

Seed data plus seeder behaviour; no service math, no schema change. See §7 and §8 for the content. Decisions: the 11 existing items stay frozen as the starter tier T0; the 80 V1 items become tiers T1 to T5 by formula (V1's per-item stats were random noise and are not used); `min_level` = 3 per tier; faction locks from the V1 themes; 7 rows renamed (6 V1 names appeared on more than one slot) so all 91 names are unique; the 25 V1 jobs replace the four placeholder jobs; items are never deleted (a deletion cascades through `character_items`). All 11 forks took option A (the recommendation); fork 6 was taken literally, so the L1-2 jobs pay 1 gold per energy (changing them to 2 is a two-number edit and a re-run of the time-to-afford sim).

## 7. Factions

`faction_1` = **Cinder Dominion** ("Brass, ash, and the long patience of the desert."), `faction_2` = **Tidebound Reach** ("Iron, salt, and the weight of the sea."). Decided 2026-12-12. Display copy (name, tagline, blurb) lives only in `config/factions.php`; the DB keys never change. Both are invented lands; art direction avoids crescent-versus-cross imagery. A faction grants **no stat bonus**, only access to its own wares. The faction pick is still required, permanent, and made at character creation. The old "display names not decided / placeholders" text is obsolete.

## 8. The catalogue and the art

- **91 items** = 11 frozen starters (T0, min levels 1 to 8, no art) + 80 items in tiers T1 to T5 at `min_level` **3 / 6 / 9 / 12 / 15**. By lock: **63 universal, 14 `faction_1`, 14 `faction_2`** (each faction's 14 = 13 catalogue items + its starter weapon, Ashen Scimitar and Tidebound Axe). The 80 alone split 54 universal / 13 / 13.
- **Slots:** weapon, shield, head, body. Faction sets are matched in power (same slots, tier multiset, total core stats and cost; simulated parity 50.0% at L6 to L15); the faction flavour lives only in the strength-versus-defence split.
- **Budgets (ADR-003 §5):** weapon deltas 0 to 10; head and body 0 to 3 (armour capped at 2 per delta below level 8); shield defence/strength 0 to 3 with a speed and a dexterity penalty of -3 to -1 each. Two frozen starters sit outside the literal head/body range (Grave Warden Helm, Plate Armor); the guard tests exempt the starter tier.
- **Price formula:** `cost = round_to_10( 4 × max_energy(L) × gold_per_energy(L) × slot_factor × theme_factor )` with `L` = the tier level, `max_energy(L) = 9 + L`, `gold_per_energy(L) = L`, slot factors weapon 1.25 / body 1.00 / shield 0.85 / head 0.75, theme factor 1.0 (verdant 0.6). So any item costs about 3 to 5 full shifts at its tier level. Examples: a T1 weapon 180 gold, a T3 body 650, a T5 weapon 1,800.
- **Tunables live in the generator**, `tests/Simulation/LaunchCatalogue.php`; `database/seeders/data/items.php` is a hand copy of its output and a test fails if they drift. Never rename or remove an item row.
- **Art:** 76 optimised files in `public/images/items/{weapon,shield,head,body}/` (512 x 512 transparent WebP, lowercase hyphenated slugs, about 3 MB in total), built once by `scripts/build-item-art` from the V1 sources (originals are not in the repo). `items.image` holds a path relative to `public/`; `Item::imageUrl()` returns the URL only when the file exists, otherwise the Market shows the slot's fallback icon. **Fallback icon (no art): the 11 starters and 4 weapons** (Ashenblade, Thunderclaw, Emberwing, Serpentine; the last two had byte-identical cutouts). Convention and regeneration: `docs/ITEM-IMAGES.md`.
- **Market:** one tab per slot (default Weapon), the shop shows universal wares plus the viewer's own faction's, with a "<faction> only" tag on locked items; the item id is re-checked server-side on buy.

## 9. Opponent search and the level window

`OpponentService::find()` reveals one mark at a time, uniformly at random among eligible characters (not the seeker, not the mark being rejected, not hospitalized) **within `LEVEL_WINDOW` = 2 levels** of the seeker. If fewer than `MIN_ELIGIBLE_MARKS` = 5 eligible marks are in reach, the window widens one level at a time until 5 are in reach or the whole pool is covered; "There is no one else to face." only when nobody at all is eligible. The first reveal is free; re-rolls cost `REROLL_BASE` (10) × 2^n (10, 20, 40...) and the counter resets when a fight commits; `current()` and the pricing are unchanged. This is a rule change for every character, not only against bots (ADR-006 open item 1, owner-approved 2026-12-12, built as phase 4a). Both constants are owner tunables; the bot-curve simulation recommends keeping 2 and 5 with the evasive table. Known edge: at level 1 the window opens upward only (own level to +2).

## 10. Occupations

25 V1 jobs replace the four placeholders (Grave Digger, Cursed Courier, Bone Merchant, Soul Broker, deleted by name on every seed; a running shift on one still pays from its snapshotted rate). `gold_per_energy` = the job's `min_level`, so every level has exactly one best rate (1 at L1 up to 15 at L15). The ladder runs in level pairs: Farmhand and Village Courier (L1-2, 1 gold per energy), Apprentice Herbalist and Fisher's Apprentice (L2-3, 2), Squire and Tavern Server (L3-4, 3), and so on to Master Healer (L14-15, 14) and **High Warlord (L15, 15, `max_level` NULL, no upper cap)**. Work still spends the whole energy bar per shift, lasts 5 min + 60 s per level above 1, and pays energy × `gold_per_energy` plus 1 XP per energy. Time to afford one item at its tier level is 2 to 5 shifts (median 4) from L3; at L1-2 the frozen starter prices cost 8 to 9 shifts for the dearest.

## 11. Registration and environment keys (names and meanings, no values)

| Key | Meaning |
|---|---|
| `REGISTRATION_INVITE_CODE` | Non-empty: the register form requires this code (constant-time compare; `POST /register` throttled 6 a minute). Empty: open registration, no field |
| `REQUIRE_VERIFIED_EMAIL` | Default off. On: game routes and Livewire's update endpoint demand a verified email and registration sends the mail (`User` implements `MustVerifyEmail`, enforced per request from config). Off: no verification and no mail. Password reset needs mail either way |
| `MAIL_*` | Mailer settings; placeholders only in `.env.example`; mail is dropped for the first closed test |
| `GAME_FACTION_HEADCOUNT` | Default on. Whether Home shows the human head-count of the viewer's faction |
| `GAME_LANDING_STATS` | Default on. Whether the landing page shows player, character and battle counts |

Operations (setting these on a server, the cron line, backups, the post-deploy smoke checklist) belong to `docs/DEPLOY.md`.

## 12. Scheduled jobs and seeding

- **Two scheduled jobs**, both `everyFiveMinutes()` behind the same one-line cron `schedule:run`: `game:regen-tick` (+1 energy and +10 HP for every character below max, hospitalized included) and `game:restore-bots` (`withoutOverlapping(10)`, so a killed run releases its lock after 10 minutes instead of 24 hours). CLAUDE.md's rule that regen runs on the scheduler is unchanged; `game:restore-bots` is the owner-approved exception named in ADR-006 §6.
- **Seeding contract.** `php artisan db:seed --force` runs `OccupationSeeder`, `ItemSeeder`, `BotSeeder` and is **production-safe and idempotent**: it never changes a player row (users, characters, character_items, combat_logs), and a repeat run changes nothing, timestamps included. Items and occupations are `updateOrCreate` keyed on name; the four retired occupations are deleted by name; item rows are never deleted. `BotSeeder` is create-only, keyed on the bot's `.invalid` email, never rewrites an existing bot (its stats, password and timestamps stay), and never deletes. The `test@example.com` dev login is created only when `APP_ENV=local`. Pinned by `tests/Feature/ProductionSeedingTest.php`. Retuning or retiring a live bot is a deliberate act, never a seed side effect.

## 13. Data model changes since the last upload

- `characters.is_bot` (boolean, default false, no index, not in `$fillable`).
- Seeded content: 91 items, 25 occupations, 36 bot users and characters. The `items.image` column now holds a path relative to `public/`.
- Everything else (the four stat columns, `faction` with DB default `faction_1`, the six `activity_*` columns, `opponent_id`, `opponent_rerolls`, `items.slot`, `items.faction`, `items.description`) is as in the earlier model. There is still no `is_npc`.
- Tunables checked against their ADR tables on 2026-12-13, no divergence: `MAX_ROUNDS` 10, `DODGE_CAP` 75, `MISS_CAP` 40, `MISS_DIVISOR` 4, `MIN_DAMAGE` 1, gold reward 20 + 5 per loser level, `HOSPITAL_MINUTES` 30, XP 50 + 10 per loser level, `FARM_GAP` 5, HP +10 and energy +1 per level, `XP_PER_ENERGY` 1, Train 300 s + 30 s per level, Work 300 s + 60 s per level, `LEVEL_WINDOW` 2, `MIN_ELIGIBLE_MARKS` 5, and the bot stat table in `bots.php` against ADR-006 §Tunables.

## 14. Open decisions and flagged findings

- **ADR-004 and ADR-005 forks** (§3, §4): unanswered; nothing built. Do not describe them as accepted.
- **Bot farm before registration opens:** accepted for the invite-only test only, re-confirmed 2026-12-13 (ADR-006 open item 2 and finding B-01). Revisit before registration opens beyond invited testers.
- **Bot-loop audit findings (ADR-006 §Exploit audit, 2026-12-13).** B-01 (the ±2 window does not bound one strong player; the farm above) and B-04 (registration accepts `*@bots.invalid`; a squatted roster email makes `BotSeeder` skip that bot, unlikely under the invite gate and seed-before-registration order) are **flagged, not fixed**: they are the two "flag:" tests in `tests/Exploits/BotLoopTest.php` that fail on purpose, and they are decisions for the owner, not defects the agents may fix. B-02 (bots released at about 60 HP) is fixed by the heal-in-hospital amendment, and B-03 (the 1440-minute overlap lock) by `withoutOverlapping(10)`; both are passing regression tests.
- **ADR-006 housekeeping for the owner:** Action Items 12 (the ADR-001 addendum) and 13 (docs) are still unticked in ADR-006. Item 12 is now done (ADR-001 addendum 2026-12-13) and item 13 is done except `docs/DEPLOY.md` (a devops pass owns it); the owner ticks them. Item 12's wording ("healed ... while out of hospital") predates the §6 amendment; the ADR-001 addendum states the amended rule (healed including while hospitalized).
- **Newcomer at level 1:** a fresh character with no gear wins about 30% against the L1 evasive bot (flagged below the ~40% line); buying the Rusty Dagger lifts it to about 70%.
- **Known economy gaps (unchanged, deliberate):** no recurring gold sink; Train beats gear per gold by 2 to 5 times; gold is minted, not conserved.
- **Open from the hardening pass:** `qa-team` agent overlaps `qa-engineer`; `composer.json` allows PHP `^8.2` while Pest 4 needs 8.3; the "draft formula, NOT yet finalized" and "decided this session" headings in CLAUDE.md are stale wording (the content below them is correct).

## 15. Corrections to what an older upload may still say

- "Pre-development" / "combat formula not designed": obsolete since ADR-001 to 003 shipped; the combat spec is ADR-001 as amended by ADR-003.
- "Faction display names are not decided / placeholders": replaced by §7.
- "4 occupations, 11 items", "Grave Digger pays 2 gold per energy": replaced by §8 and §10; the starting jobs are Farmhand and Village Courier at 1.
- "The scheduler is for regen only": there are now two jobs (§12).
- "No NPCs / `is_npc`": bots exist as `is_bot` (§5); `is_npc` still does not.
- "A level-1 player can be shown any opponent": the ±2 window applies (§9).
- Test count 230 / 1,968: now 321 / 3,912.

---

## WHAT IS NEW SINCE THE LAST UPLOAD

Re-upload the whole Knowledge Base with these additions or replacements:

1. **Status:** launch-prep built, nothing deployed, 321 tests / 3,912 assertions, CI never run on GitHub (§1).
2. **ADR register:** ADR-006 (Accepted) and ADR-007 (Accepted) added; ADR-001 gained a 2026-12-13 addendum; ADR-004 and ADR-005 summarised as Proposed with their open forks (§2 to §6).
3. **Factions:** Cinder Dominion and Tidebound Reach are decided; display text lives in `config/factions.php` (§7).
4. **Catalogue:** 91 items in tiers T0 to T5, 14 / 14 / 63 by faction lock, the price formula, the 76 optimised images and the 15 items on fallback icons, Market slot tabs (§8).
5. **Occupations:** the 25-job ladder replaces the four placeholders; the starting jobs pay 1 (§10).
6. **Opponent level window:** ±2 levels, widening below 5 eligible marks (§9).
7. **Bots:** 36 passive Mercenary bots, the bot-winner reward guard, the evasive stat table (confirmed), the farm accepted and re-confirmed for the invite-only closed test only (§5).
8. **Scheduler:** the second job `game:restore-bots`, which now heals hospitalized bots too (§12).
9. **Registration and env keys:** invite code, verification toggle, the keys and what they mean (§11).
10. **Seeding contract:** production-safe, idempotent `db:seed --force` (§12).
11. **Data model:** `characters.is_bot`; still no `is_npc` (§13).
12. **Open decisions and flags:** the bot-loop audit findings B-01 and B-04 (failing-by-design flags), the bot farm revisit before registration opens beyond invited testers, ADR-006 Action Items 12 and 13 to tick (§14).
