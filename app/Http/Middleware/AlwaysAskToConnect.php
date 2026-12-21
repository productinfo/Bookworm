<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Shows the Allow page every time an app connects. Passport skips it for an app
 * that is already connected, so any program on the user's computer could claim to
 * be Claude Code and be let in without a click.
 */
class AlwaysAskToConnect
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->routeIs('passport.authorizations.authorize')) {
            $request->query->set('prompt', 'consent');
        }

        return $next($request);
    }
}
