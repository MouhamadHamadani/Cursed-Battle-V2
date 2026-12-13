<?php

use App\Livewire\Battle;
use App\Livewire\Home;
use App\Models\Character;
use App\Models\CharacterItem;
use App\Models\CombatLog;
use App\Models\User;
use App\Services\CombatService;
use App\Services\GameActionException;
use App\Services\LandingStats;
use App\Services\OpponentService;
use App\Services\RegenService;
use Database\Seeders\BotSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Random\Engine\Mt19937;
use Random\Randomizer;

/*
 * Passive bot opponents (ADR-006). Bots are ordinary `characters` rows flagged `is_bot`; these tests pin
 * what the flag changes (no reward when a bot wins, a full heal job, two headcount exclusions, one UI tag)
 * and the seeder that creates them.
 *
 * Nothing here hard-codes the per-level stat table: it is read from database/seeders/data/bots.php, so the
 * balance-analyst's final numbers swap in without touching a test. Fights that need a certain outcome use
 * forceCreate()d bots with their own stats instead.
 */

/** @return array{stats: array<int, array<int, int>>, roster: list<array<string, mixed>>} */
function botData(): array
{
    return require database_path('seeders/data/bots.php');
}

function botRow(array $attributes = []): Character
{
    return Character::forceCreate(['user_id' => User::factory()->create()->id, 'is_bot' => true] + $attributes);
}

function humanRow(array $attributes = []): Character
{
    return Character::forceCreate(['user_id' => User::factory()->create()->id] + $attributes);
}

/** How many bots the data file defines: what the seeder must create, however the roster is tuned. */
function botRosterSize(): int
{
    return count(botData()['roster']);
}

/** A fresh seeded Randomizer: two fights on the same seed can be compared draw for draw. */
function botRng(): Randomizer
{
    return new Randomizer(new Mt19937(4242));
}

function botCombat(?Randomizer $rng = null): CombatService
{
    return new CombatService($rng ?? botRng());
}

/**
 * One fixed fight, identical whether the defender is a bot or its human mirror (every column the same
 * but is_bot): a human attacker lands one chip hit, then the defender one-shots it. Speeds are equal,
 * so nobody misses; both dexterities are 0, so nobody dodges; 1000 strength against 100 HP is a KO for
 * any seed. The defender sits at xp 99 of 100, so any xp award at all would level it.
 *
 * @return array{0: Character, 1: Character} [attacker, defender]
 */
function botDuel(bool $defenderIsBot): array
{
    $attacker = humanRow([
        'level' => 1, 'gold' => 50, 'health' => 100, 'max_health' => 100,
        'strength' => 10, 'defense' => 0, 'speed' => 50, 'dexterity' => 0,
    ]);

    $stats = [
        'level' => 1, 'xp' => 99, 'gold' => 7, 'health' => 1000, 'max_health' => 1000,
        'strength' => 1000, 'defense' => 0, 'speed' => 50, 'dexterity' => 0,
    ];
    $defender = $defenderIsBot ? botRow($stats) : humanRow($stats);

    // The search that led to this fight, so the reset is observable afterwards.
    $attacker->forceFill(['opponent_id' => $defender->id, 'opponent_rerolls' => 3])->save();

    return [$attacker, $defender];
}

// ---------------------------------------------------------------------------
// The flag
// ---------------------------------------------------------------------------

test('is_bot defaults to false, casts to a boolean and cannot be mass assigned', function () {
    $human = humanRow()->fresh();
    $bot = botRow()->fresh();

    expect($human->is_bot)->toBeFalse()
        ->and($bot->is_bot)->toBeTrue()
        ->and((new Character)->isFillable('is_bot'))->toBeFalse();
});

// ---------------------------------------------------------------------------
// Bots as opponents
// ---------------------------------------------------------------------------

test('a bot is revealed as an opponent when it is the only eligible mark', function () {
    $me = humanRow(['level' => 1, 'gold' => 100]);
    $bot = botRow(['level' => 2]);

    $found = app(OpponentService::class)->find($me);

    expect($found->id)->toBe($bot->id)
        ->and($found->is_bot)->toBeTrue()
        ->and($me->fresh()->opponent_id)->toBe($bot->id);
});

