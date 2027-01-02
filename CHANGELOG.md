# Changelog

## 1.98.12

* Outside production, testing and local, every record a service logs at `error` or above, including the
  exceptions Laravel reports, is posted to `#dev-error-alerts` with a short masked text (S20-5275). The same
  error is posted at most once an hour, and a service posts at most 10 a minute. On by default; set
  `SLACK_ERROR_ALERTS_ENABLED=false` to switch it off. It needs `SLACK_WEBHOOK`. Production is unchanged.
* A failed upstream call that `ShekelBaseService` already posted is not posted again when its exception is
  logged or reported.
* `SlackNotify::sendMessage` takes an optional `$timeout` in seconds.

## 1.98.11

* `Utils\VehicleBodyType::shippingClass()` returns the class a stored body type is shipped as (`sedan`,
  `suv` or `other`), so car-api and storefront-api price a vehicle the same way. Crossovers and CUVs
  are SUVs. `variations()` is unchanged.

## 1.98.10

* `composer update` no longer overwrites a service's `config/shekel.php`, `tenant.php`, `amplitude.php` or
  `n8nworkflow.php`: they moved from the `laravel-assets` publish tag, which services force-publish, to
  `shekel-config`. The library merges its defaults under each service's own keys, so a new library key needs
  no publish.
* The `store-secret` default reads `STORE_SERVICE_SECRET`, not `LOAN_SERVICE_SECRET` (S20-4065).

## 1.98.9

* `Utils\VehicleBrand::canonical()` returns the approved spelling of a vehicle brand for a known
  spelling or alias (`MERCEDES BENZ`, `Benz` → `Mercedes-Benz`), ignoring capitals, spaces and
  hyphens. Unknown brands come back as given. Nothing in the library calls it.
* `Utils\VehicleBodyType::variations()` returns the names a body type goes by (`saloon` and `sedan`,
  `jeep` and `suv`), for searching. The alias list is the one storefront-api already uses.

## 1.98.8

* `InternationalLoanEnum::isInternationalLoan` now lowercases the given loan type before matching,
  so values like `Import`, `IMPORT` or `Shipping` are recognised as international loans. The enum
  values are still the canonical lowercase strings; only the comparison is case-insensitive.

## 1.98.7

* A rate-limited call (429 "Too Many Attempts.") from an upstream service no longer posts a Slack
  alert, in both `ShekelBaseService` (v1) and `v3\ShekelBaseService`. The call is retried up to
  3 attempts in total, 0.5s apart (a 429 is refused before the receiver runs it, so this is safe
  for any method); if it is still refused the service answers 429 as before and logs a
  `Upstream rate limit hit` warning instead of alerting. Every other failure is not retried and
  still alerts. Previously one hot caller posted one alert per rejected request (seen on
  `car-service /api/v3/cars/{id}`, which car-api limits to 160/min per caller IP). This hides the
  noise, not the cause: find the caller and batch or cache its car lookups.

## 1.98.6

* sAuth (`ShekelAuthMiddleware`, v1 and v3) no longer posts a Slack alert for authentication-api's
  403 `email_unverified` refusal (S20-5050). It is an expected answer once the email-verification
  gate is on, not a fault. It is matched by body `code` (the message is the fallback) and logged at
  info level with the service name only. The refusal keeps its status, `code` and `message` in the
  JSON response; `ShekelInvalidArgumentException` gains an optional `errorCode` (and
  `getErrorCode()`), v1 throws the new `ShekelHttpException` with it, and `NotFoundHandler`
  includes `code` when it is set. Every other non-2xx answer (and 401s) behaves exactly as before.

## 1.98.5

* `SlackNotify::sendMessage` no longer posts non-production alerts to the real channel. Previously
  it skipped only `testing` and `local`, so `dev` (staging hosts) and `staging` posted to
  `#error-alerts`, including through `ShekelBaseService::handleRequest`. Now `prod` and
  `production` post to the channel given (default `#error-alerts`); `testing` and `local` still
  send nothing; every other `app.env` posts to the same channel with a `dev-` prefix
  (`#dev-error-alerts`), unless it already carries it. The Slack webhook must be allowed to post
  to the `dev-` channel (an app webhook bound to one channel ignores the override).

