<?php

use App\Models\Character;
use Database\Seeders\ItemSeeder;
use Database\Seeders\OccupationSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Simulation\Player;
use Tests\Simulation\Sim;

/*
|--------------------------------------------------------------------------
| Balance report 2026-09-29, §7: the same small subset on SQLite and MySQL.
|--------------------------------------------------------------------------
| Writes docs/balance/data/crosscheck-<driver>.md; the two files must match
| line for line except the header. Every item here is exact on both engines:
| Work draws no RNG, the duel draws only the seeded combat RNG, and in the
| ring every alt is identical, so MySQL's unseeded RAND() reveal order cannot
| change a total.
|
| SQLite (default):  php -dxdebug.mode=off vendor/bin/pest tests/Simulation/CrossCheckSimTest.php
| MySQL scratch DB:  DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=33306 DB_DATABASE=cb_scratch DB_USERNAME=root DB_PASSWORD= php -dxdebug.mode=off vendor/bin/pest tests/Simulation/CrossCheckSimTest.php
*/

beforeEach(function () {
    set_time_limit(0);
    $this->seed([OccupationSeeder::class, ItemSeeder::class]);
});

test('7 cross-check subset', function () {
    $driver = DB::connection()->getDriverName();
    $file = "crosscheck-{$driver}.md";
    Sim::reset($file, "## 7 Cross-check subset on {$driver} (".DB::connection()->getDatabaseName().')');

    // 1. Work-only to level 10 (1a policy).
    $p = (new Player(Sim::character(), new Sim(101), 'work'))->run(1000, 10);
    $c = $p->c->fresh();
    Sim::emit($file, sprintf('work-only to L10: L5 at %.4f h, L10 at %.4f h, work gold %d, gold held %d, lifetime XP %d, shifts %d, refill energy %d, energy %d/%d',
        $p->levelAt[5], $p->levelAt[10], $p->goldWork, $c->gold, Sim::lifetimeXp($c), $p->shifts, $p->refillEnergy, $c->energy, $c->max_energy));

    // 2. One fairness cell: §2A level 5, gap +1, 500 fights per seed.
    $a = Sim::fighter(5, Sim::stats(16, 16, 16, 16));
    $d = Sim::fighter(5, Sim::stats(15, 15, 15, 15));
    $pool = Sim::duelSeeds(Sim::SEEDS, $a, $d, 500);
    Sim::emit($file, sprintf('fairness 2A L5 gap +1 (3 x 500): attacker wins %d/%d, seeds %s, KOs %d, attacker swings %d, sum HP lost atk/def %d/%d',
        $pool['atkWins'], $pool['n'], implode('/', array_map(fn ($r) => Sim::pct($r), $pool['seedRates'])), $pool['kos'], $pool['atkSwings'],
        array_sum($pool['atkHpLost']), array_sum($pool['defHpLost'])));

    // 3. The exploit audit's F-01 window: forced main, 5 passive level-1 alts, 4 h, no Work.
    Character::query()->delete();
    $sim = new Sim(101);
    Sim::population(5, 1, 1);
    $main = Sim::character(['level' => 1, 'xp' => 0, 'gold' => 0, 'health' => 1000, 'max_health' => 1000,
        'strength' => 1000, 'defense' => 50, 'speed' => 50, 'dexterity' => 0]);
    $p = (new Player($main, $sim, 'pvp', ['spend' => 'none']))->run(4);
    Sim::emit($file, sprintf('alt ring k=5, 4 h: wins %d/%d, minted gold %d, XP %d, end level %d, halved wins %d',
        $p->wins, $p->fights, $p->goldCombat, $p->xpDelta(), $p->c->fresh()->level, $p->halvedWins));

    expect(true)->toBeTrue();
});
