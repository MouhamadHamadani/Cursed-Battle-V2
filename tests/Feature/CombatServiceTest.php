<?php

use App\Models\Character;
use App\Models\CharacterItem;
use App\Models\CombatLog;
use App\Models\Item;
use App\Models\Occupation;
use App\Models\User;
use App\Services\CombatService;
use App\Services\GameActionException;
use App\Services\TrainingService;
use App\Services\WorkService;
use Random\Engine\Mt19937;
use Random\Randomizer;

// Determinism strategy throughout this file: inject a seeded Randomizer AND
// force stats so the stat gap swamps the ± level variance and (for the
// loser) dexterity 0 means it never dodges — outcomes below are deterministic
// for ANY seed.
test('a one-shot knockout wins instantly, hospitalizes the loser, and awards the winner xp', function () {
    $attacker = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'xp' => 0,
        'gold' => 0,
        'health' => 100,
        'strength' => 1000,
        'defense' => 5,
        'dexterity' => 5,
    ]);
    $defender = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'gold' => 100,
        'health' => 100,
        'strength' => 5,
        'defense' => 5,
        'dexterity' => 0, // never dodges
    ]);

    $result = (new CombatService(new Randomizer(new Mt19937(12345))))->resolve($attacker, $defender);

    expect($result->knockout)->toBeTrue();
    expect($result->rounds)->toBe(1);
    expect($result->winner->id)->toBe($attacker->id);

    $attacker->refresh();
    $defender->refresh();

    expect($defender->health)->toBe(0);
    expect($attacker->health)->toBe(100); // defender never got a turn
    expect($defender->isHospitalized())->toBeTrue();
    // Raw timestamp diff avoids Carbon's diffInMinutes sign ambiguity when comparing a future time to now().
    $secondsUntilRelease = $defender->hospitalized_until->getTimestamp() - now()->getTimestamp();
    expect($secondsUntilRelease)->toBeGreaterThanOrEqual(29 * 60)
        ->and($secondsUntilRelease)->toBeLessThanOrEqual(30 * 60);
    expect($attacker->xp)->toBe(60); // XP_BASE 50 + loser.level(1) * XP_PER_LEVEL 10, no farm-gap halving
});

test('a defender with high effective defense and dexterity wins the 10-round tiebreak on remaining hp', function () {
    // Attacker: too weak to hurt the defender (floors to 1 dmg, 75% dodged) but never dodges defender's real hits.
    $attacker = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'health' => 1000,
        'strength' => 1,
        'defense' => 5,
        'dexterity' => 0, // never dodges defender's hits
    ]);
    // Defender: hits hard and is nearly unhittable, so it only ever loses a few chip points.
    $defender = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'health' => 1000,
        'strength' => 50,
        'defense' => 1000,
        'dexterity' => 200, // dodge-capped at 75%
    ]);

    $result = (new CombatService(new Randomizer(new Mt19937(12345))))->resolve($attacker, $defender);

    expect($result->knockout)->toBeFalse();
    expect($result->rounds)->toBe(CombatService::MAX_ROUNDS);
    expect($result->winner->id)->toBe($defender->id);

    $attacker->refresh();
    $defender->refresh();

    // Bounded regardless of RNG: defender loses at most 10 (10 rounds * MIN_DAMAGE),
    // attacker always takes every hit (dodge 0%) for ~45 per round.
    expect($defender->health)->toBeGreaterThanOrEqual(990);
    expect($attacker->health)->toBeLessThanOrEqual(560);
    expect($defender->health)->toBeGreaterThan($attacker->health);
});

test('effectiveDodgeChance caps at 75 percent and scales linearly below the cap', function () {
    $service = new CombatService;

    expect($service->effectiveDodgeChance(200))->toBe(75);
    expect($service->effectiveDodgeChance(0))->toBe(0);
    expect($service->effectiveDodgeChance(10))->toBe(5);
});

// ---------------------------------------------------------------------------
// ADR-003: speed governs hit chance via an OPPOSED roll on the differential.
// ---------------------------------------------------------------------------

test('effectiveMissChance is zero whenever the attacker is at least as fast as the target', function () {
    $service = new CombatService;

    expect($service->effectiveMissChance(0, 0))->toBe(0);       // both at zero
    expect($service->effectiveMissChance(5, 5))->toBe(0);       // symmetric, the starting-stats case
    expect($service->effectiveMissChance(500, 500))->toBe(0);   // symmetric and large — absolute speed is irrelevant
    expect($service->effectiveMissChance(100, 40))->toBe(0);    // attacker faster: max(0, …) floors it
    expect($service->effectiveMissChance(1000, 1))->toBe(0);    // no matter how far ahead
});

