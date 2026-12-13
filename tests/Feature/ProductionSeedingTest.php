<?php

use App\Models\Character;
use App\Models\CharacterItem;
use App\Models\CombatLog;
use App\Models\Item;
use App\Models\Occupation;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/*
 * Launch-prep Phase 5. `php artisan db:seed --force` is a deploy step: it runs on a LIVE
 * database, every release. These tests run the real command and pin what that means:
 * no dev account outside `local`, no row added or lost on a repeat, and no player row touched.
 *
 * The one legitimate set of users the seed writes is the passive bots (ADR-006): users on an
 * `.invalid` email, each with a bot character. They are create-only, so a repeat leaves them
 * byte-identical like everything else, and the whole-table fingerprints below cover them.
 */

/** How many bots BotSeeder writes, from its own data file. */
function seedingBotCount(): int
{
    return count((require database_path('seeders/data/bots.php'))['roster']);
}

/** The deploy command. `--force` because the command refuses to run in production without it. */
function seedLive(): void
{
    test()->artisan('db:seed', ['--force' => true])->assertSuccessful();
}

/** @return list<string> */
function seedingPlayerTables(): array
{
    return ['users', 'characters', 'character_items', 'combat_logs'];
}

/** @return list<string> */
function seedingReferenceTables(): array
{
    return ['items', 'occupations'];
}

/**
 * One md5 per table over every column of every row (ids and timestamps included), so any
 * added, removed or touched row shows up under the table's name.
 *
 * @param  list<string>  $tables
 * @param  array<string, list<string>>  $except  columns to leave out, per table
 * @return array<string, string>
 */
function seedingFingerprint(array $tables, array $except = []): array
{
    return collect($tables)->mapWithKeys(fn (string $table) => [
        $table => md5(json_encode(
            DB::table($table)->orderBy('id')->get()
                ->map(fn ($row) => Arr::except((array) $row, $except[$table] ?? []))
                ->all()
        )),
    ])->all();
}

/** @return array<string, int> */
function seedingCounts(array $tables): array
{
    return collect($tables)->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()])->all();
}

/**
 * Three players in different states, as a live database would hold them: a mid-shift
 * worker who owns and wears gear, a hospitalized player with a revealed mark, and a trainee.
 * Must be called after the reference data is seeded.
 *
 * @return array<string, Character>
 */
function seedingLivePlayers(): array
{
    $alice = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'faction' => 'faction_1',
        'level' => 7, 'xp' => 420, 'gold' => 12345,
        'health' => 61, 'max_health' => 120, 'energy' => 0, 'max_energy' => 12,
        'strength' => 14, 'defense' => 9, 'speed' => 8, 'dexterity' => 7,
        'activity_type' => 'work',
        'activity_occupation_id' => Occupation::where('name', 'Squire')->value('id'),
        'activity_energy_spent' => 12, 'activity_gold_rate' => 3,
        'activity_completes_at' => now()->addMinutes(30),
    ]);

    $bob = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'faction' => 'faction_2',
        'level' => 5, 'xp' => 90, 'gold' => 17,
        'health' => 0, 'max_health' => 100,
        'hospitalized_until' => now()->addHours(2),
        'opponent_id' => $alice->id, 'opponent_rerolls' => 2,
    ]);

    $carol = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'faction' => 'faction_2',
        'level' => 3, 'gold' => 999,
        'energy' => 0,
        'activity_type' => 'train', 'activity_stat' => 'strength',
        'activity_energy_spent' => 10,
        'activity_completes_at' => now()->addMinutes(10),
    ]);

    foreach ([[$alice, 'Iron Sword', true], [$alice, 'Plate Armor', false], [$bob, 'Rusty Dagger', true]] as [$character, $name, $equipped]) {
        CharacterItem::create([
            'character_id' => $character->id,
            'item_id' => Item::where('name', $name)->value('id'),
            'equipped' => $equipped,
        ]);
    }

    CombatLog::create([
        'attacker_id' => $bob->id, 'defender_id' => $alice->id,
        'attacker_level' => 5, 'defender_level' => 7,
        'attacker_stats' => ['strength' => 5, 'hp' => 100], 'defender_stats' => ['strength' => 14, 'hp' => 120],
        'events' => [['round' => 1, 'attacker' => 'miss', 'defender' => 'hit']],
        'winner_id' => $alice->id, 'gold_change' => -12, 'xp_change' => 0,
    ]);

    return compact('alice', 'bob', 'carol');
}

// ---------------------------------------------------------------------------
// What a seed creates
// ---------------------------------------------------------------------------

