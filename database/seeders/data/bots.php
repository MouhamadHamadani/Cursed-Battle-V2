<?php

/*
 * Passive bot opponents (ADR-006), consumed by BotSeeder.
 *
 * Two keys:
 *
 *   'stats'  [level => [strength, defense, speed, dexterity, max_health]]
 *            One stat line per level, shared by every bot of that level. Raw stats only: bots hold no items.
 *
 *   'roster' 36 rows, 3 per level for levels 1-12. Factions alternate down the list (f1, f2, f1, f2, ...),
 *            so each faction ends with 18 bots and the faction that gets two bots at a level swaps every level.
 *
 * `email` is the bot's stable identity: BotSeeder is keyed on it (create-only), so it must never be edited once a bot has
 * shipped (a changed email seeds a second bot; a renamed `name` does nothing to an existing one). Every
 * email is on the reserved `.invalid` TLD (RFC 2606), so mail can never be delivered to one.
 *
 * Names: Cinder Dominion (faction_1) takes brass, ash and sun names, Tidebound Reach (faction_2) takes salt,
 * iron and sea names. Invented, no real people, no religious references, no digits. A bot's name is rendered
 * as a user name on the Battle opponent card, so keep them short.
 */

return [

    /*
     * The ADR-006 §Tunables table, "evasive" variant, derived by the balance-analyst's simulation
     * (docs/balance/bot-curve-2026-12-13.md, tests/Simulation/BotCurveSimTest.php): the only raw-stat line that
     * meets both owner-approved targets (a reference player beats a same-level bot 60-65% of the time and a
     * bot one level lower about 75%). Glass cannons: strength = round(35 + 1.45(L-1)), defense 0,
     * speed = round(6 + 0.36(L-1)), dexterity 150 (the 75% dodge cap), max_health solved per level.
     *
     * CONFIRMED BY THE OWNER (2026-12-13). The accepted trade-off is the look: 6-41 HP on the battle card,
     * three in four swings dodged, every fight a KO. The alternative "natural" table (bots that look like
     * players, but miss the one-level-lower target by 18-25 points and only hold for players close to the
     * reference) is in ADR-006 §Results and was not chosen. Swapping tables is a change to this block only,
     * made BEFORE the first production seed.
     *
     * BotSeeder never rewrites an existing bot, so any database seeded before the final table lands keeps the
     * stats it was seeded with; reset such a database with migrate:fresh --seed (dev/staging only: deleting
     * bots cascades combat_logs, never do that in production). The final table must be in place before the
     * first production seed.
     *
     *            level => [strength, defense, speed, dexterity, max_health]
     */
    'stats' => [
        1 => [35, 0, 6, 150, 6],
        2 => [36, 0, 6, 150, 7],
        3 => [38, 0, 7, 150, 9],
        4 => [39, 0, 7, 150, 9],
        5 => [41, 0, 7, 150, 12],
        6 => [42, 0, 8, 150, 14],
        7 => [44, 0, 8, 150, 20],
        8 => [45, 0, 9, 150, 23],
        9 => [47, 0, 9, 150, 27],
        10 => [48, 0, 9, 150, 29],
        11 => [50, 0, 10, 150, 33],
        12 => [51, 0, 10, 150, 41],
    ],

    'roster' => [
        ['level' => 1, 'faction' => 'faction_1', 'name' => 'Brassjaw Orrin', 'email' => 'brassjaw-orrin@bots.invalid'],
        ['level' => 1, 'faction' => 'faction_2', 'name' => 'Saltbeard Brannoc', 'email' => 'saltbeard-brannoc@bots.invalid'],
        ['level' => 1, 'faction' => 'faction_1', 'name' => 'Ashveil Marn', 'email' => 'ashveil-marn@bots.invalid'],

        ['level' => 2, 'faction' => 'faction_2', 'name' => 'Ironkeel Gorm', 'email' => 'ironkeel-gorm@bots.invalid'],
        ['level' => 2, 'faction' => 'faction_1', 'name' => 'Sunsear Orla', 'email' => 'sunsear-orla@bots.invalid'],
        ['level' => 2, 'faction' => 'faction_2', 'name' => 'Seawolf Aldren', 'email' => 'seawolf-aldren@bots.invalid'],

        ['level' => 3, 'faction' => 'faction_1', 'name' => 'Brassbell Kaldo', 'email' => 'brassbell-kaldo@bots.invalid'],
        ['level' => 3, 'faction' => 'faction_2', 'name' => 'Saltwind Hesk', 'email' => 'saltwind-hesk@bots.invalid'],
        ['level' => 3, 'faction' => 'faction_1', 'name' => 'Ashwalker Veyra', 'email' => 'ashwalker-veyra@bots.invalid'],

        ['level' => 4, 'faction' => 'faction_2', 'name' => 'Ironhook Skarn', 'email' => 'ironhook-skarn@bots.invalid'],
        ['level' => 4, 'faction' => 'faction_1', 'name' => 'Sunscorch Vael', 'email' => 'sunscorch-vael@bots.invalid'],
        ['level' => 4, 'faction' => 'faction_2', 'name' => 'Seathorn Vesk', 'email' => 'seathorn-vesk@bots.invalid'],

        ['level' => 5, 'faction' => 'faction_1', 'name' => 'Brasswright Sorel', 'email' => 'brasswright-sorel@bots.invalid'],
        ['level' => 5, 'faction' => 'faction_2', 'name' => 'Saltbrine Ulla', 'email' => 'saltbrine-ulla@bots.invalid'],
        ['level' => 5, 'faction' => 'faction_1', 'name' => 'Ashbrand Rhazo', 'email' => 'ashbrand-rhazo@bots.invalid'],

        ['level' => 6, 'faction' => 'faction_2', 'name' => 'Ironwake Dellan', 'email' => 'ironwake-dellan@bots.invalid'],
        ['level' => 6, 'faction' => 'faction_1', 'name' => 'Sunmane Hadro', 'email' => 'sunmane-hadro@bots.invalid'],
        ['level' => 6, 'faction' => 'faction_2', 'name' => 'Seacaller Ima', 'email' => 'seacaller-ima@bots.invalid'],

        ['level' => 7, 'faction' => 'faction_1', 'name' => 'Brassmane Dakan', 'email' => 'brassmane-dakan@bots.invalid'],
        ['level' => 7, 'faction' => 'faction_2', 'name' => 'Saltgrim Torv', 'email' => 'saltgrim-torv@bots.invalid'],
        ['level' => 7, 'faction' => 'faction_1', 'name' => 'Ashcrown Teb', 'email' => 'ashcrown-teb@bots.invalid'],

        ['level' => 8, 'faction' => 'faction_2', 'name' => 'Ironlash Brix', 'email' => 'ironlash-brix@bots.invalid'],
        ['level' => 8, 'faction' => 'faction_1', 'name' => 'Sunward Kesh', 'email' => 'sunward-kesh@bots.invalid'],
        ['level' => 8, 'faction' => 'faction_2', 'name' => 'Seagrave Tolan', 'email' => 'seagrave-tolan@bots.invalid'],

        ['level' => 9, 'faction' => 'faction_1', 'name' => 'Brasshelm Ilvar', 'email' => 'brasshelm-ilvar@bots.invalid'],
        ['level' => 9, 'faction' => 'faction_2', 'name' => 'Saltmast Edrin', 'email' => 'saltmast-edrin@bots.invalid'],
        ['level' => 9, 'faction' => 'faction_1', 'name' => 'Ashmantle Joll', 'email' => 'ashmantle-joll@bots.invalid'],

        ['level' => 10, 'faction' => 'faction_2', 'name' => 'Ironhelm Haldor', 'email' => 'ironhelm-haldor@bots.invalid'],
        ['level' => 10, 'faction' => 'faction_1', 'name' => 'Sunbrand Illa', 'email' => 'sunbrand-illa@bots.invalid'],
        ['level' => 10, 'faction' => 'faction_2', 'name' => 'Seabound Orsk', 'email' => 'seabound-orsk@bots.invalid'],

        ['level' => 11, 'faction' => 'faction_1', 'name' => 'Brassfang Tessik', 'email' => 'brassfang-tessik@bots.invalid'],
        ['level' => 11, 'faction' => 'faction_2', 'name' => 'Saltcrust Pell', 'email' => 'saltcrust-pell@bots.invalid'],
        ['level' => 11, 'faction' => 'faction_1', 'name' => 'Ashreaper Nim', 'email' => 'ashreaper-nim@bots.invalid'],

        ['level' => 12, 'faction' => 'faction_2', 'name' => 'Ironbolt Rukk', 'email' => 'ironbolt-rukk@bots.invalid'],
        ['level' => 12, 'faction' => 'faction_1', 'name' => 'Sunhearth Doma', 'email' => 'sunhearth-doma@bots.invalid'],
        ['level' => 12, 'faction' => 'faction_2', 'name' => 'Seareach Nym', 'email' => 'seareach-nym@bots.invalid'],
    ],

];
