<?php

use App\Livewire\Market;
use App\Models\Character;
use App\Models\Item;
use App\Models\User;
use Database\Seeders\ItemSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * Item art (docs/ITEM-IMAGES.md): Item::imageUrl() is the one source for "does
 * this item have art", the Market card and details modal render it, and an
 * item without any falls back to the slot roundel. Slot tabs and the faction
 * lock tag are Phase 1 and covered in FactionNamesTest.
 */

// ---------------------------------------------------------------------------
// Item::imageUrl()
// ---------------------------------------------------------------------------

test('imageUrl is null for an item with no image', function () {
    expect(Item::factory()->make(['image' => null])->imageUrl())->toBeNull();
});

test('imageUrl is null when the file is missing from disk or the path is a directory', function () {
    expect(Item::factory()->make(['image' => 'images/items/body/not-a-real-file.webp'])->imageUrl())->toBeNull()
        ->and(Item::factory()->make(['image' => 'images/items/body'])->imageUrl())->toBeNull();
});

test('imageUrl is the asset URL for a shipped file', function () {
    $item = Item::factory()->make(['image' => 'images/items/body/starplate.webp']);

    expect($item->imageUrl())->toBe(asset('images/items/body/starplate.webp'));
});

// ---------------------------------------------------------------------------
// The card and the details modal
// ---------------------------------------------------------------------------

test('the item card shows the art when the item has it and the slot roundel when it has not', function () {
    $card = fn (Item $item) => $this->blade(
        '<x-item-card :item="$item" icon="fa-swords" slot-label="Weapon">x</x-item-card>',
        ['item' => $item],
    );

    $card(Item::factory()->make(['id' => 1, 'name' => 'Starplate', 'image' => 'images/items/body/starplate.webp']))
        ->assertSee('<img', false)
        ->assertSee('src="'.asset('images/items/body/starplate.webp').'" alt="Starplate"', false)
        ->assertDontSee('rounded-full', false);

    foreach ([null, 'images/items/body/not-a-real-file.webp'] as $image) {
        $card(Item::factory()->make(['id' => 2, 'image' => $image]))
            ->assertDontSee('<img', false)
            ->assertSee('rounded-full', false);
    }
});

/** A character of the given faction and level standing in the seeded launch catalogue. */
function marketVisitor(string $faction, int $level, int $gold = 5000): User
{
    $user = User::factory()->create();
    Character::forceCreate(['user_id' => $user->id, 'faction' => $faction, 'level' => $level, 'gold' => $gold]);

    return $user;
}

test('the market renders real art for a shipped item and the roundel for one without, in the card and the modal', function () {
    $this->seed(ItemSeeder::class);
    $starfall = Item::where('name', 'Starfall')->sole();     // weapon with art
    $ashenblade = Item::where('name', 'Ashenblade')->sole(); // weapon, faction_1, art skipped

    $page = Livewire::actingAs(marketVisitor('faction_1', 15))->test(Market::class)
        ->assertSee('src="'.asset('images/items/weapon/starfall.webp').'"', false)
        ->assertSee('Ashenblade');

    // Exactly the roundel for each artless weapon on this tab, an <img> for each of the rest.
    $artless = Item::where('slot', 'weapon')->whereNull('image')
        ->where(fn ($q) => $q->whereNull('faction')->orWhere('faction', 'faction_1'))->count();
    expect(substr_count($page->html(), 'h-16 w-16'))->toBe($artless);

    $page->call('selectItem', $starfall->id)
        ->assertSee('class="h-56 w-full object-contain" src="'.asset('images/items/weapon/starfall.webp').'" alt="Starfall"', false)
        ->call('selectItem', $ashenblade->id)
        ->assertDontSee('class="h-56 w-full object-contain"', false)
        ->assertSee('flex h-56 w-full items-center justify-center', false);
});

// ---------------------------------------------------------------------------
// The Shop's slot tabs, with the faction filter and the level display
// ---------------------------------------------------------------------------

test('the shop lists only the active slot, still hides the other faction, and shows the level gate', function () {
    Item::factory()->slot('weapon')->create(['name' => 'Plain Spear', 'min_level' => 1]);
    Item::factory()->slot('weapon')->create(['name' => 'Cinder Spear', 'faction' => 'faction_1', 'min_level' => 6]);
    Item::factory()->slot('weapon')->create(['name' => 'Tide Spear', 'faction' => 'faction_2']);
    Item::factory()->slot('shield')->create(['name' => 'Plain Wall', 'min_level' => 1]);
    Item::factory()->slot('shield')->create(['name' => 'Tide Wall', 'faction' => 'faction_2']);
    Item::factory()->slot('head')->create(['name' => 'Plain Cap']);

    $page = Livewire::actingAs(marketVisitor('faction_1', 5))->test(Market::class);

    // Default tab is weapon: its own slot, own faction, not the other one.
    expect($page->get('shopSlot'))->toBe('weapon');
    $page->assertSee('Plain Spear')->assertSee('Cinder Spear')
        ->assertDontSee('Tide Spear')->assertDontSee('Plain Wall')->assertDontSee('Plain Cap')
        ->assertSee('Req. level 6')->assertSee('Locked (Lv 6)'); // level 5 against a level-6 item

    $page->call('selectSlot', 'shield')
        ->assertSee('Plain Wall')->assertDontSee('Tide Wall')->assertDontSee('Plain Spear');
    expect($page->instance()->shopItems()->pluck('slot')->unique()->values()->all())->toBe(['shield']);

    // An unknown slot (client input) changes nothing.
    $page->call('selectSlot', 'bogus')->assertSet('shopSlot', 'shield');
});

// ---------------------------------------------------------------------------
// The real seeded catalogue
// ---------------------------------------------------------------------------

test('the market renders the full seeded catalogue for both factions at level 15 on every tab, in a constant number of queries', function () {
    $this->seed(ItemSeeder::class);

    foreach (['faction_1' => ['Ashenblade', 'Frostbite'], 'faction_2' => ['Frostbite', 'Ashenblade']] as $faction => [$mine, $theirs]) {
        $page = Livewire::actingAs(marketVisitor($faction, 15))->test(Market::class);

        $page->assertOk()->assertSee($mine)->assertDontSee($theirs);

        foreach (Item::SLOTS as $slot) {
            DB::flushQueryLog();
            DB::enableQueryLog();

            $page->call('selectSlot', $slot)->assertOk();

            // A Shop grid of up to ~24 cards costs 3 queries today; an N+1 would add one per card.
            expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(8);
            DB::disableQueryLog();
        }
    }
});
