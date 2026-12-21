<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use phpseclib4\Crypt\RSA;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    private static ?RSA\PrivateKey $passportKey = null;

    protected function setUp(): void
    {
        parent::setUp();

        // Passport signs tokens with its own keys, which a fresh checkout does not have.
        self::$passportKey ??= RSA::createKey(2048);
        config([
            'passport.private_key' => (string) self::$passportKey,
            'passport.public_key' => (string) self::$passportKey->getPublicKey(),
        ]);
    }
}
