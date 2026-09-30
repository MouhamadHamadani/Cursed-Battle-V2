<?php

use App\Models\Item;
use Database\Seeders\ItemSeeder;
use Database\Seeders\OccupationSeeder;
use Tests\Simulation\Player;
use Tests\Simulation\Sim;

/*
|--------------------------------------------------------------------------
| Balance report 2026-09-29, item 4: marginal value of stats and gear.
|--------------------------------------------------------------------------
| A variant (reference stats plus k trained points, or plus one catalogue
| item bought and equipped through MarketService) fights the unmodified
| reference in both roles. Value is the change in win rate, not the raw
| stat count. Costs: a trained point = 5 energy (TrainingService::ENERGY_COST),
| worth 5 x the best gold/energy the level can Work. An item's gold cost
| converts to energy at the same rate. Tables append to
| docs/balance/data/marginal-*.md.
|
| Fast run: php -dxdebug.mode=off vendor/bin/pest tests/Simulation/MarginalValueSimTest.php
*/

beforeEach(function () {
    set_time_limit(0);
    $this->seed([OccupationSeeder::class, ItemSeeder::class]);
});

test('4a stat points and catalogue items against a mirror reference', function () {
    Sim::reset('marginal-4a.md', '## 4a Marginal value against a mirror reference (both roles, full HP, n = 1,200 fights per role per row, 3 seeds)');
    marginalGrid('marginal-4a.md', [5 => 10, 10 => 15], 400);
    expect(true)->toBeTrue();
});

test('4c the same grid at level 20 and 30', function () {
    Sim::reset('marginal-4c.md', '## 4c Marginal value at higher level (both roles, full HP, n = 900 fights per role per row, 3 seeds)');
    marginalGrid('marginal-4c.md', [20 => 25, 30 => 40], 300);
    expect(true)->toBeTrue();
});

/** @param array<int, int> $levels level => the reference's value in every stat */
function marginalGrid(string $file, array $levels, int $n): void
{
    foreach ($levels as $level => $base) {
        $gpe = (int) Sim::bestOccupation($level)->gold_per_energy;
        $ref = Sim::fighter($level, Sim::stats($base, $base, $base, $base));
        $baseStats = Sim::stats($base, $base, $base, $base);

        $variants = ['baseline (mirror)' => ['stats' => $baseStats, 'items' => [], 'faction' => 'faction_1', 'energy' => 0, 'gold' => 0]];
        foreach (Player::STATS as $stat) {
            foreach ([1, 4] as $k) {
                $variants["+{$k} {$stat} (train)"] = ['stats' => [$stat => $base + $k] + $baseStats, 'items' => [], 'faction' => 'faction_1',
                    'energy' => 5 * $k, 'gold' => 5 * $k * $gpe];
            }
        }
        foreach (Item::where('min_level', '<=', $level)->orderBy('slot')->orderBy('cost')->get() as $item) {
            $d = sprintf('%+d/%+d/%+d/%+d', $item->strength_delta, $item->defense_delta, $item->speed_delta, $item->dexterity_delta);
            $variants["{$item->name} [{$item->slot} {$d}]"] = ['stats' => $baseStats, 'items' => [$item->name],
                'faction' => $item->faction ?? 'faction_1', 'energy' => $item->cost / $gpe, 'gold' => $item->cost];
        }

        $rows = [];
        $baseMean = null;
        foreach ($variants as $name => $v) {
            $me = Sim::fighter($level, $v['stats'], $v['items'], $v['faction']);
            $atk = Sim::duelSeeds(Sim::SEEDS, $me, $ref, $n);
            $def = Sim::flip(Sim::duelSeeds(Sim::SEEDS, $ref, $me, $n));
            $mean = ($atk['winRate'] + $def['winRate']) / 2;
            $baseMean ??= $mean;
            $delta = ($mean - $baseMean) * 100;
            $rows[] = [$name,
                $v['gold'] ? $v['gold'].' g / '.Sim::fmt($v['energy']).' e' : '—',
                Sim::pct($atk['winRate']).' ('.Sim::pct(min($atk['seedRates'])).'–'.Sim::pct(max($atk['seedRates'])).')',
                Sim::pct($def['winRate']).' ('.Sim::pct(min($def['seedRates'])).'–'.Sim::pct(max($def['seedRates'])).')',
                Sim::fmt($delta),
                $v['gold'] ? Sim::fmt($delta / $v['gold'] * 100, 2) : '—',
                $v['energy'] ? Sim::fmt($delta / $v['energy'] * 10, 2) : '—',
                Sim::distCell($atk['atkHpLost']),
                Sim::pct(1 - ($atk['kos'] + $def['kos']) / ($atk['n'] + $def['n'])),
            ];
        }

        Sim::emit($file, "### Level {$level}: reference {$base}/{$base}/{$base}/{$base}, best Work {$gpe} gold/energy\n\n".Sim::table(
            ['variant', 'cost (gold / energy-eq)', 'win as attacker (seeds)', 'win as defender (seeds)', 'Δ mean win, pp', 'pp per 100 g', 'pp per 10 energy', 'HP lost as atk, med (p10–p90)', 'round cap'],
            $rows));
    }
}

test('4b shield penalty by build', function () {
    Sim::reset('marginal-4b.md', '## 4b Shield and armour effect by build (level 10, 80 trained points, vs the same build unshielded; n = 1,200 per role per row, 3 seeds)');
    $n = 400;
    $builds = [
        'STR 85/5/5/5' => Sim::stats(85, 5, 5, 5),
        'EVASION 5/5/45/45' => Sim::stats(5, 5, 45, 45),
        'BALANCED 25/25/25/25' => Sim::stats(25, 25, 25, 25),
    ];

    foreach ($builds as $label => $stats) {
        $ref = Sim::fighter(10, $stats);
        $rows = [];
        foreach ([[], ['Oaken Buckler'], ['Bone Shield'], ['Padded Coif'], ['Leather Vest'], ['Plate Armor']] as $items) {
            $me = Sim::fighter(10, $stats, $items);
            $atk = Sim::duelSeeds(Sim::SEEDS, $me, $ref, $n);
            $def = Sim::flip(Sim::duelSeeds(Sim::SEEDS, $ref, $me, $n));
            $rows[] = [$items[0] ?? 'none (mirror)', Sim::pct($atk['winRate']), Sim::pct($def['winRate']),
                Sim::pct(($atk['winRate'] + $def['winRate']) / 2), Sim::pct(($atk['kos'] + $def['kos']) / ($atk['n'] + $def['n']))];
        }
        Sim::emit('marginal-4b.md', "### {$label}\n\n".Sim::table(['worn', 'win as attacker', 'win as defender', 'mean', 'KO share'], $rows));
    }

    expect(true)->toBeTrue();
});