test('effectiveMissChance scales with the speed deficit and caps at MISS_CAP', function () {
    $service = new CombatService;

    // 1% per MISS_DIVISOR(4) points of deficit, truncated.
    expect($service->effectiveMissChance(0, 4))->toBe(1);
    expect($service->effectiveMissChance(0, 7))->toBe(1);    // intdiv truncates, never rounds up
    expect($service->effectiveMissChance(0, 20))->toBe(5);
    expect($service->effectiveMissChance(10, 50))->toBe(10); // differential 40, not absolute 50
    expect($service->effectiveMissChance(0, 100))->toBe(25);

    // The cap bites at a 160-point deficit and holds for any deficit beyond it.
    expect($service->effectiveMissChance(0, 160))->toBe(CombatService::MISS_CAP);
    expect($service->effectiveMissChance(0, 10_000))->toBe(CombatService::MISS_CAP);
    expect($service->effectiveMissChance(900, 1060))->toBe(CombatService::MISS_CAP);
});

test('a slower attacker misses, and a miss is recorded as a miss rather than as a dodge', function () {
    // Dodge is switched OFF (defender dexterity 0), so every whiff here can
    // only be a miss. This is what proves the miss roll actually runs.
    $attacker = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'health' => 200,
        'strength' => 30,
        'defense' => 5,
        'speed' => 0,   // 200 slower than the target -> MISS_CAP 40%
        'dexterity' => 0,
    ]);
    $defender = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'health' => 1000, // deep enough that no KO cuts the fight short
        'strength' => 5,
        'defense' => 5,
        'speed' => 200,
        'dexterity' => 0, // never dodges
    ]);

    $result = (new CombatService(new Randomizer(new Mt19937(12345))))->resolve($attacker, $defender);

    $swings = collect($result->events)->where('actor', 'attacker');
    expect($swings)->toHaveCount(CombatService::MAX_ROUNDS);

    // Not vacuous: some swings miss AND some land, so both branches ran.
    expect($swings->where('missed', true))->not->toBeEmpty();
    expect($swings->where('missed', false))->not->toBeEmpty();

    foreach ($swings->where('missed', true) as $event) {
        expect($event['dodged'])->toBeFalse();  // a miss is never reported as a dodge
        expect($event['damage'])->toBe(0);
    }

    // The mirror: the faster fighter never misses (differential floors at 0).
    foreach (collect($result->events)->where('actor', 'defender') as $event) {
        expect($event['missed'])->toBeFalse();
    }
});

test('miss is rolled before dodge, so the two outcomes stay distinct in one fight', function () {
    // Both defences maxed: 40% miss AND a 75%-capped dodge on what gets past
    // it. Both labels must appear, and neither may be reported as the other.
    $attacker = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'health' => 200,
        'strength' => 30,
        'defense' => 5,
        'speed' => 0,
        'dexterity' => 0,
    ]);
    $defender = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'health' => 1000,
        'strength' => 5,
        'defense' => 5,
        'speed' => 200,   // -> 40% miss
        'dexterity' => 200, // -> 75% dodge on anything that isn't a miss
    ]);

    $result = (new CombatService(new Randomizer(new Mt19937(12345))))->resolve($attacker, $defender);

    $swings = collect($result->events)->where('actor', 'attacker');

    $missed = $swings->where('missed', true);
    $dodged = $swings->where('dodged', true);

    expect($missed)->not->toBeEmpty();
    expect($dodged)->not->toBeEmpty();

    // Mutually exclusive by construction — a missed swing short-circuits
    // before the dodge roll, so it can never be flagged as both.
    expect($swings->where('missed', true)->where('dodged', true))->toBeEmpty();

    foreach ($missed->merge($dodged) as $event) {
        expect($event['damage'])->toBe(0);
    }
});

test('every landed hit deals at least the minimum damage floor even when strength is far below defense', function () {
    $attacker = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'health' => 5000,
        'strength' => 1,
        'defense' => 1000,
        'dexterity' => 100,
    ]);
    $defender = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'health' => 1000,
        'strength' => 5,
        'defense' => 1000,
        'dexterity' => 0, // never dodges, so every attacker swing deterministically lands
    ]);

    $result = (new CombatService(new Randomizer(new Mt19937(12345))))->resolve($attacker, $defender);

    $attackerHits = collect($result->events)->where('actor', 'attacker')->values();
    expect($attackerHits)->toHaveCount(CombatService::MAX_ROUNDS);
    foreach ($attackerHits as $hit) {
        expect($hit['dodged'])->toBeFalse();
        expect($hit['damage'])->toBe(CombatService::MIN_DAMAGE);
    }

    $defender->refresh();
    expect($defender->health)->toBe(1000 - CombatService::MAX_ROUNDS * CombatService::MIN_DAMAGE);
});

