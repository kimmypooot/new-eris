<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Opens a route only to the roles whose sidebar lists the module:
 * `module:enlookup` checks the `use-module` gate for the App\Support\Modules key.
 */
class EnsureModuleAccess
{
    public function handle(Request $request, Closure $next, string $module): Response
    {
        Gate::authorize('use-module', $module);

        return $next($request);
    }
}
