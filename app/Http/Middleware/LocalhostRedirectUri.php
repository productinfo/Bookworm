<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Reads http://localhost in an app's return address as http://127.0.0.1. Claude
 * Code registers both without a port and then listens on whichever port is free,
 * and the OAuth library ignores the port only for 127.0.0.1 and [::1]. Both are
 * this computer. Runs for connecting and for exchanging the code, which must agree.
 */
class LocalhostRedirectUri
{
    public function handle(Request $request, Closure $next)
    {
        foreach ([$request->query, $request->request] as $input) {
            $uri = $input->all()['redirect_uri'] ?? null;

            if (is_string($uri)) {
                $input->set('redirect_uri', preg_replace('#^http://localhost(?=[:/]|$)#', 'http://127.0.0.1', $uri));
            }
        }

        return $next($request);
    }
}
