<?php

namespace Tests\Simulation;

use App\Models\Character;
use App\Models\Item;
use App\Models\Occupation;
use App\Models\User;
use App\Services\CombatService;
use App\Services\LevelingService;
use App\Services\MarketService;
use App\Services\RegenService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Balance-simulation harness (docs/balance/balance-report-2026-09-29.md).
 *
 * It decides no game rule. It builds characters, seeds the two RNGs, moves
 * the clock and fires the real RegenService::tick() on every 5-minute
 * boundary. Combat, payouts, XP, level-ups and regen are all applied by the
 * real services.
 */
final class Sim
{
    /** Combat seeds used by every stochastic measurement in the report. */
    public const SEEDS = [101, 202, 303];

    public CombatService $combat;

    public CarbonImmutable $start;

    public CarbonImmutable $now;

    public int $ticks = 0;

    /** @var (callable(): void)|null runs right before each regen tick (used to count capped ticks) */
    public $beforeTick = null;

    private CarbonImmutable $nextTick;

    public function __construct(public readonly int $seed, string $start = '2026-10-01 00:00:00')
    {
        // RefreshDatabase wraps each test in one outer transaction, which turns
        // every service DB::transaction into a SAVEPOINT. Over thousands of
        // fights SQLite gets linearly slower per savepoint inside one long
        // transaction (measured: 2.3 ms -> 9 ms per fight after 3,000). So the
        // simulation commits the outer transaction: every service transaction
        // is then top-level, as in production. Isolation is kept by Laravel:
        // RefreshDatabase's teardown sees no open transaction, clears its
        // migrated flag, and the next test starts from migrate:fresh.
        while (DB::transactionLevel() > 0) {
            DB::commit();
        }

        $this->combat = new CombatService(new Randomizer(new Mt19937($seed)));
        app()->instance(CombatService::class, $this->combat);
        self::seedReveals($seed + 1_000_003);

        $this->start = $this->now = CarbonImmutable::parse($start);
        $this->nextTick = $this->now->addMinutes(RegenService::TICK_MINUTES);
        Carbon::setTestNow($this->now);
    }