test('the seeded roster is revealed through the level window: only bots, only within two levels', function () {
    $this->seed(BotSeeder::class);
    $me = humanRow(['level' => 5, 'gold' => 100]);

    for ($i = 0; $i < 20; $i++) {
        Character::whereKey($me->id)->update(['opponent_id' => null, 'opponent_rerolls' => 0]);
        $found = app(OpponentService::class)->find($me->fresh());

        expect($found->is_bot)->toBeTrue()
            ->and($found->level)->toBeBetween(5 - OpponentService::LEVEL_WINDOW, 5 + OpponentService::LEVEL_WINDOW);
    }
});

test('the opponent card tags a bot as a Mercenary and a human as nothing', function () {
    $viewer = User::factory()->create();
    Character::forceCreate(['user_id' => $viewer->id, 'level' => 1, 'gold' => 100]);
    $bot = botRow(['level' => 1]);

    Livewire::actingAs($viewer)->test(Battle::class)
        ->call('search')
        ->assertSee($bot->user->name)
        ->assertSee('Mercenary');

    // Same viewer, but the only mark is now a person.
    $bot->delete();
    $human = humanRow(['level' => 1]);
    Character::where('user_id', $viewer->id)->update(['opponent_id' => null]);

    Livewire::actingAs($viewer)->test(Battle::class)
        ->call('search')
        ->assertSee($human->user->name)
        ->assertDontSee('Mercenary');
});

test('the Mercenary tag dims with the rest of the card when the viewer cannot fight', function () {
    $viewer = User::factory()->create();
    $me = Character::forceCreate(['user_id' => $viewer->id, 'level' => 1, 'gold' => 100]);
    botRow(['level' => 1]);

    $tagClasses = function (string $html): string {
        preg_match('/<span[^>]*class="([^"]*)"[^>]*>\s*Mercenary\s*<\/span>/', $html, $match);

        return $match[1] ?? '';
    };

    $component = Livewire::actingAs($viewer)->test(Battle::class)->call('search');
    expect($tagClasses($component->html()))->toContain('text-yellow-600')->not->toContain('text-stone-400');

    // Hospitalized after the reveal: the card is dimmed, and so is the tag.
    $me->forceFill(['hospitalized_until' => now()->addMinutes(10)])->save();

    expect($tagClasses($component->call('$refresh')->html()))->toContain('text-stone-400')->not->toContain('text-yellow-600');
});

// ---------------------------------------------------------------------------
// Fighting bots
// ---------------------------------------------------------------------------

test('a player can fight and beat a seeded bot, and is paid the ordinary reward', function () {
    $this->seed(BotSeeder::class);

    $bot = Character::where('is_bot', true)->where('level', 1)->orderBy('id')->firstOrFail();
    // Dodge zeroed so the one-shot below does not depend on the stat table.
    $bot->forceFill(['dexterity' => 0])->save();

    $player = humanRow([
        'level' => 1, 'xp' => 0, 'gold' => 0, 'health' => 100, 'max_health' => 100,
        'strength' => 10000, 'speed' => 1000, 'dexterity' => 0,
    ]);

    $result = botCombat()->resolve($player, $bot);

    expect($result->winner->id)->toBe($player->id)
        ->and($result->goldChange)->toBe(CombatService::GOLD_REWARD_BASE + $bot->level * CombatService::GOLD_REWARD_PER_LEVEL)
        ->and($result->xpChange)->toBe(CombatService::XP_BASE + $bot->level * CombatService::XP_PER_LEVEL)
        ->and($player->fresh()->gold)->toBe($result->goldChange)
        ->and($bot->fresh()->health)->toBe(0)
        ->and($bot->fresh()->isHospitalized())->toBeTrue();
});

