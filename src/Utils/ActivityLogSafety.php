<?php

namespace Shekel\ShekelLib\Utils;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use PDOException;
use Throwable;

/**
 * Helpers for ActivityLogMiddleware (v1 and v3): keep activity_logs inserts valid, and keep
 * failure logs free of request data.
 */
final class ActivityLogSafety
{
    /** Columns that may be named in a failure log. Anything else is reported as "unknown". */
    private const KNOWN_COLUMNS = [
        'id', 'log', 'description', 'url', 'headers', 'ip', 'initiator_id', 'actor_id', 'status',
        'properties', 'response_data', 'user_agent', 'client_id', 'app_client_id', 'device',
        'ip_geo_location', 'created_at', 'updated_at',
    ];

    /**
     * The user id from a token lookup, or null when the token did not verify or its subject is
     * not a user uuid (client-credentials and service tokens). The uuid columns reject anything else.
     */
    public static function userId(?array $tokenUser): ?string
    {
        return self::uuid($tokenUser['user_id'] ?? null);
    }

    /**
     * The value when it is a uuid string, otherwise null. For ids taken from request input, such
     * as the client id in the x-auth header, which go into uuid columns.
     */
    public static function uuid(mixed $value): ?string
    {
        return is_string($value) && Str::isUuid($value) ? $value : null;
    }

    /**
     * Run the activity log insert. HasClient copies the tenant client id from the session into
     * client_id (a uuid column in the services), and that id can come straight from the
     * x-client-id header. A non-uuid one is left out of the session for the insert, then put back.
     */
    public static function withValidTenant(callable $write): void
    {
        $tenant = TenantClient::getClientId();
        if ($tenant === null || self::uuid($tenant) !== null) {
            $write();

            return;
        }

        Session::forget(TenantClient::clientKey);
        try {
            $write();
        } finally {
            TenantClient::setClientId($tenant);
        }
    }

    /**
     * Log context for a failed insert. The exception message embeds the full insert (request
     * body, IPs), so only the class, the SQLSTATE, the path and, for a not-null violation, the
     * column name are kept. The column must be a known activity_logs column.
     */
    public static function failureContext(Throwable $th, string $path): array
    {
        $context = [
            'exception' => get_class($th),
            'code' => $th->getCode(),
            'path' => $path,
        ];

        $column = self::notNullColumn($th);
        if ($column !== null) {
            $context['column'] = $column;
        }

        return $context;
    }

    private static function notNullColumn(Throwable $th): ?string
    {
        $pdo = $th->getPrevious();
        if (!$th instanceof QueryException || !$pdo instanceof PDOException) {
            return null;
        }

        // Anchored to the start of the driver's own diagnostic, so text from a quoted value
        // later in the message cannot be read as the column.
        // Postgres: `SQLSTATE[23502]: Not null violation: 7 ERROR:  null value in column "x" ...`.
        // SQLite:   `SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: t.x`.
        $patterns = [
            '23502' => '/^SQLSTATE\[23502\]: Not null violation: \d+ ERROR:\s+null value in column "([A-Za-z0-9_]{1,63})"/',
            '23000' => '/^SQLSTATE\[23000\]: Integrity constraint violation: \d+ NOT NULL constraint failed: [A-Za-z0-9_]{1,63}\.([A-Za-z0-9_]{1,63})/',
        ];
        $pattern = $patterns[(string) $pdo->getCode()] ?? null;
        if ($pattern === null || preg_match($pattern, $pdo->getMessage(), $m) !== 1) {
            return null;
        }

        return in_array($m[1], self::KNOWN_COLUMNS, true) ? $m[1] : 'unknown';
    }
}
