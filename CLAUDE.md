# Cursed Battle — Project Memory (V2)

Read this fully before doing anything. It encodes decisions already made — don't relitigate them, don't propose stack/framework changes.

## What this is
Text-based, browser-first persistent multiplayer RPG (PBBG). Solo passion/portfolio project, non-revenue. Genre reference: OpenDominion, Torn — attack resolves against stored stats, not live twitch combat.

## Stack (locked)
Laravel 12 + Livewire 3 + Alpine.js + MySQL, Hetzner VPS. Do not suggest switching frameworks/languages — already evaluated. Only revisit if live simultaneous combat becomes the primary mode and Reverb proves insufficient (not applicable now).

## Architecture principle (non-negotiable)
All game logic — combat resolution, economy math, training math — lives in plain PHP service classes under `app/Services/`, fully decoupled from Livewire components. Livewire components call services and render results; they never contain calculation logic. This is so the "brain" survives a future client swap (Livewire text UI → visual/mobile) without a rewrite.

## MVP scope — build only this
Auth, character, work, train, market/equip, instant-resolve battle, hospital cooldown, leveling, faction selection.

**Faction selection** (added to MVP scope 2026-08-30, built — not a deferred item): a required, permanent two-way faction pick at character creation, and a market that only sells a character universal wares plus its own faction's. That is the whole slice.

**Do not build, even if it seems natural to add:** quests, tournaments, clans, live/real-time combat, a class system, Arabic/MENA theming or localization, any monetization, faction switching, or the nation-vs-nation scheduled battle event (that is the intended phase 2 of factions, deliberately not started). These are deliberately deferred — if a task seems to need one of these, flag it instead of building it.

Faction **display names are decided** (2026-12-12): `faction_1` = **Cinder Dominion**, `faction_2` = **Tidebound Reach**, held only in `config/factions.php` (name, tagline, blurb). The DB keys stay deliberately generic (`faction_1`, `faction_2`, in `Character::FACTIONS`) and never change, so naming can change again without touching schema or queries. Both are invented lands, not a real dynasty or caliphate; a faction grants no stat bonus, only access to its own wares.

## Data model (decided this session — add to knowledge doc if not already there)