test('a bot that wins is paid nothing: gold, xp and level stay put, the loser is still hospitalized and both rows are saved', function () {
    [$attacker, $bot] = botDuel(defenderIsBot: true);

    $result = botCombat()->resolve($attacker, $bot);

    expect($result->winner->id)->toBe($bot->id)
        ->and($result->leveledUp)->toBeFalse()
        ->and($result->goldChange)->toBe(0)
        ->and($result->xpChange)->toBe(0);

    $bot = $bot->fresh();
    expect($bot->gold)->toBe(7)
        ->and($bot->xp)->toBe(99)
        ->and($bot->level)->toBe(1)
        ->and($bot->max_health)->toBe(1000)
        ->and($bot->health)->toBeLessThan(1000) // saved: it took the attacker's chip hit
        ->and($bot->isHospitalized())->toBeFalse();

    $attacker = $attacker->fresh();
    expect($attacker->isHospitalized())->toBeTrue()
        ->and($attacker->health)->toBe(0)
        ->and($attacker->gold)->toBe(50)
        ->and($attacker->opponent_id)->toBeNull()   // the search reset still runs
        ->and($attacker->opponent_rerolls)->toBe(0);

    $log = CombatLog::sole();
    expect($log->winner_id)->toBe($bot->id)
        ->and($log->gold_change)->toBe(0)
        ->and($log->xp_change)->toBe(0);
});

test('a bot win replays a human-defender win draw for draw: the guard consumes no randomness', function () {
    $rngBot = botRng();
    [$attackerA, $bot] = botDuel(defenderIsBot: true);
    $botResult = botCombat($rngBot)->resolve($attackerA, $bot);

    $rngHuman = botRng();
    [$attackerB, $human] = botDuel(defenderIsBot: false);
    $humanResult = botCombat($rngHuman)->resolve($attackerB, $human);

    expect($botResult->events)->not->toBeEmpty()
        ->and($botResult->events)->toBe($humanResult->events)
        ->and($botResult->rounds)->toBe($humanResult->rounds)
        ->and($botResult->knockout)->toBe($humanResult->knockout);

    // `events` are fixed before persistOutcome() runs, so they cannot show a draw the guard makes.
    // The stream position after the whole of resolve() can: an extra draw shifts the next one.
    expect($rngBot->getInt(0, PHP_INT_MAX))->toBe($rngHuman->getInt(0, PHP_INT_MAX));

    $logs = CombatLog::orderBy('id')->get();
    expect($logs)->toHaveCount(2)
        ->and($logs[0]->events)->toBe($logs[1]->events);
});

test('a human defender that wins is still paid exactly as before (the guard is bot-only, not ADR-005 fork 4)', function () {
    [$attacker, $human] = botDuel(defenderIsBot: false);

    $result = botCombat()->resolve($attacker, $human);

    $human = $human->fresh();
    // 99 + the level-1 loser's xp is past the 100 threshold: level up, 59 carried, new max HP.
    expect($result->winner->id)->toBe($human->id)
        ->and($result->leveledUp)->toBeTrue()
        ->and($human->gold)->toBe(7 + CombatService::GOLD_REWARD_BASE + 1 * CombatService::GOLD_REWARD_PER_LEVEL)
        ->and($human->level)->toBe(2)
        ->and($human->xp)->toBe(99 + CombatService::XP_BASE + 1 * CombatService::XP_PER_LEVEL - 100)
        ->and($human->max_health)->toBe(1010)
        // The log has always reported 0 / 0 for a defender win.
        ->and($result->goldChange)->toBe(0)
        ->and($result->xpChange)->toBe(0);
});

