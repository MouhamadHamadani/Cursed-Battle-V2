<?php

use Illuminate\Support\Facades\Route;

// Security review 2026-09-29, S-15: the app never issues a signed storage URL,
// so the local disk's file-serving routes are attack surface with no user.
test('the local disk registers no file-serving routes', function () {
    expect(Route::has('storage.local'))->toBeFalse();
    expect(Route::has('storage.local.upload'))->toBeFalse();
});
