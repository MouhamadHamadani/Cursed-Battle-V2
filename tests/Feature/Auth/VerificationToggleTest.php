<?php

use App\Models\Character;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

// config('game.require_verified_email') is read per request by
// EnsureEmailVerifiedWhenRequired, so config() flips it mid-test.

function playerWithCharacter(bool $verified): User
{
    $user = $verified ? User::factory()->create() : User::factory()->unverified()->create();
    Character::forceCreate(['user_id' => $user->id]);

    return $user;
}

test('flag off: an unverified account reaches the game', function () {
    config(['game.require_verified_email' => false]);

    $this->actingAs(playerWithCharacter(verified: false))->get('/home')->assertOk();
    $this->actingAs(User::factory()->unverified()->create())->get('/faction')->assertOk();
});

test('flag on: an unverified account is sent to the verification notice, a verified one passes', function () {
    config(['game.require_verified_email' => true]);

    $unverified = playerWithCharacter(verified: false);
    $this->actingAs($unverified)->get('/home')->assertRedirect(route('verification.notice'));
    $this->actingAs($unverified)->get('/faction')->assertRedirect(route('verification.notice'));
    $this->actingAs($unverified)->getJson('/home')->assertForbidden();

    $this->actingAs(playerWithCharacter(verified: true))->get('/home')->assertOk();
});

test('flag off: changing the profile email does not lock the account out', function () {
    config(['game.require_verified_email' => false]);
    $user = playerWithCharacter(verified: true);

    $this->actingAs($user)->patch('/profile', ['name' => $user->name, 'email' => 'new@example.com', 'current_password' => 'password']);

    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
    $this->actingAs($user->fresh())->get('/home')->assertOk();
});

test('the profile page only nags about an unverified email when verification is required', function () {
    $user = User::factory()->unverified()->create();

    config(['game.require_verified_email' => false]);
    $this->actingAs($user)->get('/profile')->assertOk()->assertDontSee('Your email address is unverified.');

    config(['game.require_verified_email' => true]);
    $this->actingAs($user)->get('/profile')->assertOk()->assertSee('Your email address is unverified.');
});

test('flag off: registering sends no verification mail', function () {
    config(['game.require_verified_email' => false, 'game.registration_invite_code' => '']);
    Notification::fake();
    Mail::fake();

    $this->post('/register', registrationPayload())->assertRedirect(route('faction.select', absolute: false));

    Notification::assertNothingSent();
    Mail::assertNothingSent();
});

test('flag on: registering sends exactly one verification mail to the new user', function () {
    config(['game.require_verified_email' => true, 'game.registration_invite_code' => '']);
    Notification::fake();

    $this->post('/register', registrationPayload());

    Notification::assertSentTo(User::firstOrFail(), VerifyEmail::class);
    Notification::assertCount(1);
});

// /livewire/update re-runs only an allow-list of the page's middleware. Livewire::test()
// skips persistent middleware entirely, so this goes through the real endpoint with a
// snapshot lifted from the page, exactly as the browser would hold it.
test('flag on: an account that lost its verification cannot keep driving a Livewire component', function () {
    $user = playerWithCharacter(verified: true);
    $html = $this->actingAs($user)->get('/train')->assertOk()->getContent();
    preg_match('/wire:snapshot="([^"]+)"/', $html, $match);
    $payload = ['components' => [[
        'snapshot' => html_entity_decode($match[1], ENT_QUOTES),
        'updates' => [],
        'calls' => [],
    ]]];

    $user->markEmailAsUnverified();

    config(['game.require_verified_email' => false]);
    $this->post('/livewire/update', $payload, ['X-Livewire' => 'true'])->assertOk();

    config(['game.require_verified_email' => true]);
    $this->post('/livewire/update', $payload, ['X-Livewire' => 'true'])
        ->assertRedirect(route('verification.notice'));

    $user->markEmailAsVerified();
    $this->post('/livewire/update', $payload, ['X-Livewire' => 'true'])->assertOk();
});
