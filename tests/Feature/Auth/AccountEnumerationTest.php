<?php

use App\Models\User;
use Illuminate\Support\Facades\Notification;

// Exploit audit F-10: the password forms must answer the same for an address
// with an account and one without. Registration still tells them apart
// (tests/Exploits/AccountEnumerationTest.php) until there is mail to hide it behind.

test('forgot-password answers the same for known, unknown and recently asked addresses', function () {
    Notification::fake();
    User::factory()->create(['email' => 'player@example.test']);

    $ask = function (string $email): array {
        $session = $this->post('/forgot-password', ['email' => $email])->getSession();

        return [$session->get('status'), $session->get('errors')?->first('email')];
    };

    $known = $ask('player@example.test');
    $again = $ask('player@example.test'); // the broker's own per-user throttle
    $unknown = $ask('nobody@example.test');

    expect($known[0])->not->toBeNull()
        ->and($known[1])->toBeNull()
        ->and($again)->toBe($known)
        ->and($unknown)->toBe($known);
});

test('a bad reset token answers the same whether or not the address has an account', function () {
    User::factory()->create(['email' => 'player@example.test']);

    $try = fn (string $email) => $this->post('/reset-password', [
        'token' => 'not-a-token',
        'email' => $email,
        'password' => 'a-new-password',
        'password_confirmation' => 'a-new-password',
    ])->getSession()->get('errors')?->first('email');

    $known = $try('player@example.test');

    expect($known)->not->toBeNull()
        ->and($try('nobody@example.test'))->toBe($known);
});
