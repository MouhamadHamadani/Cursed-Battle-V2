<?php

use App\Models\Character;
use App\Models\User;
use App\Services\CombatService;
use App\Services\GameActionException;
use App\Services\OpponentService;
use Illuminate\Support\Arr;

/** A character with sane defaults; pass overrides for whatever the test cares about. */
function fighter(array $attributes = []): Character
{
    return Character::forceCreate(['user_id' => User::factory()->create()->id] + $attributes);
}

function opponents(): OpponentService
{
    return app(OpponentService::class);
}

test('the first search is free and reveals an eligible opponent', function () {
    $me = fighter(['gold' => 100]);
    $them = fighter();

    $found = opponents()->find($me);

    expect($found->id)->toEqual($them->id);
    expect($me->fresh()->gold)->toEqual(100);
    expect($me->fresh()->opponent_id)->toEqual($them->id);
    expect($me->fresh()->opponent_rerolls)->toEqual(0);
});

test('cost is zero with no mark revealed and the escalating price once there is one', function () {
    $me = fighter(['gold' => 1000]);
    fighter();
    fighter();
    fighter();

    expect(opponents()->cost($me))->toEqual(0);

    opponents()->find($me);
    expect(opponents()->cost($me->fresh()))->toEqual(10);

    opponents()->find($me->fresh());
    expect(opponents()->cost($me->fresh()))->toEqual(20);

    opponents()->find($me->fresh());
    expect(opponents()->cost($me->fresh()))->toEqual(40);
});

test('re-rolls charge the escalating price and bank the counter', function () {
    $me = fighter(['gold' => 1000]);
    fighter();
    fighter();
    fighter();

    opponents()->find($me);                    // free
    opponents()->find($me->fresh());           // 10
    opponents()->find($me->fresh());           // 20

    expect($me->fresh()->gold)->toEqual(970);
    expect($me->fresh()->opponent_rerolls)->toEqual(2);
});

test('a re-roll never hands back the mark being rejected', function () {
    $me = fighter(['gold' => 1000]);
    fighter();
    fighter();

    $first = opponents()->find($me);
    $second = opponents()->find($me->fresh());

    expect($second->id)->not->toEqual($first->id);
});

test('a re-roll with too little gold is rejected and changes nothing', function () {
    $me = fighter(['gold' => 5]);
    fighter();
    fighter();

    $revealed = opponents()->find($me);

    expect(fn () => opponents()->find($me->fresh()))
        ->toThrow(GameActionException::class, 'Not enough gold to seek another.');

    expect($me->fresh()->gold)->toEqual(5);
    expect($me->fresh()->opponent_id)->toEqual($revealed->id);
    expect($me->fresh()->opponent_rerolls)->toEqual(0);
});

test('the reveal survives a fresh read of the character - a refresh is not a free re-roll', function () {
    $me = fighter(['gold' => 100]);
    $them = fighter();

    opponents()->find($me);

    // Everything a component would have held in memory is thrown away here.
    expect(opponents()->current(Character::findOrFail($me->id))->id)->toEqual($them->id);
    expect(opponents()->cost(Character::findOrFail($me->id)))->toEqual(10);
});

test('self is never revealed', function () {
    $me = fighter(['gold' => 100]);

    expect(fn () => opponents()->find($me))
        ->toThrow(GameActionException::class, 'There is no one else to face.');

    expect($me->fresh()->opponent_id)->toBeNull();
});

test('a hospitalized character is never revealed', function () {
    $me = fighter(['gold' => 100]);
    fighter(['hospitalized_until' => now()->addMinutes(10)]);

    expect(fn () => opponents()->find($me))
        ->toThrow(GameActionException::class, 'There is no one else to face.');
});

test('a fruitless search costs nothing', function () {
    $me = fighter(['gold' => 100]);
    $them = fighter();

    opponents()->find($me);                    // free, reveals the only other character
    $them->forceFill(['hospitalized_until' => now()->addMinutes(10)])->save();

    expect(fn () => opponents()->find($me->fresh()))
        ->toThrow(GameActionException::class, 'There is no one else to face.');

    expect($me->fresh()->gold)->toEqual(100);
    expect($me->fresh()->opponent_rerolls)->toEqual(0);
});

