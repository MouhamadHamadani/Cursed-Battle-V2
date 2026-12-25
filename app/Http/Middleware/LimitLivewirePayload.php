<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security review S-02: throttle:game counts HTTP requests, and Livewire runs
 * every component, call and property update a request carries. This bounds
 * what one request may carry.
 *
 * The action cap is well above one click on purpose: Livewire queues the clicks
 * made while a request is in flight and sends them together (30 fast clicks on
 * an item card were measured as one request of 29 calls).
 */
class LimitLivewirePayload
{
    public const MAX_COMPONENTS = 5;

    /** Method calls plus property updates, summed over all components. */
    public const MAX_ACTIONS = 50;

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('*livewire.update')) {
            $components = (array) $request->input('components');

            abort_if(count($components) > self::MAX_COMPONENTS, 413);

            $actions = 0;

            foreach ($components as $component) {
                $actions += count((array) ($component['calls'] ?? []))
                    + count((array) ($component['updates'] ?? []));
            }

            abort_if($actions > self::MAX_ACTIONS, 413);
        }

        return $next($request);
    }
}
