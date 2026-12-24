<?php

use App\Livewire\Battle;
use App\Models\Character;
use App\Models\CombatLog;
use App\Models\User;
use App\Services\CombatService;
use App\Services\GameActionException;
use App\Services\OpponentService;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Random\Engine\Mt19937;
use Random\Randomizer;

// ADR-005 (accepted 2026-12-25): the per-victim cap on paid wins and, below it,
// release protection. Numbers are written out, not read from the constants, so
// a silent retune fails here.

/** An attacker that acts first and one-shots any 100-HP mark, for any seed. */
function bountyHunter(array $attributes = []): Character
{
    return Character::forceCreate($attributes + [
        'user_id' => User::factory()->create()->id,
        'gold' => 0, 'health' => 1000, 'max_health' => 1000,
        'strength' => 1000, 'defense' => 50, 'speed' => 50, 'dexterity' => 0,
    ]);
}

function bountyMark(array $attributes = []): Character
{
    return Character::forceCreate($attributes + [
        'user_id' => User::factory()->create()->id,
        'gold' => 0, 'health' => 100, 'max_health' => 100, 'dexterity' => 0,
    ]);
}

/** One real fight from the rows as they are now. */
function bountyFight(Character $attacker, Character $defender, int $seed = 1)
{
    return (new CombatService(new Randomizer(new Mt19937($seed))))->resolve($attacker->fresh(), $defender->fresh());
}

/** Rows as resolve() writes them for wins the attacker was paid for. */
function paidWins(Character $attacker, Character $defender, int $count): void
{
    foreach (range(1, $count) as $_) {
        CombatLog::create([
            'attacker_id' => $attacker->id, 'defender_id' => $defender->id,
            'attacker_level' => 1, 'defender_level' => 1,
            'attacker_stats' => [], 'defender_stats' => [], 'events' => [],
            'winner_id' => $attacker->id, 'gold_change' => 25, 'xp_change' => 60,
        ]);
    }
}

test('six wins over one defender inside 24 hours pay, the seventh is fought but pays nothing', function () {
    $hunter = bountyHunter();
    $mark = bountyMark();

    foreach (range(1, 6) as $lap) {
        $result = bountyFight($hunter, $mark);
        expect($result->goldChange)->toBe(25)->and($result->rewardCapped)->toBeFalse();
        $this->travel(45)->minutes();
    }
    $before = $hunter->fresh();

    $seventh = bountyFight($hunter, $mark);

    expect($seventh->winner->id)->toBe($hunter->id)
        ->and($seventh->rewardCapped)->toBeTrue()
        ->and($seventh->goldChange)->toBe(0)
        ->and($seventh->xpChange)->toBe(0)
        ->and($seventh->leveledUp)->toBeFalse()
        ->and($hunter->fresh()->gold)->toBe($before->gold)
        ->and($hunter->fresh()->xp)->toBe($before->xp)
        ->and($mark->fresh()->isHospitalized())->toBeTrue();

    $log = CombatLog::latest('id')->first();
    expect(CombatLog::count())->toBe(7)
        ->and($log->winner_id)->toBe($hunter->id)
        ->and($log->gold_change)->toBe(0)
        ->and($log->xp_change)->toBe(0);
});

test('the window trails: a slot frees 24 hours after the win that used it, and a capped win does not extend it', function () {
    $hunter = bountyHunter();
    $mark = bountyMark();
    $combat = app(CombatService::class);
    $start = now();

    foreach (range(1, 7) as $lap) { // the seventh is capped
        bountyFight($hunter, $mark);
        $this->travel(45)->minutes();
    }
    expect($combat->paidWinsLeft($hunter, $mark))->toBe(0);

    // Only the first win has aged out.
    $this->travelTo($start->copy()->addHours(24)->addMinute());
    expect($combat->paidWinsLeft($hunter, $mark))->toBe(1)
        ->and(bountyFight($hunter, $mark)->goldChange)->toBe(25)
        ->and($combat->paidWinsLeft($hunter, $mark))->toBe(0);
});

test('the cap is per attacker and defender: another of either is unaffected', function () {
    $hunter = bountyHunter();
    $mark = bountyMark();
    paidWins($hunter, $mark, 6);

    expect(bountyFight($hunter, bountyMark())->goldChange)->toBe(25)
        ->and(bountyFight(bountyHunter(), $mark)->goldChange)->toBe(25);
});

test('a loss does not use up a paid win', function () {
    $hunter = bountyHunter();
    $mark = bountyMark();
    paidWins($hunter, $mark, 5);
    CombatLog::latest('id')->first()->update(['winner_id' => $mark->id, 'gold_change' => 0, 'xp_change' => 0]);

    expect(app(CombatService::class)->paidWinsLeft($hunter, $mark))->toBe(2);
});

test('a halved win counts as paid', function () {
    $level = 1 + CombatService::FARM_GAP + 1;
    $hunter = bountyHunter(['level' => $level]);
    $mark = bountyMark();
    paidWins($hunter, $mark, 5);

    expect(bountyFight($hunter, $mark)->goldChange)->toBe(12); // floor(25 / 2), the sixth
    $this->travel(45)->minutes();
    expect(bountyFight($hunter, $mark)->rewardCapped)->toBeTrue();
});

