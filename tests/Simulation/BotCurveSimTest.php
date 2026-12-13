<?php

use App\Models\Character;
use App\Services\CombatService;
use App\Services\OpponentService;
use Database\Seeders\ItemSeeder;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Simulation\BotCurve;
use Tests\Simulation\Sim;

/*
|--------------------------------------------------------------------------
| ADR-006 Action Item 2 / 10: the passive-bot stat table (2026-12-13).
|--------------------------------------------------------------------------
| Reference players (BotCurve::reference: level N, 2(N-1) Train sessions
| alternating strength/defense, gear bought greedily from the seeded ADR-007
| catalogue with the gold of 20 energy and the bot wins of each level) attack
| bots that carry raw stats only. Fights run through the real CombatService
| with seeded Mt19937 (seeds 101/202/303). The HP search and the sensitivity
| table use the real private simulate() (test 0 proves it is identical to
| resolve() per seed); the headline grids and the newcomer check use resolve().
| The reveal shares in test D use the real OpponentService::find().
|
| Not part of phpunit.xml. Run by path:
|   php -dxdebug.mode=off vendor/bin/pest tests/Simulation/BotCurveSimTest.php
| BC_N = fights per seed per resolve() cell (default 700, so 2,100 per cell).
| Data: docs/balance/data/bot-curve-2026-12-13-*.md
| Report: docs/balance/bot-curve-2026-12-13.md
*/

const BC_PREFIX = 'bot-curve-2026-12-13-';
const BC_SEARCH_N = 400; // per seed, fast path

beforeEach(function () {
    set_time_limit(0);
    $this->seed([ItemSeeder::class]);
});

function bcEff(Character $c): string
{
    return implode('/', app(CombatService::class)->effectiveStats($c)).' hp'.$c->max_health;
}

function bcPct(array $r): string
{
    return Sim::pct($r['k'] / $r['n']);
}

/** Fast-path rate of $player against the $curve bot of level $b. */
function bcFast(Character $player, string $curve, int $b, int $n = 300): array
{
    return BotCurve::fastRate($player, $b, BotCurve::line($curve, $b), $n);
}

test('0 fast path equals resolve per seed', function () {
    $rows = [];
    foreach ([[6, 'natural', 6], [3, 'evasive', 3], [10, 'natural', 11]] as [$L, $curve, $b]) {
        $p = BotCurve::reference($L);
        $line = BotCurve::stats($curve, $b) + ['max_health' => 100 + 10 * ($b - 1)];
        $bot = BotCurve::bot($b, $line);
        foreach (BotCurve::SEEDS as $seed) {
            $fast = BotCurve::fastRate($p, $b, $line, 200, [$seed]);
            $real = (new Sim($seed))->duels($p, $bot, 200);
            $rows[] = ["L{$L} v {$curve} L{$b}", $seed, $fast['k'], $real['atkWins']];
            expect($fast['k'])->toBe($real['atkWins']);
        }
    }
    Sim::reset(BC_PREFIX.'equivalence.md', '## 0 simulate() via reflection vs resolve(): attacker wins out of 200, same seed (must be equal)');
    Sim::emit(BC_PREFIX.'equivalence.md', Sim::table(['cell', 'seed', 'simulate() wins', 'resolve() wins'], $rows));
});

