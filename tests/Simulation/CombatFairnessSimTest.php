<?php

use Database\Seeders\ItemSeeder;
use Database\Seeders\OccupationSeeder;
use Tests\Simulation\Sim;

/*
|--------------------------------------------------------------------------
| Balance report 2026-09-29, item 2: combat fairness.
|--------------------------------------------------------------------------
| Every fight is a real CombatService::resolve() with a seeded Mt19937
| (Sim::SEEDS). Both fighters start at full HP, not hospitalized. Tables
| append to docs/balance/data/fairness.md.
|
| Fast run (Xdebug off):  php -dxdebug.mode=off vendor/bin/pest tests/Simulation/CombatFairnessSimTest.php
| Same, slower:           php artisan test tests/Simulation/CombatFairnessSimTest.php
*/

beforeEach(function () {
    set_time_limit(0);
    $this->seed([OccupationSeeder::class, ItemSeeder::class]);
});

test('2A win rate by uniform stat gap at equal level', function () {
    Sim::reset('fairness-2A.md', '## 2A Uniform stat gap (attacker = 15+gap in all four stats, defender 15/15/15/15, same level, full HP)');
    $n = 500;

    foreach ([5, 30] as $level) {
        $rows = [];
        foreach ([-8, -4, -2, -1, 0, 1, 2, 4, 8] as $gap) {
            $s = 15 + $gap;
            $a = Sim::fighter($level, Sim::stats($s, $s, $s, $s));
            $d = Sim::fighter($level, Sim::stats(15, 15, 15, 15));
            $p = Sim::duelSeeds(Sim::SEEDS, $a, $d, $n);
            $rows[] = [$gap, Sim::rateCell($p), Sim::pct($p['kos'] / $p['n']), Sim::pct(1 - $p['kos'] / $p['n']),
                Sim::distCell($p['atkHpLost']), Sim::distCell($p['rounds'])];
        }
        Sim::emit('fairness-2A.md', "### Level {$level} (n = ".(3 * $n)." fights per row, 3 seeds)\n\n".Sim::table(
            ['gap', 'attacker win [95% CI] (seed range)', 'KO', 'round cap', 'attacker HP lost med (p10–p90)', 'rounds med (p10–p90)'], $rows));
    }

    expect(true)->toBeTrue();
});

test('2B win rate by level gap at equal stats', function () {
    Sim::reset('fairness-2B.md', '## 2B Level gap at equal stats (lower fighter level 10, both full HP)');
    $n = 400;

    foreach (['untrained 5/5/5/5' => 5, 'trained 20/20/20/20' => 20] as $label => $s) {
        $rows = [];
        foreach ([0, 1, 2, 3, 5, 8, 12, 20] as $gap) {
            $hi = Sim::fighter(10 + $gap, Sim::stats($s, $s, $s, $s));
            $lo = Sim::fighter(10, Sim::stats($s, $s, $s, $s));
            $asAtk = Sim::duelSeeds(Sim::SEEDS, $hi, $lo, $n);
            $asDef = Sim::flip(Sim::duelSeeds(Sim::SEEDS, $lo, $hi, $n));
            $rows[] = [$gap, (10 + $gap).' vs 10', Sim::rateCell($asAtk), Sim::rateCell($asDef),
                Sim::pct(($asAtk['kos'] + $asDef['kos']) / (2 * 3 * $n)),
                Sim::distCell($asAtk['atkHpLost']), Sim::distCell($asAtk['defHpLost'])];
        }
        Sim::emit('fairness-2B.md', "### {$label} (n = ".(3 * $n)." fights per cell, 3 seeds)\n\n".Sim::table(
            ['gap', 'levels', 'higher level wins as ATTACKER', 'higher level wins as DEFENDER', 'KO (both)', 'higher HP lost (as atk)', 'lower HP lost (as def)'], $rows));
    }

    expect(true)->toBeTrue();
});