test('winning a fight mints a level-scaled gold reward without touching the losers balance', function () {
    // Gold is minted to the winner, not stolen from the loser (owner decision,
    // 2026-09-04) — same formula shape as XP: BASE + loser.level * PER_LEVEL.
    $attacker = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'gold' => 0,
        'health' => 100,
        'strength' => 1000,
        'defense' => 5,
        'dexterity' => 5,
    ]);
    $defender = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'gold' => 100,
        'health' => 100,
        'strength' => 5,
        'defense' => 5,
        'dexterity' => 0,
    ]);

    $result = (new CombatService(new Randomizer(new Mt19937(12345))))->resolve($attacker, $defender);

    $attacker->refresh();
    $defender->refresh();

    $expectedReward = CombatService::GOLD_REWARD_BASE + 1 * CombatService::GOLD_REWARD_PER_LEVEL; // loser.level(1)
    expect($result->goldChange)->toBe($expectedReward);
    expect($attacker->gold)->toBe($expectedReward); // started at 0, minted in
    expect($defender->gold)->toBe(100); // untouched despite losing
});

test('the gold reward scales with the losers level, same shape as xp', function () {
    $attacker = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 5,
        'gold' => 0,
        'health' => 100,
        'strength' => 1000,
        'defense' => 5,
        'dexterity' => 5,
    ]);
    $defender = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 5,
        'gold' => 0,
        'health' => 100,
        'strength' => 5,
        'defense' => 5,
        'dexterity' => 0,
    ]);

    (new CombatService(new Randomizer(new Mt19937(12345))))->resolve($attacker, $defender);

    $attacker->refresh();

    expect($attacker->gold)->toBe(CombatService::GOLD_REWARD_BASE + 5 * CombatService::GOLD_REWARD_PER_LEVEL);
});

test('effectiveStats reflects base stats plus only the equipped items deltas', function () {
    $character = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'strength' => 5,
        'defense' => 5,
        'speed' => 5,
        'dexterity' => 5,
    ]);
    $equippedItem = Item::create([
        'name' => 'Cursed Blade',
        'slot' => 'weapon',
        'strength_delta' => 10,
        'defense_delta' => -2,
        'speed_delta' => 3,
        'dexterity_delta' => 4,
        'min_level' => 1,
        'cost' => 100,
    ]);
    CharacterItem::create([
        'character_id' => $character->id,
        'item_id' => $equippedItem->id,
        'equipped' => true,
    ]);
    $unequippedItem = Item::create([
        'name' => 'Spare Dagger',
        'slot' => 'weapon',
        'strength_delta' => 999,
        'min_level' => 1,
        'cost' => 10,
    ]);
    CharacterItem::create([
        'character_id' => $character->id,
        'item_id' => $unequippedItem->id,
        'equipped' => false,
    ]);

    $stats = (new CombatService)->effectiveStats($character);

    // Distinct deltas on speed (+3) and dexterity (+4) so a swapped pair
    // would fail rather than silently pass on equal numbers.
    expect($stats)->toBe([
        'strength' => 15,
        'defense' => 3,
        'speed' => 8,
        'dexterity' => 9,
    ]);
});

test('attacking yourself is rejected and nothing is persisted', function () {
    $character = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'health' => 100,
        'gold' => 100,
    ]);

    expect(fn () => (new CombatService(new Randomizer(new Mt19937(12345))))->resolve($character, $character))
        ->toThrow(GameActionException::class, 'You cannot attack yourself.');

    expect(CombatLog::count())->toBe(0);
    $character->refresh();
    expect($character->health)->toBe(100);
    expect($character->gold)->toBe(100);
});

test('an attacker who is hospitalized cannot attack and nothing is persisted', function () {
    $attacker = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'health' => 100,
        'gold' => 100,
        'hospitalized_until' => now()->addMinutes(10),
    ]);
    $defender = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'health' => 100,
        'gold' => 100,
    ]);

    expect(fn () => (new CombatService(new Randomizer(new Mt19937(12345))))->resolve($attacker, $defender))
        ->toThrow(GameActionException::class, 'You are hospitalized and cannot fight.');

    expect(CombatLog::count())->toBe(0);
    $attacker->refresh();
    $defender->refresh();
    expect($attacker->health)->toBe(100);
    expect($defender->health)->toBe(100);
    expect($attacker->gold)->toBe(100);
    expect($defender->gold)->toBe(100);
});

test('a hospitalized defender cannot be attacked and nothing is persisted', function () {
    $attacker = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'health' => 100,
        'gold' => 100,
    ]);
    $defender = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'health' => 100,
        'gold' => 100,
        'hospitalized_until' => now()->addMinutes(10),
    ]);

    expect(fn () => (new CombatService(new Randomizer(new Mt19937(12345))))->resolve($attacker, $defender))
        ->toThrow(GameActionException::class, 'That target is hospitalized and cannot be attacked.');

    expect(CombatLog::count())->toBe(0);
    $attacker->refresh();
    $defender->refresh();
    expect($attacker->health)->toBe(100);
    expect($defender->health)->toBe(100);
    expect($attacker->gold)->toBe(100);
    expect($defender->gold)->toBe(100);
});