// ADR-006 §6 as amended by the owner (2026-12-13, "heal in hospital"): a hospitalized bot is healed
// by the restore run, so it leaves hospital at full health. The stay itself is untouched.
test('a beaten bot is healed inside its hospital stay, still cannot be revealed or attacked, and leaves hospital at full health with no restore needed', function () {
    $bot = botRow(['level' => 1, 'health' => 100, 'max_health' => 100, 'dexterity' => 0]);
    $player = humanRow([
        'level' => 1, 'health' => 100, 'max_health' => 100, 'gold' => 100,
        'strength' => 10000, 'speed' => 1000, 'dexterity' => 0,
    ]);

    botCombat()->resolve($player, $bot);

    $beaten = $bot->fresh();
    expect($beaten->health)->toBe(0)
        ->and($beaten->isHospitalized())->toBeTrue();

    // One restore run later: full HP, and the stay is exactly what the loss set.
    expect(app(RegenService::class)->restoreBots())->toBe(1);

    $healed = $bot->fresh();
    expect($healed->health)->toBe(100)
        ->and($healed->hospitalized_until->equalTo($beaten->hospitalized_until))->toBeTrue()
        ->and($healed->isHospitalized())->toBeTrue()
        // Healed is not fightable: the reveal skips it and the attack is refused before anything is written.
        ->and(fn () => app(OpponentService::class)->find($player->fresh()))
        ->toThrow(GameActionException::class, 'There is no one else to face.')
        ->and(fn () => botCombat()->resolve($player->fresh(), $healed))
        ->toThrow(GameActionException::class, 'That target is hospitalized and cannot be attacked.');
    expect($bot->fresh()->health)->toBe(100)
        ->and(CombatLog::count())->toBe(1); // only the original fight

    // Past the 30 minutes, with NO restore run in between: it is a mark again, at full health.
    $this->travel(CombatService::HOSPITAL_MINUTES + 1)->minutes();

    $revealed = app(OpponentService::class)->find($player->fresh());
    expect($revealed->id)->toBe($bot->id)
        ->and($revealed->health)->toBe($revealed->max_health);
});

test('a bot beaten at an off-cron minute is full health at the first moment it can be revealed again', function () {
    // The former failure mode: the 30-minute stay is a multiple of the 5-minute cadence, so a bot beaten
    // 2 minutes past a mark was released 2 minutes past a mark, about 60 HP (6 ticks x 10), before any restore.
    $this->travelTo(now()->setTime(10, 2, 0));
    $bot = botRow(['level' => 1, 'health' => 100, 'max_health' => 100, 'dexterity' => 0]);
    $player = humanRow([
        'level' => 1, 'health' => 100, 'max_health' => 100, 'gold' => 100,
        'strength' => 10000, 'speed' => 1000, 'dexterity' => 0,
    ]);

    botCombat()->resolve($player, $bot);
    $releasedAt = $bot->fresh()->hospitalized_until;

    // Both cron jobs on every 5-minute mark, minute by minute, until the bot is revealable.
    $regen = app(RegenService::class);
    while (now()->lt($releasedAt)) {
        expect(fn () => app(OpponentService::class)->find($player->fresh()))->toThrow(GameActionException::class);

        $this->travel(1)->minutes();
        if (now()->minute % 5 === 0) {
            $regen->tick();
            $regen->restoreBots();
        }
    }

    expect(now()->minute % 5)->toBe(2); // released off a cron mark, not on one
    $revealed = app(OpponentService::class)->find($player->fresh());
    expect($revealed->id)->toBe($bot->id)
        ->and($revealed->health)->toBe($revealed->max_health);
});

// ---------------------------------------------------------------------------
// game:restore-bots (ADR-006 §6)
// ---------------------------------------------------------------------------

test('restoring heals every hurt bot in or out of hospital, in a single UPDATE, and writes nothing else', function () {
    $hurt = botRow(['health' => 10, 'max_health' => 100]);
    $released = botRow(['health' => 30, 'max_health' => 100, 'hospitalized_until' => now()->subMinute()]);
    $hospitalized = botRow(['health' => 0, 'max_health' => 100, 'hospitalized_until' => now()->addMinutes(10)]);
    $full = botRow(['health' => 100, 'max_health' => 100]);
    $fullHospitalized = botRow(['health' => 100, 'max_health' => 100, 'hospitalized_until' => now()->addMinutes(10)]);
    $human = humanRow(['health' => 10, 'max_health' => 100]);
    $hospitalizedHuman = humanRow(['health' => 0, 'max_health' => 100, 'hospitalized_until' => now()->addMinutes(10)]);

    $untouchedBefore = collect([$full, $fullHospitalized, $human, $hospitalizedHuman])
        ->map(fn (Character $c) => $c->fresh()->getAttributes())->all();
    $untilBefore = collect([$hurt, $released, $hospitalized])->map(fn (Character $c) => $c->fresh()->hospitalized_until)->all();

    // Time moves (the stays still have 9 minutes to run), so any stray write to a row would show in its updated_at.
    $this->travel(1)->minute();

    DB::enableQueryLog();
    $healed = app(RegenService::class)->restoreBots();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($healed)->toBe(3)
        ->and($queries)->toHaveCount(1)
        ->and(strtolower($queries[0]['query']))->toStartWith('update')->not->toContain('now(')->not->toContain('hospitalized_until')
        ->and($hurt->fresh()->health)->toBe(100)
        ->and($released->fresh()->health)->toBe(100)
        ->and($hospitalized->fresh()->health)->toBe(100)
        ->and($hospitalized->fresh()->isHospitalized())->toBeTrue();

    // The stay itself is never changed, healed or not.
    expect(collect([$hurt, $released, $hospitalized])->map(fn (Character $c) => $c->fresh()->hospitalized_until)->all())
        ->toEqual($untilBefore);

    // Full-HP bots and every human: not written to at all.
    expect(collect([$full, $fullHospitalized, $human, $hospitalizedHuman])->map(fn (Character $c) => $c->fresh()->getAttributes())->all())
        ->toEqual($untouchedBefore);
});