test('a mark hospitalized after being revealed reads as no mark, and the replacement is free', function () {
    $me = fighter(['gold' => 100]);
    fighter();
    fighter();

    // Which of the two is revealed is random — hospitalize whoever it was.
    $revealed = opponents()->find($me);
    $revealed->forceFill(['hospitalized_until' => now()->addMinutes(10)])->save();

    expect(opponents()->current($me->fresh()))->toBeNull();
    expect(opponents()->cost($me->fresh()))->toEqual(0);

    // current() is a pure read (it runs twice per Battle render), so the stale
    // id survives until an action overwrites it. Inert either way: every reader
    // goes through current(), which reports no mark.
    expect($me->fresh()->opponent_id)->toEqual($revealed->id);

    $replacement = opponents()->find($me->fresh());

    expect($me->fresh()->gold)->toEqual(100);              // the free replacement still stands
    expect($me->fresh()->opponent_id)->toEqual($replacement->id); // and the stale id is overwritten
});

test('a deleted mark clears the reveal', function () {
    $me = fighter(['gold' => 100]);
    $them = fighter();

    opponents()->find($me);
    $them->delete();

    expect(opponents()->current($me->fresh()))->toBeNull();
});

test('a hospitalized character cannot search, and is not charged', function () {
    $me = fighter(['gold' => 100, 'hospitalized_until' => now()->addMinutes(10)]);
    fighter();

    expect(fn () => opponents()->find($me))
        ->toThrow(GameActionException::class, 'You are hospitalized and cannot fight.');

    expect($me->fresh()->gold)->toEqual(100);
    expect($me->fresh()->opponent_id)->toBeNull();
});

test('a busy character cannot search, and the refusal names what they are doing', function () {
    $me = fighter([
        'gold' => 100,
        'activity_type' => 'train',
        'activity_stat' => 'strength',
        'activity_completes_at' => now()->addMinutes(10),
    ]);
    fighter();

    expect(fn () => opponents()->find($me))
        ->toThrow(GameActionException::class, 'training');

    expect($me->fresh()->gold)->toEqual(100);
});

test('committing to a fight resets the search to free, win or lose', function () {
    // Attacker one-shots: defender never dodges, strength gap swamps variance.
    $me = fighter([
        'gold' => 1000, 'health' => 200, 'max_health' => 200,
        'strength' => 1000, 'defense' => 5, 'dexterity' => 5,
    ]);
    fighter(['dexterity' => 0]);
    fighter(['dexterity' => 0]);

    opponents()->find($me);                        // free
    $target = opponents()->find($me->fresh());     // paid re-roll

    expect($me->fresh()->opponent_rerolls)->toEqual(1);

    app(CombatService::class)->resolve($me->fresh(), $target);

    expect($me->fresh()->opponent_id)->toBeNull();
    expect($me->fresh()->opponent_rerolls)->toEqual(0);
    expect(opponents()->cost($me->fresh()))->toEqual(0);
});

test('losing a fight also resets the search to free', function () {
    // Mirror of the above: the defender one-shots the attacker instead.
    $me = fighter(['gold' => 1000, 'health' => 10, 'dexterity' => 0]);
    $them = fighter([
        'health' => 200, 'max_health' => 200,
        'strength' => 1000, 'defense' => 5, 'speed' => 50, // acts first: one-shots $me before it can swing
    ]);

    opponents()->find($me);
    $me->forceFill(['opponent_rerolls' => 3])->save();

    $result = app(CombatService::class)->resolve($me->fresh(), $them);

    expect($result->winner->id)->toEqual($them->id);
    expect($me->fresh()->opponent_id)->toBeNull();
    expect($me->fresh()->opponent_rerolls)->toEqual(0);
});

test('the defender search state is untouched - they did not choose the fight', function () {
    $me = fighter([
        'health' => 200, 'max_health' => 200,
        'strength' => 1000, 'defense' => 5, 'dexterity' => 5,
    ]);
    $them = fighter(['dexterity' => 0]);
    $bystander = fighter();

    // The defender has a search of their own in flight.
    $them->forceFill(['opponent_id' => $bystander->id, 'opponent_rerolls' => 2])->save();
    opponents()->find($me);

    app(CombatService::class)->resolve($me->fresh(), $them);

    expect($them->fresh()->opponent_id)->toEqual($bystander->id);
    expect($them->fresh()->opponent_rerolls)->toEqual(2);
});