test('an attacker with zero health cannot fight and nothing is persisted', function () {
    $attacker = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'health' => 0,
        'gold' => 100,
    ]);
    $defender = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'health' => 100,
        'gold' => 100,
    ]);

    expect(fn () => (new CombatService(new Randomizer(new Mt19937(12345))))->resolve($attacker, $defender))
        ->toThrow(GameActionException::class, 'You have no health to fight with.');

    expect(CombatLog::count())->toBe(0);
    $attacker->refresh();
    $defender->refresh();
    expect($attacker->health)->toBe(0);
    expect($defender->health)->toBe(100);
    expect($attacker->gold)->toBe(100);
    expect($defender->gold)->toBe(100);
});

test('two identically seeded Randomizers produce identical getInt sequences', function () {
    $a = new Randomizer(new Mt19937(999));
    $b = new Randomizer(new Mt19937(999));

    $sequenceA = [];
    $sequenceB = [];
    for ($i = 0; $i < 20; $i++) {
        $sequenceA[] = $a->getInt(1, 100);
        $sequenceB[] = $b->getInt(1, 100);
    }

    expect($sequenceA)->toBe($sequenceB);
});

test('resolving a fight writes exactly one combat log with the winner, events, and gold/xp deltas', function () {
    $attacker = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'gold' => 0,
        'xp' => 0,
        'health' => 100,
        'strength' => 1000,
        'defense' => 5,
        'dexterity' => 5,
    ]);
    $defender = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'gold' => 100,
        'health' => 100,
        'strength' => 5,
        'defense' => 5,
        'dexterity' => 0,
    ]);

    (new CombatService(new Randomizer(new Mt19937(12345))))->resolve($attacker, $defender);

    expect(CombatLog::count())->toBe(1);

    $log = CombatLog::sole();
    expect($log->attacker_id)->toBe($attacker->id);
    expect($log->defender_id)->toBe($defender->id);
    expect($log->winner_id)->toBe($attacker->id);
    expect($log->events)->not->toBeEmpty();
    expect($log->gold_change)->toBe(25); // GOLD_REWARD_BASE(20) + loser.level(1) * GOLD_REWARD_PER_LEVEL(5)
    expect($log->xp_change)->toBe(60); // attacker's xp gain, from the attacker's perspective
});

// --- Gap-fill: turn order, in-fight dodge, anti-farm XP, level-scaled gold, non-KO tiebreak win ---

test('the higher-speed defender acts first and can knock out the attacker before it swings', function () {
    $attacker = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'health' => 100,
        'strength' => 5,
        'defense' => 5,
        'speed' => 50,
    ]);
    $defender = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'health' => 100,
        'strength' => 1000,
        'defense' => 5,
        'speed' => 100, // higher than attacker's 50 -> defender acts first
    ]);

    $result = (new CombatService(new Randomizer(new Mt19937(12345))))->resolve($attacker, $defender);

    expect($result->winner->id)->toBe($defender->id);
    expect($result->knockout)->toBeTrue();
    expect($result->rounds)->toBe(1);
    expect($result->events[0]['actor'])->toBe('defender');
    expect($result->events[0]['dodged'])->toBeFalse();
    expect($result->events[0]['target_hp'])->toBe(0);

    $attacker->refresh();
    expect($attacker->health)->toBe(0); // never got a turn
});

test('mirror: the higher-speed attacker acts first and can knock out the defender before it swings', function () {
    $attacker = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'health' => 100,
        'strength' => 1000,
        'defense' => 5,
        'speed' => 100, // higher than defender's 50 -> attacker acts first
    ]);
    $defender = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'health' => 100,
        'strength' => 5,
        'defense' => 5,
        'speed' => 50,
    ]);

    $result = (new CombatService(new Randomizer(new Mt19937(12345))))->resolve($attacker, $defender);

    expect($result->winner->id)->toBe($attacker->id);
    expect($result->knockout)->toBeTrue();
    expect($result->rounds)->toBe(1);
    expect($result->events[0]['actor'])->toBe('attacker');
    expect($result->events[0]['dodged'])->toBeFalse();
    expect($result->events[0]['target_hp'])->toBe(0);

    $defender->refresh();
    expect($defender->health)->toBe(0); // never got a turn
});

