<?php

use App\Models\Character;
use App\Models\CharacterItem;
use App\Models\Item;
use App\Models\Occupation;
use App\Models\User;
use App\Services\WorkService;
use Database\Seeders\ItemSeeder;
use Database\Seeders\OccupationSeeder;

/*
 * ADR-007 guards, run against the seeded database (the same rows
 * `db:seed` writes): the catalogue rows in database/seeders/data/items.php
 * plus the 11 frozen starters, and the 25 V1 occupations. Counts are derived
 * from those sources everywhere except the two tests that pin the ADR shape
 * (the faction/tier split and the 25 jobs). The helpers are compact copies of
 * the guards in tests/Simulation/LaunchCatalogue.php, which this suite
 * deliberately does not require (Simulation/ is outside the default run).
 */

beforeEach(function () {
    $this->seed(ItemSeeder::class);
    $this->seed(OccupationSeeder::class);
});

/** The catalogue rows ItemSeeder reads from its data file. */
function catalogueRows(): array
{
    return require database_path('seeders/data/items.php');
}

/** How many item rows a seeded database holds: the catalogue plus the frozen starters. */
function catalogueSeededCount(): int
{
    return count(catalogueRows()) + count(catalogueStarters());
}

/** The 11 frozen starters (ItemSeeder): name => [slot, faction, str, def, spd, dex, min_level, cost, image]. */
function catalogueStarters(): array
{
    return [
        'Rusty Dagger' => ['weapon', null, 2, 0, 1, 0, 1, 50, null],
        'Iron Sword' => ['weapon', null, 5, 0, 0, 0, 3, 200, null],
        'Cursed Blade' => ['weapon', null, 9, 0, 2, 0, 8, 600, null],
        'Ashen Scimitar' => ['weapon', 'faction_1', 4, 0, 1, 1, 2, 180, null],
        'Tidebound Axe' => ['weapon', 'faction_2', 5, 0, 0, 0, 2, 180, null],
        'Bone Shield' => ['shield', null, 0, 3, -2, -1, 2, 150, null],
        'Oaken Buckler' => ['shield', null, 0, 1, -1, -1, 1, 70, null],
        'Padded Coif' => ['head', null, 0, 1, 0, 0, 1, 60, null],
        'Grave Warden Helm' => ['head', null, 0, 3, 0, -1, 6, 320, null],
        'Leather Vest' => ['body', null, 0, 2, 1, 1, 1, 80, null],
        'Plate Armor' => ['body', null, 0, 3, -1, -1, 8, 500, null],
    ];
}

/** @return array<int, int> [str, def, spd, dex] */
function catalogueDeltas(Item $item): array
{
    return [(int) $item->strength_delta, (int) $item->defense_delta, (int) $item->speed_delta, (int) $item->dexterity_delta];
}

/**
 * ADR-003 §5 budgets: weapon 0..10; head/body 0..3; shield str/def 0..3 with
 * speed AND dexterity penalties of -3..-1. ADR-007 fork 1 A: the two frozen
 * starters that carry a penalty on head/body are exempt by name (their floor
 * is -1), so ADR-003 stays literally true for everything generated.
 *
 * @param  iterable<Item>  $items
 * @return list<string>
 */
function catalogueBudgetViolations(iterable $items): array
{
    $exempt = ['Grave Warden Helm', 'Plate Armor'];
    $between = fn (int $v, int $lo, int $hi) => $v >= $lo && $v <= $hi;
    $bad = [];

    foreach ($items as $item) {
        $d = catalogueDeltas($item);
        $floor = in_array($item->name, $exempt, true) ? -1 : 0;

        $ok = match ($item->slot) {
            'weapon' => min($d) >= 0 && max($d) <= 10,
            'head', 'body' => min($d) >= $floor && max($d) <= 3,
            'shield' => $between($d[0], 0, 3) && $between($d[1], 0, 3) && $between($d[2], -3, -1) && $between($d[3], -3, -1),
            default => false,
        };

        if (! $ok) {
            $bad[] = "{$item->name} [{$item->slot} ".implode('/', $d).']';
        }
    }

    return $bad;
}

