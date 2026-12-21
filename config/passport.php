<?php

// Passport's own defaults cover everything else.
return [

    'middleware' => [
        App\Http\Middleware\AlwaysAskToConnect::class,
        App\Http\Middleware\LocalhostRedirectUri::class,
    ],

];
