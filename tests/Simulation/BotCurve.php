<?php

namespace Tests\Simulation;

use App\Models\Character;
use App\Models\Item;
use App\Services\CombatService;
use App\Services\LevelingService;
use App\Services\TrainingService;
use Random\Engine\Mt19937;
use Random\Randomizer;
use ReflectionMethod;

/**
 * ADR-006 Action Item 2: the passive-bot stat curve (docs/balance/bot-curve-2026-12-13.md).
 *
 * Two things live here, both assumptions of the simulation, not game rules:
 *  - the REFERENCE PLAYER at level N (Train sessions, and the gear its gold buys
 *    from the seeded ADR-007 catalogue, bought greedily as it levels);
 *  - the CANDIDATE BOT CURVE, as a formula of level, so the table is a smooth
 *    function and not per-level noise fitting.
 *
 * Fights: the search uses CombatService::simulate() through reflection (the real
 * private method, same Randomizer, no DB writes) because it is ~100x faster;
 * every reported number is re-measured through the real resolve(). Test 0 of
 * BotCurveSimTest pins that the two paths give identical winners per seed.
 */
final class BotCurve
{
    /** Combat seeds (house convention, Sim::SEEDS). */
    public const SEEDS = [101, 202, 303];

    /** Train sessions per level gained (2 = one 10-energy block per level). */
    public const TRAIN_PER_LEVEL = 2;

    /** Work energy per level gained (the other half of the 20-energy budget). */
    public const WORK_ENERGY_PER_LEVEL = 10;

    /** Starting purse (characters.gold default). */
    public const START_GOLD = 100;

    /**
     * The two candidate curves. Strength/defense/speed/dexterity are formulas
     * of level (x = L - 1, rounded half up); max_health is the per-level dial,
     * solved by bisection in test A of BotCurveSimTest against the reference
     * player (not forced monotone: natural L9 sits 3 below L8, see the report). HP lists below are that solution, pinned
     * so the seeder table is a literal; test A fails if the search drifts.
     *
     *  natural: looks like a player of its level (stats track the reference
     *           player's trend, 5 dexterity, HP near the LevelingService curve).
     *  evasive: glass cannon: 0 defense, strength 30 above the natural defense
     *           trend, dexterity 150 (the 75% DODGE_CAP), tiny HP. Fights are
     *           mostly dodge luck, which is what flattens the level slope.
     */
    public const CURVES = [
        'natural' => ['str' => [7, 2.2], 'def' => [5, 1.45], 'spd' => [6, 0.36], 'dex' => [5, 0]],
        'evasive' => ['str' => [35, 1.45], 'def' => [0, 0], 'spd' => [6, 0.36], 'dex' => [150, 0]],
    ];

    /** @var array<string, array<int, int>> curve => [level => max_health] (from test A) */
    public const HP = [
        'natural' => [1 => 98, 2 => 114, 3 => 122, 4 => 127, 5 => 136, 6 => 152, 7 => 174, 8 => 183, 9 => 180, 10 => 190, 11 => 192, 12 => 201],
        'evasive' => [1 => 6, 2 => 7, 3 => 9, 4 => 9, 5 => 12, 6 => 14, 7 => 20, 8 => 23, 9 => 27, 10 => 29, 11 => 33, 12 => 41],
    ];

    /** The four stats of a curve at a level (no HP). @return array{strength: int, defense: int, speed: int, dexterity: int} */
    public static function stats(string $curve, int $level): array
    {
        $c = self::CURVES[$curve];
        $f = fn (array $ab) => (int) round($ab[0] + $ab[1] * ($level - 1));

        return ['strength' => $f($c['str']), 'defense' => $f($c['def']), 'speed' => $f($c['spd']), 'dexterity' => $f($c['dex'])];
    }

    /** @return array{strength: int, defense: int, speed: int, dexterity: int, max_health: int} */
    public static function line(string $curve, int $level): array
    {
        return self::stats($curve, $level) + ['max_health' => self::HP[$curve][$level]];
    }

    /** @return array<int, list<int>> level => [strength, defense, speed, dexterity, max_health] */
    public static function table(string $curve): array
    {
        $out = [];
        for ($l = 1; $l <= 12; $l++) {
            $out[$l] = array_values(self::line($curve, $l));
        }

        return $out;
    }

    // ------------------------------------------------------- reference player

    /**
     * Base stats after Train. $scale multiplies the session count (sensitivity);
     * $split 'strdef' alternates strength/defense (the report's trainer policy),
     * 'even' rotates all four stats.
     *
     * @return array{sessions: int, stats: array{strength: int, defense: int, speed: int, dexterity: int}}
     */
    public static function trained(int $level, float $scale = 1.0, string $split = 'strdef'): array
    {
        $sessions = (int) round(self::TRAIN_PER_LEVEL * ($level - 1) * $scale);
        $order = $split === 'even' ? Player::STATS : ['strength', 'defense'];
        $stats = Sim::stats(5, 5, 5, 5);
        for ($i = 0; $i < $sessions; $i++) {
            $stats[$order[$i % count($order)]] += TrainingService::STAT_GAIN;
        }

        return ['sessions' => $sessions, 'stats' => $stats];
    }

