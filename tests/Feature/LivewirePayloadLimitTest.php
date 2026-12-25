<?php

use App\Models\Character;
use App\Models\User;

// Security review S-02 / exploit audit F-05. throttle:game counts one hit per
// HTTP request, and Livewire runs every entry of `components`, `calls` and
// `updates` with no cap of its own, so one POST could carry thousands of
// actions. Livewire::test() never builds that request, so these go through the
// real endpoint with a snapshot lifted from the page, as the browser holds it.

function battleSnapshot(): string
{
    $user = User::factory()->create();
    Character::forceCreate(['user_id' => $user->id]);
    Character::forceCreate(['user_id' => User::factory()->create()->id]);

    $html = test()->actingAs($user)->get('/battle')->assertOk()->getContent();
    preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);

    return collect($matches[1])
        ->map(fn ($raw) => html_entity_decode($raw, ENT_QUOTES))
        ->first(fn ($json) => json_decode($json, true)['memo']['name'] === 'battle');
}

function livewireEntry(string $snapshot, int $calls = 0, array $updates = [], string $method = 'refreshCharacter'): array
{
    return [
        'snapshot' => $snapshot,
        'updates' => $updates,
        'calls' => array_fill(0, $calls, ['path' => '', 'method' => $method, 'params' => []]),
    ];
}

function postLivewire(array $components)
{
    return test()->postJson('/livewire/update', ['components' => $components], ['X-Livewire' => 'true']);
}

test('a request stuffed with game actions is rejected before any of them run', function () {
    $snapshot = battleSnapshot();

    postLivewire([livewireEntry($snapshot, calls: 150, method: 'search')])->assertStatus(413);

    expect(Character::firstWhere('user_id', auth()->id())->opponent_id)->toBeNull();
});

test('the call cap counts calls and property updates across every component', function (array $shape) {
    $snapshot = battleSnapshot();

    postLivewire(array_map(
        fn (array $c) => livewireEntry($snapshot, $c[0], $c[1]),
        $shape,
    ))->assertStatus(413);
})->with([
    'one over, one component' => [[[51, []]]],
    'split across components' => [[[26, []], [25, []]]],
    'property updates count too' => [[[50, ['showResult' => false]]]],
]);

test('a request with too many components is rejected', function () {
    $snapshot = battleSnapshot();

    postLivewire(array_fill(0, 6, livewireEntry($snapshot)))->assertStatus(413);
});

test('a request at both caps is served', function () {
    $snapshot = battleSnapshot();

    postLivewire([
        livewireEntry($snapshot, calls: 49, updates: ['showResult' => false]),
        ...array_fill(0, 4, livewireEntry($snapshot)),
    ])->assertOk();
});

// Measured in a real browser: Livewire queues the clicks made while a request is
// in flight and sends them together, so 30 impatient clicks on an item card over
// a slow link arrive as one request of 29 calls. That must not be an error.
test('the queued clicks of an impatient player are served', function () {
    $snapshot = battleSnapshot();

    postLivewire([livewireEntry($snapshot, calls: 29)])->assertOk();
});
