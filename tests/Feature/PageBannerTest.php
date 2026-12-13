<?php

use App\Livewire\Market;
use App\Models\Character;
use App\Models\User;
use Livewire\Livewire;

/*
 * <x-page-banner>: the hero strip that is each main page's <h1>. Visual only, so
 * this pins what can silently go wrong: a banner picture missing from disk, the
 * Market picking a shopfront per slot, and that choice staying put for a character.
 */

test('the banner is the page title: one h1 over a decorative picture, the market eyebrow above its title', function () {
    $this->blade('<x-page-banner title="Work" image="/x.webp" position="50% 8%" />')
        ->assertSee('<h1', false)->assertSee('Work')
        ->assertSee('src="/x.webp" alt=""', false)
        ->assertSee('object-position: 50% 8%', false);

    $this->blade('<x-page-banner title="Weapon" subtitle="Market" image="/x.webp" />')
        ->assertSeeInOrder(['Market', 'Weapon']);
});

test('every page banner picture ships', function () {
    foreach (['home', 'work', 'train', 'battle', 'hospital'] as $page) {
        expect(public_path("images/banners/{$page}.webp"))->toBeFile();
    }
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