test('A reference players and the HP search', function () {
    $file = BC_PREFIX.'reference.md';
    Sim::reset($file, '## Reference player by level (deterministic: no RNG)');
    $rows = [];
    for ($L = 1; $L <= 13; $L++) {
        foreach (Character::FACTIONS as $f) {
            $g = BotCurve::gear($L, $f);
            $t = BotCurve::trained($L);
            $rows[] = [$L, $f, $t['sessions'].' ('.implode('/', $t['stats']).')', $g['gold_earned'], $g['gold_spent'],
                implode(', ', $g['items']), implode('/', $g['sum']), bcEff(BotCurve::reference($L, $f))];
        }
    }
    Sim::emit($file, Sim::table(['level', 'faction', 'Train sessions (base str/def/spd/dex)', 'gold earned to date', 'gold spent on gear', 'worn', 'gear Σ', 'effective str/def/spd/dex, max HP'], $rows));

    $file = BC_PREFIX.'search.md';
    Sim::reset($file, '## A HP search: the integer max_health whose win rate for the faction_1 reference at the same level is closest to 62.5% ('.BC_SEARCH_N.' fights x 3 seeds per probe, simulate() path). Strength/defense/speed/dexterity come from the curve formula.');
    $solved = [];
    foreach (array_keys(BotCurve::CURVES) as $curve) {
        $rows = [];
        for ($L = 1; $L <= 12; $L++) {
            $p = BotCurve::reference($L);
            $stats = BotCurve::stats($curve, $L);
            [$hp, $rate] = BotCurve::solveHp($p, $L, $stats, BC_SEARCH_N);
            $solved[$curve][$L] = $hp;
            $nb = fn (int $h) => bcPct(BotCurve::fastRate($p, $L, $stats + ['max_health' => $h], BC_SEARCH_N));
            $rows[] = [$L, implode('/', $stats), $hp, Sim::pct($rate), $hp > 1 ? $nb($hp - 1) : '�', $nb($hp + 1),
                $L > 1 ? sprintf('%+d', $hp - $solved[$curve][$L - 1]) : '�', 100 + 10 * ($L - 1)];
        }
        Sim::emit($file, "### {$curve}

".Sim::table(['level', 'bot str/def/spd/dex (formula)', 'solved HP', 'rate', 'rate at HP-1', 'rate at HP+1', 'HP step from previous level', 'LevelingService HP at L'], $rows));
    }
    Sim::emit($file, "Pinned in BotCurve::HP:\n\n```php\n".var_export($solved, true)."\n```");

    expect($solved)->toBe(BotCurve::HP);
});

test('B win-rate grid through resolve()', function () {
    $file = BC_PREFIX.'grid.md';
    $n = (int) (getenv('BC_N') ?: 700);
    Sim::reset($file, "## B Reference player (attacker) vs bot at gap -2..+2, real resolve(), full HP, {$n} fights x 3 seeds per cell: pooled rate [Wilson 95%] (seed range)");

    foreach (array_keys(BotCurve::CURVES) as $curve) {
        $bots = [];
        for ($b = 1; $b <= 12; $b++) {
            $bots[$b] = BotCurve::bot($b, BotCurve::line($curve, $b), Character::FACTIONS[$b % 2]);
        }
        $f1Eff = [];
        foreach (Character::FACTIONS as $faction) {
            $rows = [];
            $extra = [];
            for ($N = 1; $N <= 12; $N++) {
                $p = BotCurve::reference($N, $faction);
                $eff = bcEff($p);
                if ($faction === 'faction_1') {
                    $f1Eff[$N] = $eff;
                } elseif ($f1Eff[$N] === $eff) {
                    continue; // identical effective stats and HP: identical fights under the same seeds
                }
                $row = [$N, $eff];
                foreach ([-2, -1, 0, 1, 2] as $g) {
                    $b = $N + $g;
                    if ($b < 1 || $b > 12) {
                        $row[] = '—';

                        continue;
                    }
                    $pool = Sim::duelSeeds(BotCurve::SEEDS, $p, $bots[$b], $n);
                    $row[] = Sim::rateCell($pool);
                    if ($g === 0) {
                        $extra[] = [$N, Sim::pct($pool['kos'] / $pool['n']), Sim::distCell($pool['rounds']),
                            Sim::pct($pool['atkMiss'] / max(1, $pool['atkSwings'])), Sim::pct($pool['atkDodged'] / max(1, $pool['atkSwings'])),
                            Sim::distCell($pool['atkHpLost'])];
                    }
                }
                $rows[] = $row;
            }
            if ($rows === []) {
                Sim::emit($file, "### {$curve} curve, {$faction}\n\nEvery level has the same effective stats and HP as faction_1, so every cell is identical to the faction_1 table.");

                continue;
            }
            Sim::emit($file, "### {$curve} curve, {$faction}".($faction === 'faction_2' ? ' (only levels whose effective stats differ from faction_1)' : '')."\n\n"
                .Sim::table(['N', 'reference effective', 'vs bot N-2', 'vs bot N-1', 'vs bot N (same)', 'vs bot N+1', 'vs bot N+2'], $rows));
            Sim::emit($file, "Same-level fights, {$curve}, {$faction}: KO share, rounds, the reference's miss and dodged share of its swings, HP the reference lost\n\n"
                .Sim::table(['N', 'KO share', 'rounds median (p10–p90)', 'reference swings missed', 'reference swings dodged', 'reference HP lost median (p10–p90)'], $extra));
        }

        // A fresh character: level 1, 5/5/5/5, 100 HP, no gear, no Train.
        $bare = Sim::fighter(1, Sim::stats(5, 5, 5, 5));
        $rows = [];
        foreach ([1, 2, 3] as $b) {
            $rows[] = ["L{$b} bot ".implode('/', BotCurve::line($curve, $b)), Sim::rateCell(Sim::duelSeeds(BotCurve::SEEDS, $bare, $bots[$b], $n))];
        }
        Sim::emit($file, "Fresh level-1 character (5/5/5/5, 100 HP, no gear, no Train) vs the {$curve} bots\n\n".Sim::table(['bot', 'fresh character wins'], $rows));
    }
    expect(true)->toBeTrue();
});

test('C sensitivity of the reference assumptions (simulate() path)', function () {
    $file = BC_PREFIX.'sensitivity.md';
    $n = BC_SEARCH_N;
    Sim::reset($file, "## C Sensitivity: same-level / one-lower win rate when one reference assumption moves ({$n} fights x 3 seeds per cell, simulate() path; faction_1)");
    $variants = [
        'reference' => [1.0, 'strdef', true],
        'Train x0.75' => [0.75, 'strdef', true],
        'Train x1.25' => [1.25, 'strdef', true],
        'Train x0' => [0.0, 'strdef', true],
        'Train split over 4 stats' => [1.0, 'even', true],
        'no gear' => [1.0, 'strdef', false],
    ];
    foreach (array_keys(BotCurve::CURVES) as $curve) {
        $rows = [];
        for ($N = 1; $N <= 12; $N++) {
            $row = [$N];
            foreach ($variants as [$scale, $split, $geared]) {
                $p = BotCurve::reference($N, 'faction_1', $scale, $split, $geared);
                $same = bcPct(bcFast($p, $curve, $N, $n));
                $row[] = $N > 1 ? $same.' / '.bcPct(bcFast($p, $curve, $N - 1, $n)) : $same.' / —';
            }
            $rows[] = $row;
        }
        Sim::emit($file, "### {$curve}\n\n".Sim::table(['N', ...array_keys($variants)], $rows));
    }

    // Option for the owner, not the table: a level-1 row tuned to the fresh, ungeared character.
    $bare = Sim::fighter(1, Sim::stats(5, 5, 5, 5));
    $dagger = BotCurve::reference(1);
    $stats = Sim::stats(5, 5, 5, 5);
    [$hp] = BotCurve::solveHp($bare, 1, $stats, $n);
    $line = $stats + ['max_health' => $hp];
    $rows = [];
    foreach (['fresh character (no gear)' => $bare, 'reference L1 (Rusty Dagger)' => $dagger] as $who => $c) {
        $rows[] = [$who, bcPct(BotCurve::fastRate($c, 1, $line, $n)), bcPct(bcFast($c, 'natural', 1, $n)), bcPct(bcFast($c, 'natural', 2, $n))];
    }
    Sim::emit($file, '### Option: a level-1 row tuned to the fresh character ('.implode('/', $line).")\n\n"
        .Sim::table(['attacker', 'vs that L1 row', 'vs natural L1', 'vs natural L2'], $rows));
    expect(true)->toBeTrue();
});

test('D what the window reveals (real OpponentService::find())', function () {
    $file = BC_PREFIX.'window.md';
    $m = (int) (getenv('BC_REVEALS') ?: 600);
    $sim = new Sim(101); // seeds SQLite RANDOM() for inRandomOrder() (seed + 1,000,003)
    Sim::reset($file, '## D Reveal shares under LEVEL_WINDOW='.OpponentService::LEVEL_WINDOW.', MIN_ELIGIBLE_MARKS='.OpponentService::MIN_ELIGIBLE_MARKS
        ." with 36 bots (3 per level, L1-12) and no other players: {$m} free reveals per row through the real find(); expected win per reveal uses the simulate() path (300 x 3 per gap)");

    $bots = [];
    for ($b = 1; $b <= 12; $b++) {
        for ($k = 0; $k < 3; $k++) {
            $bots[$b][] = BotCurve::bot($b, BotCurve::line('natural', $b), Character::FACTIONS[$k % 2]);
        }
    }
    $seeker = Sim::character(['faction' => 'faction_1']);
    $pick = new Randomizer(new Mt19937(4242));
    $all = collect($bots)->flatten()->pluck('id')->all();

    $scenarios = [
        'all 36 available' => fn (int $N) => [],
        'own-level bots hospitalized' => fn (int $N) => collect($bots[$N] ?? [])->pluck('id')->all(),
        'a random third hospitalized' => fn (int $N) => array_slice($pick->shuffleArray($all), 0, 12),
    ];

    foreach ($scenarios as $label => $hospitalized) {
        $rows = [];
        for ($N = 1; $N <= 16; $N++) {
            Character::whereIn('id', $all)->update(['hospitalized_until' => null]);
            $out = $hospitalized($N);
            if ($out !== []) {
                Character::whereIn('id', $out)->update(['hospitalized_until' => now()->addMinutes(30)]);
            }
            Character::whereKey($seeker->id)->update(['level' => $N, 'opponent_id' => null, 'opponent_rerolls' => 0]);

            $byGap = [];
            for ($i = 0; $i < $m; $i++) {
                $mark = app(OpponentService::class)->find($seeker);
                $byGap[$mark->level - $N] = ($byGap[$mark->level - $N] ?? 0) + 1;
                Character::whereKey($seeker->id)->update(['opponent_id' => null]);
            }
            ksort($byGap);

            $p = BotCurve::reference($N);
            $exp = ['natural' => 0.0, 'evasive' => 0.0];
            foreach ($byGap as $g => $count) {
                foreach ($exp as $curve => $_) {
                    $r = bcFast($p, $curve, $N + $g);
                    $exp[$curve] += $count / $m * $r['k'] / $r['n'];
                }
            }
            $rows[] = [$N, 36 - count($out), collect($byGap)->map(fn ($c, $g) => sprintf('%+d: %s', $g, Sim::pct($c / $m)))->implode(', '),
                max(array_map('abs', array_keys($byGap))), Sim::pct($exp['natural']), Sim::pct($exp['evasive'])];
            $p->delete();
        }
        Sim::emit($file, "### {$label}\n\n".Sim::table(['seeker level', 'bots eligible', 'share of reveals by gap (bot level - seeker level)', 'widest gap seen', 'expected win per reveal, natural', 'expected win per reveal, evasive'], $rows));
    }
    expect(true)->toBeTrue();
});
