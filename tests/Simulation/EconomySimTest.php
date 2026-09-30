<?php

use App\Models\Character;
use App\Models\Item;
use App\Services\CombatService;
use Database\Seeders\ItemSeeder;
use Database\Seeders\OccupationSeeder;
use Tests\Simulation\Player;
use Tests\Simulation\Sim;

/*
|--------------------------------------------------------------------------
| Balance report 2026-09-29, item 3: gold flow (sources, sinks, best safe
| solo loop by level). Tables append to docs/balance/data/economy-*.md.
|--------------------------------------------------------------------------
| Fast run: php -dxdebug.mode=off vendor/bin/pest tests/Simulation/EconomySimTest.php
*/

beforeEach(function () {
    set_time_limit(0);
    $this->seed([OccupationSeeder::class, ItemSeeder::class]);
});

test('3a catalogue sink and Work-only buy-out time', function () {
    Sim::reset('economy-3a.md', '## 3a The market catalogue (the one-time sink) and how long Work-only takes to buy it');

    $rows = [];
    foreach (Character::FACTIONS as $faction) {
        $items = Item::whereNull('faction')->orWhere('faction', $faction)->get();
        $rows[] = [$faction, $items->count(), $items->sum('cost'), $items->max('min_level'),
            $items->groupBy('slot')->map(fn ($g) => $g->count())->toJson()];
    }
    Sim::emit('economy-3a.md', Sim::table(['faction', 'items', 'total cost', 'highest min_level', 'items per slot'], $rows));

    // How long until a Work-only character could own everything: gold >= total and level >= the highest gate.
    $total = Item::whereNull('faction')->orWhere('faction', 'faction_1')->sum('cost');
    $gate = Item::max('min_level');
    $sim = new Sim(101);
    $p = new Player(Sim::character(), $sim, 'work');
    $at = null;
    while ($at === null && $sim->hours() < 2000) {
        $p->run($sim->hours() + 1);
        $c = $p->c->fresh();
        if ($c->gold >= $total && $c->level >= $gate) {
            $at = $sim->hours();
        }
    }
    Sim::emit('economy-3a.md', sprintf("\nWork-only (always-on, spending nothing): owns enough gold for the whole %s catalogue (%d gold) and is level >= %d after %s. Level at that point: %d.\n",
        'faction_1', $total, $gate, Sim::hoursCell($at), $p->c->fresh()->level));

    expect(true)->toBeTrue();
});