- `users` — standard Laravel auth fields
- `characters` (1:1 `users`, its own table — NOT merged into `users`): faction (not null, picked once at creation, immutable for MVP), level, xp, gold, health, max_health, energy, max_energy, strength, defense, speed, dexterity, hospitalized_until (nullable timestamp), the six nullable `activity_*` columns that hold a running Train/Work session ([ADR-002](.claude/adr/ADR-002-timed-sessions.md): `activity_type`, `activity_stat`, `activity_occupation_id`, `activity_energy_spent`, `activity_gold_rate`, `activity_completes_at` — resolved lazily by `ActivityService`, and while one runs the character is busy: it cannot attack, trade or start another, but can still be attacked), opponent_id (nullable self-FK — the one revealed battle mark) + opponent_rerolls (unsigned int, default 0). The last two are the opponent search: server-side so a refresh or logout can't buy a free re-roll. `OpponentService` owns them; `CombatService::resolve()` zeroes them when a fight is committed. `OpponentService::find()` reveals only marks within ±2 levels of the seeker (`LEVEL_WINDOW`), widening one level at a time below 5 eligible marks (`MIN_ELIGIBLE_MARKS`) — ADR-006 open item 1. `is_bot` (boolean, default false, not mass-assignable — [ADR-006](.claude/adr/ADR-006-bot-opponents.md)) flags the 36 passive bot opponents (3 per level, L1–12): each is a normal `characters` row plus its own `users` row that cannot log in (random hashed password, email on the reserved `.invalid` TLD). Bots never act and never earn, `BotSeeder` is create-only keyed on the bot's email, and bot rows are never deleted (`combat_logs` cascades on delete). `is_bot` is not an ADR-004/005 column; there is still no `is_npc`.
- `occupations` (this doc originally said `jobs`; renamed because Laravel's queue owns a `jobs` table and QUEUE/SESSION/CACHE run on the DB driver — the name collided): name, description, min_level, max_level, gold_per_energy, timestamps. Seeded with the 25 V1 jobs ([ADR-007](.claude/adr/ADR-007-launch-catalogue.md)): `gold_per_energy` = the job's `min_level`, High Warlord's `max_level` is NULL (no level cap); the four original placeholder jobs (Grave Digger, Cursed Courier, Bone Merchant, Soul Broker) are retired.
- `items`: name, slot (`weapon`/`shield`/`head`/`body` — replaced the old `type` in [ADR-003](.claude/adr/ADR-003-battle-stats-and-equipment-slots.md); `body` is a full worn suit, `shield` is carried and is the one slot with a built-in mobility penalty), description (nullable, pure flavour text — no mechanical effect), faction (nullable — NULL is universal, sold to everyone), strength_delta, defense_delta, speed_delta, dexterity_delta, min_level, cost, image. One equipped item per slot; `MarketService::equip()` is keyed on `slot`. Market listing filters to `faction IS NULL OR faction = character.faction`, and `MarketService::buy()` re-checks it (the item id is client input). `image` is a path relative to `public/` (`Item::imageUrl()`; NULL shows the slot's fallback icon). Seeded with the launch catalogue (ADR-007): 91 items = the 11 frozen starters (T0) + 80 items in tiers T1–T5 at `min_level` 3/6/9/12/15; 14 are `faction_1`-locked, 14 `faction_2`-locked, 63 universal (each side's 14 = 13 catalogue items + its starter weapon). **Item rows are never deleted** — `character_items.item_id` cascades, so a delete erases the item from every inventory; retire by making it unsellable.
- `character_items`: character_id, item_id, equipped (bool)
- `combat_logs`: attacker_id, defender_id, attacker_level, defender_level, attacker_stats (json snapshot), defender_stats (json snapshot), events (json round-by-round), winner_id, gold_change, xp_change, created_at

Stats are **fixed columns** (strength/defense/speed/dexterity — four since [ADR-003](.claude/adr/ADR-003-battle-stats-and-equipment-slots.md) split the old single `agility` into speed for hit chance/turn order and dexterity for dodge), not a skills-pivot table. An earlier prototype used a `skills` + `user_skills` + `weapon_skills` pivot model — deliberately not carried forward for MVP; four stats don't justify the join overhead. Revisit only if a class system or a larger stat pool gets added post-MVP.

**Still deferred, discussed and deliberately not built:** durability, weight and any repair/decay mechanic; two-handed weapons that would preclude a shield (needs a `two_handed` flag plus equip validation — ADR-003 §8); cosmetic weapon subcategories (`slot` is mechanical, not decorative).

## Combat — draft formula, NOT yet finalized

> **SUPERSEDED by [ADR-001](.claude/adr/ADR-001-combat-hospital-leveling.md) (Accepted 2026-07-24), and its stat model in turn by [ADR-003](.claude/adr/ADR-003-battle-stats-and-equipment-slots.md) (Accepted 2026-09-01).** Phases 6–8 shipped against ADR-001; ADR-003 then split `agility` into `speed` (hit chance + turn order) and `dexterity` (dodge) and added a miss roll ahead of the dodge roll. Together they are the authoritative combat/hospital/leveling spec. The draft below is kept for history only.

Carried forward from an earlier prototype and adjusted. **Run `/architecture` to formalize this into an ADR before implementing Phase 6** — treat it as a draft, not a locked spec.

```
damage = attacker.strength - defender.defense, then apply ± rand(0, attacker.level) variance
dodge_chance = min(defender.agility / 2, 75)   // HARD CAP at 75% — prototype had no cap, that was a bug
turn order = higher agility goes first (or a dedicated speed stat — decide in the ADR)
max 10 rounds, then resolve by remaining health if no KO
```

MVP is instant-resolve: this must be a single synchronous, bounded loop inside one service call — never a `while(true)` with real-time timers.

**Gold from combat is minted, not stolen** (ADR-001 addendum, 2026-09-04): a winning attacker gets `GOLD_REWARD_BASE` + loser.level × `GOLD_REWARD_PER_LEVEL`, halved by the same `FARM_GAP` gate as XP, and the loser's gold is never touched. A win-streak multiplier is deferred (needs a persisted `win_streak` and a balance decision).

**Farming controls** ([ADR-005](.claude/adr/ADR-005-farming-and-reward-controls.md), Accepted 2026-12-25): only the attacker is paid; at most 6 paid wins per (attacker, defender) in a trailing 24 h (`REPEAT_PAID_WINS`, counted from `combat_logs` rows with `xp_change > 0`); 10 minutes of protection after leaving hospital (`Character::isProtected()`) for humans, **bots exempt** (owner decision); `FARM_GAP` 2. No daily reward cap.

`CombatService::resolve(Character $attacker, Character $defender): CombatResult` is the only entry point. The defender is not client input — the Battle component reads it from `characters.opponent_id` (see `OpponentService`), replacing the old list-of-all-opponents view. It must check `hospitalized_until` on both characters before running anything else and reject the attack if either is still hospitalized.

## Regen
Energy/health regen ticks run via Laravel's scheduler (cron), not client-side timers, not lazy per-request timestamp math. This is locked — a lazy-timestamp alternative was considered and explicitly set aside in favor of a visible, global tick feel matching the genre reference games. The one owner-approved second scheduled job is `game:restore-bots` ([ADR-006](.claude/adr/ADR-006-bot-opponents.md) §6): every 5 minutes it sets every hurt bot (`characters.is_bot`) back to full HP, hospitalized or not. It is HP restoration for bots only and does not change this rule for human regen.

## Content ported from the old prototype
Old repo: github.com/MouhamadHamadani/Cursed-Battle (unreachable/private as of this writing — confirm access before assuming any of this is directly available in this codebase).
- Job tiers (names, descriptions, level gates) — reusable, but rework the payout mechanic from `min_hours/max_hours` (idle-timer job) to `gold_per_energy` (energy-spend job) to match the Work design above.
- `battle_histories` schema shape (stats-snapshot + events JSON + a `read` flag) — informed the `combat_logs` design above.
- If a `cursed battle weapons.xlsx` still exists from the old prototype, it's a fast path to seed `items` — ask before assuming it's available.
- Do NOT port: the live `while(true)`-with-real-time-timers battle loop, combat logic embedded directly in a Livewire component, Jetstream `current_team_id`/teams leftovers, the old `MainController` monolith.

## Agents
Specialist agents live in `.claude/agents/` (roster and escalation paths: `.claude/agents/README.md`). Any change to game rules, tunables, or schema shape goes through an ADR (Proposed, then owner-accepted) before implementation. Tunables belong to the owner: agents recommend values, they do not change constants.

**Proposed ADRs awaiting the owner (as of 2026-12-25):** [ADR-004](.claude/adr/ADR-004-population-and-opponent-pool.md) (population gate, NPC opponents) is **Proposed**; the owner has not answered its forks. Do not implement it, the population gate or NPC opponents, until the owner marks it Accepted. The data model above deliberately has no `is_npc` or any other column from it; `is_bot` (ADR-006, below) is not one of its columns. [ADR-005](.claude/adr/ADR-005-farming-and-reward-controls.md) is Accepted and built (see Combat above).

**Accepted since (2026-12-12):** [ADR-006](.claude/adr/ADR-006-bot-opponents.md) (passive bot opponents, built) realises the NPC idea for the closed test as `characters.is_bot`. It was built before ADR-005 and adopted none of its forks; ADR-005 now applies to bots too (only the attacker is paid, the per-victim cap), except release protection. ADR-004's population gate is not built. The bot-farm exposure was accepted for the invite-only closed test only (re-confirmed by the owner 2026-12-13) and must be revisited before registration opens beyond invited testers. [ADR-007](.claude/adr/ADR-007-launch-catalogue.md) (the launch catalogue and the 25 occupations, built) is seed data only.

## Build order
0. Bootstrap — Laravel 12 + Livewire 3 install, `app/Services` structure, placeholder theme
1. Auth + `characters` table
2. Energy/health regen (scheduler)
3. Work
4. Train
5. Market/Equip
6. Combat (`CombatService`) + `combat_logs` — formalize the formula via ADR first
7. Hospital cooldown
8. Leveling
9. Tests (Pest, service-layer focused) + docs + deploy prep

## Plugins to use while building this
- `/make-plan` before starting each phase group (0–2, 3–5, 6–8, 9) — include a **Documentation Discovery** pass against the actual installed Laravel 12 / Livewire 3 docs before writing code. Laravel 12 is recent enough that stale training data on syntax is a real risk — verify, don't assume.
- `/do` to execute a plan once it's made — keeps implementation work in subagents with fresh context per phase instead of one long thread.
- `/architecture` for the combat formula ADR before Phase 6, and later (post-MVP, not now) for the long-term combat model and theme decisions listed as open.
- `/testing-strategy` at Phase 9 for the `CombatService` / `WorkService` / `TrainingService` test plan — focus coverage on combat math and economy edge cases, skip trivial accessors.
- `/documentation` at the end of Phase 9 for the README and deploy runbook.
