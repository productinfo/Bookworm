<?php

namespace App\Http\Controllers;

use App\Models\McpConnection;
use Illuminate\Support\Facades\Auth;

class ConnectedAppsController extends Controller
{
    public function index()
    {
        return [
            'url' => url('/mcp'),
            'apps' => McpConnection::with('client')->active()->where('user_id', Auth::id())->latest()->orderByDesc('id')->get()
                ->map(fn ($connection) => [
                    'id' => $connection->id,
                    'name' => $connection->client->name,
                    'connected_at' => $connection->created_at,
                    'last_used_at' => $connection->last_used_at,
                ]),
        ];
    }

    public function destroy($id)
    {
        McpConnection::where('user_id', Auth::id())->find($id)?->disconnect();
    }
}
