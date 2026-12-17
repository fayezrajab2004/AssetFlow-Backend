<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureInventoryRouteIdsFitInteger
{
    public function handle(Request $request, Closure $next): Response
    {
        foreach ($request->route()->parameters() as $id) {
            // Keep zero-padded IDs valid while checking the numeric value before PHP coerces it.
            $digits = ltrim($id, '0') ?: '0';
            abort_if(filter_var($digits, FILTER_VALIDATE_INT) === false, 404);
        }

        return $next($request);
    }
}
