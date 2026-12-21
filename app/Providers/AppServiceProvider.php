<?php

namespace App\Providers;

use App\Mcp\Auth\ClientMetadata;
use App\Models\McpConnection;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Events\AccessTokenCreated;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        // Passport registers its routes before this provider boots.
        Passport::$deviceCodeGrantEnabled = false;
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        // An app in regular use stays signed in, and one left unused for a month has to connect again.
        Passport::tokensExpireIn(now()->addHour());
        Passport::refreshTokensExpireIn(now()->addDays(30));
        Passport::resolveClientsUsing(ClientMetadata::resolve(...));
        Passport::authorizationView('auth.connect-app');

        // Someone signed out goes to the login and back after it. An AI app needs the 401, which tells it where to sign in.
        AuthenticationException::redirectUsing(fn ($request) => $request->is('mcp') ? null : route('login'));

        Event::listen(AccessTokenCreated::class, McpConnection::record(...));
    }
}
