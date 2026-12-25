<?php

use App\Models\Character;
use App\Models\CombatLog;
use App\Models\Item;
use App\Services\CombatService;
use App\Services\GameActionException;
use App\Services\MarketService;
use App\Services\WorkService;
use Carbon\CarbonImmutable;
use Database\Seeders\ItemSeeder;
use Database\Seeders\OccupationSeeder;
use Tests\Simulation\Player;
use Tests\Simulation\Sim;

/*
|--------------------------------------------------------------------------
| Balance report 2026-09-29, item 5: alt-ring and repeat-victim loops
| (exploit audit F-01 / F-04), re-measured with the real services.
|--------------------------------------------------------------------------
| Fast run: php -dxdebug.mode=off vendor/bin/pest tests/Simulation/AltRingSimTest.php
*/

beforeEach(function () {
    set_time_limit(0);
    $this->seed([OccupationSeeder::class, ItemSeeder::class]);
});

/** The exploit audit's forced main: acts first, one-shots a 100-HP alt, wins the tiebreak even if every swing whiffs. */
function ringForcedMain(): Character
{
    return Sim::character(['level' => 1, 'xp' => 0, 'gold' => 0, 'health' => 1000, 'max_health' => 1000,
        'strength' => 1000, 'defense' => 50, 'speed' => 50, 'dexterity' => 0]);
}

/** A plausible main: level 1 with 20 trained points (100 energy, about 8 h of Train at level 1). */
function ringModestMain(): Character
{
    return Sim::character(['strength' => 15, 'defense' => 10, 'speed' => 10, 'dexterity' => 5]);
}

function ringRow(string $label, int $k, float $hours, Player $p): array
{
    $c = $p->c->fresh();

    return [$label, $k, Sim::fmt($hours, 0).' h', $p->wins.'/'.$p->fights,
        Sim::fmt($p->goldCombat / $hours), Sim::fmt($p->goldWork / $hours),
        Sim::fmt($p->xpDelta() / $hours), 'L'.$c->level, $p->refillEnergy, $p->rerollSpend];
}

const RING_HEAD = ['main', 'alts k', 'window', 'wins/fights', 'minted gold/h', 'work gold/h', 'XP/h', 'end level', 'refill energy', 're-roll spend'];

test('5a ring of k passive level-1 alts', function () {
    Sim::reset('ring-5a.md', "## 5a Ring of k passive level-1 alts (default stats, never act)\n\nPolicy: reveal → attack → repeat until no one is out of hospital. `+work` = also works whenever it cannot fight.");

    // Cross-check against the audit's exact setup: forced main, no Work, 4 h, k = 5.
    $rows = [];
    foreach ([1, 2, 5, 10] as $k) {
        Character::query()->delete();
        $sim = new Sim(101);
        Sim::population($k, 1, 1);
        $p = (new Player(ringForcedMain(), $sim, 'pvp', ['spend' => 'none']))->run(4);
        $rows[] = ringRow('forced, no work (audit setup)', $k, 4, $p);
    }
    Sim::emit('ring-5a.md', "### 4-hour window, the audit's setup\n\n".Sim::table(RING_HEAD, $rows));

    foreach ([24, 72] as $hours) {
        $rows = [];
        foreach ([1, 2, 5, 10] as $k) {
            foreach (['forced +work' => 'ringForcedMain', 'modest +work' => 'ringModestMain'] as $label => $make) {
                $seedRows = [];
                foreach (Sim::SEEDS as $seed) {
                    Character::query()->delete();
                    $sim = new Sim($seed);
                    Sim::population($k, 1, 1);
                    $seedRows[] = (new Player($make(), $sim, 'pvp', ['buyout' => [2210, 8]]))->run($hours);
                }
                $g = Sim::summary(array_map(fn ($p) => $p->goldCombat / $hours, $seedRows));
                $x = Sim::summary(array_map(fn ($p) => $p->xpDelta() / $hours, $seedRows));
                $p = $seedRows[0];
                $rows[] = [$label, $k, "{$hours} h", $p->wins.'/'.$p->fights,
                    Sim::fmt($g['median']).' ('.Sim::fmt($g['p10']).'–'.Sim::fmt($g['p90']).')',
                    Sim::fmt($p->goldWork / $hours), Sim::fmt($x['median']).' ('.Sim::fmt($x['p10']).'–'.Sim::fmt($x['p90']).')',
                    'L'.$p->endLevel(), $p->refillEnergy, $p->rerollSpend,
                    Sim::pct($p->halvedWins / max(1, $p->wins)), Sim::pct($p->cappedWins / max(1, $p->wins)),
                    isset($p->levelAt[CombatService::FARM_GAP + 2]) ? Sim::fmt($p->levelAt[CombatService::FARM_GAP + 2], 1).' h' : '—',
                    implode('/', array_map(fn ($r) => $r->buyoutAt === null ? '—' : Sim::fmt($r->buyoutAt, 1), $seedRows))];
            }
        }
        Sim::emit('ring-5a.md', "### {$hours}-hour window, 3 seeds (median (p10–p90); other columns from seed 101)\n\n".Sim::table(
            array_merge(RING_HEAD, ['halved share of wins', 'capped (unpaid) share of wins', 'reached L'.(CombatService::FARM_GAP + 2).' (FARM_GAP passes the L1 alts) at', 'catalogue buy-out at, h (per seed)']), $rows));
    }

    expect(true)->toBeTrue();
});