test('a dodge actually occurs inside a real fight and deals zero damage', function () {
    // Seed 12345 (this file's standard seed) confirmed, by running the sim
    // standalone rather than assuming: the defender's 75%-capped dodge
    // chance (dexterity 150) dodges 8 of the attacker's 10 swings. Every other
    // combat test in this file uses dexterity 0 (never dodges) -- this is the
    // only test that exercises the dodged:true branch inside resolve()
    // itself (effectiveDodgeChance is otherwise only unit-tested in
    // isolation above).
    $attacker = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'health' => 100,
        'strength' => 30,
        'defense' => 5,
        'dexterity' => 0,
    ]);
    $defender = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'health' => 300,
        'strength' => 5,
        'defense' => 5,
        'dexterity' => 150, // dodge-capped at 75%
    ]);

    $result = (new CombatService(new Randomizer(new Mt19937(12345))))->resolve($attacker, $defender);

    $attackerSwings = collect($result->events)->where('actor', 'attacker');
    $dodged = $attackerSwings->where('dodged', true);

    // Not vacuous: some swings dodge AND some land, proving both branches ran.
    expect($dodged)->not->toBeEmpty();
    expect($attackerSwings->where('dodged', false))->not->toBeEmpty();
    foreach ($dodged as $event) {
        expect($event['damage'])->toBe(0);
    }
});

test('winner xp and gold reward are both halved by the anti-farm gap when a high-level attacker beats a much lower-level defender', function () {
    $attacker = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 20,
        'xp' => 0,
        'gold' => 100,
        'health' => 100,
        'strength' => 1000,
    ]);
    $defender = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'health' => 100,
        'gold' => 100,
        'dexterity' => 0,
    ]);

    $result = (new CombatService(new Randomizer(new Mt19937(12345))))->resolve($attacker, $defender);

    // xp = XP_BASE 50 + loser.level(1) * XP_PER_LEVEL 10 = 60; winner.level(20) >
    // loser.level(1) + FARM_GAP(2) is true, so it's halved: floor(60 / 2) = 30.
    expect($result->xpChange)->toBe(30);

    // Same gate, same halving: gold = GOLD_REWARD_BASE(20) + loser.level(1) *
    // GOLD_REWARD_PER_LEVEL(5) = 25, halved to floor(25 / 2) = 12.
    expect($result->goldChange)->toBe(12);

    $attacker->refresh();
    $defender->refresh();
    expect($attacker->xp)->toBe(30); // started at 0; threshold(20)=2000 so no level-up interferes
    expect($attacker->gold)->toBe(112); // started at 100, minted reward halved by the farm gap
    expect($defender->gold)->toBe(100); // untouched — loser's gold is never at risk
});

test('an attacker who wins the 10-round tiebreak on remaining hp still hospitalizes the loser and moves gold', function () {
    // Deterministic for ANY seed, not just the one below: the defender's
    // damage is strength(5) - defense(5) = 0, plus at most +-level(1)
    // variance, which always floors to MIN_DAMAGE 1 -- so the attacker's
    // health after 10 rounds is always exactly 100 - 10 = 90. The attacker's
    // damage floor (10 - 5 - 1 = 4/round minimum) caps the defender's worst
    // case at 120 - 40 = 80, which is always < 90 -- so the attacker always
    // wins the tiebreak and neither side is ever knocked out.
    $attacker = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'gold' => 0,
        'health' => 100,
        'strength' => 10,
        'defense' => 5,
        'dexterity' => 0,
    ]);
    $defender = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'gold' => 100,
        'health' => 120,
        'strength' => 5,
        'defense' => 5,
        'dexterity' => 0, // speeds tie -> attacker acts first
    ]);

    $result = (new CombatService(new Randomizer(new Mt19937(12345))))->resolve($attacker, $defender);

    expect($result->knockout)->toBeFalse();
    expect($result->rounds)->toBe(CombatService::MAX_ROUNDS);
    expect($result->winner->id)->toBe($attacker->id);

    $attacker->refresh();
    $defender->refresh();

    expect($attacker->health)->toBe(90);
    expect($defender->health)->toBeGreaterThanOrEqual(60)->and($defender->health)->toBeLessThanOrEqual(80);
    expect($attacker->health)->toBeGreaterThan($defender->health);

    expect($defender->isHospitalized())->toBeTrue();
    expect($defender->gold)->toBe(100); // untouched despite losing — gold is minted, not stolen
    expect($attacker->gold)->toBe(CombatService::GOLD_REWARD_BASE + 1 * CombatService::GOLD_REWARD_PER_LEVEL); // loser.level(1)
});

