<?php

namespace Tests\Simulation;

use App\Models\Character;
use App\Services\ActivityService;
use App\Services\CombatResult;
use App\Services\CombatService;
use App\Services\GameActionException;
use App\Services\OpponentService;
use App\Services\TrainingService;
use App\Services\WorkService;
use Carbon\CarbonImmutable;

/**
 * One simulated player. The policy only decides what to click next; every
 * consequence comes from the real services. Policies (the report states them
 * as assumptions, not as predictions of real behaviour):
 *
 *  - work:  whenever idle with energy > 0, work the whole bar at the best
 *           occupation its level allows.
 *  - train: acts in 5-energy chunks. With trainShare 1.0 (the literal
 *           Train-heavy player) it trains every chunk and works only when the
 *           bar is full, i.e. only energy that Train cannot absorb (the
 *           ADR-002 §1 crossover, level 42+). With trainShare s < 1 it trains
 *           while Train's share of spent energy is <= s, else works the bar.
 *  - pvp:   whenever it can fight (HP at or above minHp of max, not
 *           hospitalized, not busy), take the held mark or reveal one through
 *           OpponentService, optionally re-roll it, and attack. Energy goes to
 *           `spend` (work | train | none) when `spendWhen` says so:
 *           cannotFight (naive: as soon as it cannot fight) or fullBar (only
 *           when regen would otherwise be wasted).
 *
 * A policy acts at every event: a regen tick, a session ending, its own or a
 * mark's hospital release. That is a player who is always watching; the
 * `awake` option limits it to a daily window.
 */
final class Player
{
    public const STATS = ['strength', 'defense', 'speed', 'dexterity'];

    /** @var array<int, float> level => hours since start when first reached */
    public array $levelAt = [];

    /** @var array<int, array<string, int>> level => state when first reached */
    public array $snapAt = [];

    /** @var array<int, array{fights: int, wins: int, gold: int, xp: int, halved: int}> combat totals by the main's level at the time of the fight */
    public array $byLevel = [];

    public int $fights = 0;

    public int $wins = 0;

    public int $kos = 0;

    public int $halvedWins = 0;

    /** Wins past the ADR-005 per-victim cap: fought, paid nothing. */
    public int $cappedWins = 0;

    public int $noTarget = 0;

    public int $declined = 0;

    public int $goldCombat = 0;

    public int $goldWork = 0;

    public int $rerollSpend = 0;

    public int $rerolls = 0;

    public int $xpCombat = 0;

    public int $xpWork = 0;

    public int $trainEnergy = 0;

    public int $workEnergy = 0;

    public int $trains = 0;

    public int $shifts = 0;

    public int $refillEnergy = 0;

    public int $refillHp = 0;

    public int $cappedTicks = 0;

    public int $hpLost = 0;

    public ?float $buyoutAt = null;

    public int $endGold = 0;

    public int $endXp = 0;

    public int $endLevel = 0;

    /** @var array<string, int|float> filled by the caller: the passive population's state after the run */
    public array $popEnd = [];

    public int $goldStart;

    public int $xpStart;

    private int $statIdx = 0;

    private int $lastLevel;

    private bool $lastNoTarget = false;

    /**
     * @param  array{minHp?: float, awake?: array{0: int, 1: int}, reroll?: (callable(Character, Character): bool), maxRerolls?: int, maxPrice?: (callable(Character): int), decline?: bool, spend?: string, spendWhen?: string, trainShare?: float, trainStats?: list<string>, buyout?: array{0: int, 1: int}}  $opt
     */
    public function __construct(public Character $c, public Sim $sim, public string $policy, public array $opt = [])
    {
        $c->refresh();
        $this->lastLevel = (int) $c->level;
        $this->levelAt[$this->lastLevel] = 0.0;
        $this->goldStart = (int) $c->gold;
        $this->xpStart = Sim::lifetimeXp($c);

        // Regen wasted: a tick that lands while the bar is already full.
        $sim->beforeTick = function () {
            if (Character::whereKey($this->c->id)->whereColumn('energy', '>=', 'max_energy')->exists()) {
                $this->cappedTicks++;
            }
        };
    }

