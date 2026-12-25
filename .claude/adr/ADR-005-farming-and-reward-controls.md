# ADR-005: Farming and Reward Controls

**Status:** Accepted (2026-12-25, owner), with the values in "Owner decision" below
**Date:** 2026-09-30
**Deciders:** Mouhamad (project owner)
**Related:**
- [ADR-004](ADR-004-population-and-opponent-pool.md) is decided alongside this one. Its NPC half needs this ADR's per-victim cap, and fork 4 here sets its gate threshold and removes its NPC-earning guard.
- [ADR-001](ADR-001-combat-hospital-leveling.md): the 2026-09-04 minted-reward addendum, which this ADR keeps; §Hospital; `FARM_GAP` in §Tunables; and "Revisit post-MVP", which already names level-range attack restrictions, an energy or "nerve" cost per attack, and pay-to-heal.
- [ADR-002](ADR-002-timed-sessions.md) fork 1.

**Supersedes:** nothing. If accepted, ADR-001 gets a dated addendum covering the paid side, the per-victim cap and release protection (Action Items). ADR-001's decision text is not edited.

---

## Owner decision (2026-12-25)

Accepted by the owner. Where this section differs from the text below, this section wins.

| Question | Decision |
|---|---|
| Per-victim cap (fork 1) | **6** paid wins per (attacker, defender) in a trailing **24 h**. Later fights still happen and pay nothing. |
| Release protection (fork 2) | **10 minutes** after leaving hospital, for **humans only. Bots (`is_bot`) are exempt.** |
| Daily reward cap, energy or nerve cost (fork 3) | None. |
| Who is paid (fork 4) | **Only the attacker.** |
| `FARM_GAP` (fork 5) | **5 → 2.** |
| Re-roll pricing (fork 6) | Unchanged. |
| Forks 7, 8 and 9 | As written, except that protection does not apply to bots. |

**The bot exemption is the owner's decision and differs from this ADR's recommendation** (fork 2 and fork 9: protection for every character, NPCs included). Its effect: a bot is revealable and attackable the moment it leaves hospital, as before. The per-victim cap does apply to bots.

**Known limit, accepted and not fixed here:** one strong player can still keep many bots hospitalized (exploit proof `tests/Exploits/BotLoopTest.php`, B-01). The cap limits the pay per bot, not how many bots one player can hold.

**Open questions, as closed for implementation.** DB-5: the index is `(attacker_id, defender_id, created_at)`. DB-6: the count runs after `lockBoth()`, and two fights on the same pair cannot overlap, so correctness does not depend on the isolation level. DB-7: `created_at` stays written by Eloquent from the app clock. EA-1 to EA-3 and BA-1 to BA-3: see the measurements in `docs/balance/adr-005-rerun-2026-12-25.md`; what they do not cover is listed there.

---

## Context

### The loop as coded

- **The mint.** The winner receives `20 + 5 × loser.level` gold and `50 + 10 × loser.level` XP. Both are halved when `winner.level > loser.level + FARM_GAP` (5), and the loser pays nothing (`CombatService::persistOutcome()`, `CombatService.php:333-357`; ADR-001 addendum 2026-09-04). The winner is paid **whichever side it was on**. Gold is deliberately not conserved across a fight; this ADR does not treat the mint as a bug.
- **The only limit on repeats is the loser's 30-minute stay** (`:336`).
  - Attacking costs nothing: `assertCanFight()` (`:144-167`) checks no resource.
  - The next reveal is free after every fight (`:330-331`).
  - The reveal is uniform over everyone eligible (`OpponentService.php:101-107`).
  - Being busy does not block being attacked (ADR-002 fork 1).

### What it costs, measured (`docs/balance/balance-report-2026-09-29.md`, `docs/audits/exploit-audit-2026-09-29.md`)

- **F-01, alt ring (§5a).** With k = 5 passive alts over 4 h: 40/40 wins, 935 gold (233.8/h) and 2,250 XP (562.5/h), L1 → L7. After FARM_GAP halving each alt still pays 60 XP/h, 5× Work's 12 XP/h. Income is linear in k with no ceiling, and k = 5 reaches L20 in 72 h, against 1,558 h on Work.
- **F-04, repeat victim (§5d).** A level-20 player against a level-1 newcomer: 24 laps in 12 h, the victim's combat window is **0 s**, and the griefer is paid 24 gold/h and 60 XP/h. Four strong bystanders do not help: the re-rolls to find the victim cost 80–117 gold a hit, 0.1% of a level-20's idle gold.
- **Trading pair (§5b).** 287–377 XP/h per pair at L10 (143–189 per player).
- **Defend-mode amplifier (§5c).** Alts attack the busy main, which is paid as the defender: +12% income, +26% refill energy.
- **Losing costs nothing (§6b.1).** A loss means a 30-minute lockout, HP that regenerates, and 0 gold. The audit calls this the root of F-01 and F-04 (audit §3, "Hospital as a shelter"). It is also the root of ADR-004's small-pool trap.
- **Required effect size (§5e, §6d).**
  - For Work to compete, the per-victim repeat-win XP must fall by `1 − 12/(60k)` of today's halved yield: **80% for k = 1, 96% for k = 5, 98% for k = 10**. Before halving (`1 − 12/(120k)`) it is 90% for k = 1.
  - Otherwise k must be bounded, or the attacker's total must be.
  - For F-04, any combat window above 0 s is an improvement.
