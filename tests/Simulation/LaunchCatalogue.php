<?php

namespace Tests\Simulation;

use App\Models\Item;
use App\Models\Occupation;
use App\Services\LevelingService;

/**
 * The launch-catalogue PROPOSAL (docs/balance/launch-catalogue-proposal-2026-12-12.md),
 * expressed as the formula itself so the numbers can be regenerated, not
 * hand-copied. Nothing here is a live tunable: it only builds rows for the
 * simulation DB and the proposal JSON. ItemSeeder / OccupationSeeder are not
 * touched.
 *
 * Inputs: .claude/reference/v1-catalogue.json (names, slot, theme,
 * faction_hint, V1 level/cost as ORDERING hints only, art paths).
 */
final class LaunchCatalogue
{
    /** Elemental tier => V2 min_level. The 11 existing items are tier 0 (starter, L1-8). */
    public const TIER_LEVEL = [1 => 3, 2 => 6, 3 => 9, 4 => 12, 5 => 15];

    /** Items per tier per slot before faction pairing (20 per slot / 5 tiers). */
    public const ITEMS_PER_TIER = 4;

    /** Price = SHIFTS x (gold of one full-energy shift at the tier level) x slot x theme. */
    public const SHIFTS_PER_ITEM = 4;

    public const SLOT_PRICE = ['weapon' => 1.25, 'body' => 1.0, 'shield' => 0.85, 'head' => 0.75];

    /**
     * Below this level an elemental armour piece caps every delta at 2, so it
     * cannot make the starter tier's top pieces (Grave Warden Helm L6, Plate
     * Armor L8, both carrying a -1) strictly obsolete before their own level.
     */
    public const EARLY_ARMOR_CAP_BELOW = 8;

    public const EARLY_ARMOR_CAP = 2;

    public const ARMOR_CAP = 3;    // ADR-003 ARMOR_DELTA_MAX

    public const WEAPON_CAP = 10;  // ADR-003 WEAPON_DELTA_MAX

    /** Shield total penalty (speed + dexterity) = BASE + tier + theme relief, clipped to -6..-2: T1 -6 ... T5 -2. */
    public const SHIELD_PENALTY_BASE = -7;

    /**
     * theme => [core split, mobility split, core mod, mobility mod, price factor]
     *   core = strength + defence points, mobility = speed + dexterity points.
     *   Exchange rate used by the mobility themes: 1 core point buys 2 mobility points.
     */
    public const THEMES = [
        'star' => ['even', 'even', 0, 0, 1.0],
        'radiant' => ['evenD', 'even', 0, 0, 1.0],
        'thunder' => ['str', 'spd', 0, 0, 1.0],
        // The six faction themes all split mobility evenly. Paired faction items
        // then carry identical speed, so neither side wins initiative (and with
        // it most KO fights) from its catalogue. Their lean lives in core only.
        'flame' => ['str', 'even', 0, 0, 1.0],
        'blaze' => ['str', 'even', 0, 0, 1.0],
        'blood' => ['str', 'even', 0, 0, 1.0],
        'storm' => ['str', 'even', 0, 0, 1.0],
        'frost' => ['def', 'even', 0, 0, 1.0],
        'tide' => ['def', 'even', 0, 0, 1.0],
        'soul' => ['even', 'even', 0, 0, 1.0],
        'spectre' => ['evenD', 'dex', 0, 0, 1.0],
        'earth' => ['def', 'even', 0, 0, 1.0],
        'ivory' => ['def', 'dex', 0, 0, 1.0],
        'raven' => ['def', 'spd', 0, 0, 1.0],
        'sky' => ['evenD', 'spd', -1, 2, 1.0],
        'gale' => ['even', 'spd', -1, 2, 1.0],
        'night' => ['evenD', 'dex', -1, 2, 1.0],
        'shadow' => ['str', 'dex', -1, 2, 1.0],
        'silent' => ['even', 'dex', -1, 2, 1.0],
        'verdant' => ['even', 'even', -1, 0, 0.6],
    ];

