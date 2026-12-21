<?php

namespace Shekel\ShekelLib\Tests\Middleware;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Orchestra\Testbench\TestCase;
use Shekel\ShekelLib\Middleware\ShekelAuthMiddleware;
use Shekel\ShekelLib\Middleware\v3\ShekelAuthMiddleware as V3ShekelAuthMiddleware;
use Shekel\ShekelLib\Services\AuthService as LegacyAuthService;
use Shekel\ShekelLib\Services\v3\AuthService;

/**
 * S20-5050: authentication-api's 403 `email_unverified` is an expected refusal. sAuth must not post a
 * Slack alert for it and must hand the upstream status, code and message on; any other refusal still
 * alerts and still answers as before.
 */
class EmailUnverifiedRefusalTest extends TestCase
{
    private const AUTH_URL = 'https://auth-api.test';
    private const SLACK_URL = 'https://hooks.slack.test/services/x';
    private const MESSAGE = 'Please verify your email address to continue.';

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('shekel.auth', self::AUTH_URL);
        $app['config']->set('shekel.auth-secret', 'test-s2s-secret');
        $app['config']->set('shekel.slack_webhook', self::SLACK_URL);
        // SlackNotify is a no-op in testing/local; run as production so a post would really happen.
        $app['config']->set('app.env', 'production');
        $app['config']->set('cache.default', 'array');
    }

    private function fakeAuth(int $status, array $body): void
    {
        Http::fake([
            self::AUTH_URL.'/*' => Http::response($body, $status),
            self::SLACK_URL => Http::response('ok', 200),
        ]);
    }

    private function slackPosts(): int
    {
        return Http::recorded(fn ($request) => $request->url() === self::SLACK_URL)->count();
    }

    private function callMiddleware(string $middleware, string $authService)
    {
        $request = Request::create('/anything', 'GET');
        $request->headers->set('Authorization', 'Bearer test-token');
        return (new $middleware(new $authService()))->handle($request, fn () => response('next'));
    }

    public static function middlewares(): array
    {
        return [
            'v1' => [ShekelAuthMiddleware::class, LegacyAuthService::class],
            'v3' => [V3ShekelAuthMiddleware::class, AuthService::class],
        ];
    }

    /** @dataProvider middlewares */
    public function test_email_unverified_does_not_alert_and_keeps_code_and_message(string $mw, string $svc): void
    {
        Cache::flush();
        $logged = [];
        Log::listen(function ($event) use (&$logged) {
            $logged[] = [$event->level, $event->message.json_encode($event->context)];
        });
        $this->fakeAuth(403, ['code' => 'email_unverified', 'message' => self::MESSAGE, 'data' => []]);

        $response = $this->callMiddleware($mw, $svc);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(['code' => 'email_unverified', 'message' => self::MESSAGE], json_decode($response->getContent(), true));
        $this->assertSame(0, $this->slackPosts());
        $ours = array_values(array_filter($logged, fn ($l) => str_contains($l[1], 'email_unverified')));
        $this->assertCount(1, $ours);
        $this->assertSame('info', $ours[0][0]);
        $this->assertStringNotContainsString('test-token', $ours[0][1]);
    }

    /** @dataProvider middlewares */
    public function test_matching_the_message_alone_is_the_fallback(string $mw, string $svc): void
    {
        Cache::flush();
        $this->fakeAuth(403, ['message' => self::MESSAGE]);

        $response = $this->callMiddleware($mw, $svc);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(['message' => self::MESSAGE], json_decode($response->getContent(), true));
        $this->assertSame(0, $this->slackPosts());
    }

    /** @dataProvider middlewares */
    public function test_another_403_still_alerts(string $mw, string $svc): void
    {
        Cache::flush();
        $this->fakeAuth(403, ['code' => 'account_suspended', 'message' => 'Account suspended']);

        $response = $this->callMiddleware($mw, $svc);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(['message' => 'Account suspended'], json_decode($response->getContent(), true));
        $this->assertSame(1, $this->slackPosts());
    }

    /** @dataProvider middlewares */
    public function test_a_401_still_does_not_alert_and_is_unchanged(string $mw, string $svc): void
    {
        Cache::flush();
        $this->fakeAuth(401, ['message' => 'Unauthenticated.']);

        $response = $this->callMiddleware($mw, $svc);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame(['message' => 'Unauthenticated.'], json_decode($response->getContent(), true));
        $this->assertSame(0, $this->slackPosts());
    }

    /** @dataProvider middlewares */
    public function test_a_500_still_alerts(string $mw, string $svc): void
    {
        Cache::flush();
        $this->fakeAuth(500, ['message' => 'boom']);

        $response = $this->callMiddleware($mw, $svc);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(1, $this->slackPosts());
    }
}