- **Honest reference rates (§6c).**
  - The best honest loop at N = 20 fights 3.3 times an hour, about **once per mark every 6 h**.
  - The trainer-fighter hits each mark **once per 80 min**.
  - A ring hits each alt twice an hour, the hospital maximum.
- **Idle accounts are alts to the code (§5e).** The trainer-fighter farming 20 inactive characters it does not own earns 1,325 XP/h at L30 → L42. Any F-01 fix also changes that.

### What already exists to build on

- **`combat_logs` already records every fight**, written in the same transaction as the payout (`:364-375`):
  - `attacker_id`, `defender_id` and `winner_id`, each with an FK index from `foreignId()->constrained()`;
  - `gold_change` and `xp_change`, from the attacker's side (0 when the attacker lost, `:359-362`);
  - `created_at`, with no index.
  - Eloquent writes `created_at` from the app clock (`CombatLog` keeps timestamps with `UPDATED_AT = null`, `CombatLog.php:14`), so `travel()` ages it in tests.
- **`hospitalized_until` is never cleared after release.** `Character::isHospitalized()` (`Character.php:82-85`) is a lazy comparison, so "released less than P minutes ago" can be read off that column with no new column.
- **`resolve()` locks both rows in ascending id order and re-checks under the lock** (`:128-138`, `lockBoth()` `:177-191`). Two fights on the same pair cannot overlap: the first loser is hospitalized and the second fight is refused (`ExploitGuardsTest`).

### Forces

- **Locked constraints (CLAUDE.md).** Logic lives in services. The scheduler runs regen only, everything else is a lazy timestamp, and there is no monetization.
- **The minted reward stays** (owner decision, 2026-09-04). So does the owner's rule that **the loser must not hand the winner money**; any "a loss costs gold" proposal runs into it.
- **Determinism.** `CombatService` takes a seeded `\Random\Randomizer`, and every seeded test depends on the draw order in `simulate()` / `resolveTurn()` (ADR-003 §2 shows how fragile that is). **No control here may draw a random number.**
- **Atomicity.** Every consequence lands in one transaction with both rows locked.
- **Account controls sit outside this ADR** (DEPLOY.md "Registration gate"; security review F-02, F-03, S-06, S-07).
- **Deferred scope.** The win-streak multiplier stays deferred (ADR-001 addendum). This ADR states constraints on it and does not design it.

### Forks that need an explicit answer

**1. The repeat-victim rule**

*1a. Where does the count come from?*

- **Recommended:** count existing `combat_logs` rows. Adding a composite index is the **only** schema change, provided fork 4 is accepted.
- **Why:**
  - The rows are already there, and they cannot drift from the payouts because they are written in the same transaction.
  - With fork 4, only the attacker is ever paid. A paid win is then exactly a row with this attacker, this defender and `xp_change > 0`; every paid win logs at least 30 XP (`floor((50+10)/2)`).
- **Cost on the `resolve()` path:** one indexed COUNT inside the transaction, after `lockBoth()` and the re-check. It scans only this pair's rows in the window: at most 48 (2/h × 24 h, bounded by the hospital), fewer with fork 2. That is negligible next to the two locked reads, three writes and one insert the transaction already does.
- **Cost of a persisted counter instead:**
  - a new per-pair table written on every fight;
  - an ageing rule, which means either fixed windows or a sweeper (and the scheduler is for regen only);
  - a second record of the same facts, which can disagree with the log.
- **If fork 4 is rejected:** defender wins are paid too, and the log cannot tell a paid defender win from a capped one, because its columns are the attacker's (`:359-362`). There are then two ways out:
  - `combat_logs` gains a winner-reward column: a second schema change, for the database-expert.
  - The count takes every win in either role. Capped wins then extend the window.

*1b. What shape does the rule take?*

- **Recommended:** a **step cap that unpays, not refuses.**
  - The first R *paid* wins over the same defender in a trailing W hours pay in full, with FARM_GAP still applied.
  - Later wins in the window still fight, still hospitalize and still log, but pay 0 gold and 0 XP.
  - A capped win logs `xp_change = 0`, so it does not extend the window.