test('an exact remaining-hp tie after the round cap is resolved in the defenders favour', function () {
    // Both fighters are identical with strength == defense (base damage 0), so
    // every hit is max(MIN_DAMAGE 1, 0 +- variance) == exactly 1 for ANY seed.
    // After MAX_ROUNDS with no KO both sit at exactly 40 HP -- a true tie, which
    // ADR-001 resolves in the defender's favour (no draw in MVP). This is the
    // only test that exercises that exact-equality tiebreak branch.
    $attacker = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'gold' => 100,
        'health' => 50,
        'strength' => 5,
        'defense' => 5,
        'dexterity' => 0,
    ]);
    $defender = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'gold' => 0,
        'health' => 50,
        'strength' => 5,
        'defense' => 5,
        'dexterity' => 0,
    ]);

    $result = (new CombatService(new Randomizer(new Mt19937(777))))->resolve($attacker, $defender);

    expect($result->knockout)->toBeFalse();
    expect($result->rounds)->toBe(CombatService::MAX_ROUNDS);
    expect($result->winner->id)->toBe($defender->id); // exact HP tie -> defender wins

    $attacker->refresh();
    $defender->refresh();

    expect($attacker->health)->toBe($defender->health); // genuinely tied
    expect($attacker->health)->toBe(40); // 50 - 10 rounds * 1 dmg each
    expect($attacker->isHospitalized())->toBeTrue(); // the loser is hospitalized
    expect($attacker->gold)->toBe(100); // untouched despite losing — gold is minted, not stolen
    expect($defender->gold)->toBe(0); // winning the tiebreak as defender pays nothing (ADR-005)
});

// ---------------------------------------------------------------------------
// ADR-002 §4: the full lock. Busy blocks attacking, NOT being attacked.
// ---------------------------------------------------------------------------

test('a busy attacker cannot fight, and the refusal names what they are doing', function () {
    $attackerUser = User::factory()->create();
    $attacker = Character::forceCreate(['user_id' => $attackerUser->id, 'level' => 1, 'energy' => 10]);
    $defender = Character::forceCreate(['user_id' => User::factory()->create()->id]);

    app(WorkService::class)->start($attacker, Occupation::create([
        'name' => 'Grave Digger', 'description' => 'Dig.', 'min_level' => 1,
        'max_level' => 5, 'gold_per_energy' => 2,
    ]));

    expect(fn () => app(CombatService::class)->resolve($attacker->refresh(), $defender))
        ->toThrow(GameActionException::class, 'Thou canst not take up arms while at thy labours.');

    expect(CombatLog::count())->toBe(0);
});

test('a busy defender CAN still be attacked — a shift is not invulnerability', function () {
    $attackerUser = User::factory()->create();
    $attacker = Character::forceCreate([
        'user_id' => $attackerUser->id,
        'health' => 200, 'max_health' => 200, 'strength' => 1000, 'dexterity' => 5,
    ]);
    $defender = Character::forceCreate([
        'user_id' => User::factory()->create()->id, 'level' => 1, 'energy' => 10, 'dexterity' => 0,
    ]);

    app(WorkService::class)->start($defender, Occupation::create([
        'name' => 'Grave Digger', 'description' => 'Dig.', 'min_level' => 1,
        'max_level' => 5, 'gold_per_energy' => 2,
    ]));

    expect($defender->refresh()->isBusy())->toBeTrue();

    $result = app(CombatService::class)->resolve($attacker, $defender->refresh());

    expect($result->winner->id)->toBe($attacker->id);
    expect(CombatLog::count())->toBe(1);
});

test('a finished session unblocks attacking without any explicit resolve call', function () {
    $attackerUser = User::factory()->create();
    $attacker = Character::forceCreate([
        'user_id' => $attackerUser->id, 'level' => 1, 'energy' => 10,
        'health' => 200, 'max_health' => 200, 'strength' => 1000, 'dexterity' => 5,
    ]);
    $defender = Character::forceCreate(['user_id' => User::factory()->create()->id, 'dexterity' => 0]);

    app(TrainingService::class)->start($attacker, 'strength');

    $this->travel(6)->minutes();

    // resolve() resolves the pending session itself, then fights.
    $result = app(CombatService::class)->resolve($attacker->refresh(), $defender);

    expect($result->winner->id)->toBe($attacker->id);
    expect($attacker->refresh()->strength)->toEqual(1001); // the drill landed
    expect($attacker->refresh()->activity_type)->toBeNull();

    $this->travelBack();
});

// --- QA sweep: invariants asserted directly on the pure functions and the log ---

test('effectiveDodgeChance floors at zero, so a gear-driven negative dexterity is never a negative chance', function () {
    $service = new CombatService;

    // A shield carries a negative dexterity_delta (ADR-003 §5), so effective
    // dexterity can land below the base column's unsigned floor. Both caps are
    // stated as "cap at DODGE_CAP, floor at 0" — effectiveMissChance already
    // floors with max(0, …); this is the same invariant on the other roll.
    expect($service->effectiveDodgeChance(-1))->toBe(0);
    expect($service->effectiveDodgeChance(-10))->toBe(0);
    expect($service->effectiveDodgeChance(-1000))->toBe(0);
});

