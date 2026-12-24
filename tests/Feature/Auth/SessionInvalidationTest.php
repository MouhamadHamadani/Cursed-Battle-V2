<?php

use App\Models\Character;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

// Security review S-10: a password change must end every other session. These
// log in through the real form, so the session (not actingAs) carries the user;
// forgetGuards() makes each following request resolve it again, as a new PHP
// request would.

/** The password changing on another device: a separate model instance, not this session's. */
function changePasswordElsewhere(User $user): void
{
    User::findOrFail($user->id)->update(['password' => 'changed-elsewhere']);
    Auth::forgetGuards();
}

function logIn(User $user, array $extra = [])
{
    return test()->post('/login', $extra + ['email' => $user->email, 'password' => 'password']);
}

test('a password change elsewhere ends this session', function () {
    $user = User::factory()->create();
    logIn($user);
    $this->get('/profile')->assertOk();

    changePasswordElsewhere($user);

    $this->get('/profile')->assertRedirect(route('login'));
    $this->assertGuest();
});

test('a password change elsewhere also stops the open Livewire page', function () {
    $user = User::factory()->create();
    Character::forceCreate(['user_id' => $user->id]);
    logIn($user);
    $html = $this->get('/train')->assertOk()->getContent();
    preg_match('/wire:snapshot="([^"]+)"/', $html, $match);

    changePasswordElsewhere($user);

    $this->post('/livewire/update', ['components' => [[
        'snapshot' => html_entity_decode($match[1], ENT_QUOTES),
        'updates' => [],
        'calls' => [],
    ]]], ['X-Livewire' => 'true'])->assertRedirect(route('login'));
});

test('a remember-me cookie from before the change no longer signs anyone in', function () {
    $user = User::factory()->create();
    $name = Auth::guard()->getRecallerName();
    $cookie = logIn($user, ['remember' => 'on'])->getCookie($name)->getValue();

    changePasswordElsewhere($user);
    $this->flushSession();

    $this->withCookie($name, $cookie)->get('/profile')->assertRedirect(route('login'));
});

test('changing your own password keeps the session and the remember-me cookie that did it', function () {
    $user = User::factory()->create();
    $name = Auth::guard()->getRecallerName();
    $cookie = logIn($user, ['remember' => 'on'])->getCookie($name)->getValue();

    $response = $this->withCookie($name, $cookie)->put('/password', [
        'current_password' => 'password',
        'password' => 'my-new-password',
        'password_confirmation' => 'my-new-password',
    ])->assertSessionHasNoErrors();

    Auth::forgetGuards();
    $this->withCookie($name, $cookie)->get('/profile')->assertOk();

    // The old cookie now carries a stale hash; the response must replace it,
    // or "remember me" silently stops working on this device.
    $fresh = $response->getCookie($name)->getValue();

    $this->flushSession();
    Auth::forgetGuards();
    $this->withCookie($name, $fresh)->get('/profile')->assertOk();
});
