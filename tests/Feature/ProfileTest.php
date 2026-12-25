<?php

use App\Models\User;

test('profile page is displayed', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get('/profile');

    $response->assertOk();
});

test('profile information can be updated', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch('/profile', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'current_password' => 'password',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/profile');

    $user->refresh();

    $this->assertSame('Test User', $user->name);
    $this->assertSame('test@example.com', $user->email);
    $this->assertNull($user->email_verified_at);
});

// Security review S-11: a stolen session must not be enough to move the
// account to the thief's address and then "forgot password" it away.
test('changing the email needs the current password', function (array $extra) {
    $user = User::factory()->create();
    $before = $user->email;

    $this->actingAs($user)
        ->patch('/profile', $extra + ['name' => 'Thief', 'email' => 'thief@example.com'])
        ->assertSessionHasErrors('current_password');

    expect($user->fresh()->email)->toBe($before)
        ->and($user->fresh()->name)->not->toBe('Thief');
})->with([
    'no password' => [[]],
    'wrong password' => [['current_password' => 'not-it']],
]);

test('password guesses through the email change are throttled', function () {
    $this->actingAs(User::factory()->create());
    $guess = ['name' => 'x', 'email' => 'thief@example.com', 'current_password' => 'not-it'];

    foreach (range(1, 6) as $i) {
        expect($this->patch('/profile', $guess)->status())->not->toBe(429);
    }

    $this->patch('/profile', $guess)->assertStatus(429);
});

test('changing only the name needs no password', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->patch('/profile', ['name' => 'Renamed', 'email' => $user->email])
        ->assertSessionHasNoErrors();

    expect($user->fresh()->name)->toBe('Renamed');
});

test('the profile form offers the current password field', function () {
    $this->actingAs(User::factory()->create())
        ->get('/profile')
        ->assertSee('id="profile_current_password"', escape: false);
});

test('email verification status is unchanged when the email address is unchanged', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch('/profile', [
            'name' => 'Test User',
            'email' => $user->email,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/profile');

    $this->assertNotNull($user->refresh()->email_verified_at);
});

test('user can delete their account', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->delete('/profile', [
            'password' => 'password',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/');

    $this->assertGuest();
    $this->assertNull($user->fresh());
});

test('correct password must be provided to delete account', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from('/profile')
        ->delete('/profile', [
            'password' => 'wrong-password',
        ]);

    $response
        ->assertSessionHasErrorsIn('userDeletion', 'password')
        ->assertRedirect('/profile');

    $this->assertNotNull($user->fresh());
});