    /** Gold earned while at level l: bot wins worth 100l XP pay exactly 50l gold, plus the Work block. */
    public static function goldAtLevel(int $l): int
    {
        // wins = 100l / (XP_BASE + XP_PER_LEVEL l); gold = wins x (GOLD_BASE + GOLD_PER_LEVEL l).
        $xpPerWin = CombatService::XP_BASE + CombatService::XP_PER_LEVEL * $l;
        $goldPerWin = CombatService::GOLD_REWARD_BASE + CombatService::GOLD_REWARD_PER_LEVEL * $l;
        $combat = (int) round(app(LevelingService::class)->threshold($l) / $xpPerWin * $goldPerWin);

        return $combat + self::WORK_ENERGY_PER_LEVEL * $l; // best job's gold_per_energy = its level
    }

    /**
     * The gear a player of $faction holds on reaching $level, buying greedily on
     * arrival at each level with the gold earned so far: per slot (weapon, body,
     * head, shield), the affordable item with the most strength+defense (then
     * speed, dexterity, cheapest) that beats what it wears. Nothing is resold.
     *
     * @return array{items: list<string>, gold_earned: int, gold_spent: int, sum: array<string, int>}
     */
    public static function gear(int $level, string $faction): array
    {
        $gold = self::START_GOLD;
        $earned = self::START_GOLD;
        $worn = [];
        $value = fn (Item $i) => [$i->strength_delta + $i->defense_delta, $i->speed_delta, $i->dexterity_delta, -$i->cost];

        for ($l = 1; $l <= $level; $l++) {
            if ($l > 1) {
                $g = self::goldAtLevel($l - 1);
                $gold += $g;
                $earned += $g;
            }
            $pool = Item::where('min_level', '<=', $l)
                ->where(fn ($q) => $q->whereNull('faction')->orWhere('faction', $faction))->get();
            do {
                $bought = false;
                foreach (['weapon', 'body', 'head', 'shield'] as $slot) {
                    $best = $pool->where('slot', $slot)->where('cost', '<=', $gold)
                        ->filter(fn ($i) => ! isset($worn[$slot]) || $value($i) > $value($worn[$slot]))
                        ->sort(fn ($a, $b) => $value($b) <=> $value($a))->first();
                    if ($best) {
                        $worn[$slot] = $best;
                        $gold -= $best->cost;
                        $bought = true;
                    }
                }
            } while ($bought);
        }

        $sum = ['strength' => 0, 'defense' => 0, 'speed' => 0, 'dexterity' => 0];
        foreach ($worn as $i) {
            foreach ($sum as $k => $_) {
                $sum[$k] += $i->{$k.'_delta'};
            }
        }

        return ['items' => array_values(array_map(fn ($i) => $i->name, $worn)), 'gold_earned' => $earned,
            'gold_spent' => $earned - $gold, 'sum' => $sum];
    }

    /** A real, geared, trained reference player row (gear through the real MarketService). */
    public static function reference(int $level, string $faction = 'faction_1', float $scale = 1.0, string $split = 'strdef', bool $geared = true): Character
    {
        return Sim::fighter($level, self::trained($level, $scale, $split)['stats'],
            $geared ? self::gear($level, $faction)['items'] : [], $faction);
    }

    /** A real bot row: raw stats, level written directly (as BotSeeder does), no items, full HP. */
    public static function bot(int $level, array $line, string $faction = 'faction_2'): Character
    {
        return Sim::character(['faction' => $faction, 'level' => $level,
            'health' => $line['max_health']] + $line);
    }

    // ------------------------------------------------------------ fast path

    /**
     * Attacker win rate over $n fights per seed through the real private
     * simulate() (no persistence). The bot is an unsaved in-memory Character.
     *
     * @return array{k: int, n: int}
     */
    public static function fastRate(Character $player, int $botLevel, array $line, int $n, array $seeds = self::SEEDS): array
    {
        $bot = new Character;
        $bot->forceFill(['level' => $botLevel, 'health' => $line['max_health']] + $line);
        $bot->setRelation('characterItems', collect());
        $player->loadMissing('characterItems.item');
        $player->health = $player->max_health;

        $k = 0;
        foreach ($seeds as $seed) {
            $svc = new CombatService(new Randomizer(new Mt19937($seed)));
            $sim = new ReflectionMethod($svc, 'simulate');
            for ($i = 0; $i < $n; $i++) {
                $k += $sim->invoke($svc, $player, $bot)['winnerKey'] === 'attacker' ? 1 : 0;
            }
        }

        return ['k' => $k, 'n' => $n * count($seeds)];
    }

    /**
     * The integer max_health whose win rate for $player is closest to $target
     * (win rate falls as bot HP rises, so bisect, then pick the nearer of the
     * two neighbours). Returns [hp, rate].
     *
     * @return array{0: int, 1: float}
     */
    public static function solveHp(Character $player, int $botLevel, array $stats, int $n, float $target = 0.625): array
    {
        $rate = fn (int $hp) => ($r = self::fastRate($player, $botLevel, $stats + ['max_health' => $hp], $n))['k'] / $r['n'];
        [$lo, $hi] = [1, 2000];
        while ($hi - $lo > 1) {
            $mid = intdiv($lo + $hi, 2);
            $rate($mid) >= $target ? $lo = $mid : $hi = $mid;
        }
        [$rLo, $rHi] = [$rate($lo), $rate($hi)];

        return abs($rLo - $target) <= abs($rHi - $target) ? [$lo, $rLo] : [$hi, $rHi];
    }
}