    /**
     * OpponentService::find() reveals with inRandomOrder(), which is SQLite's
     * RANDOM() and cannot be seeded from PHP. SQLite lets an application
     * function override a built-in, so RANDOM() becomes a seeded Mt19937
     * stream. This touches the DB engine only, no game code. On MySQL it is a
     * no-op, so RAND() there stays unseeded: reveals are reproducible in
     * distribution but not bit for bit.
     */
    public static function seedReveals(int $seed): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            return;
        }

        $rng = new Randomizer(new Mt19937($seed));
        DB::connection()->getPdo()->sqliteCreateFunction('random', fn () => $rng->getInt(PHP_INT_MIN, PHP_INT_MAX), 0);
    }

    public function nextTick(): CarbonImmutable
    {
        return $this->nextTick;
    }

    /** Move the clock forward, firing every regen tick due on the way. */
    public function advanceTo(CarbonImmutable $t): void
    {
        if ($t->lessThanOrEqualTo($this->now)) {
            return;
        }

        while ($this->nextTick->lessThanOrEqualTo($t)) {
            Carbon::setTestNow($this->nextTick);
            if ($this->beforeTick) {
                ($this->beforeTick)();
            }
            app(RegenService::class)->tick();
            $this->ticks++;
            $this->nextTick = $this->nextTick->addMinutes(RegenService::TICK_MINUTES);
        }

        $this->now = $t;
        Carbon::setTestNow($t);
    }

    public function hours(): float
    {
        return ($this->now->getTimestamp() - $this->start->getTimestamp()) / 3600;
    }

    // ---------------------------------------------------------------- setup

    public static function character(array $attributes = []): Character
    {
        // refresh(): column defaults (level 1, 100 gold, 100 HP, 10 energy, 5s) live in the migration
        return Character::forceCreate(['user_id' => User::factory()->create()->id] + $attributes)->refresh();
    }

    /**
     * Raise a character to $level through the real XP seam, so max HP, max
     * energy and the level-up refill are whatever LevelingService makes them.
     */
    public static function raiseTo(Character $c, int $level): Character
    {
        $leveling = app(LevelingService::class);
        $xp = 0;
        for ($l = $c->level; $l < $level; $l++) {
            $xp += $leveling->threshold($l);
        }
        if ($xp > 0) {
            $leveling->awardXp($c, $xp);
        }

        return $c->refresh();
    }

    /**
     * N passive characters (they never act). Levels spread evenly over
     * [$lo, $hi]: N = 5 over 1..10 is 1, 3, 5, 7, 9; N >= band width covers
     * every level equally.
     *
     * @return list<Character>
     */
    public static function population(int $n, int $lo, int $hi, array $stats = []): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $c = self::character(['faction' => Character::FACTIONS[$i % 2]] + $stats);
            $out[] = self::raiseTo($c, $lo + intdiv($i * ($hi - $lo + 1), $n));
        }

        return $out;
    }

    /** Lifetime XP: characters.xp is progress toward the next level only. */
    public static function lifetimeXp(Character $c): int
    {
        $total = (int) $c->xp;
        for ($l = 1; $l < $c->level; $l++) {
            $total += app(LevelingService::class)->threshold($l);
        }

        return $total;
    }

    /** The player's choice, not a rule: the highest-paying occupation the level gate allows. */
    public static function bestOccupation(int $level): Occupation
    {
        return Occupation::query()
            ->where('min_level', '<=', $level)
            ->where(fn ($q) => $q->whereNull('max_level')->orWhere('max_level', '>=', $level))
            ->orderByDesc('gold_per_energy')
            ->firstOrFail();
    }

    // -------------------------------------------------------------- duels

    /**
     * A fighter at $level (pools from the real level-up path), with forced
     * base stats and real bought-and-equipped gear.
     *
     * @param  array<string, int>  $stats
     * @param  list<string>  $items  item names, bought and equipped through MarketService
     */
    public static function fighter(int $level, array $stats = [], array $items = [], string $faction = 'faction_1'): Character
    {
        $c = self::raiseTo(self::character(['faction' => $faction]), $level);

        if ($items !== []) {
            Character::whereKey($c->id)->update(['gold' => 1_000_000]);
            foreach ($items as $name) {
                $item = Item::where('name', $name)->firstOrFail();
                app(MarketService::class)->buy($c, $item);
                app(MarketService::class)->equip($c, $item);
            }
        }

        if ($stats !== []) {
            Character::whereKey($c->id)->update($stats);
        }

        return $c->refresh();
    }

    /** @return array{strength: int, defense: int, speed: int, dexterity: int} */
    public static function stats(int $str, int $def, int $spd, int $dex): array
    {
        return ['strength' => $str, 'defense' => $def, 'speed' => $spd, 'dexterity' => $dex];
    }

    /** The row state a duel starts from; restored before every fight. */
    public static function blueprint(Character $c): array
    {
        $c->refresh();

        return [
            'level' => $c->level, 'xp' => 0, 'gold' => $c->gold,
            'health' => $c->max_health, 'max_health' => $c->max_health,
            'energy' => $c->max_energy, 'max_energy' => $c->max_energy,
            'strength' => $c->strength, 'defense' => $c->defense, 'speed' => $c->speed, 'dexterity' => $c->dexterity,
            'hospitalized_until' => null, 'opponent_id' => null, 'opponent_rerolls' => 0,
        ];
    }

    /**
     * $n real fights, $a attacking $d, both at full HP. Before each fight the
     * harness puts both rows back to their prepared state (a setup step, like
     * forceCreate); resolve() does everything else. Returns raw counters.
     */
    public function duels(Character $a, Character $d, int $n): array
    {
        [$bpA, $bpD] = [self::blueprint($a), self::blueprint($d)];
        $acc = ['n' => 0, 'atkWins' => 0, 'kos' => 0, 'atkSwings' => 0, 'atkMiss' => 0, 'atkDodged' => 0,
            'defSwings' => 0, 'defMiss' => 0, 'defDodged' => 0, 'atkHpLost' => [], 'defHpLost' => [], 'rounds' => []];

        for ($i = 0; $i < $n; $i++) {
            Character::whereKey($a->id)->update($bpA);
            Character::whereKey($d->id)->update($bpD);

            $r = $this->combat->resolve($a, $d);

            $acc['n']++;
            $acc['atkWins'] += $r->winner->id === $a->id ? 1 : 0;
            $acc['kos'] += $r->knockout ? 1 : 0;
            $acc['rounds'][] = $r->rounds;
            $dmg = ['attacker' => 0, 'defender' => 0];
            foreach ($r->events as $e) {
                $who = $e['actor'] === 'attacker' ? 'atk' : 'def';
                $acc[$who.'Swings']++;
                $acc[$who.'Miss'] += $e['missed'] ? 1 : 0;
                $acc[$who.'Dodged'] += $e['dodged'] ? 1 : 0;
                $dmg[$e['actor']] += $e['damage'];
            }
            $acc['atkHpLost'][] = min($dmg['defender'], $bpA['health']);
            $acc['defHpLost'][] = min($dmg['attacker'], $bpD['health']);
        }

        return $acc;
    }

    /**
     * Run $n duels per seed and pool them.
     *
     * @param  list<int>  $seeds
     */
    public static function duelSeeds(array $seeds, Character $a, Character $d, int $n): array
    {
        $pool = null;
        $rates = [];
        foreach ($seeds as $seed) {
            $acc = (new self($seed))->duels($a, $d, $n);
            $rates[] = $acc['atkWins'] / $acc['n'];
            if ($pool === null) {
                $pool = $acc;

                continue;
            }
            foreach ($acc as $k => $v) {
                $pool[$k] = is_array($v) ? array_merge($pool[$k], $v) : $pool[$k] + $v;
            }
        }
        $pool['seedRates'] = $rates;
        $pool['winRate'] = $pool['atkWins'] / $pool['n'];
        $pool['ci'] = self::wilson($pool['atkWins'], $pool['n']);

        return $pool;
    }

    /** The same pool read from the defender's side. */
    public static function flip(array $pool): array
    {
        $pool['atkWins'] = $pool['n'] - $pool['atkWins'];
        $pool['winRate'] = 1 - $pool['winRate'];
        $pool['seedRates'] = array_map(fn ($r) => 1 - $r, $pool['seedRates']);
        $pool['ci'] = [1 - $pool['ci'][1], 1 - $pool['ci'][0]];

        return $pool;
    }

    /** 95% Wilson interval for a win rate. */
    public static function wilson(int $k, int $n): array
    {
        $z = 1.96;
        $p = $k / $n;
        $den = 1 + $z * $z / $n;
        $mid = ($p + $z * $z / (2 * $n)) / $den;
        $half = $z * sqrt($p * (1 - $p) / $n + $z * $z / (4 * $n * $n)) / $den;

        return [$mid - $half, $mid + $half];
    }

    /** "54.3% [51.8–56.8] (seeds 52.0–56.2)" */
    public static function rateCell(array $pool): string
    {
        return sprintf('%s [%s–%s] (seeds %s–%s)',
            self::pct($pool['winRate']), self::pct($pool['ci'][0]), self::pct($pool['ci'][1]),
            self::pct(min($pool['seedRates'])), self::pct(max($pool['seedRates'])));
    }

    /** "12 (4–25)" median (p10–p90) */
    public static function distCell(array $xs, int $dp = 0): string
    {
        $s = self::summary($xs);

        return sprintf('%s (%s–%s)', self::fmt($s['median'], $dp), self::fmt($s['p10'], $dp), self::fmt($s['p90'], $dp));
    }

    // -------------------------------------------------------------- output

    /** @return array{n: int, median: float, p10: float, p90: float, mean: float} */
    public static function summary(array $xs): array
    {
        sort($xs);
        $n = count($xs);
        $q = function (float $p) use ($xs, $n) {
            if ($n === 0) {
                return NAN;
            }
            $pos = $p * ($n - 1);
            $lo = (int) floor($pos);
            $hi = (int) ceil($pos);

            return $xs[$lo] + ($xs[$hi] - $xs[$lo]) * ($pos - $lo);
        };

        return ['n' => $n, 'median' => $q(0.5), 'p10' => $q(0.1), 'p90' => $q(0.9), 'mean' => $n ? array_sum($xs) / $n : NAN];
    }

    public static function table(array $headers, array $rows): string
    {
        $out = '| '.implode(' | ', $headers)." |\n|".str_repeat('---|', count($headers))."\n";
        foreach ($rows as $r) {
            $out .= '| '.implode(' | ', array_map(fn ($v) => is_float($v) ? self::fmt($v) : (string) $v, $r))." |\n";
        }

        return $out;
    }

    /** "1,234 h (51.4 d)" */
    public static function hoursCell(?float $h): string
    {
        return $h === null || is_infinite($h) ? 'not reached' : number_format($h, 0).' h ('.number_format($h / 24, 1).' d)';
    }

    public static function fmt(float $v, int $dp = 1): string
    {
        return is_nan($v) ? 'n/a' : number_format($v, $dp, '.', '');
    }

    public static function pct(float $v): string
    {
        return number_format($v * 100, 1).'%';
    }

    /** Print to stdout and append to docs/balance/data/$file so partial runs survive. */
    public static function emit(string $file, string $text): void
    {
        fwrite(STDOUT, $text."\n");
        $dir = base_path('docs/balance/data');
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($dir.'/'.$file, $text."\n", FILE_APPEND);
    }

    public static function reset(string $file, string $header): void
    {
        $dir = base_path('docs/balance/data');
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($dir.'/'.$file, $header."\n\n");
    }
}
