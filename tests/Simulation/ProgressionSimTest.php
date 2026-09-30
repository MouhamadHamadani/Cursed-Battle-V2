<?php

use App\Models\Character;
use App\Services\TrainingService;
use Database\Seeders\ItemSeeder;
use Database\Seeders\OccupationSeeder;
use Tests\Simulation\Player;
use Tests\Simulation\Sim;

/*
|--------------------------------------------------------------------------
| Balance report 2026-09-29, item 1: progression pacing (Work and Train).
|--------------------------------------------------------------------------
| One fresh level-1 character per run (migration defaults), driven by a
| Player policy (see Player.php) with real regen ticks, real session
| durations, and real XP and level-ups. Work and Train draw no RNG, so every
| run here is deterministic: one run per variant, no percentiles. Tables
| append to docs/balance/data/progression-*.md. PvP-heavy pacing (1c) is in
| PvpProgressionSimTest.php.
|
| Fast run (Xdebug off):  php -dxdebug.mode=off vendor/bin/pest tests/Simulation/ProgressionSimTest.php
| One test:               ... --filter="1b split half always"   (never put "=" in a filter: Pest mis-matches it)
*/

const PROG_LEVELS = [5, 10, 20, 30, 42, 50];

beforeEach(function () {
    set_time_limit(0);
    $this->seed([OccupationSeeder::class, ItemSeeder::class]);
});

$variants = ['always-on' => [], '16 h/day (08-24)' => ['awake' => [8, 24]]];

$emitRun = function (string $file, string $label, Player $p, float $wall) {
    $cells = array_map(fn ($l) => Sim::hoursCell($p->levelAt[$l] ?? null), PROG_LEVELS);
    $pts = array_map(fn ($l) => $p->snapAt[$l]['points'] ?? '—', [5, 10, 20, 30, 42, 50]);
    $energy = $p->trainEnergy + $p->workEnergy;
    Sim::emit($file, Sim::table(
        array_merge(['run'], array_map(fn ($l) => "L{$l}", PROG_LEVELS)),
        [array_merge([$label], $cells)]
    ).sprintf("\nstat points held at L5/L10/L20/L30/L42/L50: %s · train share of spent energy: %s · shifts %d, trains %d · work gold %d, combat gold %d · level-up refill %d energy · capped ticks %d · %.0f simulated h · wall %.0fs\n",
        implode('/', $pts), $energy ? Sim::pct($p->trainEnergy / $energy) : 'n/a', $p->shifts, $p->trains,
        $p->goldWork, $p->goldCombat, $p->refillEnergy, $p->cappedTicks, $p->sim->hours(), $wall));
};

test('1a work-only pacing', function () use ($variants, $emitRun) {
    Sim::reset('progression-work.md', '## 1a Work-only (deterministic: no RNG is drawn)');

    foreach ($variants as $label => $opt) {
        $t = microtime(true);
        $p = (new Player(Sim::character(), new Sim(101), 'work', $opt))->run(40_000, 50);
        $emitRun('progression-work.md', $label, $p, microtime(true) - $t);

        $perLevel = [];
        foreach ([1, 2, 5, 10, 15, 20, 30, 41, 49] as $l) {
            if (isset($p->levelAt[$l + 1])) {
                $h = $p->levelAt[$l + 1] - $p->levelAt[$l];
                $perLevel[] = ["{$l}→".($l + 1), Sim::fmt($h), Sim::fmt($l * 100 / $h), Sim::fmt(($p->snapAt[$l + 1]['gold'] - ($p->snapAt[$l]['gold'] ?? 100)) / $h)];
            }
        }
        Sim::emit('progression-work.md', "Per-level ({$label}):\n\n".Sim::table(['level', 'hours', 'XP/h', 'gold/h'], $perLevel));
    }

    expect(true)->toBeTrue();
});

