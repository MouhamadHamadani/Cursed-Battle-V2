<?php

namespace App\Services;

use App\Models\Character;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Opponent search: one mark revealed at a time, held on the character row.
 *
 * The first reveal is free. Rejecting the revealed mark for another is a
 * re-roll, and re-rolls get steadily more expensive until the character
 * commits to a fight — CombatService zeroes the counter when it does.
 *
 * State lives in `characters.opponent_id` / `.opponent_rerolls` rather than in
 * the session or the Livewire component so a refresh, a second tab or a logout
 * cannot be used to dodge the price.
 *
 * Marks are drawn from a level window around the seeker (ADR-006 open item 1,
 * Phase 4a) so a newcomer is not matched against a veteran: find() reveals
 * only marks within LEVEL_WINDOW levels and widens one level at a time while
 * fewer than MIN_ELIGIBLE_MARKS eligible marks are in reach.
 */
class OpponentService
{
    /** Gold for the first re-roll. Doubles per re-roll already bought: 10, 20, 40, 80... */
    public const REROLL_BASE = 10;

    /**
     * How many levels either side of the seeker a mark may sit (ADR-006 open
     * item 1, owner-approved 2026-12-12). Owner tunable, to be confirmed by
     * the balance-analyst (ADR-006 Action Item 2); the window only ever
     * widens past this, never narrows.
     */
    public const LEVEL_WINDOW = 2;

    /**
     * The stall floor: below this many eligible marks in reach the window
     * widens (ADR-006 open item 1). Owner tunable, to be confirmed by the
     * balance-analyst (ADR-006 Action Item 2).
     */
    public const MIN_ELIGIBLE_MARKS = 5;

    /**
     * Exponent ceiling for the doubling curve.
     *
     * ponytail: flat past this point (10 * 2^16 = 655,360 gold, far beyond
     * what any character can pay) purely to keep the arithmetic bounded. If
     * the economy ever grows into that range, replace the curve rather than
     * raising the cap.
     */
    public const REROLL_EXPONENT_CAP = 16;

    /**
     * The mark currently revealed, or null if there is none.
     *
     * A reveal the game itself invalidated — the mark got hospitalized after
     * being revealed (or is still under release protection), or was deleted —
     * reads as no mark at all, which makes the
     * replacement free (cost() prices off this). The player paid for a usable
     * target and did not get to use it; charging again for the game's own doing
     * would be a bug, not a balance choice.
     *
     * PURE READ. This runs twice per Battle render (the opponent and searchCost
     * computeds), so it must not write: clearing opponent_id here turned a plain
     * GET into two UPDATEs. Nothing needs the write — find() overwrites
     * opponent_id on its next success and CombatService::persistOutcome() clears
     * it after a committed fight, so a stale id is inert until then and every
     * reader routes through this method.
     */
    public function current(Character $character): ?Character
    {
        if ($character->opponent_id === null) {
            return null;
        }

        $opponent = Character::with('user')->find($character->opponent_id);

        return $opponent === null || $opponent->isHospitalized() || $opponent->isProtected() ? null : $opponent;
    }

    /**
     * What the next find() will charge: nothing when no mark is revealed,
     * an escalating price when one is being thrown away.
     */
    public function cost(Character $character): int
    {
        return $this->current($character) === null ? 0 : $this->rerollCost($character->opponent_rerolls);
    }

    /**
     * Reveal an opponent, charging for it if this is a re-roll. Multi-write
     * (gold + counter + the reveal itself) so it runs inside a transaction
     * with a row lock on the character, same shape as MarketService::buy().
     *
     * Only marks within LEVEL_WINDOW levels of the seeker are revealed; the
     * window widens a level at a time until MIN_ELIGIBLE_MARKS eligible marks
     * are in reach or it covers the whole pool. "Eligible" is: not the seeker,
     * not the mark being rejected, not hospitalized and, for a human, not under
     * release protection. Nobody eligible at any
     * distance is the only way to get "no one else to face".
     *
     * @throws GameActionException
     */
    public function find(Character $character): Character
    {
        app(ActivityService::class)->resolvePending($character);

        return DB::transaction(function () use ($character) {
            $fresh = Character::whereKey($character->id)->lockForUpdate()->firstOrFail();

            // Guarded so gold is never taken for a hunt the character cannot
            // act on — both states block attacking outright (ADR-001, ADR-002).
            if ($fresh->isHospitalized()) {
                throw new GameActionException('You are hospitalized and cannot fight.');
            }

            if ($fresh->isBusy()) {
                throw new GameActionException('Thou canst not hunt for a mark while '.ActivityService::describe($fresh->activity_type).'.');
            }

            $rejectedId = $this->current($fresh)?->id;
            $cost = $rejectedId === null ? 0 : $this->rerollCost($fresh->opponent_rerolls);

            if ($fresh->gold < $cost) {
                throw new GameActionException('Not enough gold to seek another.');
            }

            $eligible = Character::query()
                ->whereKeyNot($fresh->id)
                // A paid re-roll that hands back the same face is not a re-roll.
                ->when($rejectedId, fn ($query) => $query->whereKeyNot($rejectedId))
                // The query form of isHospitalized() / isProtected() (ADR-005).
                ->where(fn ($query) => $query
                    ->whereNull('hospitalized_until')
                    ->orWhere('hospitalized_until', '<=', now()->subMinutes(CombatService::RELEASE_PROTECTION_MINUTES))
                    ->orWhere(fn ($bot) => $bot->where('is_bot', true)->where('hospitalized_until', '<=', now())));

            $radius = $this->windowRadius($eligible, $fresh->level);

            $opponent = $eligible
                ->whereBetween('level', [max(0, $fresh->level - $radius), $fresh->level + $radius])
                ->with('user')
                ->inRandomOrder()
                ->first();

            // Thrown before any write, so a fruitless search costs nothing.
            if ($opponent === null) {
                throw new GameActionException('There is no one else to face.');
            }

            $fresh->gold -= $cost;
            $fresh->opponent_id = $opponent->id;

            if ($rejectedId !== null) {
                $fresh->opponent_rerolls++;
            }

            $fresh->save();

            return $opponent;
        });
    }

    /**
     * The smallest radius >= LEVEL_WINDOW that puts MIN_ELIGIBLE_MARKS of the
     * eligible marks within that many levels of $level, capped at the farthest
     * eligible mark (whole pool). One grouped query over the eligible set, so
     * the cost does not grow with the pool.
     *
     * CAST(... AS SIGNED): level is UNSIGNED, and MySQL raises "BIGINT UNSIGNED
     * value is out of range" when `level - ?` goes negative.
     *
     * @param  Builder<Character>  $eligible
     */
    private function windowRadius(Builder $eligible, int $level): int
    {
        $marksByGap = (clone $eligible)->toBase()
            ->selectRaw('ABS(CAST(level AS SIGNED) - ?) AS gap, COUNT(*) AS n', [$level])
            ->groupBy('gap')
            ->orderBy('gap')
            ->pluck('n', 'gap');

        $radius = self::LEVEL_WINDOW;
        $inReach = 0;

        foreach ($marksByGap as $gap => $count) {
            if ($inReach >= self::MIN_ELIGIBLE_MARKS && $gap > $radius) {
                break;
            }

            $inReach += $count;
            $radius = max($radius, $gap);
        }

        return $radius;
    }

    private function rerollCost(int $rerollsAlreadyBought): int
    {
        return self::REROLL_BASE * (2 ** min($rerollsAlreadyBought, self::REROLL_EXPONENT_CAP));
    }
}