test('the re-roll price is capped so the arithmetic stays bounded', function () {
    $me = fighter(['gold' => 100, 'opponent_rerolls' => 999]);
    $them = fighter();
    $me->forceFill(['opponent_id' => $them->id])->save();

    $capped = OpponentService::REROLL_BASE * (2 ** OpponentService::REROLL_EXPONENT_CAP);

    expect(opponents()->cost($me))->toEqual($capped);
});

// ---------------------------------------------------------------------------
// Level window (ADR-006 open item 1, Phase 4a): reveal only marks within
// LEVEL_WINDOW levels of the seeker, widening a level at a time while fewer
// than MIN_ELIGIBLE_MARKS eligible marks are in reach. inRandomOrder() is not
// seedable, so these assert membership over repeated draws, never "which one".
// ---------------------------------------------------------------------------

/** $count marks at each given level, keyed by level => their ids. */
function marksAt(array $countsByLevel, array $attributes = []): array
{
    $ids = [];

    foreach ($countsByLevel as $level => $count) {
        for ($i = 0; $i < $count; $i++) {
            $ids[$level][] = fighter(['level' => $level] + $attributes)->id;
        }
    }

    return $ids;
}

/** The ids revealed over repeated first (free) searches; each draw starts from a clean slate. */
function drawnMarks(Character $me, int $draws = 40): array
{
    $drawn = [];

    for ($i = 0; $i < $draws; $i++) {
        Character::whereKey($me->id)->update(['opponent_id' => null, 'opponent_rerolls' => 0]);
        $drawn[] = opponents()->find($me->fresh())->id;
    }

    return $drawn;
}

test('the window reveals only marks within two levels of the seeker', function () {
    $me = fighter(['level' => 5, 'gold' => 100]);
    $inside = marksAt([3 => 1, 4 => 1, 5 => 1, 6 => 1, 7 => 1]);
    marksAt([1 => 1, 9 => 1, 20 => 1]);

    expect(OpponentService::LEVEL_WINDOW)->toEqual(2);
    expect(OpponentService::MIN_ELIGIBLE_MARKS)->toEqual(5);

    expect(array_diff(drawnMarks($me), Arr::flatten($inside)))->toBeEmpty();
});

test('a level-1 seeker is never shown a level-12 mark while the window is stocked', function () {
    $me = fighter(['level' => 1, 'gold' => 100]);
    $far = marksAt([12 => 1]);
    $near = marksAt([1 => 2, 2 => 2, 3 => 2]);

    $drawn = drawnMarks($me);

    expect(array_intersect($drawn, $far[12]))->toBeEmpty();
    expect(array_diff($drawn, Arr::flatten($near)))->toBeEmpty();
});

test('the window widens only as far as it takes to reach five marks', function () {
    $me = fighter(['level' => 5, 'gold' => 100]);
    $inside = marksAt([4 => 1, 6 => 1]);   // gap 1: two in the window
    $gapThree = marksAt([8 => 3]);          // radius 3 makes 2 + 3 = 5
    $gapFive = marksAt([10 => 3]);          // never needed

    $drawn = drawnMarks($me);

    expect(array_diff($drawn, [...Arr::flatten($inside), ...$gapThree[8]]))->toBeEmpty();
    expect(array_intersect($drawn, $gapFive[10]))->toBeEmpty();
});

test('the window widens to the whole pool when fewer than five are eligible anywhere', function () {
    $me = fighter(['level' => 1, 'gold' => 100]);
    $far = marksAt([30 => 2]);

    expect(array_diff(drawnMarks($me, 10), $far[30]))->toBeEmpty();
});

test('the window is symmetric: a high-level seeker widens downward', function () {
    $me = fighter(['level' => 30, 'gold' => 100]);
    $low = marksAt([1 => 2]);

    expect(array_diff(drawnMarks($me, 10), $low[1]))->toBeEmpty();
});

test('with nobody eligible at any distance the search fails, and costs nothing', function () {
    $me = fighter(['level' => 5, 'gold' => 100]);
    marksAt([5 => 3, 20 => 2], ['hospitalized_until' => now()->addMinutes(10)]);

    expect(fn () => opponents()->find($me))
        ->toThrow(GameActionException::class, 'There is no one else to face.');

    expect($me->fresh()->gold)->toEqual(100);
    expect($me->fresh()->opponent_id)->toBeNull();
    expect($me->fresh()->opponent_rerolls)->toEqual(0);
});