test('the cap draws nothing from the RNG: a capped fight replays an uncapped one swing for swing', function () {
    // Stats that make the fight actually roll: dodges and damage variance.
    $stats = ['strength' => 30, 'defense' => 5, 'speed' => 20, 'dexterity' => 60, 'health' => 100, 'max_health' => 100];
    [$a, $b] = [bountyHunter($stats), bountyMark($stats)];
    [$c, $d] = [bountyHunter($stats), bountyMark($stats)];
    paidWins($c, $d, 6);

    $paidRng = new Randomizer(new Mt19937(99));
    $cappedRng = new Randomizer(new Mt19937(99));
    $paid = (new CombatService($paidRng))->resolve($a, $b);
    $capped = (new CombatService($cappedRng))->resolve($c, $d);

    expect($capped->events)->toBe($paid->events)
        ->and($cappedRng->getInt(0, PHP_INT_MAX))->toBe($paidRng->getInt(0, PHP_INT_MAX));
});

test('the mark card says when no bounty is left, and a capped win reads as a victory', function () {
    $hunter = bountyHunter();
    $mark = bountyMark();
    paidWins($hunter, $mark, 6);
    $this->actingAs($hunter->user);

    Livewire::test(Battle::class)
        ->call('search')
        ->assertSee('No bounty left on this one today.')
        ->call('attack')
        ->assertSet('lastFight.reward_capped', true, true)
        ->assertSee('Victory')
        ->assertDontSee('Defeated')
        ->assertSee('No bounty: thou hast taken all this one will pay today.');
});

test('the mark card says nothing about bounty while a paid win is left', function () {
    $hunter = bountyHunter();
    $mark = bountyMark();
    paidWins($hunter, $mark, 5);
    $this->actingAs($hunter->user);

    Livewire::test(Battle::class)
        ->call('search')
        ->assertDontSee('No bounty left')
        ->call('attack')
        ->assertSet('lastFight.reward_capped', false, true)
        ->assertDontSee('No bounty');
});

// Release protection (ADR-005 fork 2): 10 minutes after leaving hospital, humans only.

test('a human is neither revealed nor attackable for 10 minutes after leaving hospital', function () {
    $this->freezeSecond();
    $hunter = bountyHunter();
    $mark = bountyMark(['hospitalized_until' => now()]);
    $search = app(OpponentService::class);

    $this->travel(10 * 60 - 1)->seconds();
    expect($mark->fresh()->isProtected())->toBeTrue()
        ->and(fn () => $search->find($hunter->fresh()))->toThrow(GameActionException::class, 'There is no one else to face.')
        ->and(fn () => bountyFight($hunter, $mark))->toThrow(GameActionException::class, 'That one has only just left the infirmary.')
        ->and(CombatLog::count())->toBe(0);

    $this->travel(1)->seconds();
    expect($mark->fresh()->isProtected())->toBeFalse()
        ->and($search->find($hunter->fresh())->id)->toBe($mark->id)
        ->and(bountyFight($hunter, $mark)->winner->id)->toBe($hunter->id);
});

test('protection is re-checked under the lock, so a stale read of the defender does not get through', function () {
    $hunter = bountyHunter();
    $mark = bountyMark();
    $stale = $mark->fresh();
    $mark->forceFill(['hospitalized_until' => now()->subMinute()])->save();

    expect(fn () => (new CombatService)->resolve($hunter, $stale))
        ->toThrow(GameActionException::class, 'That one has only just left the infirmary.')
        ->and(CombatLog::count())->toBe(0);
});

test('a protected character can still attack', function () {
    $hunter = bountyHunter(['hospitalized_until' => now()->subMinute()]);

    expect(bountyFight($hunter, bountyMark())->winner->id)->toBe($hunter->id);
});

test('a mark that becomes protected reads as no mark, so the replacement is free', function () {
    $hunter = bountyHunter(['gold' => 100]);
    $first = bountyMark();
    $search = app(OpponentService::class);
    $search->find($hunter);
    $other = bountyMark();
    $first->forceFill(['hospitalized_until' => now()->subMinute()])->save();

    expect($search->current($hunter->fresh()))->toBeNull()
        ->and($search->cost($hunter->fresh()))->toBe(0)
        ->and($search->find($hunter->fresh())->id)->toBe($other->id)
        ->and($hunter->fresh()->gold)->toBe(100);
});

test('bots are exempt: revealable and attackable the moment they leave hospital', function () {
    $hunter = bountyHunter();
    $bot = bountyMark(['hospitalized_until' => now()]);
    $bot->forceFill(['is_bot' => true])->save();

    expect($bot->fresh()->isProtected())->toBeFalse()
        ->and(app(OpponentService::class)->find($hunter->fresh())->id)->toBe($bot->id)
        ->and(bountyFight($hunter, $bot)->winner->id)->toBe($hunter->id);
});

test('a bot still in hospital is not revealed', function () {
    $bot = bountyMark(['hospitalized_until' => now()->addMinute()]);
    $bot->forceFill(['is_bot' => true])->save();

    expect(fn () => app(OpponentService::class)->find(bountyHunter()))
        ->toThrow(GameActionException::class, 'There is no one else to face.');
});

// The per-victim count runs inside every fight's locked transaction.
test('the pair count has an index to run on', function () {
    expect(Schema::hasIndex('combat_logs', ['attacker_id', 'defender_id', 'created_at']))->toBeTrue();
});