test('game:restore-bots prints how many bots it healed, hospitalized ones included', function () {
    botRow(['health' => 10, 'max_health' => 100]);
    botRow(['health' => 30, 'max_health' => 100, 'hospitalized_until' => now()->subMinute()]);
    $hospitalized = botRow(['health' => 0, 'max_health' => 100, 'hospitalized_until' => now()->addMinutes(10)]);
    humanRow(['health' => 10, 'max_health' => 100]);

    $this->artisan('game:restore-bots')->expectsOutputToContain('Restored 3 bots.')->assertSuccessful();
    expect($hospitalized->fresh()->health)->toBe(100)
        ->and($hospitalized->fresh()->isHospitalized())->toBeTrue();

    // Nothing left to heal, however long the hospital stay still has to run.
    $this->artisan('game:restore-bots')->expectsOutputToContain('Restored 0 bots.')->assertSuccessful();

    // A bot that took chip damage as a defender is the next run's work: exactly one.
    $hospitalized->forceFill(['health' => 40])->save();
    $this->artisan('game:restore-bots')->expectsOutputToContain('Restored 1 bot.')->assertSuccessful();
    expect($hospitalized->fresh()->health)->toBe(100);
});

test('game:restore-bots is scheduled every five minutes and cannot overlap itself, with a lock that expires in 10 minutes', function () {
    $restore = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains($event->command ?? '', 'game:restore-bots'));

    // The lock expiry bounds the damage of a killed run: the default 1440 would stop bot healing for a day.
    expect($restore)->not->toBeNull()
        ->and($restore->expression)->toBe('*/5 * * * *')
        ->and($restore->withoutOverlapping)->toBeTrue()
        ->and($restore->expiresAt)->toBe(10);
});

test('the regen tick still applies to bots, without error', function () {
    $bot = botRow(['health' => 50, 'max_health' => 100, 'energy' => 3, 'max_energy' => 10]);

    (new RegenService)->tick();

    $bot->refresh();
    expect($bot->health)->toBe(60)
        ->and($bot->energy)->toBe(4);
});

// ---------------------------------------------------------------------------
// BotSeeder (ADR-006 Action Item 4)
// ---------------------------------------------------------------------------

test('the data file holds a complete, well-formed roster and a stat line for every level', function () {
    ['stats' => $stats, 'roster' => $roster] = botData();

    foreach ($stats as $line) {
        expect($line)->toHaveCount(5); // strength, defense, speed, dexterity, max_health
    }

    // Every roster level has a stat line, every row names a real faction, and the emails (the identity key) are unique.
    expect(array_diff(array_column($roster, 'level'), array_keys($stats)))->toBe([])
        ->and(array_diff(array_column($roster, 'faction'), Character::FACTIONS))->toBe([])
        ->and(array_unique(array_column($roster, 'email')))->toHaveCount(count($roster));
});

