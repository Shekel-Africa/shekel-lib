<?php

namespace Shekel\ShekelLib\Testing;

use Illuminate\Support\Facades\Log;

/**
 * Staging-only automated testing mode (S20-4677): state for the current request or job.
 *
 * A request is "testing" when it carries X-Shekel-Testing with the raw token whose SHA-256 digest is
 * configured. It is honoured only when all of these hold, checked on every call:
 *  - config('shekel.testing_mode.enabled') === true (a boolean; the string "true" is off);
 *  - config('app.env') === 'staging' (an allow-list, not "anything but production");
 *  - config('shekel.testing_mode.token_sha256') is a non-empty string, and hash_equals() it with
 *    sha256(token).
 * Production therefore ignores the header whatever its config says.
 */
final class TestingMode
{
    public const HEADER = 'X-Shekel-Testing';
    public const COOKIE = 'shekel_testing';
    public const CONFIG_KEY = 'shekel.testing_mode';
    public const BCC_DOMAIN = 'shekel.africa';

    // Longer values are refused without hashing.
    private const MAX_TOKEN_LENGTH = 512;

    private static ?string $token = null;

    /**
     * Whether the switch is on for this process (config and environment only).
     */
    public static function enabled(): bool
    {
        return config(self::CONFIG_KEY.'.enabled') === true
            && config('app.env') === 'staging'
            && self::digest() !== null;
    }

    /**
     * Activate for the given raw token. A wrong, missing or empty token deactivates.
     */
    public static function activate(?string $token): bool
    {
        self::$token = self::matches($token) ? $token : null;

        return self::$token !== null;
    }

    public static function active(): bool
    {
        return self::$token !== null && self::matches(self::$token);
    }

    /**
     * The raw token while active, for forwarding to other services; null otherwise.
     */
    public static function token(): ?string
    {
        return self::active() ? self::$token : null;
    }

    public static function reset(): void
    {
        self::$token = null;
    }

    /**
     * BCC addresses from config only (never from the request). Entries that are not a valid address
     * at exactly @shekel.africa are dropped with a warning.
     *
     * @return string[]
     */
    public static function bccAddresses(): array
    {
        $configured = config(self::CONFIG_KEY.'.bcc', []);
        if (is_string($configured)) {
            $configured = explode(',', $configured);
        }
        $configured = array_map(fn ($a) => is_string($a) ? trim($a) : '', (array) $configured);
        $configured = array_values(array_filter($configured, fn ($a) => $a !== ''));

        $valid = array_values(array_filter($configured, [self::class, 'isAllowedBcc']));
        if (($dropped = count($configured) - count($valid)) > 0) {
            Log::warning('Testing mode: BCC addresses outside @'.self::BCC_DOMAIN.' or invalid were dropped', ['dropped' => $dropped]);
        }

        return $valid;
    }

    private static function isAllowedBcc(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }
        $domain = substr($address, strrpos($address, '@') + 1);

        return strtolower($domain) === self::BCC_DOMAIN;
    }

    private static function matches(?string $token): bool
    {
        if ($token === null || $token === '' || strlen($token) > self::MAX_TOKEN_LENGTH || !self::enabled()) {
            return false;
        }

        return hash_equals(self::digest(), hash('sha256', $token));
    }

    private static function digest(): ?string
    {
        $digest = config(self::CONFIG_KEY.'.token_sha256');
        if (!is_string($digest) || ($digest = strtolower(trim($digest))) === '') {
            return null;
        }

        return $digest;
    }
}