test('5b two same-level accounts trading wins', function () {
    Sim::reset('ring-5b.md', '## 5b Two same-level accounts trading wins every 30 min (both 10/10/10/10, each owns an Iron Sword: the designated winner equips it, the loser unequips). Both Work in the gaps, never starting a shift that would overlap the next fight.');
    $hours = 48;
    $rows = [];

    foreach ([5, 10, 20] as $level) {
        foreach (Sim::SEEDS as $seed) {
            Character::query()->delete();
            $sim = new Sim($seed);
            $players = [];
            foreach ([0, 1] as $i) {
                $c = Sim::fighter($level, Sim::stats(10, 10, 10, 10), ['Iron Sword']);
                Character::whereKey($c->id)->update(['gold' => 0]);
                $players[$i] = new Player($c->refresh(), $sim, 'work');
            }
            $sword = Item::where('name', 'Iron Sword')->first();
            $designatedWins = 0;
            $end = $sim->start->addHours($hours);

            for ($fightAt = $sim->start, $i = 0; $fightAt->lessThan($end); $fightAt = $fightAt->addMinutes(30), $i++) {
                // Both work in the gap before this fight, never overlapping it.
                while (true) {
                    foreach ($players as $pl) {
                        $pl->settle();
                        $c = $pl->c;
                        if (! $c->isBusy() && $c->energy > 0 && $sim->now->addSeconds(WorkService::durationFor($c->level))->lessThanOrEqualTo($fightAt)) {
                            $pl->work();
                        }
                    }
                    $next = min($players[0]->wakeAt(), $players[1]->wakeAt(), $fightAt);
                    if ($next->greaterThanOrEqualTo($fightAt)) {
                        $sim->advanceTo($fightAt);
                        break;
                    }
                    $sim->advanceTo($next);
                }

                [$w, $l] = $i % 2 === 0 ? [$players[0], $players[1]] : [$players[1], $players[0]];
                $w->settle();
                $l->settle();
                app(MarketService::class)->equip($w->c, $sword);
                app(MarketService::class)->unequip($l->c, $sword);
                try {
                    $r = $w->fight($l->c, attacking: true);
                    $designatedWins += $r->winner->id === $w->c->id ? 1 : 0;
                } catch (GameActionException) {
                    // a surprise loss last lap left the roles crossed; this lap is lost
                }
            }
            $sim->advanceTo($end);

            foreach ($players as $j => $pl) {
                $pl->settle();
                $rows[] = ["L{$level}", $seed, $j === 0 ? 'A' : 'B', $designatedWins.'/'.$i,
                    Sim::fmt($pl->goldCombat / $hours), Sim::fmt($pl->goldWork / $hours), Sim::fmt($pl->goldDelta() / $hours),
                    Sim::fmt($pl->xpDelta() / $hours), 'L'.$pl->c->fresh()->level];
            }
        }
    }

    Sim::emit('ring-5b.md', "### {$hours}-hour window per seed\n\n".Sim::table(
        ['start', 'seed', 'player', 'designated wins', 'minted gold/h', 'work gold/h', 'net gold/h', 'XP/h', 'end level'], $rows));

    expect(true)->toBeTrue();
});

