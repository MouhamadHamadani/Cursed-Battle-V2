<?php

namespace App\Models;

use App\Services\CombatService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Character extends Model
{
    /**
     * Faction keys are deliberately generic so display names can change
     * without touching schema or queries. Picked once at character creation,
     * immutable for MVP.
     */
    public const FACTIONS = ['faction_1', 'faction_2'];

    /**
     * Display copy lives in config/factions.php. An unknown or empty entry
     * falls back to the raw key as the name and to '' for the rest.
     */
    public static function factionLabel(string $faction): string
    {
        return config("factions.{$faction}.name") ?: $faction;
    }

    public static function factionTagline(string $faction): string
    {
        return config("factions.{$faction}.tagline") ?: '';
    }

    public static function factionDescription(string $faction): string
    {
        return config("factions.{$faction}.blurb") ?: '';
    }

    public function factionName(): string
    {
        return self::factionLabel($this->faction);
    }

    /**
     * The only two columns request-influenced code may set. Everything else
     * (gold, xp, level, stats, hospitalized_until, ...) is server-decided and
     * must go through explicit property assignment + save(), not mass
     * assignment. Tests that seed full character state use forceCreate().
     *
     * @var array<int, string>
     */
    protected $fillable = ['user_id', 'faction'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            // Not fillable: only BotSeeder sets it (ADR-006 §1).
            'is_bot' => 'boolean',
            'hospitalized_until' => 'datetime',
            'activity_completes_at' => 'datetime',
        ];
    }

    /**
     * Get the user that owns the character.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the character's owned item rows (see CharacterItem for the item relation).
     */
    public function characterItems(): HasMany
    {
        return $this->hasMany(CharacterItem::class);
    }

    /**
     * A hospitalized character can't attack or be attacked (CombatService
     * pre-check, ADR-001 §Hospital). Lazy time check, no scheduler: release
     * is implicit once hospitalized_until passes.
     */
    public function isHospitalized(): bool
    {
        return $this->hospitalized_until !== null && $this->hospitalized_until->isFuture();
    }

    /**
     * Release protection (ADR-005): for a short while after leaving hospital a
     * character can be neither revealed nor attacked. It may still attack.
     * Bots are exempt (owner decision, 2026-12-25).
     */
    public function isProtected(): bool
    {
        return ! $this->is_bot
            && $this->hospitalized_until !== null
            && ! $this->hospitalized_until->isFuture()
            && $this->hospitalized_until->copy()->addMinutes(CombatService::RELEASE_PROTECTION_MINUTES)->isFuture();
    }

    /**
     * A busy character is mid Train/Work session and is locked out of
     * starting another one, of attacking, and of the market (ADR-002 §4).
     * Being attacked is NOT blocked (ADR-002 fork 1).
     *
     * Pure time comparison, same shape as isHospitalized(). Callers resolve
     * any pending activity first, then check this — once completes_at passes
     * this is already false while activity_type is still set, so the resolve
     * clears the session and the action proceeds in the same request.
     */
    public function isBusy(): bool
    {
        return $this->activity_completes_at !== null && $this->activity_completes_at->isFuture();
    }
}
