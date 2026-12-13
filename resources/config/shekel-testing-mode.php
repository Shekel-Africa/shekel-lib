<?php

/*
 * Staging automated testing mode (S20-4677). Merged under config('shekel.testing_mode').
 *
 * Off by default and everywhere except app.env === 'staging'. Only services that set these are affected
 * (authentication-api and messaging on staging). Add a 'testing_mode' array to config/shekel.php to
 * override any key.
 */

return [
    // Must be boolean true (env "true" becomes true); any other value is off.
    'enabled' => env('TESTING_MODE_ENABLED', false),

    // Hex SHA-256 of the raw token. Empty means off. The raw token is never stored here.
    'token_sha256' => (string) env('TESTING_MODE_TOKEN_SHA256', ''),

    // Comma separated. Only valid @shekel.africa addresses are used; others are dropped with a warning.
    'bcc' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('TESTING_MODE_BCC', ''))
    ), fn ($address) => $address !== '')),
];
