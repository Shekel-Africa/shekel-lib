<?php

namespace Shekel\ShekelLib\Testing;

/**
 * Removes the testing token (header X-Shekel-Testing, cookie shekel_testing) from request data sent to
 * error reporting. Registered as a Sentry global event processor when Sentry is installed.
 */
final class TestingModeRedaction
{
    public const REDACTED = '[redacted]';

    public static function request(array $request): array
    {
        if (isset($request['headers']) && is_array($request['headers'])) {
            foreach ($request['headers'] as $name => $value) {
                $lower = is_string($name) ? strtolower($name) : '';
                if ($lower === strtolower(TestingMode::HEADER)) {
                    $request['headers'][$name] = is_array($value) ? array_map(fn () => self::REDACTED, $value) : self::REDACTED;
                } elseif ($lower === 'cookie') {
                    $request['headers'][$name] = is_array($value)
                        ? array_map(fn ($v) => is_string($v) ? self::cookieHeader($v) : $v, $value)
                        : (is_string($value) ? self::cookieHeader($value) : $value);
                }
            }
        }
        if (isset($request['cookies']) && is_array($request['cookies'])) {
            foreach ($request['cookies'] as $name => $value) {
                if (is_string($name) && strtolower($name) === TestingMode::COOKIE) {
                    $request['cookies'][$name] = self::REDACTED;
                }
            }
        }

        return $request;
    }

    /**
     * Sentry event processor (duck-typed, so Sentry stays optional).
     */
    public static function sentryEventProcessor($event, $hint = null)
    {
        if (is_object($event) && method_exists($event, 'getRequest') && method_exists($event, 'setRequest')) {
            $request = $event->getRequest();
            if (is_array($request)) {
                $event->setRequest(self::request($request));
            }
        }

        return $event;
    }

    /**
     * Telescope filter: scrubs the header and cookie from a recorded entry in place, and keeps it.
     */
    public static function telescopeEntry($entry): bool
    {
        if (is_object($entry) && isset($entry->content) && is_array($entry->content)) {
            $entry->content = self::request($entry->content);
        }

        return true;
    }

    private static function cookieHeader(string $value): string
    {
        return preg_replace('/(^|;\s*)('.preg_quote(TestingMode::COOKIE, '/').')=[^;]*/i', '$1$2='.self::REDACTED, $value) ?? $value;
    }
}
