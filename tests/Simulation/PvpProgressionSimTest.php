<?php

use App\Models\Character;
use App\Models\User;
use Database\Seeders\ItemSeeder;
use Database\Seeders\OccupationSeeder;
use Tests\Simulation\Player;
use Tests\Simulation\Sim;

/*
|--------------------------------------------------------------------------
| Balance report 2026-09-29, item 1c: PvP-heavy pacing.
|--------------------------------------------------------------------------
| A fresh level-1 main against N passive characters (default 5/5/5/5 stats,
| levels spread evenly over [lo, hi]; they never act, never level, never
| fight back; they regen and are hospitalized by the main's wins). That
| population is a modelling assumption, not a prediction: a real one levels
| and attacks. Five seeds per group, a fresh world per seed, runs capped at
| PVP_CAP simulated hours or level 50.
|
| Policy ladder (each rung changes one thing; see pvpOpts()):
|   naive      attack whatever is revealed at any HP > 0; work when it cannot fight
|   naive+hp   + fight only at full HP
|   selective  + re-roll marks above its own level (<= 3 re-rolls per search,
|                real gold); decline a mark still above it and work instead
|   best       + work only when the bar is full (never blocks a fight with a shift)
|   trainer    naive+hp, but energy goes to Train (STR/DEF alternating), never Work
|
| Each test writes its own docs/balance/data/progression-pvp-*.md.
| Fast run: php -dxdebug.mode=off vendor/bin/pest tests/Simulation/PvpProgressionSimTest.php --filter="1c naive pop5"
*/

const PVP_SEEDS = [101, 202, 303, 404, 505];
const PVP_CAP = 2000;
const PVP_LEVELS = [5, 10, 15, 20, 30, 42, 50];
const PVP_BANDS = [[1, 5], [5, 10], [10, 15], [15, 20], [20, 30], [30, 42], [42, 50]];

beforeEach(function () {
    set_time_limit(0);
    $this->seed([OccupationSeeder::class, ItemSeeder::class]);
});

function pvpOpts(string $policy): array
{
    $above = fn (Character $me, Character $mark) => $mark->level > $me->level;
    $selective = ['minHp' => 1.0, 'reroll' => $above, 'maxRerolls' => 3, 'decline' => true];

    return match ($policy) {
        'naive' => [],
        'naive+hp' => ['minHp' => 1.0],
        'selective' => $selective,
        'best' => $selective + ['spendWhen' => 'fullBar'],
        'trainer' => ['minHp' => 1.0, 'spend' => 'train', 'trainStats' => ['strength', 'defense']],
    };
}

/** Work-only reference levels at fixed hours (deterministic, computed once). */
function pvpWorkRef(): array
{
    static $ref = null;
    if ($ref === null) {
        Character::query()->delete();
        $p = (new Player(Sim::character(), new Sim(101), 'work'))->run(PVP_CAP);
        $ref = [24 => $p->levelAtHour(24), 168 => $p->levelAtHour(168), 720 => $p->levelAtHour(720), PVP_CAP => $p->levelAtHour(PVP_CAP)];
        Character::query()->delete();
    }

    return $ref;
}

/** "123 (45–678) [k/n]" over runs; INF = not reached. */
function pvpHours(array $hs): string
{
    $reached = count(array_filter($hs, 'is_finite'));
    $s = Sim::summary($hs);
    $f = fn ($v) => is_finite($v) ? number_format($v, 0) : '—';

    return sprintf('%s (%s–%s) [%d/%d]', $f($s['median']), $f($s['p10']), $f($s['p90']), $reached, count($hs));
}

