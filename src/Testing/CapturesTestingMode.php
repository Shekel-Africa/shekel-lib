<?php

namespace Shekel\ShekelLib\Testing;

use Illuminate\Support\Facades\Crypt;

/**
 * For queued jobs dispatched from a testing request. Call captureTestingMode() in the constructor and
 * return [new RestoreTestingMode()] from middleware(). The token travels encrypted with the app key
 * (Crypt::encryptString); the payload never holds it in plain text.
 */
trait CapturesTestingMode
{
    public ?string $testingModeToken = null;

    protected function captureTestingMode(): void
    {
        $token = TestingMode::token();
        $this->testingModeToken = $token === null ? null : self::encryptTestingModeToken($token);
    }

    private static function encryptTestingModeToken(#[\SensitiveParameter] string $token): string
    {
        return Crypt::encryptString($token);
    }
}