test('2C miss and dodge grid', function () {
    Sim::reset('fairness-2C.md', '## 2C Miss/dodge grid (level 10; attacker 20/15/5/5 str/def/spd/dex; defender 20/15/SPD/DEX)');
    $n = 500;
    $speeds = [5, 45, 85, 125, 165];
    $dexes = [5, 40, 80, 120, 150];
    $grids = ['whiff' => [], 'cap' => [], 'win' => [], 'lost' => []];

    foreach ($speeds as $spd) {
        $row = ['whiff' => ["spd {$spd}"], 'cap' => ["spd {$spd}"], 'win' => ["spd {$spd}"], 'lost' => ["spd {$spd}"]];
        foreach ($dexes as $dex) {
            $a = Sim::fighter(10, Sim::stats(20, 15, 5, 5));
            $d = Sim::fighter(10, Sim::stats(20, 15, $spd, $dex));
            $p = Sim::duelSeeds(Sim::SEEDS, $a, $d, $n);
            $row['whiff'][] = Sim::pct(($p['atkMiss'] + $p['atkDodged']) / $p['atkSwings']);
            $row['cap'][] = Sim::pct(1 - $p['kos'] / $p['n']);
            $row['win'][] = Sim::pct($p['winRate']).' ('.Sim::pct(min($p['seedRates'])).'–'.Sim::pct(max($p['seedRates'])).')';
            $row['lost'][] = Sim::distCell($p['defHpLost']);
        }
        foreach ($grids as $k => $_) {
            $grids[$k][] = $row[$k];
        }
    }

    $head = array_merge(['defender'], array_map(fn ($x) => "dex {$x}", $dexes));
    Sim::emit('fairness-2C.md', '### Share of the ATTACKER\'s swings that whiff (miss + dodge), n = '.(3 * $n)." fights per cell\n\n".Sim::table($head, $grids['whiff']));
    Sim::emit('fairness-2C.md', "### Fights ending at the round cap\n\n".Sim::table($head, $grids['cap']));
    Sim::emit('fairness-2C.md', "### Attacker win rate (seed range)\n\n".Sim::table($head, $grids['win']));
    Sim::emit('fairness-2C.md', "### Defender HP lost per fight, median (p10–p90), defender max HP 190\n\n".Sim::table($head, $grids['lost']));

    expect(true)->toBeTrue();
});

test('2D builds at equal total stat points', function () {
    Sim::reset('fairness-2D.md', '## 2D Builds at equal trained points P over the 5/5/5/5 base (level 10, no gear)');
    $n = 300;
    $builds = [
        'STR' => fn ($p) => [$p, 0, 0, 0],
        'BRUISER' => fn ($p) => [intdiv($p, 2), intdiv($p, 2), 0, 0],
        'EVASION' => fn ($p) => [0, 0, intdiv($p, 2), intdiv($p, 2)],
        'DEX' => fn ($p) => [0, 0, 0, $p],
        'BALANCED' => fn ($p) => [intdiv($p, 4), intdiv($p, 4), intdiv($p, 4), intdiv($p, 4)],
    ];

    foreach ([20, 80, 320] as $points) {
        $make = fn (string $b) => Sim::fighter(10, Sim::stats(...array_map(fn ($x) => 5 + $x, $builds[$b]($points))));
        $rows = [];
        $field = [];
        foreach (array_keys($builds) as $atk) {
            $row = [$atk];
            foreach (array_keys($builds) as $def) {
                $p = Sim::duelSeeds(Sim::SEEDS, $make($atk), $make($def), $n);
                $row[] = Sim::pct($p['winRate']).' / '.Sim::pct(1 - $p['kos'] / $p['n']);
                $field[$atk][] = $p['winRate'];
                $field[$def][] = 1 - $p['winRate'];
            }
            $rows[] = $row;
        }
        $avg = array_map(fn ($b) => [$b, Sim::pct(array_sum($field[$b]) / count($field[$b]))], array_keys($builds));
        Sim::emit('fairness-2D.md', "### P = {$points} (n = ".(3 * $n).' per cell). Cell = row ATTACKING column: attacker win / round-cap share'."\n\n"
            .Sim::table(array_merge(['atk \\ def'], array_keys($builds)), $rows)
            ."\nMean win rate over all 10 pairings (both roles):\n\n".Sim::table(['build', 'win rate vs field'], $avg));
    }

    expect(true)->toBeTrue();
});
