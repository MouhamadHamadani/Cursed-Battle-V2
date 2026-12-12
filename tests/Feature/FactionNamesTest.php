<?php

use App\Livewire\Market;
use App\Models\Character;
use App\Models\Item;
use App\Models\User;
use Livewire\Livewire;

/*
 * Faction display names come from config/factions.php; the DB keys never
 * change. These cover the config contract, the fallback, and the lock tag on
 * Market (the creation screen and Home are covered in FactionSelectTest and
 * HomeTest).
 */

test('every faction key has a name, tagline and blurb in config', function () {
    expect(array_keys(config('factions')))->toEqual(Character::FACTIONS);

    foreach (Character::FACTIONS as $key) {
        expect(config("factions.{$key}"))->toHaveKeys(['name', 'tagline', 'blurb']);
    }

    expect(Character::factionLabel('faction_1'))->toBe('Cinder Dominion')
        ->and(Character::factionLabel('faction_2'))->toBe('Tidebound Reach');
});

test('an unknown faction key falls back to the raw key instead of erroring', function () {
    expect(Character::factionLabel('faction_9'))->toBe('faction_9')
        ->and(Character::factionTagline('faction_9'))->toBe('')
        ->and(Character::factionDescription('faction_9'))->toBe('')
        ->and((new Character(['faction' => 'faction_9']))->factionName())->toBe('faction_9')
        ->and(Item::factory()->make(['faction' => 'faction_9'])->factionName())->toBe('faction_9');
});

test('a null or empty configured value falls back instead of throwing', function () {
    config(['factions.faction_1' => ['name' => null, 'tagline' => null, 'blurb' => '']]);

    expect(Character::factionLabel('faction_1'))->toBe('faction_1')
        ->and(Character::factionTagline('faction_1'))->toBe('')
        ->and(Character::factionDescription('faction_1'))->toBe('');
});

test('a universal item has no faction name and a locked one carries its faction', function () {
    expect(Item::factory()->make(['faction' => null])->factionName())->toBeNull()
        ->and(Item::factory()->make(['faction' => 'faction_1'])->factionName())->toBe('Cinder Dominion')
        ->and(Item::factory()->make(['faction' => 'faction_2'])->factionName())->toBe('Tidebound Reach');
});

test('the item card shows the lock tag for a faction item and nothing for a universal one', function () {
    $card = fn (Item $item) => $this->blade(
        '<x-item-card :item="$item" :art="null" icon="fa-sword" slot-label="Weapon">x</x-item-card>',
        ['item' => $item],
    );

    $card(Item::factory()->make(['id' => 1, 'faction' => 'faction_1']))->assertSee('Cinder Dominion only');
    $card(Item::factory()->make(['id' => 2, 'faction' => 'faction_2']))->assertSee('Tidebound Reach only');
    $card(Item::factory()->make(['id' => 3, 'faction' => null]))
        ->assertDontSee('Cinder Dominion only')
        ->assertDontSee('Tidebound Reach only');
});

test('the market shows the lock tag on a faction item card and none on a universal one', function () {
    $user = User::factory()->create();
    $user->character()->create(['faction' => 'faction_2']);

    Item::factory()->slot('weapon')->create(['name' => 'Salt Axe', 'faction' => 'faction_2']);
    Item::factory()->slot('weapon')->create(['name' => 'Plain Staff', 'faction' => null]);

    $page = Livewire::actingAs($user)->test(Market::class)
        ->assertSee('Salt Axe')
        ->assertSee('Plain Staff')
        ->assertSee('Tidebound Reach only');

    // Exactly one tag across two cards: the universal one carries none.
    expect(substr_count($page->html(), 'Tidebound Reach only'))->toBe(1);
});

test('the item details popup shows the lock tag for a faction item only', function () {
    $user = User::factory()->create();
    $user->character()->create(['faction' => 'faction_1']);

    // Head slot: not on the default weapon tab, so the tag below can only
    // come from the popup and not from a grid card.
    $locked = Item::factory()->slot('head')->create(['faction' => 'faction_1']);
    $universal = Item::factory()->slot('head')->create(['faction' => null]);

    Livewire::actingAs($user)->test(Market::class)
        ->assertDontSee('Cinder Dominion only')
        ->call('selectItem', $locked->id)
        ->assertSee('Cinder Dominion only')
        ->call('selectItem', $universal->id)
        ->assertDontSee('Cinder Dominion only');
});
