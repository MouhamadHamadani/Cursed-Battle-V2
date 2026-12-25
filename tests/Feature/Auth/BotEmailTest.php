<?php

use App\Models\User;

// ADR-006 audit finding B-04: BotSeeder is create-only and keyed on email, so a
// human holding a @bots.invalid roster address makes it silently skip that bot.
// The accented domain matters on MySQL, whose collation compares it equal to the
// ascii one.
dataset('bot addresses', [
    'a roster address' => 'brassjaw-orrin@bots.invalid',
    'any address on the domain' => 'mercenary-squat@bots.invalid',
    'an accented look-alike' => 'brassjaw-orrin@bóts.invalid',
]);

test('nobody can register on the bots domain', function (string $email) {
    $this->post('/register', registrationPayload(['email' => $email]))->assertSessionHasErrors('email');

    expect(User::count())->toBe(0);
})->with('bot addresses');

test('nobody can move their account to the bots domain', function (string $email) {
    $user = User::factory()->create();
    $before = $user->email;

    $this->actingAs($user)
        ->patch('/profile', ['name' => $user->name, 'email' => $email, 'current_password' => 'password'])
        ->assertSessionHasErrors('email');

    expect($user->fresh()->email)->toBe($before);
})->with('bot addresses');
