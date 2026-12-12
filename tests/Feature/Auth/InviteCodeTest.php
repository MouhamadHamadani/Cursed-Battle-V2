<?php

use App\Models\User;

test('no code configured: open registration and no invite field', function () {
    config(['game.registration_invite_code' => '']);

    $this->get('/register')->assertOk()->assertDontSee('invite_code');
    $this->post('/register', registrationPayload())->assertRedirect(route('faction.select', absolute: false));

    expect(User::count())->toBe(1);
});

test('code configured: the register form shows the invite field', function () {
    config(['game.registration_invite_code' => 'open-sesame']);

    $this->get('/register')->assertOk()
        ->assertSee('name="invite_code"', escape: false)
        ->assertDontSee('open-sesame');
});

test('code configured: the right code registers', function () {
    config(['game.registration_invite_code' => 'open-sesame']);

    $this->post('/register', registrationPayload(['invite_code' => 'open-sesame']))
        ->assertRedirect(route('faction.select', absolute: false));

    $this->assertAuthenticated();
});

test('code configured: a wrong, missing, empty or array code is rejected and creates nothing', function (mixed $code) {
    config(['game.registration_invite_code' => 'open-sesame']);

    $this->post('/register', registrationPayload(['invite_code' => $code]))
        ->assertSessionHasErrors('invite_code');

    $this->assertGuest();
    expect(User::count())->toBe(0);
})->with([
    'wrong' => 'open-sesame-not',
    'missing' => null,
    'empty' => '',
    'array' => [['open-sesame']],
]);

test('the invite error never echoes the configured code', function () {
    config(['game.registration_invite_code' => 'open-sesame']);

    $this->post('/register', registrationPayload(['invite_code' => 'nope']))
        ->assertSessionHasErrors(['invite_code' => 'That invite code is not valid.']);
});

test('without the code the form says nothing about which emails are taken', function () {
    config(['game.registration_invite_code' => 'open-sesame']);
    User::factory()->create(['email' => 'test@example.com']);

    $this->post('/register', registrationPayload(['invite_code' => 'nope']))
        ->assertSessionHasErrors('invite_code')
        ->assertSessionDoesntHaveErrors('email');

    // With the code the other rules do run.
    $this->post('/register', registrationPayload(['invite_code' => 'open-sesame']))
        ->assertSessionHasErrors('email');
});

test('POST /register is throttled to six a minute', function () {
    foreach (range(1, 6) as $i) {
        expect($this->post('/register', ['name' => ''])->status())->not->toBe(429);
    }

    $this->post('/register', ['name' => ''])->assertStatus(429);
});
