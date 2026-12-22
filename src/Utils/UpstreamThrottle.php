<?php

namespace Shekel\ShekelLib\Utils;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * A service that rate-limits a caller answers 429 ("Too Many Attempts."). That is the receiver
 * protecting itself, not a fault to page on: a hot caller would post one Slack alert per rejected
 * call. The call is retried a couple of times, and if it is still refused the base service answers
 * 429 without an alert.
 */
class UpstreamThrottle
{
    public const STATUS = 429;
    /** Total attempts, including the first. */
    public const ATTEMPTS = 3;
    public const DELAY_MS = 500;

    /**
     * A 429 means the receiver refused the call before running it, so retrying is safe for any
     * method. Only 429 is retried; every other failure comes back as before (throw: false).
     */
    public static function retrying(PendingRequest $client): PendingRequest
    {
        return $client->retry(
            self::ATTEMPTS,
            self::DELAY_MS,
            fn ($exception) => $exception instanceof RequestException
                && $exception->response->status() === self::STATUS,
            false
        );
    }

    public static function matches(Response $response): bool
    {
        return $response->status() === self::STATUS;
    }

    public static function log(string $service, Response $response): void
    {
        Log::warning('Upstream rate limit hit', [
            'service' => $service,
            'url' => (string) $response->effectiveUri(),
        ]);
    }
}