    /**
     * Run until $maxHours of game time have passed or the level target is
     * reached. The window is half-open, [start, start + maxHours): nothing
     * acts at the deadline itself, so "per hour" means what the exploit
     * audit's lap count means (8 laps in 4 h, not 9).
     */
    public function run(float $maxHours, ?int $targetLevel = null): self
    {
        $deadline = $this->sim->start->addSeconds((int) round($maxHours * 3600));

        while (true) {
            $this->act();

            if ($targetLevel !== null && $this->c->level >= $targetLevel) {
                break;
            }

            $wake = $this->wakeAt();
            if ($wake->greaterThanOrEqualTo($deadline)) {
                $this->sim->advanceTo($deadline);
                $this->settle();
                break;
            }
            $this->sim->advanceTo($wake);
        }
        $this->snapshotEnd();

        return $this;
    }

    /** Snapshot taken when run() returns, so results survive the next seed deleting the world. */
    private function snapshotEnd(): void
    {
        $c = $this->c->fresh();
        [$this->endGold, $this->endXp, $this->endLevel] = [(int) $c->gold, Sim::lifetimeXp($c), (int) $c->level];
    }

    public function goldDelta(): int
    {
        $c = $this->c->fresh();

        return ($c ? (int) $c->gold : $this->endGold) - $this->goldStart;
    }

    public function xpDelta(): int
    {
        $c = $this->c->fresh();

        return ($c ? Sim::lifetimeXp($c) : $this->endXp) - $this->xpStart;
    }

    public function endLevel(): int
    {
        return (int) ($this->c->fresh()?->level ?? $this->endLevel);
    }

    /** The level held at $hours since start (from the level-up log). */
    public function levelAtHour(float $hours): int
    {
        $level = array_key_first($this->levelAt);
        foreach ($this->levelAt as $l => $h) {
            if ($h <= $hours) {
                $level = $l;
            }
        }

        return $level;
    }

    // -------------------------------------------------------------- policy

    public function act(): void
    {
        $this->settle();

        if (! $this->awake()) {
            return;
        }

        match ($this->policy) {
            'work' => ! $this->c->isBusy() && $this->c->energy > 0 ? $this->work() : null,
            'train' => $this->trainOrWork(),
            'pvp' => $this->pvp(),
        };

        $this->noteLevel();
    }

    private function trainOrWork(): void
    {
        $c = $this->c;
        if ($c->isBusy() || $c->energy < TrainingService::ENERGY_COST) {
            return;
        }

        $share = $this->opt['trainShare'] ?? 1.0;
        $spent = $this->trainEnergy + $this->workEnergy;
        $train = $share >= 1.0
            ? $c->energy < $c->max_energy               // literal: work only what Train cannot absorb
            : $this->trainEnergy <= $share * $spent;     // split: keep Train's share of energy at s

        $train ? $this->train() : $this->work();
    }

    private function pvp(): void
    {
        $this->fightLoop();

        $c = $this->c;
        $spend = $this->opt['spend'] ?? 'work';
        if ($spend === 'none' || $c->isBusy() || $c->energy <= 0) {
            return;
        }

        $when = ($this->opt['spendWhen'] ?? 'cannotFight') === 'fullBar'
            ? $c->energy >= $c->max_energy
            : $this->lastNoTarget || ! $this->canFight();

        if (! $when) {
            return;
        }

        if ($spend === 'train') {
            if ($c->energy >= TrainingService::ENERGY_COST) {
                $this->train();
            }
        } else {
            $this->work();
        }
    }

    private function canFight(): bool
    {
        $c = $this->c;
        $floor = max(0, (int) ceil(($this->opt['minHp'] ?? 0) * $c->max_health) - 1);

        return $c->health > $floor && ! $c->isHospitalized() && ! $c->isBusy();
    }