function pvpGroup(string $file, string $policy, int $n, int $lo, int $hi): void
{
    $ref = pvpWorkRef();
    $runs = [];
    foreach (PVP_SEEDS as $seed) {
        $t = microtime(true);
        Character::query()->delete();
        User::query()->delete();
        $sim = new Sim($seed);
        $pop = Sim::population($n, $lo, $hi);
        $popXp0 = array_sum(array_map(fn ($c) => Sim::lifetimeXp($c), $pop));
        $p = (new Player(Sim::character(), $sim, 'pvp', pvpOpts($policy) + ['buyout' => [2210, 8]]))->run(PVP_CAP, 50);
        $runs[] = $p;
        $h = $sim->hours();

        // The marks never act, and since ADR-005 a defender that wins is paid
        // nothing, so their end levels are expected to equal their start levels.
        $popEnd = Character::whereKeyNot($p->c->id)->get();
        $lv = Sim::summary($popEnd->pluck('level')->all());
        $p->popEnd = ['maxLevel' => $popEnd->max('level'), 'medLevel' => $lv['median'],
            'gold' => $popEnd->sum('gold') - 100 * $n, 'xp' => $popEnd->sum(fn ($c) => Sim::lifetimeXp($c)) - $popXp0];
        Sim::emit($file, sprintf('%s N=%d L%d..%d seed=%d: population after: levels min/median/max %d/%s/%d; minted to it by the main\'s %d losses: %d gold, %d XP',
            $policy, $n, $lo, $hi, $seed, $popEnd->min('level'), Sim::fmt($lv['median'], 0), $popEnd->max('level'), $p->fights - $p->wins, $p->popEnd['gold'], $p->popEnd['xp']));
        Sim::emit($file, sprintf('%s N=%d L%d..%d seed=%d: end L%d at %.0f h · L at 24/168/720 h: %d/%d/%d · fights %d, wins %d (%.1f%%), KOs %d, halved wins %d · combat gold %d, work gold %d, re-roll spend %d (%d re-rolls), declined %d, no-target %d · XP combat %d / work %d · trains %d · refill energy %d, HP %d · buy-out at %s · wall %.0fs',
            $policy, $n, $lo, $hi, $seed, $p->c->fresh()->level, $h, $p->levelAtHour(24), $p->levelAtHour(168), $p->levelAtHour(720),
            $p->fights, $p->wins, 100 * $p->wins / max(1, $p->fights), $p->kos, $p->halvedWins,
            $p->goldCombat, $p->goldWork, $p->rerollSpend, $p->rerolls, $p->declined, $p->noTarget, $p->xpCombat, $p->xpWork, $p->trains,
            $p->refillEnergy, $p->refillHp, $p->buyoutAt === null ? 'never' : Sim::fmt($p->buyoutAt, 1).' h', microtime(true) - $t));
    }

    $med = fn (callable $f) => Sim::fmt(Sim::summary(array_map($f, $runs))['median']);
    $levels = fn (float $at) => implode('/', array_map(fn ($p) => $p->levelAtHour($at), $runs));
    $trapped = count(array_filter($runs, fn ($p) => $p->levelAtHour(168) <= $ref[168]));

    $rows = array_map(fn ($l) => ["L{$l}", pvpHours(array_map(fn ($p) => $p->levelAt[$l] ?? INF, $runs))], PVP_LEVELS);
    Sim::emit($file, "### {$policy} · N = {$n} · population levels {$lo}..{$hi} · ".count($runs).' seeds · cap '.PVP_CAP." h\n\n"
        .Sim::table(['level', 'hours: median (p10–p90) [runs reaching it]'], $rows)
        .sprintf("\n- population's highest level at the end, per seed: %s (it started at %d); XP the main's losses minted to it, per seed: %s\n", implode('/', array_map(fn ($p) => $p->popEnd['maxLevel'], $runs)), $hi, implode('/', array_map(fn ($p) => $p->popEnd['xp'], $runs)))
        .sprintf("- level at 24 h / 168 h / 720 h, per seed: %s · %s · %s (Work-only: L%d · L%d · L%d)\n- runs no better than Work-only at 168 h: %d/%d\n- medians per run: win %s%%, fights/h %s, combat gold/h %s, work gold/h %s, re-roll gold/h %s, halved-win share %s%%, capped (unpaid) win share %s%%, refill energy %s, refill HP %s, trains %s\n- catalogue buy-out (2,210 gold and L8) at, per seed: %s h\n",
            $levels(24), $levels(168), $levels(720), $ref[24], $ref[168], $ref[720], $trapped, count($runs),
            $med(fn ($p) => 100 * $p->wins / max(1, $p->fights)), $med(fn ($p) => $p->fights / $p->sim->hours()),
            $med(fn ($p) => $p->goldCombat / $p->sim->hours()), $med(fn ($p) => $p->goldWork / $p->sim->hours()), $med(fn ($p) => $p->rerollSpend / $p->sim->hours()),
            $med(fn ($p) => 100 * $p->halvedWins / max(1, $p->wins)), $med(fn ($p) => 100 * $p->cappedWins / max(1, $p->wins)), $med(fn ($p) => $p->refillEnergy), $med(fn ($p) => $p->refillHp), $med(fn ($p) => $p->trains),
            implode('/', array_map(fn ($p) => $p->buyoutAt === null ? '—' : Sim::fmt($p->buyoutAt, 0), $runs))));

    // Where the level-gap halving bites: XP rate and the halved share of wins per level band.
    $bands = [];
    foreach (PVP_BANDS as [$a, $b]) {
        $in = array_filter($runs, fn ($p) => isset($p->levelAt[$a], $p->levelAt[$b]));
        if ($in === []) {
            continue;
        }
        $need = array_sum(array_map(fn ($l) => 100 * $l, range($a, $b - 1)));
        $cell = fn (callable $f) => Sim::fmt(Sim::summary(array_map($f, $in))['median']);
        $sumBy = fn (Player $p, string $k) => array_sum(array_map(fn ($l) => $p->byLevel[$l][$k] ?? 0, range($a, $b - 1)));
        $bands[] = ["L{$a}→L{$b}", count($in), $cell(fn ($p) => $p->levelAt[$b] - $p->levelAt[$a]),
            $cell(fn ($p) => $need / max(1e-9, $p->levelAt[$b] - $p->levelAt[$a])),
            $cell(fn ($p) => 100 * $sumBy($p, 'xp') / $need),
            $cell(fn ($p) => 100 * $sumBy($p, 'wins') / max(1, $sumBy($p, 'fights'))),
            $cell(fn ($p) => 100 * $sumBy($p, 'halved') / max(1, $sumBy($p, 'wins'))),
            $cell(fn ($p) => $sumBy($p, 'gold') / max(1e-9, $p->levelAt[$b] - $p->levelAt[$a]))];
    }
    Sim::emit($file, "Per level band (median over the runs that crossed it):\n\n".Sim::table(
        ['band', 'runs', 'hours', 'XP/h', 'combat share of XP %', 'win %', 'halved share of wins %', 'combat gold/h'], $bands));
}