test('the combat log records the levels the fight was actually fought at, not the winner post level-up', function () {
    // 99 xp + a 60 xp win crosses threshold(1) = 100, so the attacker levels to
    // 2 inside the same transaction that writes the log.
    $attacker = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'xp' => 99,
        'gold' => 0,
        'health' => 100,
        'strength' => 1000,
        'defense' => 5,
        'dexterity' => 5,
    ]);
    $defender = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'gold' => 100,
        'health' => 100,
        'strength' => 5,
        'defense' => 5,
        'dexterity' => 0,
    ]);

    (new CombatService(new Randomizer(new Mt19937(12345))))->resolve($attacker, $defender);

    expect($attacker->refresh()->level)->toBe(2); // the level-up really happened

    $log = CombatLog::sole();
    expect($log->attacker_level)->toBe(1); // the fight was fought at level 1
    expect($log->defender_level)->toBe(1);
});

// ---------------------------------------------------------------------------
// Hardening pass: boundaries and invariants the suite only covered at a
// single point each.
// ---------------------------------------------------------------------------

test('the anti-farm halving starts strictly past FARM_GAP: a gap of exactly FARM_GAP pays in full', function (int $levelsAbove, bool $halved) {
    $attacker = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1 + $levelsAbove,
        'xp' => 0,
        'gold' => 0,
        'health' => 100,
        'strength' => 1000,
    ]);
    $defender = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'health' => 100,
        'dexterity' => 0, // never dodges, so the one-shot KO is certain for any seed
    ]);

    $result = (new CombatService(new Randomizer(new Mt19937(12345))))->resolve($attacker, $defender);

    $xp = CombatService::XP_BASE + 1 * CombatService::XP_PER_LEVEL;
    $gold = CombatService::GOLD_REWARD_BASE + 1 * CombatService::GOLD_REWARD_PER_LEVEL;

    expect($result->winner->id)->toBe($attacker->id);
    expect($result->xpChange)->toBe($halved ? intdiv($xp, 2) : $xp);
    expect($result->goldChange)->toBe($halved ? intdiv($gold, 2) : $gold);
    expect($attacker->refresh()->gold)->toBe($result->goldChange); // started at 0
})->with([
    'gap of exactly FARM_GAP' => [CombatService::FARM_GAP, false],
    'gap of FARM_GAP + 1' => [CombatService::FARM_GAP + 1, true],
    // Literal, so a retune of FARM_GAP cannot pass unnoticed (ADR-005: 5 to 2).
    'two levels above pays in full' => [2, false],
    'three levels above is halved' => [3, true],
]);

test('only the attacker is paid: a defender that wins gets no gold and no xp, and the log reads 0 / 0', function () {
    // Same fixture as the higher-speed-defender test above: the defender acts
    // first and one-shots the attacker.
    $attacker = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'gold' => 50,
        'health' => 100,
        'strength' => 5,
        'defense' => 5,
        'speed' => 50,
        'dexterity' => 0,
    ]);
    $defender = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'xp' => 0,
        'gold' => 0,
        'health' => 100,
        'strength' => 1000,
        'defense' => 5,
        'speed' => 100,
    ]);

    $result = (new CombatService(new Randomizer(new Mt19937(12345))))->resolve($attacker, $defender);

    expect($result->winner->id)->toBe($defender->id);
    expect($result->goldChange)->toBe(0);
    expect($result->xpChange)->toBe(0);

    $log = CombatLog::sole();
    expect($log->winner_id)->toBe($defender->id);
    expect($log->gold_change)->toBe(0);
    expect($log->xp_change)->toBe(0);

    // ADR-005 fork 4: defending pays nothing. The loser is still hospitalized.
    expect($attacker->refresh()->gold)->toBe(50);
    expect($attacker->isHospitalized())->toBeTrue();
    expect($defender->refresh()->gold)->toBe(0);
    expect($defender->xp)->toBe(0);
});