    private function fightLoop(): void
    {
        $this->lastNoTarget = false;
        $opp = app(OpponentService::class);

        while ($this->canFight()) {
            try {
                $mark = $this->reveal($opp);
            } catch (GameActionException) {
                $this->lastNoTarget = true;
                $this->noTarget++;

                return;
            }

            if ($mark === null) {
                $this->lastNoTarget = true;
                $this->declined++;

                return;
            }

            try {
                $this->fight($mark, attacking: true);
            } catch (GameActionException) {
                return;
            }
        }
    }

    /**
     * The held mark if one is still usable (free), else a reveal. Then pay for
     * re-rolls while the reject rule says so, the search's persisted re-roll
     * counter is under maxRerolls, and the price is affordable. With `decline`,
     * a mark still rejected after that is not fought (null).
     */
    private function reveal(OpponentService $opp): ?Character
    {
        $mark = $opp->current($this->c) ?? $opp->find($this->c);
        $this->c->refresh();

        $reject = $this->opt['reroll'] ?? null;
        $maxPrice = $this->opt['maxPrice'] ?? fn () => PHP_INT_MAX;
        while ($reject && $reject($this->c, $mark)
            && $this->c->opponent_rerolls < ($this->opt['maxRerolls'] ?? 0)
            && $this->c->gold >= $opp->cost($this->c)
            && $opp->cost($this->c) <= $maxPrice($this->c)) {
            $before = (int) $this->c->gold;
            try {
                $mark = $opp->find($this->c);
            } catch (GameActionException) {
                break; // no one else: the current mark stays revealed
            }
            $this->c->refresh();
            $this->rerollSpend += $before - (int) $this->c->gold;
            $this->rerolls++;
        }

        if ($reject && ($this->opt['decline'] ?? false) && $reject($this->c, $mark)) {
            return null;
        }

        return $mark;
    }

    /** One real fight, with the main as attacker or (for the amplifier case) as defender. */
    public function fight(Character $other, bool $attacking): CombatResult
    {
        $this->c->refresh();
        [$g0, $x0, $e0, $h0, $l0] = [(int) $this->c->gold, Sim::lifetimeXp($this->c), (int) $this->c->energy, (int) $this->c->health, (int) $this->c->level];

        $r = $attacking
            ? $this->sim->combat->resolve($this->c, $other)
            : $this->sim->combat->resolve($other, $this->c);

        $this->c->refresh();
        $me = $attacking ? 'attacker' : 'defender';
        $taken = array_sum(array_map(fn ($e) => $e['actor'] !== $me ? $e['damage'] : 0, $r->events));
        $this->hpLost += min($taken, $h0);

        $this->fights++;
        $this->byLevel[$l0] ??= ['fights' => 0, 'wins' => 0, 'gold' => 0, 'xp' => 0, 'halved' => 0];
        $this->byLevel[$l0]['fights']++;
        if ($r->winner->id === $this->c->id) {
            $gold = (int) $this->c->gold - $g0;
            $xp = Sim::lifetimeXp($this->c) - $x0;
            $this->wins++;
            $this->cappedWins += $r->rewardCapped ? 1 : 0;
            $this->kos += $r->knockout ? 1 : 0;
            $this->goldCombat += $gold;
            $this->xpCombat += $xp;
            $halved = $l0 > (int) $r->loser->level + CombatService::FARM_GAP ? 1 : 0;
            $this->halvedWins += $halved;
            $this->byLevel[$l0]['wins']++;
            $this->byLevel[$l0]['gold'] += $gold;
            $this->byLevel[$l0]['xp'] += $xp;
            $this->byLevel[$l0]['halved'] += $halved;
            if ($r->leveledUp) {
                $this->refillEnergy += (int) $this->c->energy - $e0;
                $this->refillHp += (int) $this->c->health - max(0, $h0 - $taken);
            }
        }
        $this->noteLevel();

        return $r;
    }

