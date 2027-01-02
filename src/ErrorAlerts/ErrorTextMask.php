<?php

namespace Shekel\ShekelLib\ErrorAlerts;

use RuntimeException;
use Shekel\ShekelLib\ServiceAuth\Client\RedactsAuthorization;

/**
 * Removes personal data and credentials from an error message before it goes to Slack. It works on
 * patterns, so a name written into free text without quotes or a field name is not recognised.
 */
class ErrorTextMask
{
    private const INPUT_LIMIT = 4000;

    public const UNMASKABLE = '[message removed]';

    public static function mask(string $text): string
    {
        try {
            $text = mb_scrub(substr($text, 0, self::INPUT_LIMIT), 'UTF-8');

            // Stack traces, payload dumps and response bodies: drop everything from there on.
            $text = self::replace('/(?:Stack trace:|\[stacktrace\]|(?:^|\R)\s*#0 ).*$/s', '', $text);
            $text = self::replace('/(?:\{\s*["\'\\\\]|\[\s*[\[{"\']|\barray\s*\(|<(?:!DOCTYPE|html|\?xml)|(?:(?<=response:)|(?<=status code \d{3}:))\s*\R).*$/is', ' [data removed]', $text);

            if (preg_match('/SQLSTATE|\(SQL: |\(Connection: /', $text)) {
                $text = self::sql($text);
            }

            $text = RedactsAuthorization::string($text);
            // URL credentials and query strings.
            $text = self::replace('#\b([a-z][a-z0-9+.\-]*://)[^\s/@]*@#i', '$1[redacted]@', $text);
            $text = self::replace('/\?[^\s\'"`)]*=[^\s\'"`)]*/', '?[query]', $text);
            $text = self::namedValues($text);
            $text = self::replace('/\b(?:sk|pk|rk|whsec|xox[abprs]|FLWSECK|FLWPUBK|ghp|gho|SG)[\-_.][A-Za-z0-9_\-.]{8,}|\b(?:AKIA|ASIA)[A-Z0-9]{16}\b/', '[token]', $text);
            $text = self::replace('/(?<![\p{L}\p{N}._%+\-])[\p{L}\p{N}._%+\-]+(?:\'[\p{L}\p{N}._%+\-]+)*(?:@|%40)[\p{L}\p{N}.\-]+\.\p{L}{2,}/u', '[email]', $text);
            $text = self::replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', '[uuid]', $text);
            // Other long ids and keys: letters mixed with several digits.
            $text = preg_replace_callback(
                '/[A-Za-z0-9_\-+=]{16,}/',
                fn (array $m) => preg_match('/[A-Za-z]/', $m[0]) && preg_match_all('/\d/', $m[0]) >= 3 ? '[token]' : $m[0],
                $text
            ) ?? self::fail();
            // Phone numbers (and anything shaped like one), then other long digit runs. An SQLSTATE code stays.
            $text = self::replace('/(?<!\d)\+?\(?\d(?:[ .\-()]{0,2}\d){7,}(?!\d)/', '[number]', $text);
            $text = self::replace('/(?<!SQLSTATE\[)(?<!\d)\d{5,}/', '[number]', $text);
            // Quoted values with a space, an @ or a digit; quoted identifiers stay.
            $text = self::replace('/(?<![\p{L}\p{N}])(["\'])(?=(?:(?!\1)[^\n])*[\s@\d])(?:(?!\1)[^\n]){1,200}\1(?![\p{L}\p{N}])/u', '$1?$1', $text);

            return trim(self::replace('/\s+/', ' ', $text));
        } catch (RuntimeException $e) {
            return self::UNMASKABLE;
        }
    }

    /** The masked text with every word that holds a digit replaced: ids, numbers and dates. */
    public static function normalise(string $masked): string
    {
        $text = str_replace(['[number]', '[uuid]', '[token]'], '#', $masked);
        $text = preg_replace('/[^\s\'"\/=:,;()\[\]#]*\d[^\s\'"\/=:,;()\[\]#]*/', '#', $text) ?? $text;

        // A date or time, or a list of ids, is one value however it is written.
        return preg_replace('/#(?:[ :\/.,\-]*#)+/', '#', $text) ?? $text;
    }

    /** Values written after a field name, such as clientSecret=..., userPin: ... or full_name=... */
    private static function namedValues(string $text): string
    {
        // Ends the field name: an optional quote, then "=", "=>" or ":" (not "::").
        $is = '["\']?\s*(?:=>|=|:(?!:))\s*';
        $secret = '(?<![A-Za-z0-9_\-])[A-Za-z0-9_\-]*(?:api[_\-]?key|secret|passw(?:or)?d|pwd|token|signature)(?:[_\-]\w+|Key|Value)?';
        // Short codes, only as a word of their own or a camelCase part (userPin, not shipping).
        $code = '(?:(?<![A-Za-z])(?:otp|pin|bvn|nin|dob)|(?-i:(?<=[a-z])(?:Otp|OTP|Pin|PIN|Bvn|BVN|Nin|NIN|Dob|DOB)))(?:[_\-]\w+|Code|Number)?';
        $name = '(?<![A-Za-z0-9_\-])[A-Za-z0-9_\-]*(?:(?:first|last|middle|full|account|customer|user|owner|beneficiary|sender|recipient|dealer|business)[_ \-]?name|surname|address)(?:[_\-]\w+)?';

        // A cookie header holds several pairs: the rest of the line.
        $text = self::replace('/(cookies?'.$is.')[^\n]+/i', '$1[redacted]', $text);
        // Quoted values first, so that an unquoted value beside one cannot swallow half of it.
        $text = self::replace('/((?:'.$secret.'|'.$code.'|'.$name.')'.$is.')(?:"[^"]*"|\'[^\']*\')/i', '$1[redacted]', $text);
        // Names and addresses next, as they hold spaces, commas and colons: up to the next "field=",
        // else the end of the line.
        $text = self::replace('/('.$name.$is.')\S+(?:(?![,;&\s]+[A-Za-z_][\w\-]*=)[^\n|])*+/i', '$1[redacted]', $text);

        // Credentials and codes: up to the next space, whatever delimiters they hold.
        return self::replace('/((?:'.$secret.'|'.$code.')'.$is.')\S+/i', '$1[redacted]', $text);
    }

    /**
     * Database errors repeat the statement with its bindings and quote row values: drop the
     * statement and DETAIL, and everything between the first and last quote.
     */
    private static function sql(string $text): string
    {
        $text = self::replace('/(?:\((?:SQL|Connection): |\bDETAIL:).*$/s', '', $text);
        $text = self::replace('/["\'].*["\']/s', "\0", $text);
        $text = self::replace('/["\'].*$/s', "\0", $text);

        return str_replace("\0", "'?'", $text);
    }

    private static function replace(string $pattern, string $replacement, string $text): string
    {
        return preg_replace($pattern, $replacement, $text) ?? self::fail();
    }

    /** A pattern that fails must never let the raw text through. */
    private static function fail(): string
    {
        throw new RuntimeException('Masking failed');
    }
}