- **Why a step:** a rational ring then earns exactly R per alt per window, so the arithmetic below is exact, and a player can read it ("no bounty left on this one today").
- **Why unpay rather than refuse:** refusing touches three read paths (the reveal query, `current()`, `assertCanFight()`) and removes marks from a pool ADR-004 already finds scarce. Unpaying touches only `persistOutcome()`.
- **Cost of the alternatives:**
  - **Geometric decay** (1, ½, ¼, …): floors to 0 after a few steps anyway, and the ring's figure depends on how often it attacks.
  - **Refusal:** as above, though it does one thing better than fork 2: it shelters the victim from that one griefer for the rest of the window.

*1c. Window and number*

- **Recommended:** **W = 24 h, R = 6** paid wins per (attacker, defender).
- **Arithmetic.** These are closed-form figures, labelled as such. "Ring" assumes the rational policy: attack an alt only when a paid win is available. Honest share = E[min(X, R)] / E[X] for X ~ Poisson(4), a day at the §6c mean; this approximates the trailing window by a calendar day, and the balance-analyst confirms it (BA-1).

| R per 24 h | Ring, per alt: rate kept → cut | Ring XP/h per alt (alt L1): full / halved | k at which a halved ring earns Work's 12 XP/h | Best honest loop, N = 20 (4/day per mark): share still paid | Trainer-fighter (18/day per mark): share paid | F-04 griefer XP/h (halved) |
|---|---|---|---|---|---|---|
| today (no cap) | 48/day → 0% | 120 / 60 | — | 100% | 100% | 60 |
| 2 | 4.2% → 95.8% | 5.0 / 2.5 | 4.8 | ≈ 47% | 11% | 2.5 |
| 4 | 8.3% → 91.7% | 10.0 / 5.0 | 2.4 | ≈ 80% | 22% | 5.0 |
| **6** | **12.5% → 87.5%** | **15.0 / 7.5** | **1.6** | **≈ 95%** | **33%** | **7.5** |
| 8 | 16.7% → 83.3% | 20.0 / 10.0 | 1.2 | ≈ 99% | 44% | 10.0 |

- **Why 6:**
  - §6c's honest mean is 4 wins per mark per day. Random reveals cluster, so a cap at exactly 4 would still clip about 20%; 6 leaves about 95% paid.
  - The ring's per-alt cut is 87.5%, which meets §5e's 80% for k = 1 once halved: 7.5 XP/h, under Work's 12. With `FARM_GAP` 2 (fork 5), halving starts at main L4.
  - It brings F-04's paid griefer from 60 to 7.5 XP/h.
- **What no R can do.** No R both leaves §6c's honest rate untouched **and** meets §5e's 96% for k = 5. Meeting 96% needs R ≤ 2, which clips about half the honest loop; the two constraints cross at k ≈ 1.6. So for k ≥ 2 the bound has to come from account controls (fork 8). That is the report's "or bound k".
- **Small pools.** At ADR-004's playtest size (N ≈ 10), the same 3.3 fights an hour land on half as many marks, about 9 a day each, so the cap will also bind the most active honest attackers.
  - In a pool that small, repeatedly farming the same few people has F-01's shape whether they are alts or not (§5e), and the cap treats both alike. That is by design.
  - Leaving honest small-pool play untouched would need R ≈ 10–12, and then the cap stops closing even k = 1 (1 − 12/48 = 75% < 80%).
- **The burst.** A trailing cap lets a fresh ring collect R wins per alt in its first ~3 hours and then nothing more. The daily figure is what matters, which is why the 4-hour exploit test is rewritten over at least 24 h (Action Items).
- **Cost of the alternatives:**
  - **R = 4:** closes k ≤ 2, but clips about 20% of honest play.
  - **R = 8:** clips about 1%, and k = 1 is only at or below Work after halving.
  - **A shorter W at the same daily rate:** clips honest play harder, because there are fewer fights to average over.
  - **A longer W:** delays recovery for everyone.
  - W = 24 h is a choice of unit, not a report number.

**2. Protecting newcomers (F-04)**

- **Recommended:** **release protection.**
  - For P minutes after a hospital stay ends, a character can be neither revealed nor attacked. It can still attack, and Work, Train and Market are unchanged.
  - It is derived from `hospitalized_until`, so there is no new column.
  - It applies to every character, NPCs included, and attacking does not end it.
- **Why:** F-04 needs the victim's combat window above 0 s (§5e). The cap removes the pay, but attacking is free, so a griefer who does not care about pay can still re-hospitalize the victim the instant it walks out. Protection gives every victim P minutes in every cycle, whoever is hunting it.
- **Values:** owner to choose; evidence needed. The report supports only "> 0 s" (§5e).