    public function work(): void
    {
        $r = app(WorkService::class)->start($this->c, Sim::bestOccupation((int) $this->c->level));
        $this->workEnergy += $r->energySpent;
        $this->shifts++;
        $this->c->refresh();
    }

    private function train(): void
    {
        $stats = $this->opt['trainStats'] ?? self::STATS;
        $e0 = (int) $this->c->energy;
        app(TrainingService::class)->start($this->c, $stats[$this->statIdx++ % count($stats)]);
        $this->c->refresh();
        $this->trainEnergy += $e0 - (int) $this->c->energy;
        $this->trains++;
    }

    /** What a page load does: resolve a due session through the one seam, and book the payout. */
    public function settle(): void
    {
        $this->c->refresh();
        [$e0, $h0] = [(int) $this->c->energy, (int) $this->c->health];

        $r = app(ActivityService::class)->resolvePending($this->c);
        $this->c->refresh();

        if ($r !== null && $r->type === 'work') {
            $this->goldWork += $r->goldEarned;
            $this->xpWork += $r->xpEarned;
            if ($r->leveledUp) {
                $this->refillEnergy += (int) $this->c->energy - $e0;
                $this->refillHp += (int) $this->c->health - $h0;
            }
        }

        $this->noteLevel();
    }

    private function noteLevel(): void
    {
        while ($this->lastLevel < $this->c->level) {
            $this->lastLevel++;
            $this->levelAt[$this->lastLevel] = $this->sim->hours();
            $this->snapAt[$this->lastLevel] = [
                'gold' => (int) $this->c->gold,
                'points' => $this->c->strength + $this->c->defense + $this->c->speed + $this->c->dexterity - 20,
                'trainEnergy' => $this->trainEnergy,
                'workEnergy' => $this->workEnergy,
                'wins' => $this->wins,
                'fights' => $this->fights,
            ];
        }

        // Could this character own the whole catalogue now (gold and level gate)?
        if ($this->buyoutAt === null && isset($this->opt['buyout'])
            && $this->c->gold >= $this->opt['buyout'][0] && $this->c->level >= $this->opt['buyout'][1]) {
            $this->buyoutAt = $this->sim->hours();
        }
    }

    // ---------------------------------------------------------------- time

    private function awake(): bool
    {
        if (! isset($this->opt['awake'])) {
            return true;
        }
        [$from, $to] = $this->opt['awake'];
        $h = $this->sim->now->hour;

        return $h >= $from && $h < $to;
    }

    public function wakeAt(): CarbonImmutable
    {
        $c = $this->c;
        $now = $this->sim->now;

        if (! $this->awake()) {
            $from = $this->opt['awake'][0];
            $wake = $now->setTime($from, 0);

            return $wake->greaterThan($now) ? $wake : $wake->addDay();
        }

        if ($c->isBusy()) {
            return CarbonImmutable::instance($c->activity_completes_at);
        }

        $t = $this->sim->nextTick();

        if ($this->policy === 'pvp') {
            if ($c->isHospitalized()) {
                $t = min($t, CarbonImmutable::instance($c->hospitalized_until));
            }
            if ($this->lastNoTarget) {
                // A human mark is revealable only once its release protection has passed (ADR-005).
                $protected = CombatService::RELEASE_PROTECTION_MINUTES;
                $release = Character::whereKeyNot($c->id)->where('is_bot', false)
                    ->where('hospitalized_until', '>', $now->subMinutes($protected))->min('hospitalized_until');
                if ($release !== null) {
                    $t = min($t, CarbonImmutable::parse($release)->addMinutes($protected));
                }
                $release = Character::whereKeyNot($c->id)->where('is_bot', true)
                    ->where('hospitalized_until', '>', $now)->min('hospitalized_until');
                if ($release !== null) {
                    $t = min($t, CarbonImmutable::parse($release));
                }
            }
        }

        return $t;
    }
}
