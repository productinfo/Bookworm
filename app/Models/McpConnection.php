<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Client;
use Laravel\Passport\Events\AccessTokenCreated;
use Laravel\Passport\Passport;

/** An AI app a user has let in. Its tokens come and go, and this keeps since when and when it was last used. */
class McpConnection extends Model
{
    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected $casts = ['last_used_at' => 'datetime'];

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    /** Runs each time an app gets a new token, on connecting and about once an hour while in use. */
    public static function record(AccessTokenCreated $event): void
    {
        $connection = ['user_id' => $event->userId, 'client_id' => $event->clientId];

        // Allowed again after its sign-in ran out, an app counts as newly connected. A renewal is left alone,
        // since it has just used up the sign-in that active() looks for.
        if (request('grant_type') === 'authorization_code') {
            self::where($connection)->whereNotIn('id', self::active()->select('id'))->delete();
        }

        self::firstOrCreate($connection);

        self::deleteSpentTokens();
    }

    /** Passport keeps used tokens until its purge command runs, which a web request cannot call. */
    private static function deleteSpentTokens(): void
    {
        $spent = fn ($query) => $query->where('revoked', true)->orWhere('expires_at', '<', now());

        Passport::refreshToken()->newQuery()->where($spent)->delete();
        Passport::authCode()->newQuery()->where($spent)->delete();
        // An expired access token stays while its refresh token can still replace it.
        Passport::token()->newQuery()->where($spent)
            ->whereNotIn('id', Passport::refreshToken()->newQuery()->select('access_token_id'))
            ->delete();
    }

    /** Only the apps that can still get in. One left unused until its sign-in expired has to connect again. */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereExists(fn ($tokens) => $tokens->selectRaw('1')
            ->from('oauth_access_tokens')
            ->join('oauth_refresh_tokens', 'oauth_refresh_tokens.access_token_id', 'oauth_access_tokens.id')
            ->whereColumn('oauth_access_tokens.user_id', 'mcp_connections.user_id')
            ->whereColumn('oauth_access_tokens.client_id', 'mcp_connections.client_id')
            ->where('oauth_refresh_tokens.revoked', false)
            ->where('oauth_refresh_tokens.expires_at', '>', now()));
    }

    /** Deletes everything the app could get in with, so its next request is refused. */
    public function disconnect(): void
    {
        DB::transaction(function() {
            $tokens = Passport::token()->newQuery()->where('user_id', $this->user_id)->where('client_id', $this->client_id);

            Passport::refreshToken()->newQuery()->whereIn('access_token_id', (clone $tokens)->select('id'))->delete();
            $tokens->delete();
            Passport::authCode()->newQuery()->where('user_id', $this->user_id)->where('client_id', $this->client_id)->delete();
            $this->delete();
        });
    }
}