## 1.98.4

* `DownloadReport::download` (CSV, XLS and PDF) no longer fails with `Undefined array key 0`
  when the collection is empty (S20-5078). An empty export is now an empty CSV/XLS file (no
  header row), or a PDF with an empty table, instead of a 500. Any non-empty collection is
  exported exactly as before: the header still comes from row 0's keys, and a collection with
  no row 0 now takes it from its first row instead of failing.

## 1.98.3

* v3 `ActivityLogMiddleware` stores the `x-auth` client id in `app_client_id` only when it is
  a uuid, otherwise null (S20-5072). The header is request input and the column is a uuid, so
  a non-uuid id failed the insert with SQLSTATE 22P02 (seen on staging after 1.98.2). v1 never
  stored it: `client_id` is not fillable on the v1 model.
* `ActivityLogMiddleware` (v1 and v3): a tenant client id that is not a uuid (it comes from the
  raw `x-client-id` header) is left out of `client_id` for the activity log insert, instead of
  failing it with 22P02. The session value is restored afterwards. `HasClient` is unchanged for
  every other model.

## 1.98.2

* `ActivityLogMiddleware` (v1 and v3) no longer loses the `activity_logs` row when the bearer
  token has no usable user (S20-5072). New migration makes `activity_logs.initiator_id`
  nullable: when the token does not verify (e.g. expired) or has no string subject,
  `findUserFromToken` returns null and the insert failed with SQLSTATE 23502. `initiator_id`
  and `actor_id` are now stored only when they are a uuid, otherwise null: empty or non-uuid
  subjects (client-credentials, service tokens) failed with 22P02. A failed insert now also
  logs the not-null column, read only from the driver's own diagnostic and limited to known
  `activity_logs` columns; still never the SQL or bindings. The pgsql migration sets a 10s
  `lock_timeout`. Services pick it up with `composer update shekel/shekel-lib`; deploys run
  `php artisan migrate`.

## 1.98.1

* Honour staging testing mode when `app.env` is `dev`, the value used by staging hosts, or `staging` (S20-4677).

## 1.98.0

* Staging automated testing mode (S20-4677), off by default and honoured only when
  `app.env === 'staging'`, `shekel.testing_mode.enabled === true` and
  `TESTING_MODE_TOKEN_SHA256` is set. New `Testing\TestingMode`, `Testing\DetectTestingMode`
  (global middleware, pushed only when enabled), `Testing\CapturesTestingMode` +
  `Testing\RestoreTestingMode` for queued jobs, a `MessageSending` BCC listener
  (`TESTING_MODE_BCC`, `@shekel.africa` only). The v3/v4 service clients add or strip
  `X-Shekel-Testing` per send. The header and the `shekel_testing` cookie are redacted
  from Sentry, Telescope and `RedactsAuthorization` (use
  `RedactsAuthorization::sentryBeforeSend` as Sentry `before_send`). The header is only sent
  to the service's own origin, never across a redirect to another one. Tokens must be 32 to
  512 characters; the digest must be 64 lowercase hex characters (otherwise off, with a boot
  warning). Token parameters are `#[\SensitiveParameter]`. Detection is the outermost global
  middleware and resets in `finally`; async job boundaries reset the mode. See README.

## 1.97.11

* `CarService::valuate(array $spec)` and `CarService::pollValuation(string $reference)`
  (S20-4979): proxy car-api's new `POST /v3/admin/valuation/by-spec` and
  `GET /v3/admin/valuation/by-spec/{reference}`. `valuate` submits a spec
  (`brand`, `model`, `year` + optional `trim`, `mileage_km`, `condition`,
  `fuel_type`, `gear_type`, `colour`, `region`) and returns either a cached
  completed valuation or `{reference, status}` for the caller to poll.
  `pollValuation` reads the estimator result for a reference. Both go through
  the admin S2S auth stack (`s2sAuth:car.valuation.write`/`.read`).

## 1.97.10