    /** "slot:V1 name" => V2 name. The V1 name stays on one slot per collision. */
    public const RENAMES = [
        'head:Bloodguard' => 'Bloodhelm',
        'body:Nightveil' => 'Nightmantle',
        'shield:Nightveil' => 'Nightward',
        'head:Blazeguard' => 'Blazecrest',
        'head:Starshield' => 'Starhelm',
        'head:Thunderguard' => 'Thunderhelm',
        'head:Skyward' => 'Skycrest',
    ];

    /** The four occupations the proposal retires (replace option). */
    public const RETIRED_OCCUPATIONS = ['Grave Digger', 'Cursed Courier', 'Bone Merchant', 'Soul Broker'];

    public static function v1(): array
    {
        return json_decode(file_get_contents(base_path('.claude/reference/v1-catalogue.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /** max_energy at level L, from the real defaults: 10 at L1, +EN_PER_LEVEL per level. */
    public static function maxEnergy(int $level): int
    {
        return 10 + ($level - 1) * LevelingService::EN_PER_LEVEL;
    }

    /** Proposed occupation rate: gold_per_energy = the job's min_level. */
    public static function goldPerEnergy(int $level): int
    {
        return $level;
    }

    /** Gold from one full-energy shift at the best job of level L. */
    public static function shiftGold(int $level): int
    {
        return self::maxEnergy($level) * self::goldPerEnergy($level);
    }

    public static function price(int $level, string $slot, string $theme): int
    {
        $raw = self::SHIFTS_PER_ITEM * self::shiftGold($level) * self::SLOT_PRICE[$slot] * self::THEMES[$theme][4];

        return (int) (round($raw / 10) * 10);
    }

    public static function cap(string $slot, int $level): int
    {
        if ($slot === 'weapon') {
            return self::WEAPON_CAP;
        }

        return $level < self::EARLY_ARMOR_CAP_BELOW ? self::EARLY_ARMOR_CAP : self::ARMOR_CAP;
    }

    /** Core (strength + defence) and mobility budgets for a slot and tier, before the theme mods. */
    public static function budget(string $slot, int $tier): array
    {
        return match ($slot) {
            'weapon' => ['core' => 3 * $tier + 2, 'mob' => $tier],
            // Same core as head/body; a shield's tier also shows in a lighter
            // penalty, which is what still separates T5 from T4 once core caps.
            'shield' => ['core' => min(6, $tier + 2), 'mob' => self::SHIELD_PENALTY_BASE + $tier],
            default => ['core' => min(6, $tier + 2), 'mob' => $tier - 1],
        };
    }

    /** @return array{0: int, 1: int} [first, second] */
    private static function split(int $points, string $how, int $cap): array
    {
        $points = max(0, min($points, 2 * $cap));
        $first = match ($how) {
            'str', 'def', 'spd', 'dex' => min($cap, $points),
            'even', 'evenD' => min($cap, (int) ceil($points / 2)),
        };

        return [$first, min($cap, $points - $first)];
    }

    /** The four deltas for one item. */
    public static function deltas(string $slot, string $theme, int $tier): array
    {
        [$coreHow, $mobHow, $coreMod, $mobMod] = self::THEMES[$theme];
        $level = self::TIER_LEVEL[$tier];
        $cap = self::cap($slot, $level);
        $b = self::budget($slot, $tier);
        $core = $b['core'] + $coreMod;

        // A weapon is an offensive implement first: a defence lean can only go
        // as far as an even split (strength gets the odd point).
        if ($slot === 'weapon' && in_array($coreHow, ['def', 'evenD'], true)) {
            $coreHow = 'even';
        }
        // ...and a shield is a defensive one: a strength lean stops at an even split.
        if ($slot === 'shield' && in_array($coreHow, ['str', 'even'], true)) {
            $coreHow = 'evenD';
        }

        // split() fills its first output first: strength for str/even, defence for def/evenD.
        [$a, $c] = self::split($core, $coreHow, $cap);
        [$str, $def] = in_array($coreHow, ['def', 'evenD'], true) ? [$c, $a] : [$a, $c];

        if ($slot === 'shield') {
            // Shields carry no positive mobility: the "mobility budget" is a
            // total penalty across speed + dexterity, lighter with tier and
            // theme relief, inside ADR-003's -3..-1 per stat (total -6..-2).
            $total = max(-6, min(-2, $b['mob'] + $mobMod));
            $light = max(-3, min(-1, $total + 3)); // the leaned stat takes as little as it can
            [$spd, $dex] = match ($mobHow) {
                'spd' => [$light, $total - $light],
                'dex' => [$total - $light, $light],
                default => [intdiv($total, 2), $total - intdiv($total, 2)],
            };
        } else {
            [$m1, $m2] = self::split($b['mob'] + $mobMod, $mobHow, $cap);
            [$spd, $dex] = $mobHow === 'dex' ? [$m2, $m1] : [$m1, $m2];
        }

        return ['strength_delta' => $str, 'defense_delta' => $def, 'speed_delta' => $spd, 'dexterity_delta' => $dex];
    }

    /** Tier by V1 order within the slot, then faction pairs averaged so both sides get the same tiers. */
    public static function tiers(array $items): array
    {
        $tier = [];
        foreach (collect($items)->groupBy('slot') as $slotItems) {
            $sorted = $slotItems->sortBy([['v1_level', 'asc'], ['v1_cost', 'asc'], ['v1_id', 'asc']])->values();
            foreach ($sorted as $rank => $it) {
                $tier[$it['v1_id']] = intdiv($rank, self::ITEMS_PER_TIER) + 1;
            }
            $f1 = $sorted->where('faction_hint', 'faction_1')->values();
            $f2 = $sorted->where('faction_hint', 'faction_2')->values();
            foreach ($f1 as $k => $a) {
                $b = $f2[$k];
                $t = (int) round(($tier[$a['v1_id']] + $tier[$b['v1_id']]) / 2);
                $tier[$a['v1_id']] = $tier[$b['v1_id']] = $t;
            }
        }

        return $tier;
    }

    /** @return list<array<string, mixed>> the 80 proposed rows */
    public static function items(): array
    {
        $v1 = self::v1()['items'];
        $tiers = self::tiers($v1);
        $out = [];
        foreach ($v1 as $it) {
            $t = $tiers[$it['v1_id']];
            $level = self::TIER_LEVEL[$t];
            $name = self::RENAMES[$it['slot'].':'.$it['name']] ?? $it['name'];
            $out[] = [
                'name' => $name,
                'v1_name' => $it['name'],
                'slot' => $it['slot'],
                'theme' => $it['theme'],
                'faction' => $it['faction_hint'],
                'tier' => $t,
                'min_level' => $level,
                'cost' => self::price($level, $it['slot'], $it['theme']),
                ...self::deltas($it['slot'], $it['theme'], $t),
                'art_file' => $it['art_file'],
                'art_alt_cutout' => $it['art_alt_cutout'] ?? null,
                'v1_id' => $it['v1_id'],
                'v1_level' => $it['v1_level'],
            ];
        }

        return collect($out)->sortBy([['slot', 'asc'], ['tier', 'asc'], ['name', 'asc']])->values()->all();
    }

    /** @return list<array<string, mixed>> */
    public static function occupations(): array
    {
        $out = [];
        foreach (self::v1()['jobs'] as $job) {
            $out[] = [
                'name' => $job['name'],
                'min_level' => $job['min_level'],
                // The game has no level cap; the last job is open-ended so L16+ can work.
                'max_level' => $job['name'] === 'High Warlord' ? null : $job['max_level'],
                'gold_per_energy' => self::goldPerEnergy($job['min_level']),
                'v1_id' => $job['v1_id'],
                'v1_coins' => $job['v1_coins'],
                'description_source' => '.claude/reference/v1-catalogue.json jobs[v1_id='.$job['v1_id'].'].description',
            ];
        }

        return $out;
    }

    /**
     * Put the proposal's numbers into the (scratch, in-memory) test DB. The starters come from the real
     * ItemSeeder, which now also seeds these 80 rows from database/seeders/data/items.php, so this keys on
     * name and overwrites only the generator's columns: it never duplicates a row, and description / image
     * stay whatever the seeder wrote (null on a DB where ItemSeeder did not run).
     */
    public static function seed(): void
    {
        foreach (self::items() as $it) {
            Item::updateOrCreate(['name' => $it['name']], [
                'slot' => $it['slot'], 'faction' => $it['faction'],
                'min_level' => $it['min_level'], 'cost' => $it['cost'],
                'strength_delta' => $it['strength_delta'], 'defense_delta' => $it['defense_delta'],
                'speed_delta' => $it['speed_delta'], 'dexterity_delta' => $it['dexterity_delta'],
            ]);
        }

        $desc = collect(self::v1()['jobs'])->keyBy('v1_id');
        foreach (self::occupations() as $o) {
            Occupation::create([
                'name' => $o['name'], 'description' => $desc[$o['v1_id']]['description'],
                'min_level' => $o['min_level'], 'max_level' => $o['max_level'], 'gold_per_energy' => $o['gold_per_energy'],
            ]);
        }
    }

    // ------------------------------------------------------------------ guards

    /** @return list<string> violations of the ADR-003 budgets */
    public static function budgetViolations(iterable $items): array
    {
        $bad = [];
        foreach ($items as $i) {
            $i = (array) $i;
            $d = [$i['strength_delta'], $i['defense_delta'], $i['speed_delta'], $i['dexterity_delta']];
            $ok = match ($i['slot']) {
                'weapon' => min($d) >= 0 && max($d) <= self::WEAPON_CAP,
                'head', 'body' => min($d) >= 0 && max($d) <= self::ARMOR_CAP,
                'shield' => $d[0] >= 0 && $d[0] <= 3 && $d[1] >= 0 && $d[1] <= 3
                    && $d[2] >= -3 && $d[2] <= -1 && $d[3] >= -3 && $d[3] <= -1,
            };
            if (! $ok) {
                $bad[] = "{$i['name']} [{$i['slot']} ".implode('/', $d).']';
            }
        }

        return $bad;
    }

    /** @return list<string> names that collide after case/space normalisation */
    public static function duplicateNames(iterable $items): array
    {
        $seen = [];
        foreach ($items as $i) {
            $k = strtolower(preg_replace('/\s+/', '', ((array) $i)['name']));
            $seen[$k][] = ((array) $i)['name'];
        }

        return collect($seen)->filter(fn ($v) => count($v) > 1)->map(fn ($v) => implode(' = ', $v))->values()->all();
    }

    /**
     * Pairs (lower, higher) in one slot where the higher item has a higher
     * min_level AND a higher cost, yet is <= the lower one in all four deltas.
     *
     * @return list<string>
     */
    public static function dominatedUpgrades(iterable $items, bool $sameLevelToo = false, array $frozen = []): array
    {
        $items = collect($items)->map(fn ($i) => (array) $i)->values();
        $bad = [];
        foreach ($items as $lo) {
            foreach ($items as $hi) {
                if ($lo['slot'] !== $hi['slot'] || $lo['name'] === $hi['name']) {
                    continue;
                }
                // Pairs made only of frozen (starter) rows cannot be fixed by this proposal.
                if (in_array($lo['name'], $frozen, true) && in_array($hi['name'], $frozen, true)) {
                    continue;
                }
                $levelGate = $sameLevelToo ? $hi['min_level'] >= $lo['min_level'] : $hi['min_level'] > $lo['min_level'];
                if (! $levelGate || $hi['cost'] <= $lo['cost']) {
                    continue;
                }
                $worse = true;
                foreach (['strength_delta', 'defense_delta', 'speed_delta', 'dexterity_delta'] as $k) {
                    $worse = $worse && $hi[$k] <= $lo[$k];
                }
                // A faction-locked item is only "dominated" for buyers who can see both.
                $visible = $lo['faction'] === null || $hi['faction'] === null || $lo['faction'] === $hi['faction'];
                if ($worse && $visible) {
                    $bad[] = "{$hi['name']} (L{$hi['min_level']}, {$hi['cost']} g) <= {$lo['name']} (L{$lo['min_level']}, {$lo['cost']} g)";
                }
            }
        }

        return $bad;
    }

    /** @return list<string> */
    public static function badFactions(iterable $items): array
    {
        return collect($items)->map(fn ($i) => (array) $i)
            ->reject(fn ($i) => in_array($i['faction'], [null, 'faction_1', 'faction_2'], true))
            ->map(fn ($i) => $i['name'])->values()->all();
    }
}
