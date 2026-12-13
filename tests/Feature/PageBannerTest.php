<?php

use App\Livewire\Market;
use App\Models\Character;
use App\Models\User;
use Livewire\Livewire;

/*
 * <x-page-banner>: the hero strip that is each main page's <h1>. Visual only, so
 * this pins the three things that can silently go wrong: the map crop staying
 * on the map, the Market picking a shopfront per slot, and that choice staying
 * put for a character.
 */

test('the banner is the page title: one h1, the crop centred on the marker and kept on the map', function () {
    // Home's marker is 13% from the left; half the visible width is 25%, so the centre is held at 25.
    $this->blade('<x-page-banner title="Home" map-focus="13% 21%" />')
        ->assertSee('<h1', false)->assertSee('Home')
        ->assertSee('translate(-25%, -21%)', false)
        ->assertSee('images/map.webp', false)
        ->assertDontSee('<img', false); // the map is a CSS backdrop, nothing for a screen reader to find

    // Hospital sits high and right: 77% is inside the 25-75 band's edge, 14% is held down to 20.
    $this->blade('<x-page-banner title="Hospital" map-focus="77% 14%" />')
        ->assertSee('translate(-75%, -20%)', false);

    // A picture replaces the map, cropped by object-position, still decorative.
    $this->blade('<x-page-banner title="Weapon" subtitle="Market" image="/x.webp" position="50% 60%" />')
        ->assertSee('src="/x.webp" alt=""', false)
        ->assertSee('object-position: 50% 60%', false)
        ->assertDontSee('images/map.webp', false)
        ->assertSeeInOrder(['Market', 'Weapon']);
});

test('the market banner shows the active slot\'s shopfront, the same variant every render', function () {
    $user = User::factory()->create();
    $character = Character::forceCreate(['user_id' => $user->id, 'faction' => 'faction_1', 'level' => 5, 'gold' => 0]);
    $variant = ($character->id % 2) + 1;
    $other = 3 - $variant;

    $page = Livewire::actingAs($user)->test(Market::class);

    // Every slot's art ships, and nothing sells food, so food has no tab.
    foreach (['weapon' => 'swords', 'shield' => 'shields', 'head' => 'helmets', 'body' => 'armors'] as $slot => $trade) {
        foreach ([1, 2] as $n) {
            expect(public_path("images/market/{$trade}-{$n}.webp"))->toBeFile();
        }

        $page->call('selectSlot', $slot)
            ->assertSee(asset("images/market/{$trade}-{$variant}.webp"), false)
            ->assertDontSee("images/market/{$trade}-{$other}.webp", false)
            ->assertSee('wire:key="market-banner"', false);
    }
});
