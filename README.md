# SHEKEL LIB
> A Laravel Package to connect Services

## Installation

[PHP](https://php.net) 8.0+ and [Composer](https://getcomposer.org) are required. Supports Laravel 9 through 13.

Add this to your composer.json

```
"repositories": {
    "dev-package": {
        "type": "vcs",
        "url": "git@github.com:Shekel-Africa/shekel-lib.git"
    }
},
```
Then require a tagged release (versions are the repository's git tags), for example:
```json
"require": {
    "shekel/shekel-lib": "^1.96.145"
}
```
Avoid `dev-master`: it follows the moving `master` branch, so installs are not reproducible.

## Access-token verification (required configuration)

`PassportToken::getUserFromToken`, `ShekelAuth::verifyToken` / `verifyAnyScope` (and the scope middlewares built on
them), `AuthService::verifyToken`, `CustomRateLimiter` and the activity-log middlewares verify the access token's
signature locally before reading any claim (user id, scopes, expiry). Verification uses the OP JWKS:

```
SERVICE_AUTH_JWKS_URL=https://<authentication-api host>/oauth/jwks
```

(`config('shekel.service_auth.jwks_url')`, the same setting the service-token middleware below uses.)

- RS256 only; `none`, `HS*` and any other algorithm are refused.
- A token with a `kid` is checked against that key. A token without one (Passport's default) is checked against
  each published RSA key (at most 4), and the JWKS is refreshed at most once a minute when none matches, so a
  rotated key is picked up.
- `exp` is required; `exp`, `nbf` and `iat` are checked with the `leeway` setting (60s).
- If the token cannot be verified, it is treated as invalid: `getUserFromToken` throws
  `ShekelInvalidArgumentException` (401), `PassportToken::findUserFromToken` returns null.
- If the JWKS cannot be fetched, the last successfully fetched keys stay in use (up to 24 hours, as for service
  tokens); with no cached keys, every token is treated as invalid.
- If `SERVICE_AUTH_JWKS_URL` is not set, the first verification throws
  `ServiceAuth\ServiceAuthConfigurationException`; the scope middlewares answer 500
  `Authentication is not configured`. Set the variable before upgrading.

The JWKS is cached in the cache store (`SERVICE_AUTH_CACHE_STORE`, default store if unset).

## Service-to-service auth (OAuth service tokens)

`Shekel\ShekelLib\ServiceAuth` verifies and obtains OAuth `client_credentials` service tokens issued by
authentication-api, and gives consumers of signature-api the hint, snapshot and guard helpers (e-signature
spec §10.1, §10.2). Tokens are verified locally against the OP's JWKS.

Configuration is under `config('shekel.service_auth')` (defaults: `resources/config/shekel-service-auth.php`,
merged automatically). Set it through the environment, or publish it with
`php artisan vendor:publish --tag=shekel-service-auth` (a published `config/shekel-service-auth.php` overrides the
defaults). Key names: `SERVICE_AUTH_NAMESPACE`, `SERVICE_AUTH_SERVICE_NAME`, `SERVICE_AUTH_ISSUER`,
`SERVICE_AUTH_JWKS_URL`, `SERVICE_AUTH_CALLERS` (`client-id=service-name,...`), `SERVICE_AUTH_TOKEN_ENDPOINT`,
`SERVICE_AUTH_CLIENT_ID`, `SERVICE_AUTH_CLIENT_SECRET`, `SIGNATURE_API_URL`, `SIGNATURE_API_JWKS_URL`,
`SERVICE_AUTH_CACHE_STORE` (must support locks).

Receiving a service call (the first parameter is the required scope, the rest are the accepted callers;
or set the route default `service_callers`):

```php
Route::post('/v3/internal/signatures/hint', fn (Request $r, HintReceiver $h) => $h->receive($r))
    ->middleware('service.oauth:loan-api:signature.hint,signature-api');
```

401 = no, invalid or unverifiable token (or missing `iss`/`kid`/`tenant_id`); 403 = scope, caller, `*`, unknown
tenant or `client_id` different from the token's `tenant_id`. On success the tenant is selected (bind your own
`ServiceAuth\Tenant\TenantResolver` to change how) and the request attributes `service_caller`,
`service_client_id`, `service_tenant_id` and `service_scopes` are set.

Calling another service: `app(ServiceTokenProvider::class)->withRetryOn401(['signature-api:trigger.fire'],
$tenantId, fn (string $token) => Http::withToken($token)->post(...))`. Scrub logs with
`ServiceAuth\Client\RedactsAuthorization` (a Monolog processor and a Sentry `before_send`).

Consumers of eligibility bind `ServiceAuth\Snapshot\EligibilityProjectionStore` and use `Consumer\HintReceiver`,
`Consumer\SnapshotFetcher` and `Consumer\EligibilityGuard::check($clientId, $subjectId, $action, 'new_credit'|'servicing')`.
Listen to `Events\EligibilitySnapshotConflict` and `Events\EligibilitySnapshotRejected` for alerts.

## Staging testing mode (S20-4677)

Lets the automated end-to-end harness on **staging** mark its requests so emails are BCC'd to internal mailboxes
and services can switch to test-only behaviour (messaging writes SMS to a file). It is off by default and can
only be enabled when `app.env` is exactly `staging` or `dev` (`TestingMode::ENVIRONMENTS`). Staging hosts use
`APP_ENV=dev`.

| Env | Config | Meaning |
|---|---|---|
| `TESTING_MODE_ENABLED` | `shekel.testing_mode.enabled` | Must be boolean `true` (the string `"true"` in config is off). |
| `TESTING_MODE_TOKEN_SHA256` | `shekel.testing_mode.token_sha256` | SHA-256 of the raw token as exactly 64 lowercase hex characters. An empty value keeps the mode off. A malformed non-empty value also logs a warning at boot when the flag is on in an allowed environment. |
| `TESTING_MODE_BCC` | `shekel.testing_mode.bcc` | Comma-separated BCC list. Only valid `@shekel.africa` addresses are used; others are dropped with a warning. |

A request is testing when it carries `X-Shekel-Testing: <raw token>` (32 to 512 characters) and
`hash_equals(digest, sha256(token))`.
When the mode is enabled, the lib:

- prepends `Testing\DetectTestingMode` as the outermost global middleware (resets at the start of each request,
  in `finally` around the rest of the pipeline, and in `terminate` as a fallback);
- resets the mode at every async queue job boundary (`JobProcessing`, `JobProcessed`, `JobFailed`,
  `JobExceptionOccurred`; sync jobs excepted), so worker state never carries from one job to the next;
- adds `X-Shekel-Testing` to every v3/v4 service-client call while `Testing\TestingMode::active()`, and strips it
  otherwise (decided per send, so the singleton clients never carry a stale header). It is only sent to the
  service's own origin (scheme, host and port of its base URL): a redirect to any other origin loses it;
- BCCs every outgoing email (`MessageSending`) while active;
- logs a warning at boot.

Always, enabled or not: the header and the `shekel_testing` cookie are scrubbed from Sentry request data (a global
event processor, only if `sentry/sentry` is installed), from Telescope entries (header hidden, cookie scrubbed by a
filter; only if Telescope is installed) and by `ServiceAuth\Client\RedactsAuthorization`.

The order of a Sentry global event processor relative to Sentry's own `RequestIntegration` is not guaranteed, so a
service with testing mode enabled should also set Sentry's `before_send` (config/sentry.php) to the lib's scrubber,
which removes the header, the cookie, `Authorization` and other credentials:

```php
'before_send' => 'Shekel\ShekelLib\ServiceAuth\Client\RedactsAuthorization::sentryBeforeSend',
```

It is a string, so `config:cache` works. If the service already has a `before_send`, call this from it.

Queued jobs do not see the request, so a job dispatched from a testing request opts in:

```php
use Shekel\ShekelLib\Testing\CapturesTestingMode;
use Shekel\ShekelLib\Testing\RestoreTestingMode;

class SendStepUpCodeJob implements ShouldQueue
{
    use CapturesTestingMode, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(/* ... */)
    {
        $this->captureTestingMode(); // stores the token encrypted (Crypt::encryptString), or null
    }

    public function middleware(): array
    {
        return [new RestoreTestingMode()]; // activates before handle(), resets in finally
    }
}
```

In code, `TestingMode::active()` tells whether the current request or job is testing. Jobs without the trait,
and queued mailables, run with testing mode off.

## Errors to Slack outside production (S20-5275)

Where `app.env` is not `production`, `prod`, `testing` or `local`, every record logged at `error`, `critical`,
`alert` or `emergency` is also posted to `#dev-error-alerts`. Laravel logs the exceptions it reports, so
unhandled exceptions are included. Nothing is needed in the service beyond `SLACK_WEBHOOK`, and the webhook
must be allowed to post to that channel.

| Env | Config (`shekel.error_alerts.`) | Default | Meaning |
|---|---|---|---|
| `SLACK_ERROR_ALERTS_ENABLED` | `enabled` | `true` | `false`, `0`, `off` or `no` switches it off. |
| | `window` | `3600` | Seconds between two posts of the same error. |
| | `per_minute` | `10` | Most posts one service makes in a minute. |

A post names the service (`SERVICE_NAME`, else `APP_NAME`), environment, level, exception class, `file:line`
and up to 300 characters of the message. It never carries a stack trace, request data or the log context.

- **Masking:** e-mail addresses, phone numbers, long digit runs, UUIDs, tokens and long keys, values after
  names such as `password=` or `first_name:`, URL credentials and query strings, quoted values with a space,
  digit or `@`, JSON or array dumps, and the statement, bindings and quoted values of SQL errors. A name written
  into plain text (`Loan declined for Jane Doe`) cannot be recognised: do not log one.
- **Repeats:** errors with the same class, line and text count as one, whatever ids, numbers and dates they
  hold. The next post after the window says how many were held back.
- **Safety:** Slack gets 2 seconds (1 to connect). After a failed post the service leaves Slack alone for a
  minute. No failure here reaches the request or job, and anything logged while posting is not posted.
- **State:** kept in `storage/framework/shekel-error-alerts.json` (or the temp directory if that is not
  writable), not in the cache, so a Redis outage or a tenant store changes nothing. It is per host.
- A failure that `ShekelBaseService` already posted is not posted again when its exception is logged. Logging
  only its message text still posts it.

## Tests

The suite (PHPUnit + Orchestra Testbench) needs no network or database; keys are generated with openssl.

```bash
composer install         # PHP 8.0 - 8.3
composer install:php84   # PHP 8.4
composer test            # or vendor/bin/phpunit
```

`composer.lock` resolves for the lowest supported stack (PHP 8.0, Laravel 9). On PHP 8.4 a plain `composer install`
refuses it: `nette/schema` 1.2 (via Laravel 9's `league/commonmark`) declares `php 7.1 - 8.3`, and no release
supports both 8.0 and 8.4. `install:php84` runs `composer install --ignore-platform-req=php+`, which ignores only
upper PHP bounds; the suite passes on 8.4. To run it on PHP 8.0 with Docker:

```bash
docker run --rm -v "$PWD":/app -w /app php:8.0-cli vendor/bin/phpunit
```