/**
 * Pairs [higher, lower] in one slot where the higher item has a higher
 * min_level AND a higher cost yet is <= the lower one in all four deltas.
 * Two items locked to different factions are never compared: nobody sees both.
 *
 * @param  iterable<Item>  $items
 * @return list<array{0: string, 1: string}>
 */
function catalogueDominatedUpgrades(iterable $items): array
{
    $items = collect($items)->values();
    $pairs = [];

    foreach ($items as $lo) {
        foreach ($items as $hi) {
            if ($lo->slot !== $hi->slot || $lo->name === $hi->name
                || $hi->min_level <= $lo->min_level || $hi->cost <= $lo->cost) {
                continue;
            }

            $visible = $lo->faction === null || $hi->faction === null || $lo->faction === $hi->faction;
            $worse = collect(catalogueDeltas($hi))->zip(catalogueDeltas($lo))->every(fn ($p) => $p[0] <= $p[1]);

            if ($visible && $worse) {
                $pairs[] = [$hi->name, $lo->name];
            }
        }
    }

    return $pairs;
}

// ---------------------------------------------------------------------------
// Items
// ---------------------------------------------------------------------------

test('every seeded row sits inside the ADR-003 budgets, and the seeder wrote every row', function () {
    expect(Item::count())->toBe(catalogueSeededCount())
        ->and(catalogueBudgetViolations(Item::all()))->toBe([]);
});

test('item names are unique, ignoring case and whitespace', function () {
    $names = Item::pluck('name');

    // The seeder keys on name, so a duplicate would silently collapse into one row: the row count is the proof.
    expect($names)->toHaveCount(catalogueSeededCount())
        ->and($names->map(fn ($n) => strtolower(preg_replace('/\s+/', '', $n)))->unique())->toHaveCount(catalogueSeededCount());
});

test('no item is a dominated upgrade of another in its slot', function () {
    // ADR-007 guard 3 / fork 8 A: Iron Sword (L3, 200 g) is <= Tidebound Axe
    // (L2, 180 g) for a faction_2 buyer. Frozen starters, so passed in explicitly.
    $frozen = [['Iron Sword', 'Tidebound Axe']];

    $found = catalogueDominatedUpgrades(Item::all());

    expect(array_values(array_filter($found, fn ($pair) => ! in_array($pair, $frozen, true))))->toBe([])
        ->and($found)->toBe($frozen); // the exemption is real, not vacuous
});

test('the guards actually bite on a bad row', function () {
    $row = fn (array $a) => Item::make($a + ['faction' => null, 'strength_delta' => 0, 'defense_delta' => 0,
        'speed_delta' => 0, 'dexterity_delta' => 0, 'min_level' => 1, 'cost' => 10]);

    // A shield with no penalty, a weapon over 10 and a head over 3.
    expect(catalogueBudgetViolations([
        $row(['name' => 'A', 'slot' => 'shield', 'defense_delta' => 2]),
        $row(['name' => 'B', 'slot' => 'weapon', 'strength_delta' => 11]),
        $row(['name' => 'C', 'slot' => 'head', 'defense_delta' => 4]),
        $row(['name' => 'D', 'slot' => 'body', 'speed_delta' => -1]), // only the two named starters may carry one
    ]))->toHaveCount(4);

    $cheap = $row(['name' => 'Cheap', 'slot' => 'weapon', 'strength_delta' => 5]);
    $worse = $row(['name' => 'Worse', 'slot' => 'weapon', 'strength_delta' => 4, 'min_level' => 5, 'cost' => 99]);
    $otherBanner = $row(['name' => 'Cheap F1', 'slot' => 'weapon', 'strength_delta' => 5, 'faction' => 'faction_1']);
    $worseBanner = $row(['name' => 'Worse F2', 'slot' => 'weapon', 'strength_delta' => 4, 'min_level' => 5, 'cost' => 99, 'faction' => 'faction_2']);

    expect(catalogueDominatedUpgrades([$cheap, $worse]))->toBe([['Worse', 'Cheap']])
        ->and(catalogueDominatedUpgrades([$otherBanner, $worseBanner]))->toBe([]);
});

