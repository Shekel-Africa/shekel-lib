<?php

namespace Shekel\ShekelLib\Utils;

use Illuminate\Support\Str;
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
        $id = $tokenUser['user_id'] ?? null;

        return is_string($id) && Str::isUuid($id) ? $id : null;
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
        $message = ($th->getPrevious() ?? $th)->getMessage();

        // Postgres: `null value in column "x" [of relation "y"] violates not-null constraint`.
        // SQLite: `NOT NULL constraint failed: table.x`.
        if (preg_match('/null value in column "([A-Za-z0-9_]{1,63})"/', $message, $m) !== 1
            && preg_match('/NOT NULL constraint failed: [A-Za-z0-9_]{1,63}\.([A-Za-z0-9_]{1,63})/', $message, $m) !== 1) {
            return null;
        }

        return in_array($m[1], self::KNOWN_COLUMNS, true) ? $m[1] : 'unknown';
    }
}