// One data file per test so tests can run in parallel. Names avoid "=", which
// Pest's --filter mishandles (it matched every "1b split s=..." test at once).
foreach ([5, 20, 100] as $n) {
    foreach (['naive', 'selective'] as $policy) {
        test("1c {$policy} pop{$n}", function () use ($policy, $n) {
            $file = "progression-pvp-{$policy}-pop{$n}.md";
            Sim::reset($file, "## 1c PvP-heavy: {$policy}, N = {$n}, population levels 1..10");
            pvpGroup($file, $policy, $n, 1, 10);
            expect(true)->toBeTrue();
        });
    }
}

// Narrows where the naive trap (N = 5) stops (N = 20), for the ADR-004 question.
test('1c naive pop10', function () {
    Sim::reset('progression-pvp-naive-pop10.md', '## 1c PvP-heavy: naive, N = 10, population levels 1..10');
    pvpGroup('progression-pvp-naive-pop10.md', 'naive', 10, 1, 10);
    expect(true)->toBeTrue();
});

test('1c ladder pop20', function () {
    Sim::reset('progression-pvp-ladder.md', '## 1c PvP-heavy: the rest of the policy ladder, N = 20, population levels 1..10');
    foreach (['naive+hp', 'best', 'trainer'] as $policy) {
        pvpGroup('progression-pvp-ladder.md', $policy, 20, 1, 10);
    }
    expect(true)->toBeTrue();
});

test('1c spread pop20', function () {
    Sim::reset('progression-pvp-spread.md', '## 1c PvP-heavy: sensitivity to the population level band, N = 20');
    foreach ([[1, 3], [1, 20]] as [$lo, $hi]) {
        foreach (['naive', 'selective'] as $policy) {
            pvpGroup('progression-pvp-spread.md', $policy, 20, $lo, $hi);
        }
    }
    expect(true)->toBeTrue();
});