test('faction locks are faction_1, faction_2 or universal, in the ADR-007 counts', function () {
    expect(Item::whereNotNull('faction')->whereNotIn('faction', ['faction_1', 'faction_2'])->count())->toBe(0);

    // ADR-007 §2: the catalogue rows split 13 / 13 / 54 (the starters add one faction ware per side, pinned below).
    $catalogue = Item::whereNotIn('name', array_keys(catalogueStarters()));

    expect((clone $catalogue)->where('faction', 'faction_1')->count())->toBe(13)
        ->and((clone $catalogue)->where('faction', 'faction_2')->count())->toBe(13)
        ->and((clone $catalogue)->whereNull('faction')->count())->toBe(54);
});

test('the catalogue has the ADR-007 slot and tier shape', function () {
    $catalogue = Item::whereNotIn('name', array_keys(catalogueStarters()))->get();

    // ADR-007 §1 tier table: items per slot at each tier level.
    expect($catalogue->countBy('slot')->sortKeys()->all())->toBe(['body' => 20, 'head' => 20, 'shield' => 20, 'weapon' => 20])
        ->and($catalogue->countBy('min_level')->sortKeys()->all())->toBe([3 => 13, 6 => 19, 9 => 14, 12 => 17, 15 => 17])
        ->and($catalogue->where('slot', 'weapon')->countBy('min_level')->sortKeys()->all())->toBe([3 => 4, 6 => 3, 9 => 5, 12 => 4, 15 => 4]);
});

test('the 11 starters are exactly as they were: no stat, level, price, faction or art moved', function () {
    foreach (catalogueStarters() as $name => $expected) {
        $item = Item::where('name', $name)->sole();

        expect([$name => [$item->slot, $item->faction, ...catalogueDeltas($item), (int) $item->min_level, (int) $item->cost, $item->image]])
            ->toBe([$name => $expected]);
    }
});

test('every catalogue item and job description is plain flavour: present, short, and with no numbers in it', function () {
    foreach ([...Item::whereNotIn('name', array_keys(catalogueStarters()))->get(), ...Occupation::all()] as $row) {
        expect([$row->name => is_string($row->description) && $row->description !== ''])->toBe([$row->name => true])
            ->and(strlen($row->description))->toBeLessThanOrEqual(200)
            ->and($row->description)->not->toMatch('/\d/');
    }
});

test('the seeded rows still match the balance proposal JSON the ADR tables came from', function () {
    // If this fails after an intentional retune: copy the generator's numbers into
    // database/seeders/data/items.php (see its header). Never edit the JSON by hand.
    $shape = fn (array $r) => [
        'slot' => $r['slot'], 'faction' => $r['faction'], 'min_level' => (int) $r['min_level'], 'cost' => (int) $r['cost'],
        'strength_delta' => (int) $r['strength_delta'], 'defense_delta' => (int) $r['defense_delta'],
        'speed_delta' => (int) $r['speed_delta'], 'dexterity_delta' => (int) $r['dexterity_delta'],
    ];

    $proposal = collect(json_decode(file_get_contents(base_path('docs/balance/data/launch-catalogue-proposal-2026-12-12.json')), true, 512, JSON_THROW_ON_ERROR)['items'])
        ->mapWithKeys(fn ($r) => [$r['name'] => $shape($r)])->sortKeys()->all();

    $seeded = Item::whereIn('name', array_keys($proposal))->get()
        ->mapWithKeys(fn ($i) => [$i->name => $shape($i->toArray())])->sortKeys()->all();

    expect($seeded)->toBe($proposal);
});

test('every shipped image is a real lowercase file under public, and exactly the four skipped swords have none', function () {
    $catalogue = Item::whereNotIn('name', array_keys(catalogueStarters()))->get();

    foreach ($catalogue->whereNotNull('image') as $item) {
        expect(public_path($item->image))->toBeFile()
            ->and($item->image)->toBe(strtolower($item->image))
            ->and($item->image)->not->toMatch('/\s/')
            ->and($item->image)->toStartWith("images/items/{$item->slot}/");
    }

    expect($catalogue->whereNull('image')->pluck('name')->sort()->values()->all())
        ->toBe(['Ashenblade', 'Emberwing', 'Serpentine', 'Thunderclaw'])
        ->and($catalogue->whereNull('image')->pluck('slot')->unique()->values()->all())->toBe(['weapon']);
});