// The ONE test that pins the ADR-006 §3 shape in literals. Everything else derives from the data file.
test('the seeder creates exactly 36 bots, three per level 1 to 12, 18 to a faction, alternating', function () {
    $this->seed(BotSeeder::class);

    $bots = Character::where('is_bot', true)->orderBy('id')->get();

    expect($bots)->toHaveCount(36)
        ->and(Character::count())->toBe(36)
        ->and(User::count())->toBe(36)
        ->and($bots->countBy('level')->all())->toBe(array_fill_keys(range(1, 12), 3))
        ->and($bots->countBy('faction')->all())->toBe(['faction_1' => 18, 'faction_2' => 18]);

    // Alternating down the roster: faction_1, faction_2, faction_1, ...
    expect($bots->pluck('faction')->all())
        ->toBe($bots->keys()->map(fn (int $i) => Character::FACTIONS[$i % 2])->all());
});

test('bot identities: .invalid emails, unique names, no digits, and the faction naming rule', function () {
    $this->seed(BotSeeder::class);

    $users = User::whereIn('id', Character::where('is_bot', true)->pluck('user_id'))->with('character')->get();

    expect($users)->toHaveCount(botRosterSize())
        ->and($users->pluck('name')->unique())->toHaveCount(botRosterSize());

    foreach ($users as $user) {
        expect($user->email)->toEndWith('.invalid')
            ->and($user->name)->not->toMatch('/\d/')
            ->and(mb_strlen($user->name))->toBeLessThanOrEqual(24);

        $prefix = strtolower($user->name);
        $themes = $user->character->faction === 'faction_1' ? ['brass', 'ash', 'sun'] : ['salt', 'iron', 'sea'];

        expect(collect($themes)->contains(fn (string $theme) => str_starts_with($prefix, $theme)))
            ->toBeTrue("{$user->name} does not follow the {$user->character->faction} naming rule");
    }
});

test('every seeded bot carries the data file stat line for its level, full health and a clean slate', function () {
    $this->seed(BotSeeder::class);
    ['stats' => $stats] = botData();

    foreach (Character::where('is_bot', true)->get() as $bot) {
        [$strength, $defense, $speed, $dexterity, $maxHealth] = $stats[$bot->level];

        expect([$bot->strength, $bot->defense, $bot->speed, $bot->dexterity, $bot->max_health])
            ->toEqual([$strength, $defense, $speed, $dexterity, $maxHealth])
            ->and($bot->health)->toEqual($maxHealth)
            ->and($bot->xp)->toEqual(0)
            ->and($bot->gold)->toEqual(0)
            ->and($bot->energy)->toEqual($bot->max_energy)
            ->and($bot->hospitalized_until)->toBeNull()
            ->and($bot->activity_type)->toBeNull()
            ->and($bot->activity_completes_at)->toBeNull()
            ->and($bot->opponent_id)->toBeNull()
            ->and($bot->opponent_rerolls)->toEqual(0);
    }
});

test('bots hold no items', function () {
    $this->seed(); // the full deploy seed: the catalogue exists, the bots still own none of it

    expect(Character::where('is_bot', true)->count())->toBe(botRosterSize())
        ->and(CharacterItem::count())->toBe(0);
});

/** Every users and characters row, ids, hashes and timestamps included. */
function botFingerprint(): array
{
    return collect(['users', 'characters'])->mapWithKeys(fn (string $table) => [
        $table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
    ])->all();
}

test('re-seeding creates nothing and leaves every existing bot byte-identical, password hash and timestamps included', function () {
    $this->seed(BotSeeder::class);
    $before = botFingerprint();

    $this->travel(2)->hours();
    $this->seed(BotSeeder::class);
    $this->seed(BotSeeder::class);

    expect(botFingerprint())->toBe($before)
        ->and(Character::count())->toBe(botRosterSize())
        ->and(User::count())->toBe(botRosterSize());
});

test('re-seeding never rewrites a bot someone has since changed: tuning is a deliberate act, not a seed side effect', function () {
    $this->seed(BotSeeder::class);

    $bot = Character::where('is_bot', true)->orderBy('id')->firstOrFail();
    $bot->forceFill(['strength' => 999, 'max_health' => 777, 'level' => 12])->save();
    $bot->user->forceFill(['name' => 'Renamed Bot'])->save();
    $before = botFingerprint();

    $this->travel(1)->hour();
    $this->seed(BotSeeder::class);

    expect(botFingerprint())->toBe($before);
});

