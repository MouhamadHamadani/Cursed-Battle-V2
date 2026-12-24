<?php

use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

// Security review S-12: every route that checks a password, and the minimum
// length of a new one.

test('wrong password guesses are throttled after six a minute', function (string $method, string $uri, array $body) {
    $this->actingAs(User::factory()->create());

    foreach (range(1, 6) as $i) {
        expect($this->call($method, $uri, $body)->status())->not->toBe(429);
    }

    $this->call($method, $uri, $body)->assertStatus(429);
})->with([
    'confirm password' => ['POST', '/confirm-password', ['password' => 'not-it']],
    'password update' => ['PUT', '/password', ['current_password' => 'not-it']],
    'account deletion' => ['DELETE', '/profile', ['password' => 'not-it']],
]);

test('switching between password routes buys no extra guesses', function () {
    $this->actingAs(User::factory()->create());

    foreach (range(1, 3) as $i) {
        $this->post('/confirm-password', ['password' => 'not-it']);
        $this->put('/password', ['current_password' => 'not-it']);
    }

    $this->delete('/profile', ['password' => 'not-it'])->assertStatus(429);
});

test('a new password needs ten characters in production and eight elsewhere', function (string $env, int $length, bool $passes) {
    $this->app['env'] = $env;

    $validator = Validator::make(
        ['password' => str_repeat('a', $length)],
        ['password' => Password::defaults()],
    );

    expect($validator->passes())->toBe($passes);
})->with([
    'production, 9' => ['production', 9, false],
    'production, 10' => ['production', 10, true],
    'local, 7' => ['local', 7, false],
    'local, 8' => ['local', 8, true],
]);
