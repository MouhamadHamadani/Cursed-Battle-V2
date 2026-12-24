<?php

use App\Models\User;

test('registration screen can be rendered', function () {
    $response = $this->get('/register');

    $response->assertStatus(200);
});

test('new users can register', function () {
    $response = $this->post('/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('faction.select', absolute: false));
});

// Exploit audit F-03: one address could register account after account. The
// audit's proof used a placeholder of three; the shipped limit is six a minute,
// and the invite code is the real gate.
test('one address cannot register account after account', function () {
    foreach (range(1, 10) as $i) {
        $this->post('/register', registrationPayload(['email' => "alt{$i}@example.test"]));
        $this->post('/logout'); // the next form is a fresh visitor from the same address
    }

    expect(User::count())->toBe(6);
});