test('5c level-up refill amplifier: main defends mid-shift', function () {
    Sim::reset('ring-5c.md', "## 5c Level-up refill amplifier (forced main + 5 passive level-1 alts, 24 h)\n\n- attack-mode: the 5a `+work` policy.\n- defend-mode: the main starts a shift whenever it is idle with energy, and every alt that is out of hospital attacks it at once (resolve(alt, main); the UI would need that alt's reveal to land on the main). The main wins as defender (unpaid since ADR-005), so no level-up refill can come from those wins.");
    $hours = 24;
    $rows = [];

    foreach (['attack-mode', 'defend-mode'] as $mode) {
        Character::query()->delete();
        $sim = new Sim(101);
        $alts = Sim::population(5, 1, 1);
        $p = new Player(ringForcedMain(), $sim, 'pvp');

        if ($mode === 'attack-mode') {
            $p->run($hours);
        } else {
            $end = $sim->start->addHours($hours);
            while ($sim->now->lessThan($end)) {
                $p->settle();
                if (! $p->c->isBusy() && $p->c->energy > 0) {
                    $p->work();
                }
                foreach ($alts as $alt) {
                    $alt->refresh();
                    $p->c->refresh();
                    if (! $alt->isHospitalized() && ! $p->c->isHospitalized() && $alt->health > 0) {
                        $p->fight($alt, attacking: false);
                    }
                }
                $release = Character::whereKeyNot($p->c->id)->where('hospitalized_until', '>', $sim->now)->min('hospitalized_until');
                $next = min($p->wakeAt(), $sim->nextTick(), $release ? CarbonImmutable::parse($release) : $end, $end);
                $sim->advanceTo($next);
            }
            $p->settle();
        }

        $rows[] = [$mode, $p->wins.'/'.$p->fights, Sim::fmt($p->goldCombat / $hours), Sim::fmt($p->goldWork / $hours),
            Sim::fmt($p->xpCombat / $hours), Sim::fmt($p->xpWork / $hours), $p->refillEnergy, $p->workEnergy, 'L'.$p->c->fresh()->level];
    }

    Sim::emit('ring-5c.md', Sim::table(['mode', 'wins/fights', 'minted gold/h', 'work gold/h', 'combat XP/h', 'work XP/h', 'refill energy', 'energy worked', 'end level'], $rows));

    expect(true)->toBeTrue();
});

test('5d repeat victim: level-20 griefer and a level-1 newcomer', function () {
    Sim::reset('ring-5d.md', "## 5d Repeat victim (12 h). Griefer = the audit's forced level-20 character; newcomer = fresh level-1. Hospital share is sampled at every regen tick.");
    $hours = 12;
    $rows = [];

    foreach (['alone (2 characters)' => 0, 'plus 4 strong level-20 bystanders, re-roll up to 5 times for the newcomer' => 4] as $label => $bystanders) {
        foreach (Sim::SEEDS as $seed) {
            Character::query()->delete();
            $sim = new Sim($seed);
            $griefer = Sim::character(['level' => 20, 'gold' => 1000, 'health' => 1000, 'max_health' => 1000,
                'strength' => 1000, 'defense' => 50, 'speed' => 50]);
            $newcomer = Sim::character();
            for ($b = 0; $b < $bystanders; $b++) {
                Sim::raiseTo(Sim::character(Sim::stats(60, 60, 60, 60)), 20);
            }
            $p = new Player($griefer, $sim, 'pvp', ['spend' => 'none', 'maxRerolls' => 5,
                'reroll' => fn ($me, $mark) => $mark->id !== $newcomer->id && ! $newcomer->fresh()->isHospitalized()]);
            $samples = 0;
            $hosp = 0;
            $sim->beforeTick = function () use ($newcomer, &$samples, &$hosp) {
                $samples++;
                $hosp += $newcomer->fresh()->isHospitalized() ? 1 : 0;
            };
            $p->run($hours);
            $newcomerLosses = CombatLog::where('defender_id', $newcomer->id)->where('winner_id', $griefer->id)->count();
            $rows[] = [$label, $seed, Sim::pct($hosp / max(1, $samples)), $newcomerLosses, Sim::fmt($p->goldCombat / $hours),
                Sim::fmt($p->xpCombat / $hours), $p->rerollSpend, $newcomer->fresh()->gold];
        }
    }

    Sim::emit('ring-5d.md', Sim::table(['world', 'seed', 'newcomer hospitalized', 'newcomer losses', 'griefer minted gold/h', 'griefer XP/h', 're-roll spend', 'newcomer gold after'], $rows));

    expect(true)->toBeTrue();
});
