<?php

namespace App\Models;

use Database\Factories\ItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Item extends Model
{
    /** @use HasFactory<ItemFactory> */
    use HasFactory;

    /**
     * Equipment slots (ADR-003). One equipped item per slot — MarketService
     * unequips the current occupant before equipping a new one.
     *
     * `body` is a full worn suit (chest, arms, legs, feet abstracted into one
     * piece); `shield` is the carried defensive implement and the only slot
     * that carries a built-in mobility penalty.
     */
    public const SLOTS = ['weapon', 'shield', 'head', 'body'];

    /** The three slots that exist to contribute defense (i.e. everything but the weapon). */
    public const ARMOR_SLOTS = ['shield', 'head', 'body'];

    /**
     * The attributes that aren't mass assignable.
     *
     * @var array<int, string>
     */
    protected $guarded = [];

    /**
     * Public URL of this item's art, or null when it has none (or no file of
     * that name is on disk) so callers fall back to the slot's icon. `image` is a
     * path relative to public/ (docs/ITEM-IMAGES.md).
     */
    public function imageUrl(): ?string
    {
        return $this->image && is_file(public_path($this->image))
            ? asset($this->image)
            : null;
    }

    /**
     * Display name of the faction this item is locked to; null when universal.
     */
    public function factionName(): ?string
    {
        return $this->faction === null ? null : Character::factionLabel($this->faction);
    }
}