| P (min) | 0 (today) | 5 | 10 | 15 | 30 |
|---|---|---|---|---|---|
| Victim's unhittable share of each cycle, P / (30 + P) | 0% | 14% | 25% | 33% | 50% |
| Most fights per hour against one character, 60 / (30 + P) | 2.0 | 1.71 | 1.5 | 1.33 | 1.0 |
| Pool effect (ADR-004): recently beaten marks are out for 30 + P min | — | small | small | medium | halves a farmed mark's availability |

- **Cost of the alternatives:**
  - **Level-range attack restriction** (ADR-001's revisit list):
    - It shrinks the pool exactly where ADR-004 says it is scarce.
    - Level is the weak axis of power (§1b, §4: trained points dominate), so a same-level trained griefer is untouched.
    - It *would* stop a passive-alt ring once the main outlevels its alts, so it is worth revisiting for open registration.
  - **The per-victim rule alone:** F-04's pay falls to 7.5 XP/h, but an unpaid griefer still leaves the victim a 0 s window.
  - **Protection for new accounts only (by account age):** any low-level player can be farmed the same way.
  - **Attacking ends protection:** needs new state (a column, or rewriting `hospitalized_until`, which would corrupt its meaning), and gains nothing: reveals are random, so there is no targeted retaliation to shelter from.
- **What remains:** an unpaid griefer can still keep one victim hospitalized 30 / (30 + P) of the time. That is accepted for a private playtest, where the owner can see it with the audit's repeat-pair SQL (audit §5).

**3. Controls on the attacker's total (a daily reward cap, or an energy / "nerve" cost per attack)**

- **Recommended:** **neither, for now.**
- **Why:**
  - **A daily cap needs a PvP-vs-Work pacing target the report does not give.** Honest loops earn 20–110× Work's XP (§6a, XP row). A cap that leaves the best honest loop alone (426–678 XP/h at L20–L30, §3b) only guarantees that a ring earns no more than honest play, not that it earns no more than Work.
  - **An energy cost moves PvP onto the currency Train uses.** That re-prices the trainer-fighter, the dominant meta (§1c: L50 in 151 h), and needs its own simulation.
  - **A separate "nerve" pool is a new column, a new line in the regen tick (the scheduler's one job) and UI.** ADR-001 already lists it as post-MVP.
- **Cost of the alternative:** choosing a pacing number blind. With fork 4, a daily cap is cheap to add later: `SUM(xp_change)` per attacker over 24 h on an `(attacker_id, created_at)` index (DB-5).
- **Revisit:** before open registration, with playtest data, if account controls turn out not to be enough.

**4. Should losing cost something? Should defenders be paid?**

- **Recommended:** **pay only the attacker.** Defer "losing costs something".
- **Why:** it is one condition in `persistOutcome()`, and it:
  - removes the small-pool trap's mechanism (§1c: at N = 5 the marks absorbed 306,865–716,025 XP from the attacker's losses);
  - removes the defend-mode amplifier (§5c, +12%);
  - means ADR-004's NPCs never earn, with no guard needed;
  - makes `combat_logs.gold_change` / `xp_change` the complete ledger of the combat mint, which is what lets fork 1a count paid wins with no new column.
  
  A defender never chose the fight; even being busy does not protect it (ADR-002 fork 1). Paying it therefore rewards inactivity, which is exactly what turns idle accounts into income (§5e).
- **What it does not change:** losing still costs nothing (30 minutes, regenerating HP, 0 gold). Throwing fights stays the fastest honest policy at N ≥ 20 (§1c: 747 h against 1,438 h to L50).
- **Who loses out:** a trained player who wins a fight while attacked offline is no longer paid for it. Its training still pays whenever it attacks.
- **Cost of the alternatives:**
  - **Keep paying defenders:**
    - The trap persists below N ≈ 10–20, so ADR-004's G becomes 20.
    - Fork 1a needs a second schema change or count-every-win semantics.
    - ADR-004's NPCs need an explicit guard.
  - **Make a loss cost something now** (a gold burn on loss, or a longer stay for an attacker who loses):
    - A burn is a sink, not a transfer to the winner, so it does not break the 2026-09-04 rule, but it reopens that owner decision.
    - The report sizes neither option. §8's first row is the playtest data that would.

**5. `FARM_GAP`**

- **Recommended:** **5 → 2** (range 2–3, §6a). This is a tunable-only change under ADR-001 §Tunables and can ship on its own.
- **Why:**
  - At equal stats a 3-level gap already wins 99.2% and a 2-level gap 94% (§2B), so halving starts where the fight became a certainty.
  - Closed form (§6a): the first-4-hour 5-alt ring falls from 935 gold / 2,250 XP to about 610 / 1,500 (−35% / −33%).
  - Long rings barely change (94% of wins are already halved at 72 h), and near-level honest PvP is unchanged.
  - It is a **fairness fix, not the F-01 fix.** A halved win still counts as paid toward R.
- **Cost of keeping 5:** gaps of 3–5 levels stay near-certain wins paid in full.

**6. Re-roll pricing**

- **Recommended:** **no change.**
- **Why:**
  - Re-rolls sink about 1% of the mint in sensible play (§3d: 0.87%), and rings never re-roll (§3d: 0).
  - A higher base would deepen the sticky-decline trap (§1c) and tax careful honest players, not farmers (§6a).
  - A capped mark stays revealable; a player who does not want an unpaid fight re-rolls at today's price, which is a marginal extra sink.
- **Cost of the alternative:** it taxes the wrong players.

**7. How the deferred win-streak multiplier would interact**

- **Recommended:** a constraint on any future ADR, **not a design**. A future multiplier must:
  - (a) multiply only the post-cap reward, so a capped win stays at 0;
  - (b) count only paid wins toward the streak, or better, distinct victims, because ring wins are 100% consecutive (§6b.5: 40/40 and 565/565) while the naive player wins 63%;
  - (c) be re-measured against §5a and against this ADR's k = 1 bound before it is accepted.
- **Why:** at R = 6, a k-alt ring still produces 6k consecutive paid wins a day. §6b.5's example of ×2 after 10 straight wins would double the post-cap income of any ring with k ≥ 2.
- **Cost of ignoring it:** a streak counted on raw consecutive wins applies almost in full to exactly the loops this ADR contains.

**8. Where this ADR stops and account controls begin**

- **Recommended:** account controls stay **out of scope. They are this ADR's precondition.**
  - ADR-005 cannot tell an alt from an inactive player (§5e), and it cannot bound k.
  - **For the playtest,** k is bounded by DEPLOY.md's "Registration gate" (nginx basic auth, or `return 404` on `/register`; one invite per tester; one account stated as the rule) and by the owner watching the audit's repeat-pair SQL (audit §5).
  - **In code:** the email allowlist (security review, "Additions", F-03 option A); F-02, which needs SMTP (S-06) and S-07's persistent middleware in the same change; and F-03's registration throttle.
- **Open registration stays NO-GO** (audit §5; security review §6). This rule alone does not close k ≥ 2, so the go-ahead waits for those controls, or for fork 3 to be revisited.
- **Cost of pulling them in here:** they are ops and security changes owned by the security review, not game rules.

**9. Interactions**

- **ADR-004's NPCs.** An NPC is an infinite passive victim, the same loop as an alt.
  - Because ADR-004 keeps NPCs as persisted `characters` rows, the cap (keyed on the defender id) and release protection apply to them automatically, and fork 4 means they never earn.
  - Virtual NPCs, which ADR-004 rejects, would escape the cap entirely and reopen F-01.
- **Busy.** Unchanged: being busy blocks attacking only (ADR-002 fork 1), and it gives no protection. Protection starts only after a hospital stay. The busy-defender amplifier disappears with fork 4.
- **Hospital.** The both-directions combat block (ADR-001 §Hospital) is unchanged. Protection extends only the *defender-side* block, by P minutes after release. Work, Train and Market stay open.
- **Atomicity.**
  - The count runs inside `resolve()`'s transaction, after `lockBoth()` and the re-check.
  - The log row the next count reads is written in the same transaction as the payout it records.
  - There are no new writes and no new locks.
- **Determinism: no new RNG draws.**
  - `simulate()` and `resolveTurn()` are untouched. The cap is applied *after* `simulate()`, so a capped fight consumes exactly the same sequence as an uncapped one, and every seeded round assertion stays byte-identical. Only reward assertions change (fork 4).
  - The window and protection are app-clock comparisons, tested with `travel()`. Compare against PHP `now()`, never SQL `NOW()` (DB-7).

---

## Decision

### 1. Only the attacker is paid (fork 4)

In `persistOutcome()`, the reward block runs only when `winnerKey === 'attacker'`. A defender that wins keeps its HP and avoids the hospital, and gets nothing else. `goldChange` / `xpChange` and the log's `gold_change` / `xp_change` (attacker perspective, `:359-375`) are then the whole combat mint.

### 2. Per-victim cap (fork 1)

```php
// CombatService
public const REPEAT_WINDOW_HOURS = 24;
public const REPEAT_PAID_WINS = 6;

// persistOutcome(), before any write: still inside resolve()'s transaction,
// after lockBoth() and the re-check
$attackerWon = $winnerKey === 'attacker';
$paid = $attackerWon
    && $this->paidWinsInWindow($attacker, $defender) < self::REPEAT_PAID_WINS;

// $goldReward / $xp: today's formulas, halved past FARM_GAP, applied only when $paid; otherwise 0.
// awardXp() is called only when $paid. The log records exactly what was paid.

private function paidWinsInWindow(Character $a, Character $d): int
{
    return CombatLog::where('attacker_id', $a->id)
        ->where('defender_id', $d->id)
        ->where('xp_change', '>', 0) // paid attacker wins only (fork 4)
        ->where('created_at', '>', now()->subHours(self::REPEAT_WINDOW_HOURS))
        ->count();
}
```

- `CombatResult` gains `bool $rewardCapped`, which is true when the attacker won but was not paid.
- A public, read-only `paidWinsLeft(Character $a, Character $d): int` feeds the Battle mark card ("no bounty left on this one today"). It reads outside the lock and is for display only; the locked count inside `resolve()` decides.
- Nothing else in `resolve()` moves.

### 3. Release protection (fork 2)

```php
// CombatService
public const RELEASE_PROTECTION_MINUTES = /* owner to choose */;

// Character.php: a pure timestamp comparison, the same shape as isHospitalized()
public function isProtected(): bool
{
    return $this->hospitalized_until !== null
        && ! $this->hospitalized_until->isFuture()
        && $this->hospitalized_until->copy()
            ->addMinutes(CombatService::RELEASE_PROTECTION_MINUTES)->isFuture();
}
```

- **`assertCanFight()`:** the defender check becomes `isHospitalized() || isProtected()`, before the lock and again under it. A protected target gets its own in-character refusal, for example "That one has only just left the infirmary." Final copy is the owner's.
- **`OpponentService::find()`:** the eligible set changes from `hospitalized_until <= now()` to `<= now()->subMinutes(P)`.
- **`OpponentService::current()`:** returns null for a protected mark, the same as for a hospitalized one, so the replacement is free (`:50-59`).
- **Not changed:** the attacker side. A protected character may attack, and Work, Train and Market are unaffected.

### 4. `FARM_GAP` 5 → 2 (fork 5)

This is a tunable-only change under ADR-001 and can land separately. It is listed here because it interacts with the cap: a halved win still counts as paid.

### 5. What this closes, and what it does not

| Loop | Today | After R = 6 + fork 4 + P | Closed? |
|---|---|---|---|
| F-01, k = 1 passive alt | 120 → 60 XP/h (§5a) | 15 → 7.5 XP/h | **Yes**, at or below Work (12) once halved |
| F-01, k = 5 | 562.5 XP/h over the first 4 h; 265.9 over 72 h (§5a) | 75 → 37.5 XP/h | **No.** 3–6× Work; for the playtest k is bounded by the invite gate, not by this rule |
| Defend-mode amplifier (§5c) | +12% | 0 | **Yes** |
| F-04, paid griefer | 24 gold/h, 60 XP/h, window 0 s (§5d) | 3 gold/h, 7.5 XP/h, window P / (30 + P) | **Pay: yes. Window: > 0 s** |
| F-04, unpaid griefer | window 0 s | hospitalized 30 / (30 + P) of the time | **Partly** |
| Trading pair at L10 (§5b) | 143–189 XP/h per player | ≤ 37.5 XP/h per player (6 × 150 XP a day) | **No.** About 3× Work |
| Trainer-fighter on inactive accounts (§1c, §5e) | 1,325 XP/h (L30 → L42) | about a third (closed form) | **No.** Still far above Work; this is §1b's stat dominance, not a farming bug |
| Small-pool trap (§1c) | marks L9 → L35–56 | marks are never paid, so they never level by defending | **Mechanism removed** |
| Losing costs nothing (§6b.1) | throwing fights is the fastest honest policy at N ≥ 20 | unchanged | **No. Deferred (fork 4)** |
| No gold sink (§3) | about 1% | unchanged | **No** |

**Smallest change that closes the measured loop.** No per-victim value closes k = 5 without touching honest play (fork 1c). For the playtest, the smallest set that closes the measured loop is this ADR's rule plus the account-level bound on k that DEPLOY.md's registration gate already provides.

### Alternatives considered

| Option | Complexity | Verdict |
|---|---|---|
| **Per-victim step cap counted from `combat_logs` (unpay)** | Low: one query, one index | **Chosen** |
| Per-victim cap that refuses the attack and hides capped marks | Medium: three read paths | Rejected for now: shrinks an already scarce pool (ADR-004) |
| Persisted per-pair counter | Medium: new table, ageing | Rejected: duplicates the log |
| Geometric decay (1, ½, ¼ …) | Low–Medium | Rejected: floors to a cap anyway, and is harder to reason about |
| **Release protection derived from `hospitalized_until`** | Low: no column | **Chosen** for F-04's window |
| Level-range attack restriction | Low–Medium | Rejected for the playtest (pool scarcity; level is the weak axis). Revisit for open registration |
| Protection for new accounts only | Low | Rejected: only covers newcomers |
| **Pay only the attacker** | Trivial: one condition | **Chosen** |
| A loss costs gold (burn) / longer stay for losing attackers | Low | Deferred: reopens an owner decision, no evidence for a size |
| Daily reward cap per attacker | Low–Medium | Deferred: needs a pacing target |
| Energy or "nerve" cost per attack | High | Deferred: post-MVP per ADR-001 |
| Longer `HOSPITAL_MINUTES` | Tunable | Rejected: "a blunt instrument" (§6a); ~150 min to bring one alt to Work |
| **`FARM_GAP` 5 → 2** | Tunable | **Recommended** as a fairness fix, separate |
| Higher `REROLL_BASE` | Tunable | Rejected (§6a, fork 6) |

## Trade-off Analysis

- **Unpay vs refuse.** Unpaying keeps every fight available in a small pool and changes one method. Refusing would also stop an unpaid griefer after R laps. With fork 2 covering the window, unpaying is the smaller change.
- **Counting from the log vs a counter.** The log is already written atomically with the payout, so a second store could only disagree with it. The price is one index.
- **R = 6 vs a steeper R.** The report asks for either a steep per-victim cut or a bound on k. A steep cut clips honest play (about 50% at R = 2); a bound on k already exists for the playtest at zero code. So R is set to protect honest play, and the ADR says plainly that k ≥ 2 is bounded elsewhere.
- **Unpaid defenders vs a real loss cost.** Unpaid defenders is one condition, needs no number, removes three measured effects (the trap, the amplifier, NPC earning) and enables the no-column count. A loss cost is the deeper fix for "losing costs nothing", but it needs a size that only the playtest can supply.
- **Protection for everyone vs newcomers only.** One rule with no level or age condition is simpler and fairer. It costs every loser P extra minutes out of the pool.

## Consequences

**Easier:**
- A ring's income per alt drops by 87.5%, and F-04 stops paying.
- Every victim gets a combat window.
- `combat_logs` becomes the complete ledger of the combat mint.
- ADR-004's NPCs need no special payout code.
- The only schema change is one index.
- No seeded combat sequence changes.

**Harder:**
- Small-pool honest play is capped too, by design (fork 1c).
- Players can win fights that pay nothing, so the UI must say so up front and in the result.
- Defending successfully is no longer rewarded.
- Two combat tests change meaning (`CombatServiceTest.php:862`, `:903`).
- The exploit tests' placeholders must be rewritten against the accepted rule.
- The per-victim count runs inside the locked transaction on every fight.

**Revisit post-MVP:**
- An attacker-total bound (daily cap or nerve), before open registration.
- A cost for losing, sized from playtest data (§8, first row).
- A level-range restriction, for open registration.
- A refusal variant of the cap, if unpaid griefing shows up in the logs.
- A gold sink sized to §3b's mint rates.
- The win-streak multiplier, under fork 7's constraints.

## Tunables

| Constant | Proposed | Where | Effect |
|---|---|---|---|
| `REPEAT_WINDOW_HOURS` (W) | **24** | `CombatService` | The trailing window for the per-victim cap. A choice of unit, not a report number; R scales with it. |
| `REPEAT_PAID_WINS` (R) | **6** | `CombatService` | Paid wins per (attacker, defender) per window. Derived from §6c's 4-a-day honest mean plus headroom for clustering (≈ 95% of honest wins still paid, closed form, BA-1). Cuts a ring's per-alt yield by 87.5% (k = 1 closed once halved). 4 closes k ≤ 2 but clips ≈ 20% of honest play; 8 clips ≈ 1%. |
| `RELEASE_PROTECTION_MINUTES` (P) | **10** (owner, 2026-12-25; humans only, bots exempt) | `CombatService`, read by `Character::isProtected()` | The victim is unhittable for P / (30 + P) of each cycle; at most 60 / (30 + P) fights per hour against one character. 0 = today. |
| `FARM_GAP` | **5 → 2** (range 2–3, §6a); tunable-only under ADR-001 | `CombatService` | Halving starts where §2B's win rate reaches 94%; first-4 h ring −35% gold / −33% XP (closed form). Not the F-01 fix. |

Unchanged: `HOSPITAL_MINUTES` (30), `GOLD_REWARD_BASE` / `GOLD_REWARD_PER_LEVEL` (20 / 5; "no change until a sink exists", §6a), `XP_BASE` / `XP_PER_LEVEL` (50 / 10), `REROLL_BASE` (10), and every ADR-002 and ADR-003 constant.

## Action Items

1. [x] Owner answers forks 1–9 and the tunables. Only the owner sets Status to Accepted.
2. [x] Before any code:
   - database-expert answers DB-5 to DB-7;
   - exploit-auditor answers EA-1 to EA-3;
   - balance-analyst confirms R and W (BA-1) and simulates `FARM_GAP` 2 (BA-2).
3. [x] Migration: the composite index on `combat_logs` in the shape DB-5 settles. It must run on SQLite (the test suite) and on MySQL.
4. [x] `CombatService`:
   - attacker-only payout;
   - `REPEAT_WINDOW_HOURS` / `REPEAT_PAID_WINS` / `RELEASE_PROTECTION_MINUTES`;
   - `paidWinsInWindow()` inside the transaction;
   - public read `paidWinsLeft()`;
   - the protected-defender check in `assertCanFight()`.
   
   `CombatResult` gets `rewardCapped`, included in `toArray()`.
5. [x] `Character::isProtected()`; the `OpponentService::find()` eligibility threshold; `current()` returns null for a protected mark.
6. [x] Battle UI (presentational only):
   - "no bounty left" on the mark card when `paidWinsLeft()` is 0;
   - a capped-win line in the result modal;
   - the protected-target refusal copy.
   
   Optionally, the Hospital page shows when protection ends.
7. [x] Tests, seeded and time-travelled (`travel()`, no new RNG):
   - A defender that wins is paid nothing, and the log reads 0 / 0. This rewrites `CombatServiceTest.php:862` ("…while the defender is paid") and the defender-win branch of `:903`.
   - The 7th win over one defender inside 24 h pays 0 / 0, still hospitalizes the loser, and sets `rewardCapped`.
   - After `travel(24)->hours()` it pays again.
   - Another defender, or another attacker, is unaffected.
   - Halved wins count as paid.
   - A capped fight's `events` are identical to an uncapped mirror under the same seed.
   - Protection: a released character is neither revealed nor attackable for P minutes (both before and under the lock), can attack meanwhile, and is revealed again after P. `current()` treats a protected mark as no mark, so the replacement is free.
8. [x] Rewrite the `tests/Exploits` placeholders against the accepted rule:
   - `AltRingFarmingTest`: measure over at least 24 h (the cap's burst makes 4 h meaningless), with the ceiling taken from fork 1c's arithmetic.
   - `RepeatVictimGriefTest`: the victim gets at least P minutes per cycle, and the griefer is paid at most R times per 24 h. The old 25% placeholder would need P ≥ 90.
9. [x] `FARM_GAP` 5 → 2 as its own commit (tunable-only). Update the boundary dataset at `CombatServiceTest.php:832-860`.
10. [x] At acceptance, add a dated addendum to ADR-001 (not done by this ADR) covering: only the attacker is paid; the per-victim cap; release protection; the `FARM_GAP` value.
11. [x] Docs:
    - CLAUDE.md, Combat section: who is paid, the cap, protection.
    - README quick reference.
    - DEPLOY.md playtest checklist: the audit's repeat-pair SQL now shows paid wins as `xp_change > 0`.

## Open questions (not decided here)

- **DB-5 (database-expert).** Index shape.
  - `(attacker_id, defender_id, created_at)` serves the pair count exactly. Can it replace the single-column `attacker_id` FK index? InnoDB accepts a composite index with the FK column leftmost.
  - Would `(attacker_id, created_at)` serve both this count (filtering `defender_id` over at most one day of the attacker's fights) and a future daily-cap SUM (fork 3) well enough to prefer one index?
- **DB-6 (database-expert).** Confirm that the COUNT inside the transaction, at REPEATABLE READ, sees the previous fight's committed row. Correctness does not depend on it, because the same pair's fights cannot overlap, but it should be written down.
- **DB-7 (database-expert).** Confirm that `created_at` stays app-written by Eloquent, not switched to a DB-side default, so that `travel()` ages the window. Also confirm that app and DB timezones agree for the `>` comparison.
- **EA-1 (exploit-auditor).** Does release protection create a shelter worth abusing: lose on purpose, then attack while unhittable? The audit found the existing shelter "protects nothing of value" (§3). Confirm P does not change that.
- **EA-2 (exploit-auditor).** Can the cap be evaded without new accounts? Consider pairs alternating roles, or deleting and recreating a character (the cascade also deletes its log rows, but the new character has a new id). The account gate bounds both.
- **EA-3 (exploit-auditor).** With defenders unpaid, does any loop now pay for being attacked, or for attacking on purpose to lose?
- **BA-1 (balance-analyst).** Confirm R = 6 / W = 24 h against the real §3b best loop at N = 20 and N = 10, and against the §1c trainer. The ≈ 95% figure is a Poisson closed form.
- **BA-2 (balance-analyst).** Simulate `FARM_GAP` = 2; §6a's effect is a closed-form estimate.
- **BA-3 (balance-analyst).** Re-run §1c naive at N = 5 and N = 10 with defenders unpaid, and confirm the trap is gone. This sets ADR-004's G.
