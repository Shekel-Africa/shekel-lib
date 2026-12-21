<?php

namespace Shekel\ShekelLib\Utils;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * authentication-api refuses an unverified dealer/customer with 403 `email_unverified` on every
 * authenticated route once its email-verification gate is on (S20-5050). That is an expected
 * answer, not a fault: it must not post a Slack alert per request, and the `code` must reach the
 * client.
 */
class EmailUnverifiedRefusal
{
    public const CODE = 'email_unverified';
    public const MESSAGE = 'Please verify your email address to continue.';

    public static function matches(Response $response): bool
    {
        if ($response->status() !== 403) {
            return false;
        }
        // The message is only a fallback for a body that lacks the code.
        return $response->json('code') === self::CODE
            || $response->json('message') === self::MESSAGE;
    }

    /**
     * The upstream `code`, or null when it sent none.
     */
    public static function codeOf(Response $response): ?string
    {
        $code = $response->json('code');
        return is_string($code) ? $code : null;
    }

    public static function log(string $service): void
    {
        // No email, token or user id: only that a refusal happened.
        Log::info('Upstream refused request: email_unverified', ['service' => $service]);
    }
}
