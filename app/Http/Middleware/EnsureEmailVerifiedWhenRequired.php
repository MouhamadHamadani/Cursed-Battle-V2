<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;

/** Laravel's `verified`, gated per request on config('game.require_verified_email'). */
class EnsureEmailVerifiedWhenRequired extends EnsureEmailIsVerified
{
    public function handle($request, Closure $next, $redirectToRoute = null)
    {
        return config('game.require_verified_email')
            ? parent::handle($request, $next, $redirectToRoute)
            : $next($request);
    }
}