test('outside local, db:seed writes the reference data and the bots, and no non-bot user', function (string $environment) {
    $this->app->detectEnvironment(fn () => $environment);

    seedLive();

    $catalogue = collect(require database_path('seeders/data/items.php'))->pluck('name');

    // Every users row is a bot's (an @...invalid address that can never receive mail), and every
    // character is one of theirs: no dev login, no human.
    expect(User::count())->toBe(seedingBotCount())
        ->and(User::pluck('email')->every(fn (string $email) => str_ends_with($email, '.invalid')))->toBeTrue()
        ->and(User::where('email', 'test@example.com')->exists())->toBeFalse()
        ->and(Character::count())->toBe(seedingBotCount())
        ->and(Character::where('is_bot', false)->count())->toBe(0)
        ->and(Item::whereIn('name', $catalogue)->count())->toBe($catalogue->count())
        ->and(Item::whereNotIn('name', $catalogue)->count())->toBeGreaterThan(0) // the frozen starters came too
        ->and(Occupation::count())->toBeGreaterThan(0);
})->with(['testing', 'staging', 'production']);

test('in local, db:seed also writes the dev login, once, however often it runs', function () {
    $this->app->detectEnvironment(fn () => 'local');

    seedLive();
    seedLive(); // the second run used to die on the unique email

    expect(User::where('email', 'test@example.com')->count())->toBe(1)
        ->and(User::where('email', 'not like', '%.invalid')->count())->toBe(1) // the dev login, and no other human
        ->and(User::count())->toBe(1 + seedingBotCount())
        ->and(Item::count())->toBeGreaterThan(0);
});

// ---------------------------------------------------------------------------
// What a repeat seed must not touch
// ---------------------------------------------------------------------------

test('seeding a live database again adds, removes and changes no row anywhere', function () {
    $this->app->detectEnvironment(fn () => 'production');

    seedLive(); // the release that put the catalogue on the box
    seedingLivePlayers();

    $tables = [...seedingPlayerTables(), ...seedingReferenceTables()];
    $counts = seedingCounts($tables);
    $before = seedingFingerprint($tables);

    // A fixture that is empty could not fail: the player tables must really hold rows. The bots
    // are among them, so the fingerprints below hold their password hashes and timestamps too.
    expect($counts['users'])->toBe(3 + seedingBotCount())
        ->and($counts['characters'])->toBe(3 + seedingBotCount())
        ->and($counts['character_items'])->toBe(3)
        ->and($counts['combat_logs'])->toBe(1);

    // A stray UPDATE would bump updated_at, which is part of every fingerprint.
    $this->travel(5)->minutes();
    seedLive();
    $this->travelBack();

    expect(seedingCounts($tables))->toBe($counts)
        ->and(seedingFingerprint(seedingPlayerTables()))->toBe(Arr::only($before, seedingPlayerTables()))
        ->and(seedingFingerprint(seedingReferenceTables()))->toBe(Arr::only($before, seedingReferenceTables()));
});

test('a shift started on a retired placeholder job survives the seed: only the job link goes null', function () {
    $this->app->detectEnvironment(fn () => 'production');

    seedLive();
    $players = seedingLivePlayers();

    // A database that predates the V1 ladder still holds one of the four placeholders.
    $retired = Occupation::create([
        'name' => 'Soul Broker', 'description' => 'Old.', 'min_level' => 15, 'max_level' => null, 'gold_per_energy' => 12,
    ]);
    $shift = [
        'activity_type' => 'work', 'activity_stat' => null, 'activity_occupation_id' => $retired->id,
        'activity_energy_spent' => 10, 'activity_gold_rate' => 12, 'activity_completes_at' => now()->addMinutes(30),
    ];
    $players['carol']->forceFill($shift)->save();

    $others = [...seedingPlayerTables(), 'items'];
    $except = ['characters' => ['activity_occupation_id']];
    $occupations = Occupation::count();
    $before = seedingFingerprint($others, $except);
    $carolBefore = $players['carol']->refresh()->getAttributes();

    $this->travel(5)->minutes();
    seedLive();
    $this->travelBack();

    $carol = $players['carol']->refresh();

    expect(Occupation::where('name', 'Soul Broker')->exists())->toBeFalse()
        ->and(Occupation::count())->toBe($occupations - 1)
        ->and($carol->activity_occupation_id)->toBeNull()  // nullOnDelete, the one legitimate change
        ->and($carol->activity_type)->toBe('work')
        ->and($carol->activity_gold_rate)->toEqual(12)
        ->and($carol->activity_energy_spent)->toEqual(10)
        ->and(Arr::except($carol->getAttributes(), 'activity_occupation_id'))->toEqual(Arr::except($carolBefore, 'activity_occupation_id'))
        ->and(seedingFingerprint($others, $except))->toBe($before);
});