* `StoreService::publishToSourcing(array $data)` (S20-4879): posts a car + listing
  bundle to storefront-api's `POST /v4/sourcing/publish`. Mirrors `publishToMarketPlace`:
  one call upserts the shadow car (features, assessments, uploads) and creates-or-updates
  a Live dealer-owned sourcing listing keyed on `(car_id, creator)`, so repeat publishes
  are idempotent. Accepts `auction`, `starting_price`, `selling_price`, `currency`,
  `listing_type`, `allowed_clients` on top of the bundle fields.

## 1.97.9

* `StoreService::syncHotDealPreferences` (S20-4972): `brands` is now an array of
  objects `{name, models?, year_from?, year_to?}` instead of a flat string array.
  `models` is an optional array of model name strings; `year_from` and `year_to`
  are optional integers bounding the preferred manufacture-year range.

## 1.97.8

* `LoanService::getShippingOrder(string $orderId)` (S20-4879): fetches a single
  shipping order from loan-api's `GET /shipping/orders/{id}` (user-scoped endpoint,
  requires `shipping.order.read` or `loan.read` scope).

## 1.97.7

* `LoanService::markShippingOrderPaid(string $orderId)` (S20-4879): posts to loan-api's
  `POST /admin/shipping/orders/{id}/mark-paid`, which marks the order as paid and refreshes
  its cost from the linked car's `additional_cost`.

## 1.97.6

* `VendorService::documentReminders(array $shipments)` (S20-4922): posts `{shipments: [...]}` to
  vendor-api's `POST /v3/vendor/shippings/document-reminders`, authenticated by the service secret
  like `loanStatuses()`. Each shipment is `shipping_id`, `origin` (US, CA or KR, from its port of
  loading), `point` (`four_weeks`, `two_weeks`, `one_week` or `one_day` before arrival) and
  `estimated_arrival` (Y-m-d). loan-api's shipping notification command calls it once a day per
  tenant; vendor-api reminds the shipping partner of the documents still missing.

## 1.97.5

* **Behaviour change (S20-4896): restricted (third-party) OAuth clients.** A user access token issued
  to a restricted client is refused with 403 "This client may not use this endpoint." on every route
  that declares no scope. That covers routes guarded only by `sAuth` / `v3.sAuth`, or by `s2sAuth` /
  `v4.s2sAuth` / `s2sAuth.any` without a scope argument. On a route where a scope middleware is given
  a scope (on the route or on an enclosing group), that middleware decides as before.
  * Restricted means the token's verified `aud` (OAuth client id) is in
    `SHEKEL_RESTRICTED_OAUTH_CLIENTS` (comma separated), or the token carries
    `client_kind=third_party`.
  * Tokens of every other client (shekel-fe, admin-fe, mobile), requests without a token, service
    secrets (`s2s.required`, `s2s_or_role.required`) and OAuth service tokens are unchanged.
  * **On by default.** It acts only on listed or claimed clients, so a service with an empty
    `SHEKEL_RESTRICTED_OAUTH_CLIENTS` sees no change until authentication-api issues the claim.
    Turn it off with `SHEKEL_RESTRICTED_CLIENT_GUARD=false`.
  * Config is merged under `shekel.restricted_clients` (`resources/config/shekel-restricted-clients.php`).
    `scope_middleware` lists extra classes that enforce a scope when given parameters.
  * Each refusal logs `restricted_client.refused` with the client id, method and path.
  * Added `Utils\RestrictedClientGuard` and feature tests (`tests/Middleware/RestrictedClientGuardTest.php`).
* Before bumping a service, check that no route a third-party client must reach relies on `sAuth`
  alone. Give such a route a scope.

## 1.97.4

* `LoanService::lookupLoans()` takes an optional `$includeUploads` (default `false`, S20-4847). When
  `true`, it also sends `include_uploads: true`, so loan-api's vendor loan lookup returns each
  vehicle's photos and video under `vehicle.uploads`. Without it the request is unchanged (`ids` only)

## 1.97.3

* `AuthService::createRequiredAction(string $userId, string $action, array $options = [])` — calls
  `POST /v3/user/required-actions` on the authentication API. Set an admin token via
  `setToken($adminToken)` before calling. Optional fields (`subject_type`, `subject_id`,
  `company_id`, `metadata`, `expires_at`) go in `$options`.