test('a seeker alone in the pool still gets "no one else to face"', function () {
    $me = fighter(['level' => 7, 'gold' => 100]);

    expect(fn () => opponents()->find($me))
        ->toThrow(GameActionException::class, 'There is no one else to face.');

    expect($me->fresh()->gold)->toEqual(100);
    expect($me->fresh()->opponent_id)->toBeNull();
});

test('hospitalized marks inside the window are neither counted toward the floor nor revealed', function () {
    $me = fighter(['level' => 5, 'gold' => 100]);
    $hospitalized = marksAt([4 => 2, 5 => 2, 6 => 1], ['hospitalized_until' => now()->addMinutes(10)]);
    $reachable = marksAt([9 => 1]);   // gap 4, the only eligible mark anywhere

    // Counting the five hospitalized marks would satisfy the floor at radius 2
    // and leave the window empty; they must not, so the window widens to L9.
    $drawn = drawnMarks($me, 10);

    expect(array_unique($drawn))->toEqual([$reachable[9][0]]);
    expect(array_intersect($drawn, Arr::flatten($hospitalized)))->toBeEmpty();
});

test('once a hospital stay and its release protection have passed, the mark is eligible again', function () {
    $me = fighter(['level' => 5, 'gold' => 100]);
    $back = marksAt([5 => 5], ['hospitalized_until' => now()->addMinutes(10)]);
    marksAt([12 => 1]);

    $this->travel(10 + CombatService::RELEASE_PROTECTION_MINUTES + 1)->minutes();

    expect(array_diff(drawnMarks($me), Arr::flatten($back)))->toBeEmpty();
});

test('the re-roll price is unchanged by the window: free, then 10, then 20', function () {
    $me = fighter(['level' => 5, 'gold' => 1000]);
    marksAt([4 => 2, 5 => 2, 6 => 2]);

    opponents()->find($me);
    expect($me->fresh()->gold)->toEqual(1000);
    expect(opponents()->cost($me->fresh()))->toEqual(OpponentService::REROLL_BASE);

    opponents()->find($me->fresh());
    expect($me->fresh()->gold)->toEqual(1000 - OpponentService::REROLL_BASE);
    expect(opponents()->cost($me->fresh()))->toEqual(OpponentService::REROLL_BASE * 2);

    opponents()->find($me->fresh());
    expect($me->fresh()->gold)->toEqual(1000 - OpponentService::REROLL_BASE * 3);
    expect($me->fresh()->opponent_rerolls)->toEqual(2);
});

test('a re-roll never returns the rejected mark, even when the window holds only two marks', function () {
    $me = fighter(['level' => 5, 'gold' => 1000]);
    $pair = marksAt([5 => 2]);
    $beyond = marksAt([20 => 1]);

    for ($i = 0; $i < 20; $i++) {
        Character::whereKey($me->id)->update(['opponent_id' => null, 'opponent_rerolls' => 0]);

        $first = opponents()->find($me->fresh());
        $second = opponents()->find($me->fresh());

        expect($second->id)->not->toEqual($first->id);
        expect($second->id)->toBeIn([...$pair[5], ...$beyond[20]]);
    }
});

test('a re-roll with only the rejected mark in reach is fruitless, and costs nothing', function () {
    $me = fighter(['level' => 5, 'gold' => 100]);
    $only = marksAt([5 => 1]);

    opponents()->find($me);

    expect(fn () => opponents()->find($me->fresh()))
        ->toThrow(GameActionException::class, 'There is no one else to face.');

    expect($me->fresh()->gold)->toEqual(100);
    expect($me->fresh()->opponent_id)->toEqual($only[5][0]);
    expect($me->fresh()->opponent_rerolls)->toEqual(0);
});

test('current() and cost() still honour a stored mark that has fallen out of the window', function () {
    $me = fighter(['level' => 1, 'gold' => 100]);
    $far = marksAt([12 => 1]);
    $me->forceFill(['opponent_id' => $far[12][0]])->save();

    expect(opponents()->current($me->fresh())->id)->toEqual($far[12][0]);
    expect(opponents()->cost($me->fresh()))->toEqual(OpponentService::REROLL_BASE);

    // Still unusable the moment they are hospitalized, window or no window.
    Character::whereKey($far[12][0])->update(['hospitalized_until' => now()->addMinutes(10)]);

    expect(opponents()->current($me->fresh()))->toBeNull();
    expect(opponents()->cost($me->fresh()))->toEqual(0);
});
