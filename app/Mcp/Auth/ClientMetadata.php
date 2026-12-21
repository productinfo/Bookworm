<?php

namespace App\Mcp\Auth;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use RuntimeException;
use Throwable;

/**
 * Identifies the apps that ask to connect by their Client ID Metadata Document:
 * the client_id is an HTTPS address whose JSON names the app and where it may be
 * sent back to. Claude, ChatGPT, Codex and agent-sync all publish one, so there
 * is no open registration endpoint.
 */
class ClientMetadata
{
    /**
     * Where a document may come from. This keeps the server from fetching arbitrary
     * addresses, and limits who can ask for access at all.
     */
    public const HOSTS = ['claude.ai', 'chatgpt.com', 'assist.artelin.dev'];

    private const MAX_BYTES = 16 * 1024;

    /** Passport calls this for every client_id that is not one of its own ids. */
    public static function resolve(string $clientId, ?Client $stored): ?Client
    {
        // Only connecting looks at the document. Tokens are exchanged with the copy saved then.
        if (!request()->routeIs('passport.authorizations.*')) {
            return $stored;
        }

        try {
            self::checkAddress($clientId);
        } catch (RuntimeException $e) {
            self::refuse($e->getMessage());
        }

        try {
            $document = Cache::remember('mcp-client:' . sha1($clientId), now()->addHour(), fn () => self::fetch($clientId));
        } catch (Throwable $e) {
            report($e);

            return $stored ?? self::refuse('Bookworm could not check which app this is. Try connecting again in a minute.');
        }

        $client = ($stored ?? Passport::client())->forceFill($document);

        if ($client->exists && $client->isDirty()) {
            $client->save();
        }

        return $client;
    }

    private static function checkAddress(string $clientId): void
    {
        $url = parse_url($clientId);

        if (($url['scheme'] ?? '') !== 'https' || !isset($url['host'], $url['path']) || $url['path'] === '/'
            || isset($url['user']) || isset($url['pass']) || isset($url['port']) || isset($url['fragment'])) {
            throw new RuntimeException('It did not identify itself in a way Bookworm supports.');
        }

        if (!in_array($url['host'], self::HOSTS, true)) {
            throw new RuntimeException("Bookworm does not accept apps from {$url['host']}.");
        }
    }

    private static function fetch(string $clientId): array
    {
        $response = Http::withoutRedirecting()->acceptJson()->connectTimeout(5)->timeout(5)->get($clientId);

        if ($response->status() !== 200) {
            throw new RuntimeException("$clientId answered {$response->status()}");
        }
        if (strlen($response->body()) > self::MAX_BYTES) {
            throw new RuntimeException("$clientId is too large");
        }

        $document = $response->json();
        $redirectUris = array_values(array_filter((array) ($document['redirect_uris'] ?? []), self::allowedRedirect(...)));

        if (($document['client_id'] ?? null) !== $clientId) {
            throw new RuntimeException("$clientId names a different client_id");
        }
        if (!$redirectUris) {
            throw new RuntimeException("$clientId lists no usable redirect_uris");
        }
        // ChatGPT prefers to sign its requests but can also do without, which it lists separately.
        $authMethods = [$document['token_endpoint_auth_method'] ?? 'none', ...(array) ($document['token_endpoint_auth_methods_supported'] ?? [])];
        if (!in_array('none', $authMethods, true)) {
            throw new RuntimeException("$clientId is not a public client");
        }

        $name = is_string($document['client_name'] ?? null) ? trim($document['client_name']) : '';

        return [
            'name' => Str::limit($name ?: parse_url($clientId, PHP_URL_HOST), 200),
            'redirect_uris' => $redirectUris,
        ];
    }

    private static function allowedRedirect(mixed $uri): bool
    {
        return is_string($uri) && (parse_url($uri, PHP_URL_SCHEME) === 'https' || self::isLoopback($uri));
    }

    /** Whether the address is this computer, as command line apps use to get the browser back. */
    public static function isLoopback(string $uri): bool
    {
        return parse_url($uri, PHP_URL_SCHEME) === 'http'
            && in_array(parse_url($uri, PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true);
    }

    private static function refuse(string $reason): never
    {
        throw new HttpResponseException(response()->view('auth.connect-refused', ['reason' => $reason], 400));
    }
}