* Bootstrapped shekel-lib unit tests (`tests/Services/AuthServiceTest.php`) using
  `orchestra/testbench` and `Http::fake()`.

## 1.97.2

* **Behaviour change (S20-4646), every route that uses `s2s_or_role.required` without roles:**
  ShekelServiceRoleProtectionMiddleware now refuses the request with 401 "Unauthenticated." unless
  it carries the calling service's secret (`s2s` equal to the non-empty configured secret for
  `s2sName`). Before, a missing, wrong or empty secret fell through and the request was let in. A
  signed-in user no longer gets in on a bare route either; give the route roles
  (`s2s_or_role.required:admin`) if users must reach it. Routes with roles are unchanged.
* Before bumping a service, check every caller of its bare routes sends `s2s`/`s2sName` with the
  target's `*_SERVICE_SECRET` (shekel-lib's service clients do). Known bare routes on 2026-11-16:
  * messaging `routes/v3/api.php`: `/send/*`, `/chats/close-ch-thread`, `/comment/{type}/{id}/first`.
    shekel-admin-fe and shekel-fe call `/send/reply-withdrawal-request/{id}` from the browser
    without a secret: that call starts failing with 401
  * transaction-api `routes/v3/api.php`, `routes/v4/api.php`: `POST wallet/create`
  * authentication-api `routes/v3/api.php`: two `auth:api,admin-api` groups (`/user/permissions`,
    worksheets, users, admins, companies, locations, …) that front-ends call with a user token
    only: they all start failing with 401. Do not bump authentication-api until those groups
    drop the bare middleware or get roles
* Added feature tests for the middleware (missing, wrong, empty and unknown secrets; roles unchanged)

## 1.97.1

* Access tokens are now verified locally before their claims are trusted:
  `PassportToken::getUserFromToken`, `ShekelAuth::verifyToken` / `verifyAnyScope`,
  `AuthService::verifyToken`, `CustomRateLimiter` and the activity-log middlewares check the RS256
  signature against the OP JWKS, then `exp`/`nbf` (60s leeway), before reading the user id or scopes
  * Tokens without a `kid` are checked against each published key (at most 4); the JWKS is
    refreshed at most once a minute when none matches
  * An unverifiable token is treated as unauthenticated (401). Claims cached by earlier versions
    are no longer read
  * Added `PassportToken::findUserFromToken` (null instead of an exception) and
    `ServiceAuth\Token\AccessTokenVerifier`
* **Required configuration:** `SERVICE_AUTH_JWKS_URL` (`shekel.service_auth.jwks_url`), the OP's
  `/oauth/jwks`. Without it, verification throws `ServiceAuthConfigurationException` and the scope
  middlewares answer 500

## 1.97.0

* Added ServiceAuth (e-signature spec §10.1, §10.2): locally verified OAuth service-token auth:
  * OAuthServiceTokenAuthentication middleware, alias service.oauth:
    `service.oauth:<required scope>,<accepted service>...`. RS256 only, kid, iss, exp/nbf (60s),
    client_kind=service, namespace + endpoint scope, no `*`, caller policy, known tenant,
    client_id = tenant_id. Selects the tenant and sets service_* request attributes
  * JwksKeySet: fixed URL, cached, single-flight refresh at most once a minute, unknown kids
    negatively cached for 5 minutes, 2s timeout, bounded
  * ServiceTokenProvider (client_credentials per scope set and tenant, cached until exp - 60s,
    one refresh on 401) and RedactsAuthorization for logs and Sentry
  * EligibilitySnapshotVerifier (ES256 eligibility+jwt), ProjectionApplier with the revision
    rules and the EligibilityProjectionStore interface
  * HintReceiver, SnapshotFetcher and EligibilityGuard (the §10.2 outage matrix)
* Config under shekel.service_auth (resources/config/shekel-service-auth.php)
* Requires firebase/php-jwt ^6.10|^7.0
* Added a PHPUnit + Testbench test suite (`composer test`)

## 1.96.159

* Added `StoreService::syncHotDealPreferences` — syncs hot deal preferences via `/admin/auction/hot-deals/preferences/sync`

