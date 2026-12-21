<?php

use App\Http\Middleware\RecordMcpUse;
use App\Mcp\BookwormServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

// Apps identify themselves with a metadata document (App\Mcp\Auth\ClientMetadata),
// so there is no registration endpoint.
Mcp::oauthRoutes(registration: false);

// Replaces the document the line above serves at both addresses, which does not say
// that metadata documents work here. Claude and Codex look for that before using one.
$metadata = fn () => response()->json([
    'issuer' => url('/'),
    'authorization_endpoint' => route('passport.authorizations.authorize'),
    'token_endpoint' => route('passport.token'),
    'response_types_supported' => ['code'],
    'grant_types_supported' => ['authorization_code', 'refresh_token'],
    'code_challenge_methods_supported' => ['S256'],
    'token_endpoint_auth_methods_supported' => ['none'],
    'client_id_metadata_document_supported' => true,
    'scopes_supported' => ['mcp:use'],
]);
Route::get('/.well-known/oauth-authorization-server', $metadata);
Route::get('/.well-known/oauth-authorization-server/{path}', $metadata)->where('path', '.*');

Mcp::web('/mcp', BookwormServer::class)->middleware(['auth:api', RecordMcpUse::class]);