test('re-seeding changes no item or occupation row and deletes nothing', function () {
    $snapshot = fn () => md5(Item::orderBy('id')->get()->toJson().Occupation::orderBy('id')->get()->toJson());
    $before = $snapshot();
    $counts = [Item::count(), Occupation::count()];

    // An owned item must survive: character_items.item_id cascades on delete.
    $character = Character::forceCreate(['user_id' => User::factory()->create()->id]);
    $owned = Item::where('name', 'Starplate')->sole();
    CharacterItem::create(['character_id' => $character->id, 'item_id' => $owned->id, 'equipped' => true]);

    // A stray UPDATE would bump updated_at, which is part of the hash.
    $this->travel(5)->minutes();
    $this->seed(ItemSeeder::class);
    $this->seed(OccupationSeeder::class);
    $this->travelBack();

    expect($snapshot())->toBe($before)
        ->and([Item::count(), Occupation::count()])->toBe($counts)
        ->and(CharacterItem::where('character_id', $character->id)->where('item_id', $owned->id)->exists())->toBeTrue();
});

// ---------------------------------------------------------------------------
// Occupations
// ---------------------------------------------------------------------------

test('there are exactly 25 occupations, the four placeholders are gone, and pay equals the job min_level', function () {
    expect(Occupation::count())->toBe(25)
        ->and(Occupation::whereIn('name', ['Grave Digger', 'Cursed Courier', 'Bone Merchant', 'Soul Broker'])->count())->toBe(0);

    foreach (Occupation::all() as $job) {
        expect([$job->name => (int) $job->gold_per_energy])->toBe([$job->name => (int) $job->min_level]);
    }

    // Fork 6 A, taken literally: the two level-1 jobs stay at 1.
    expect(Occupation::whereIn('name', ['Farmhand', 'Village Courier'])->where('gold_per_energy', 1)->count())->toBe(2)
        ->and(Occupation::where('name', 'High Warlord')->sole()->max_level)->toBeNull();
});

test('every level from 1 to 40 can work, and the best job pays the level up to 15', function () {
    // The same query as tests/Simulation/Sim.php::bestOccupation(), whose firstOrFail() must never throw.
    foreach (range(1, 40) as $level) {
        $best = Occupation::query()
            ->where('min_level', '<=', $level)
            ->where(fn ($q) => $q->whereNull('max_level')->orWhere('max_level', '>=', $level))
            ->orderByDesc('gold_per_energy')
            ->first();

        expect([$level => $best === null ? null : (int) $best->gold_per_energy])->toBe([$level => min($level, 15)]);
    }
});

test('seeding over an existing database retires the four placeholders without breaking a shift in progress', function () {
    $seeded = Occupation::count();
    $broker = Occupation::create([
        'name' => 'Soul Broker', 'description' => 'Old.', 'min_level' => 15, 'max_level' => null, 'gold_per_energy' => 12,
    ]);
    foreach (['Grave Digger', 'Cursed Courier', 'Bone Merchant'] as $name) {
        Occupation::create(['name' => $name, 'description' => 'Old.', 'min_level' => 1, 'max_level' => 5, 'gold_per_energy' => 2]);
    }

    $character = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 15, 'energy' => 10, 'max_energy' => 10, 'gold' => 0, 'xp' => 0,
    ]);
    (new WorkService)->start($character, $broker);

    $this->seed(OccupationSeeder::class); // deletes the placeholder the shift was started on

    expect(Occupation::count())->toBe($seeded)
        ->and($character->refresh()->activity_occupation_id)->toBeNull() // nullOnDelete
        ->and($character->activity_type)->toBe('work');                   // the shift itself is untouched

    $this->travel(30)->minutes();
    $result = (new WorkService)->resolvePending($character);
    $this->travelBack();

    expect($result->goldEarned)->toBe(120) // 10 energy x the snapshotted rate of 12, not High Warlord's 15
        ->and($result->occupationName)->toBeNull()
        ->and($character->refresh()->gold)->toEqual(120);
});