## 1.96.158

* `InternationalLoanEnum::isInternationalLoan` now accepts a nullable string (defaults to `null`)

## 1.96.157

* Added `InternationalLoanEnum` with constants for international loan classification:
  * `IMPORT`
  * `PROFIT_SHARE_IMPORT`
  * `SHIPPING`

## 1.96.156

* Added `InternationalLoanEnum` with constants for international loan classification

## 1.96.155

* Added methods to VendorService for vendor-api's service routes (s2s/ dropped):
  * loanStatuses: /vendor/loan-statuses
  * assignedLoanIds: /vendor/assigned-loan-ids

## 1.96.154

* Added ShekelServiceSecretMiddleware: lets a request through only with the calling service's
  secret (s2s and s2sName), otherwise 401 "Service authentication failed.". Register it as
  s2s.required in place of a service's own copy
* LoanService::lookupLoans calls loan-api's /vendor/loans/lookup (s2s/ dropped)

## 1.96.153

* AuthService calls authentication-api's vendor lookups on their new paths (s2s/ dropped):
  * getVendorUser: /vendor/users/{id}
  * lookupFieldAgents: /vendor/field-agents/lookup

## 1.96.152

* ShekelServiceRoleProtectionMiddleware (s2s_or_role.required):
  * A route with roles and no signed-in user now answers 401 (it failed with a TypeError, 500)
  * A route without roles is unchanged: it still lets the request through
* The secret is compared with hash_equals, and an unset secret never matches
* A secret that does not match is logged (s2sName and path, never the secret)

## 1.96.151

* Added new methods to AuthService class:
  * getVendorUser
  * lookupFieldAgents
* Added new methods to LoanService class:
  * lookupLoans
  * listShippingLines
  * inferShippingLine
  * startShipmentTracking

## 1.96.150

* Widened activity_logs.url, ip and user_agent from varchar(255) to text:
  * Long request URLs (e.g. pagination cursors) no longer fail the audit insert
* ActivityLogMiddleware (v1 and v3) now catches activity log write failures:
  * Logs a fixed message without the SQL, so request data stays out of logs

## 1.96.149

* Added new method to LoanService class:
  * createShippingOrder

## 1.96.147

* Added new method to MessagingService class:
  * sendVendorNotification

## 1.96.146

* Added new method to BaseRepository class:
  * transaction

## 1.96.145

* Added Laravel 10–13 support (existing Laravel 9 installs resolve exactly as before):
  * `illuminate/auth`, `illuminate/console`, `illuminate/database`, `illuminate/http` now `^9.0|^10.0|^11.0|^12.0|^13.0`
  * `barryvdh/laravel-dompdf` now `^2.0|^3.1`
* Made implicitly nullable parameters explicit (PHP 8.4 deprecations), no behaviour change:
  * `Middleware\Tenant\ClientAuthPassportConnection::handle()`
  * `Middleware\ShekelAuthMiddleware::handle()`
  * `Utils\CacheRegistry::versionKey()`, `tag()`, `register()`, `forget()`, `remember()`
* Added vendor-api client:
  * New `Services\v3\VendorService`, registered in `ShekelServiceProvider`
  * New `vendor` and `vendor-secret` config keys (`VENDOR_SERVICE`, `VENDOR_SERVICE_SECRET`)
  * New `vendors` case in `v3\ShekelFactory::getService()`
  * `shekel:generate-secret` now also generates `VENDOR_SERVICE_SECRET`
## 1.96.144

* Added new method to LoanService class:
  * markDisbursed

## 1.96.143

* Added new method to MessagingService class:
  * sendPurchaseOrderLink

## 1.96.65

* Added new method ::filesExist to UploadService:

## 1.96.2

* Fixed wrong endpoint used:
  * Updated endpoint in sendSellSuggestion method in MessageService

## 1.96.1

* Updated CarService class getCarsList method:
  * Request Headers can now be sent with the request

## 1.96.0

* Added new Methods to MessagingService class:
  * sendLoanRequestConfirmation
  * sendKycSubmissionReminder
  * sendFoundersWelcome
  * sendSellSuggestionNotification
  * sendRestructureSuggestionNotification