test('1b literal train-heavy and the level-42 crossover', function () {
    Sim::reset('progression-train.md', "## 1b Train-heavy (deterministic: Train and Work draw no RNG)\n\nLiteral policy: train every 5-energy chunk (rotating STR/DEF/SPD/DEX); work only when the bar is full, i.e. energy Train cannot absorb.");

    $t = microtime(true);
    $p = (new Player(Sim::character(), new Sim(101), 'train'))->run(720);
    $c = $p->c->fresh();
    Sim::emit('progression-train.md', sprintf("Fresh level-1 character, 720 h (30 d) always-on: level %d, lifetime XP %d (all from Work: %d energy worked), stat points %d (%.1f/day), trains %d, capped ticks %d · wall %.0fs\n",
        $c->level, Sim::lifetimeXp($c), $p->workEnergy, $pts = $c->strength + $c->defense + $c->speed + $c->dexterity - 20, $pts / 30, $p->trains, $p->cappedTicks, microtime(true) - $t));

    $rows = [];
    foreach ([1, 10, 20, 30, 41, 42, 43, 45, 50] as $L) {
        Character::query()->delete();
        $sim = new Sim(101);
        $p = new Player(Sim::raiseTo(Sim::character(), $L), $sim, 'train');
        $p->run(24); // warm-up: the level-up refill leaves a full bar, which the policy works off once
        [$tr0, $wk0, $cap0] = [$p->trains, $p->workEnergy, $p->cappedTicks];
        $p->run(24 + 168);
        $dur = TrainingService::durationFor($L);
        $rows[] = ["L{$L}", Sim::fmt($dur / 60), Sim::fmt(($p->trains - $tr0) / 7), Sim::fmt(min(288 / TrainingService::ENERGY_COST, 86400 / $dur)),
            Sim::fmt(($p->workEnergy - $wk0) / 7), Sim::fmt(($p->cappedTicks - $cap0) / 7), 'L'.$p->c->fresh()->level];
    }
    Sim::emit('progression-train.md', "Steady state by level (character raised to L through the real XP seam, 24 h warm-up, then 7 days measured):\n\n".Sim::table(
        ['level', 'Train session, min', 'stat points/day (sim)', 'closed form min(57.6, 86400/dur)', 'energy worked/day', 'capped ticks/day', 'level after'], $rows));

    expect(true)->toBeTrue();
});

$split = function (string $label, float $share, array $opt, int $target) use ($emitRun) {
    $t = microtime(true);
    $p = (new Player(Sim::character(), new Sim(101), 'train', ['trainShare' => $share] + $opt))->run(80_000, $target);
    $emitRun('progression-train.md', $label, $p, microtime(true) - $t);

    $bands = [];
    foreach ([[1, 5], [5, 10], [10, 20], [20, 30], [30, 42], [42, 50]] as [$a, $b]) {
        if (isset($p->snapAt[$b])) {
            $sa = $p->snapAt[$a] ?? ['trainEnergy' => 0, 'workEnergy' => 0, 'points' => 0];
            $tr = $p->snapAt[$b]['trainEnergy'] - $sa['trainEnergy'];
            $wk = $p->snapAt[$b]['workEnergy'] - $sa['workEnergy'];
            $h = $p->levelAt[$b] - ($p->levelAt[$a] ?? 0);
            $bands[] = ["L{$a}→L{$b}", Sim::fmt($h, 0), Sim::pct($tr / max(1, $tr + $wk)), $p->snapAt[$b]['points'] - $sa['points'], Sim::fmt(($p->snapAt[$b]['points'] - $sa['points']) / $h * 24)];
        }
    }
    Sim::emit('progression-train.md', "Bands ({$label}):\n\n".Sim::table(['band', 'hours', 'train share', 'stat points', 'points/day'], $bands));
};

test('1b split half always-on', fn () => $split('train share 0.5, always-on', 0.5, [], 50) ?? expect(true)->toBeTrue());

test('1b split half 16h', fn () => $split('train share 0.5, 16 h/day (08-24)', 0.5, ['awake' => [8, 24]], 50) ?? expect(true)->toBeTrue());

test('1b split three-quarters always-on', fn () => $split('train share 0.75, always-on (stopped at L30)', 0.75, [], 30) ?? expect(true)->toBeTrue());