test('3b best safe solo loop by level', function () {
    Sim::reset('economy-3b.md', "## 3b Gold per player-hour by level: PvP-first with Work in the gaps, against a passive population of honest peers (12-hour windows)\n");

    // Honest stat curve H(level): trained points a player splitting energy 50/50
    // between Train and Work (the 1b split policy) holds on reaching each level.
    // The literal Train-heavy player never levels (1b), so it cannot define a curve.
    $trainer = (new Player(Sim::character(), new Sim(101), 'train', ['trainShare' => 0.5]))->run(40_000, 36);
    $H = [1 => 0] + array_map(fn ($s) => $s['points'], $trainer->snapAt);
    Character::query()->delete();

    // Starting gold G(level): what a Work-only character (1a policy) holds on
    // reaching each level. Gold has no other use (3a), so a level-L main can
    // pay escalating re-rolls out of it; starting everyone at 100 gold would
    // make the re-roll price, not the fight, the binding constraint.
    $worker = (new Player(Sim::character(), new Sim(101), 'work'))->run(40_000, 30);
    $G = [1 => 100] + array_map(fn ($s) => $s['gold'], $worker->snapAt);
    Character::query()->delete();
    Sim::emit('economy-3b.md', 'H(L) = trained points on reaching L (1b split policy, train share 0.5): '.json_encode(array_intersect_key($H, array_flip([1, 5, 10, 15, 20, 25, 30, 35])))
        ."\n\nG(L) = gold a Work-only character holds on reaching L (every main starts with it): ".json_encode(array_intersect_key($G, array_flip([1, 5, 10, 20, 30])))."\n");

    $balanced = function (int $points): array {
        $q = intdiv($points, 4);

        return Sim::stats(5 + $q + $points % 4, 5 + $q, 5 + $q, 5 + $q);
    };

    $mains = [
        'Work-only (reference)' => fn ($L) => $balanced($H[$L]),
        'honest (balanced H(L)), best loop' => fn ($L) => $balanced($H[$L]),
        'honest, price-blind re-rolls (<= 10 a search)' => fn ($L) => $balanced($H[$L]),
        'untrained 5/5/5/5, best loop' => fn ($L) => Sim::stats(5, 5, 5, 5),
        'ceiling (one-shots any peer)' => fn ($L) => ['strength' => 1_000_000, 'defense' => 100_000, 'speed' => 100_000, 'dexterity' => 0, 'health' => 1_000_000, 'max_health' => 1_000_000],
    ];
    // The 1c "best" policy (fight at full HP, re-roll marks above its level,
    // decline one still above, work only when the bar is full), except that a
    // rich main re-rolls while one re-roll costs no more than the gold a win
    // pays at its own level (a policy valuation: 70 at L10, 170 at L30). An
    // uncapped main in a 5-peer pool paid 10,230 gold for one futile search.
    $best = ['minHp' => 1.0, 'reroll' => fn ($me, $mark) => $mark->level > $me->level, 'maxRerolls' => 16, 'decline' => true, 'spendWhen' => 'fullBar',
        'maxPrice' => fn ($me) => CombatService::GOLD_REWARD_BASE + CombatService::GOLD_REWARD_PER_LEVEL * $me->level];

    $allMint = 0;
    $allReroll = 0;
    foreach ([1, 5, 10, 20, 30] as $L) {
        $gpe = (int) Sim::bestOccupation($L)->gold_per_energy;
        [$lo, $hi] = [max(1, $L - 5), $L + 5];
        $rows = [];
        foreach ($mains as $label => $statsFor) {
            $work = str_starts_with($label, 'Work');
            foreach ($work ? [0] : [5, 20, 100] as $n) {
                $runs = [];
                foreach ($work ? [101] : Sim::SEEDS as $seed) {
                    Character::query()->delete();
                    $sim = new Sim($seed);
                    foreach (Sim::population($n, $lo, $hi) as $peer) {
                        Character::whereKey($peer->id)->update($balanced($H[$peer->level]));
                    }
                    $main = Sim::raiseTo(Sim::character(), $L);
                    Character::whereKey($main->id)->update($statsFor($L) + ['gold' => $G[$L]]);
                    $opt = match (true) {
                        str_starts_with($label, 'ceiling') => ['spendWhen' => 'fullBar'],
                        // gold is idle, so a rich main may ignore the price: up to 10 re-rolls (10,230 gold) a search
                        str_contains($label, 'price-blind') => ['maxRerolls' => 10, 'maxPrice' => fn () => PHP_INT_MAX] + $best,
                        default => $best,
                    };
                    $runs[] = (new Player($main->refresh(), $sim, $work ? 'work' : 'pvp', $work ? [] : $opt))->run(12);
                }
                foreach ($runs as $r) {
                    $allMint += $r->goldCombat;
                    $allReroll += $r->rerollSpend;
                }
                $cell = function (callable $f) use ($runs) {
                    $s = Sim::summary(array_map($f, $runs));

                    return count($runs) === 1 ? Sim::fmt($s['median']) : Sim::fmt($s['median']).' ('.Sim::fmt($s['p10']).'–'.Sim::fmt($s['p90']).')';
                };
                $rows[] = [$label, $work ? '—' : $n,
                    $cell(fn ($r) => $r->goldCombat / 12), $cell(fn ($r) => $r->goldWork / 12), $cell(fn ($r) => $r->rerollSpend / 12),
                    $cell(fn ($r) => $r->goldDelta() / 12), $cell(fn ($r) => $r->xpDelta() / 12),
                    $cell(fn ($r) => 100 * $r->wins / max(1, $r->fights)), $cell(fn ($r) => $r->fights / 12),
                    'L'.implode('/', array_map(fn ($r) => $r->endLevel(), $runs))];
            }
        }
        Sim::emit('economy-3b.md', "### Main starts at level {$L} with {$G[$L]} gold (peers: levels {$lo}–{$hi}, evenly spread, balanced H(level)). Best Work here: {$gpe} gold/energy = ".($gpe * 12)." gold/h, 12 XP/h\n\n".Sim::table(
            ['main', 'N', 'minted gold/h', 'work gold/h', 're-roll spend/h', 'net gold/h', 'XP/h', 'win %', 'fights/h', 'end level (per seed)'], $rows));
    }

    Sim::emit('economy-3b.md', sprintf("\nAll 3b runs: minted %d gold, re-roll spend %d gold, recurring-sink-to-mint ratio %.4f\n", $allMint, $allReroll, $allReroll / max(1, $allMint)));

    expect(true)->toBeTrue();
});
