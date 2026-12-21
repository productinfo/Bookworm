<?php

namespace Tests\Feature;

use App\Models\McpConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class McpSignInTest extends TestCase
{
    use RefreshDatabase;

    private const CLAUDE_CODE = 'https://claude.ai/oauth/claude-code-client-metadata';
    private const AGENT_SYNC = 'https://assist.artelin.dev/oauth/agent-sync.json';

    private User $user;
    private string $verifier;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake([
            self::CLAUDE_CODE => Http::response($this->document(self::CLAUDE_CODE, 'Claude Code', ['http://localhost/callback', 'http://127.0.0.1/callback'])),
            self::AGENT_SYNC => Http::response($this->document(self::AGENT_SYNC, 'agent-sync', ['http://127.0.0.1:7433/callback'])),
        ]);

        $this->user = User::create(['name' => 'Reader', 'email' => 'reader@example.com', 'password' => bcrypt('secret-password')]);
        $this->verifier = Str::random(64);
    }

    private function document(string $id, string $name, array $redirectUris, array $more = []): array
    {
        return $more + ['client_id' => $id, 'client_name' => $name, 'redirect_uris' => $redirectUris, 'token_endpoint_auth_method' => 'none'];
    }

    private function authorizeUrl(array $changes = []): string
    {
        return '/oauth/authorize?' . http_build_query($changes + [
            'response_type' => 'code',
            'client_id' => self::CLAUDE_CODE,
            'redirect_uri' => 'http://localhost:51234/callback',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state' => 'abc',
            'scope' => 'mcp:use',
            'resource' => 'http://localhost/mcp',
        ]);
    }

    private function allow(array $changes = []): string
    {
        $page = $this->actingAs($this->user, 'web')->get($this->authorizeUrl($changes))->assertOk()->assertSee('Allow');
        $location = $this->post('/oauth/authorize', ['auth_token' => $page->viewData('authToken')])->assertRedirect()->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('abc', $query['state']);
        $this->assertStringStartsWith(str_replace('localhost', '127.0.0.1', $changes['redirect_uri'] ?? 'http://localhost:51234/callback') . '?', $location);

        return $query['code'];
    }

    private function exchange(string $code, array $changes = [])
    {
        return $this->post('/oauth/token', $changes + [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => self::CLAUDE_CODE,
            'redirect_uri' => 'http://localhost:51234/callback',
            'code_verifier' => $this->verifier,
        ]);
    }

    private function refresh(string $token)
    {
        return $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $token, 'client_id' => self::CLAUDE_CODE]);
    }

    private function mcp(?string $token, string $method = 'tools/list', array $params = [])
    {
        // Each request is a new one on the server, so nobody stays signed in between them.
        $this->app['auth']->forgetGuards();

        return $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params], array_filter([
            'Authorization' => $token ? "Bearer $token" : null,
            'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => '2025-11-25',
        ]));
    }

    #[Test]
    public function an_app_finds_its_way_to_sign_in()
    {
        $challenge = $this->mcp(null)->assertUnauthorized()->headers->get('WWW-Authenticate');
        $this->assertStringContainsString('/.well-known/oauth-protected-resource/mcp"', $challenge);

        $this->post('/mcp', [], ['Accept' => '*/*'])->assertUnauthorized()->assertHeader('WWW-Authenticate');

        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertOk()
            ->assertJson(['resource' => url('/mcp'), 'authorization_servers' => [url('/')]]);

        foreach (['', '/mcp'] as $path) {
            $this->getJson("/.well-known/oauth-authorization-server$path")->assertOk()
                ->assertJson(['issuer' => url('/'), 'client_id_metadata_document_supported' => true, 'code_challenge_methods_supported' => ['S256']])
                ->assertJsonMissingPath('registration_endpoint');
        }

        $this->postJson('/oauth/register', ['redirect_uris' => ['https://evil.example/cb']])->assertNotFound();
        $this->get('/oauth/device')->assertNotFound();
    }

    #[Test]
    public function signing_in_through_the_login_page_leads_back_to_the_allow_page()
    {
        $this->get($this->authorizeUrl())->assertRedirect('/login');
        $back = $this->post('/login', ['email' => 'reader@example.com', 'password' => 'secret-password'])->assertRedirect()->headers->get('Location');

        $this->assertStringContainsString('/oauth/authorize?', $back);
        $this->get($back)->assertOk()->assertSee('Claude Code')->assertSee('reader@example.com')->assertSee('only if you just started')
            ->assertHeader('X-Frame-Options', 'DENY');
    }

    #[Test]
    public function an_allowed_app_can_use_the_tools_as_that_user()
    {
        $tokens = $this->exchange($this->allow())->assertOk()->json();
        $this->assertEqualsWithDelta(3600, $tokens['expires_in'], 5);

        $tools = array_column($this->mcp($tokens['access_token'])->assertOk()->json('result.tools'), 'name');
        $this->assertEqualsCanonicalizing(['search_books', 'list_my_books', 'get_book', 'list_book_types', 'add_book', 'update_book', 'update_my_book', 'save_note', 'delete_note', 'remove_from_my_list'], $tools);

        DB::table('book_types')->insert(['name' => 'Novel', 'created_by' => $this->user->id, 'updated_by' => $this->user->id]);
        $this->mcp($tokens['access_token'], 'tools/call', ['name' => 'add_book', 'arguments' => [
            'title' => 'Unsouled', 'book_type' => 'Novel', 'authors' => [['name' => 'Will Wight']], 'status' => 'READ',
        ]])->assertOk()->assertJsonPath('result.isError', false);
        $this->assertDatabaseHas('books', ['name' => 'Unsouled', 'created_by' => $this->user->id]);
        $this->assertDatabaseHas('user_books', ['user_id' => $this->user->id, 'status' => 'READ']);
        $this->assertNotNull(McpConnection::sole()->last_used_at);
    }

    #[Test]
    public function agent_sync_connects_with_its_fixed_address()
    {
        $app = ['client_id' => self::AGENT_SYNC, 'redirect_uri' => 'http://127.0.0.1:7433/callback'];

        $this->exchange($this->allow($app), $app)->assertOk();
        $this->assertSame('agent-sync', McpConnection::sole()->client->name);

        // It has one address, so it may leave it out. The warning must not go with it.
        $this->get($this->authorizeUrl(['redirect_uri' => null] + $app))->assertOk()->assertSee('this computer')->assertSee('only if you just started');
    }

    #[Test]
    public function chatgpt_connects_although_it_prefers_to_sign_its_requests()
    {
        $app = ['client_id' => 'https://chatgpt.com/oauth/client.json', 'redirect_uri' => 'https://chatgpt.com/connector_platform_oauth_redirect'];
        Http::fake([$app['client_id'] => Http::response($this->document($app['client_id'], 'ChatGPT', [$app['redirect_uri']], [
            'token_endpoint_auth_method' => 'private_key_jwt',
            'token_endpoint_auth_methods_supported' => ['none', 'private_key_jwt'],
        ]))]);

        $this->mcp($this->exchange($this->allow($app), $app)->assertOk()->json('access_token'))->assertOk();
        $this->get($this->authorizeUrl($app))->assertSee('chatgpt.com')->assertDontSee('this computer');
    }

    #[Test]
    public function the_allow_page_shows_again_for_a_connected_app()
    {
        $this->exchange($this->allow())->assertOk();

        $this->actingAs($this->user, 'web')->get($this->authorizeUrl())->assertOk()->assertSee('Allow');
        $this->get($this->authorizeUrl(['prompt' => 'none']))->assertOk()->assertSee('Allow');
    }

    #[Test]
    public function denying_sends_the_app_back_without_access()
    {
        $page = $this->actingAs($this->user, 'web')->get($this->authorizeUrl());
        $location = $this->delete('/oauth/authorize', ['auth_token' => $page->viewData('authToken')])->assertRedirect()->headers->get('Location');

        $this->assertStringContainsString('error=access_denied', $location);
        $this->assertSame(0, McpConnection::count());
    }

    #[Test]
    public function apps_from_elsewhere_are_refused_without_being_fetched()
    {
        $this->actingAs($this->user, 'web');

        foreach (['https://evil.example/app.json', 'http://claude.ai/app.json', 'https://claude.ai.evil.example/a', 'https://claude.ai:8443/a', 'https://x@claude.ai/a'] as $id) {
            $this->get($this->authorizeUrl(['client_id' => $id]))->assertStatus(400)->assertSee('cannot connect to Bookworm');
        }
        Http::assertNothingSent();
        $this->assertSame(0, Client::count());
    }

    #[Test]
    public function a_document_that_does_not_hold_up_is_refused()
    {
        $this->actingAs($this->user, 'web');
        $id = 'https://claude.ai/other';
        $bad = [
            $this->document('https://claude.ai/different', 'X', ['http://localhost/callback']),
            $this->document($id, 'X', ['javascript:alert(1)', 'http://evil.example/cb']),
            $this->document($id, 'X', ['http://localhost/callback'], ['token_endpoint_auth_method' => 'client_secret_basic']),
            'not json',
        ];

        foreach ($bad as $body) {
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::fake([$id => Http::response($body)]);
            $this->get($this->authorizeUrl(['client_id' => $id]))->assertStatus(400)->assertSee('could not check');
        }
        $this->assertSame(0, Client::count());
    }

    #[Test]
    public function the_app_can_only_be_sent_back_where_it_registered()
    {
        $this->actingAs($this->user, 'web');

        foreach (['http://localhost:5000/other', 'https://localhost:5000/callback', 'http://localhost.evil.example/callback', 'http://localhost@evil.example/callback', 'https://evil.example/callback', 'http://localhost:1/callback?x=1'] as $uri) {
            $response = $this->get($this->authorizeUrl(['redirect_uri' => $uri]));
            $this->assertGreaterThanOrEqual(400, $response->getStatusCode(), $uri);
            $this->assertNull($response->headers->get('Location'), $uri);
        }
    }

    #[Test]
    public function a_code_works_once_and_only_with_its_verifier()
    {
        $code = $this->allow();
        $this->exchange($code, ['code_verifier' => Str::random(64)])->assertStatus(400);
        $this->exchange($code, ['redirect_uri' => 'http://localhost:9/callback'])->assertStatus(400);
        $this->exchange($code)->assertOk();
        $this->exchange($code)->assertStatus(400);

        $page = $this->actingAs($this->user, 'web')->get($this->authorizeUrl(['code_challenge' => null, 'code_challenge_method' => null]));
        $this->assertStringNotContainsString('Allow', $page->getContent());
    }

    #[Test]
    public function refreshing_replaces_both_tokens_and_keeps_the_connection()
    {
        $first = $this->exchange($this->allow())->json();
        $since = McpConnection::sole()->created_at;

        $second = $this->refresh($first['refresh_token'])->assertOk()->json();
        $this->mcp($second['access_token'])->assertOk();
        $this->refresh($first['refresh_token'])->assertStatus(400);

        $this->assertEquals($since, McpConnection::sole()->created_at);
        $this->assertSame([1, 1], [DB::table('oauth_access_tokens')->count(), DB::table('oauth_refresh_tokens')->count()], 'Used tokens do not pile up.');
    }

    #[Test]
    public function connected_apps_are_listed_and_disconnecting_ends_their_access()
    {
        $tokens = $this->exchange($this->allow())->json();
        $other = User::create(['name' => 'Other', 'email' => 'other@example.com', 'password' => 'x']);

        $list = $this->actingAs($this->user, 'web')->getJson('/json/connected-apps')->assertOk()->json();
        $this->assertSame([url('/mcp'), 'Claude Code', null], [$list['url'], $list['apps'][0]['name'], $list['apps'][0]['last_used_at']]);

        $id = $list['apps'][0]['id'];
        $this->actingAs($other, 'web')->getJson('/json/connected-apps')->assertJsonCount(0, 'apps');
        $this->deleteJson("/json/connected-apps/$id")->assertOk();
        $this->mcp($tokens['access_token'])->assertOk();

        $this->actingAs($this->user, 'web')->deleteJson("/json/connected-apps/$id")->assertOk();
        $this->getJson('/json/connected-apps')->assertJsonCount(0, 'apps');
        $this->mcp($tokens['access_token'])->assertUnauthorized();
        $this->refresh($tokens['refresh_token'])->assertStatus(400);

        // Connecting again works.
        $this->mcp($this->exchange($this->allow())->assertOk()->json('access_token'))->assertOk();
    }

    #[Test]
    public function an_app_whose_sign_in_ran_out_is_no_longer_listed()
    {
        $this->exchange($this->allow())->assertOk();
        $this->travel(31)->days();

        $this->actingAs($this->user, 'web')->getJson('/json/connected-apps')->assertJsonCount(0, 'apps');
    }

    #[Test]
    public function connecting_again_starts_a_new_date_only_after_the_sign_in_ran_out()
    {
        $this->mcp($this->exchange($this->allow())->json('access_token'))->assertOk();
        $first = McpConnection::sole();

        $this->travel(2)->days();
        $this->exchange($this->allow())->assertOk();
        $this->assertTrue($first->is(McpConnection::sole()));

        $this->travel(31)->days();
        $this->exchange($this->allow())->assertOk();
        $this->assertSame([now()->toDateString(), null], [McpConnection::sole()->created_at->toDateString(), McpConnection::sole()->last_used_at]);
    }

    #[Test]
    public function an_app_that_names_no_scope_can_use_the_tools()
    {
        $this->mcp($this->exchange($this->allow(['scope' => null]))->assertOk()->json('access_token'))->assertOk();
    }

    #[Test]
    public function the_page_login_does_not_open_mcp_and_a_token_does_not_open_the_pages()
    {
        $token = $this->exchange($this->allow())->json('access_token');

        $this->actingAs($this->user, 'web');
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->getJson('/json/book-types', ['Authorization' => "Bearer $token"])->assertUnauthorized();
        $this->getJson('/api/user', ['Authorization' => "Bearer $token"])->assertNotFound();
    }
}
