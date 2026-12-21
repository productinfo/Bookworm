<?php

namespace App\Http\Middleware;

use App\Models\McpConnection;
use Closure;
use Illuminate\Http\Request;

class RecordMcpUse
{
    public function handle(Request $request, Closure $next)
    {
        McpConnection::where('user_id', $request->user()->id)
            ->where('client_id', $request->user()->token()->oauth_client_id)
            ->update(['last_used_at' => now()]);

        return $next($request);
    }
}