test('the seeder tops up a missing bot without touching the others', function () {
    $this->seed(BotSeeder::class);

    $gone = botData()['roster'][5]['email'];
    User::where('email', $gone)->firstOrFail()->delete(); // the character cascades
    $before = botFingerprint();

    $this->seed(BotSeeder::class);
    $after = botFingerprint();

    expect(User::where('email', $gone)->exists())->toBeTrue()
        ->and(User::count())->toBe(botRosterSize())
        ->and(Character::where('is_bot', true)->count())->toBe(botRosterSize())
        // Every row that was there before is still there, untouched.
        ->and(array_udiff($before['users'], $after['users'], fn ($a, $b) => $a <=> $b))->toBe([])
        ->and(array_udiff($before['characters'], $after['characters'], fn ($a, $b) => $a <=> $b))->toBe([]);
});

test('a bot whose character cannot be written leaves no orphan user behind, and the next seed completes the roster', function () {
    if (DB::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('Needs a SQLite trigger to force the character insert to fail.');
    }

    // The user insert succeeds, the character insert aborts: only the seeder's per-bot transaction
    // can take the user back out.
    DB::unprepared('CREATE TRIGGER bot_character_abort BEFORE INSERT ON characters WHEN NEW.is_bot = 1 BEGIN SELECT RAISE(ABORT, \'forced failure\'); END');

    expect(fn () => $this->seed(BotSeeder::class))->toThrow(QueryException::class, 'forced failure');
    expect(User::count())->toBe(0)
        ->and(Character::count())->toBe(0);

    DB::unprepared('DROP TRIGGER bot_character_abort');
    $this->seed(BotSeeder::class);

    expect(User::count())->toBe(botRosterSize())
        ->and(Character::where('is_bot', true)->count())->toBe(botRosterSize());
});

// ---------------------------------------------------------------------------
// Bots cannot be logged into
// ---------------------------------------------------------------------------

test('a bot cannot authenticate, and its stored password is not derivable from anything public', function () {
    $this->seed(BotSeeder::class);

    $bot = botData()['roster'][0];
    $user = User::where('email', $bot['email'])->firstOrFail();

    foreach (['password', $bot['email'], $bot['name'], Str::slug($bot['name']), 'bot'] as $guess) {
        $this->post('/login', ['email' => $bot['email'], 'password' => $guess]);

        $this->assertGuest();
        expect(Hash::check($guess, $user->password))->toBeFalse();
    }

    // Stored hashed, and a different random value per bot (never one shared password).
    expect(Hash::isHashed($user->password))->toBeTrue()
        ->and(User::pluck('password')->unique())->toHaveCount(botRosterSize());
});

// ---------------------------------------------------------------------------
// Bots are not players (exclusions, ADR-006 Action Item 8)
// ---------------------------------------------------------------------------

test('landing stats leave bots out of players and characters but count every battle, bot fights included', function () {
    $alice = humanRow();
    humanRow();
    User::factory()->create(); // enlisted, no character yet: still a soul
    $bot = botRow();
    botRow();

    CombatLog::create([
        'attacker_id' => $alice->id, 'defender_id' => $bot->id,
        'attacker_level' => 1, 'defender_level' => 1,
        'attacker_stats' => [], 'defender_stats' => [], 'events' => [],
        'gold_change' => 0, 'xp_change' => 0,
    ]);

    // Three distinct numbers, so a mis-wired key cannot pass.
    expect(app(LandingStats::class)->counts())->toBe(['players' => 3, 'characters' => 2, 'battles' => 1]);

    $this->get('/')->assertSeeTextInOrder(['3', 'Souls enlisted', '2', 'Warriors afield', '1', 'Battles fought']);
});

test('the faction headcount on Home leaves bots out', function () {
    $user = User::factory()->create();
    $user->character()->create(['faction' => 'faction_1']);
    humanRow(['faction' => 'faction_1']);
    humanRow(['faction' => 'faction_2']);
    botRow(['faction' => 'faction_1']);
    botRow(['faction' => 'faction_1']);
    botRow(['faction' => 'faction_2']);

    Livewire::actingAs($user)->test(Home::class)->assertViewHas('factionCount', 2);
});
