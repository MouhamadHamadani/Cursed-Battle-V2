<?php

use App\Http\Middleware\LimitLivewirePayload;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Appended to the group (not declared on routes) so it also covers
        // Livewire's self-registered POST /livewire/update endpoint — see
        // AppServiceProvider::boot() for why. Limiter defined there.
        $middleware->appendToGroup('web', 'throttle:game');
        // One throttle hit must not buy an unbounded batch of actions. After
        // the throttle, so a rejected request still counts against it.
        $middleware->appendToGroup('web', LimitLivewirePayload::class);
        // A password change ends every other session (security review S-10).
        // Adds AuthenticateSession to the web group, /livewire/update included.
        $middleware->authenticateSessions();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