test('across many seeded fights the loser never gains or loses gold and only a winning attacker gains the formula reward', function () {
    // Regression guard for the 2026-09-04 mint. The defect it exists to catch is
    // a fight that moves the loser's gold at all, or pays a reward that is not
    // BASE + loser.level * PER_LEVEL (halved past FARM_GAP). The fighters are
    // drawn from their own seeded stream, apart from each fight's RNG.
    $draw = new Randomizer(new Mt19937(20260904));
    $fighter = fn () => Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => $draw->getInt(1, 30),
        'gold' => $draw->getInt(0, 500),
        'health' => $draw->getInt(60, 400),
        'strength' => $draw->getInt(1, 60),
        'defense' => $draw->getInt(1, 40),
        'speed' => $draw->getInt(0, 40),
        'dexterity' => $draw->getInt(0, 60),
    ]);

    $wins = ['attacker' => 0, 'defender' => 0];

    foreach (range(1, 40) as $seed) {
        $attacker = $fighter();
        $defender = $fighter();
        $before = [
            $attacker->id => ['gold' => $attacker->gold, 'level' => $attacker->level],
            $defender->id => ['gold' => $defender->gold, 'level' => $defender->level],
        ];

        $result = (new CombatService(new Randomizer(new Mt19937($seed))))->resolve($attacker, $defender);

        $winner = $before[$result->winner->id];
        $loser = $before[$result->loser->id];
        $wins[$result->winner->id === $attacker->id ? 'attacker' : 'defender']++;

        $reward = CombatService::GOLD_REWARD_BASE + $loser['level'] * CombatService::GOLD_REWARD_PER_LEVEL;
        if ($winner['level'] > $loser['level'] + CombatService::FARM_GAP) {
            $reward = intdiv($reward, 2);
        }

        expect(Character::find($result->loser->id)->gold)->toBe($loser['gold']);
        $paid = $result->winner->id === $attacker->id ? $reward : 0;
        expect(Character::find($result->winner->id)->gold)->toBe($winner['gold'] + $paid);
    }

    // Not vacuous: both sides won some fights, so both persistence paths ran.
    expect($wins['attacker'])->toBeGreaterThan(0);
    expect($wins['defender'])->toBeGreaterThan(0);
});

test('an equal-speed fight draws no miss roll: each swing consumes exactly one dodge roll and one damage roll', function () {
    // The `miss > 0` guard in resolveTurn() is what keeps every equal-speed RNG
    // stream byte-identical to the pre-ADR-003 one. A phantom miss draw would
    // leave $rng a step ahead of a mirror that replays only the documented rolls.
    $attacker = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'health' => 100,
        'strength' => 1000,
        'speed' => 5,
        'dexterity' => 0,
    ]);
    $defender = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'health' => 100,
        'strength' => 5,
        'speed' => 5,
        'dexterity' => 0,
    ]);
    $rng = new Randomizer(new Mt19937(4242));
    $mirror = new Randomizer(new Mt19937(4242));

    $result = (new CombatService($rng))->resolve($attacker, $defender);

    expect($result->events)->toHaveCount(1); // the attacker acts first on a tie and one-shots

    $mirror->getInt(1, 100);  // dodge roll
    $mirror->getInt(-1, 1);   // damage variance, level 1

    foreach (range(1, 8) as $_) {
        expect($rng->getInt(1, 100))->toBe($mirror->getInt(1, 100));
    }
});

test('miss is drawn before dodge and a missed swing draws nothing more, replayed against a mirror stream', function () {
    // Same fixture as the miss-before-dodge test above: the attacker is 200
    // slower (MISS_CAP miss) against a maxed dodge. The mirror replays the
    // ADR-003 draw order — miss, then dodge only if the swing connected, then
    // damage only if it was not dodged — and every event must agree with it.
    $attacker = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'health' => 200,
        'strength' => 30,
        'defense' => 5,
        'speed' => 0,
        'dexterity' => 0,
    ]);
    $defender = Character::forceCreate([
        'user_id' => User::factory()->create()->id,
        'level' => 1,
        'health' => 1000,
        'strength' => 5,
        'defense' => 5,
        'speed' => 200,
        'dexterity' => 200,
    ]);
    $rng = new Randomizer(new Mt19937(12345));
    $mirror = new Randomizer(new Mt19937(12345));

    $result = (new CombatService($rng))->resolve($attacker, $defender);

    $missed = 0;
    $dodged = 0;

    foreach ($result->events as $event) {
        $attackerSwing = $event['actor'] === 'attacker';

        // Only the slower fighter can miss; the faster one has a 0% chance, so
        // no roll is drawn for its swings at all.
        if ($attackerSwing) {
            $wasMiss = $mirror->getInt(1, 100) <= CombatService::MISS_CAP;
            expect($event['missed'])->toBe($wasMiss);

            if ($wasMiss) {
                $missed++;

                continue; // a miss ends the swing: no dodge roll, no damage roll
            }
        } else {
            expect($event['missed'])->toBeFalse();
        }

        $wasDodge = $mirror->getInt(1, 100) <= ($attackerSwing ? CombatService::DODGE_CAP : 0);
        expect($event['dodged'])->toBe($wasDodge);

        if ($wasDodge) {
            $dodged++;

            continue;
        }

        $mirror->getInt(-1, 1); // damage variance, level 1
    }

    // Not vacuous: the fight really contained a miss and a dodge.
    expect($missed)->toBeGreaterThan(0);
    expect($dodged)->toBeGreaterThan(0);

    // And it consumed exactly the stream the mirror did — nothing extra drawn.
    foreach (range(1, 8) as $_) {
        expect($rng->getInt(1, 100))->toBe($mirror->getInt(1, 100));
    }
});
