<?php

namespace Shekel\ShekelLib\Tests\Services;

use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase;
use Shekel\ShekelLib\Exceptions\ShekelInvalidArgumentException;
use Shekel\ShekelLib\Utils\UpstreamThrottle;
use Shekel\ShekelLib\Services\v3\CarService;

/**
 * car-api rate-limits a hot caller with 429 "Too Many Attempts.". That is not a fault to alert on:
 * the call is retried, and if it is still refused it answers 429 without a Slack post. Any other
 * failure still alerts.
 */
class ThrottledResponseTest extends TestCase
{
    private const CAR_URL = 'https://car-api.test';
    private const SLACK_URL = 'https://hooks.slack.test/services/x';

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('shekel.car', self::CAR_URL);
        $app['config']->set('shekel.car-secret', 'test-s2s-secret');
        $app['config']->set('shekel.slack_webhook', self::SLACK_URL);
        // SlackNotify is a no-op in testing/local; run as production so a post would really happen.
        $app['config']->set('app.env', 'production');
    }

    private function slackPosts(): int
    {
        return Http::recorded(fn ($request) => $request->url() === self::SLACK_URL)->count();
    }

    private function carCalls(): int
    {
        return Http::recorded(fn ($request) => str_starts_with($request->url(), self::CAR_URL))->count();
    }

    public function test_a_429_that_clears_on_retry_succeeds_without_alert(): void
    {
        Http::fake([
            self::CAR_URL.'/*' => Http::sequence()
                ->push(['message' => 'Too Many Attempts.'], 429)
                ->push(['data' => ['id' => 'c1']], 200),
            self::SLACK_URL => Http::response('ok', 200),
        ]);

        $response = (new CarService())->getItem('c1');

        $this->assertTrue($response->successful());
        $this->assertSame(2, $this->carCalls());
        $this->assertSame(0, $this->slackPosts());
    }

    public function test_a_persistent_429_answers_429_without_alert(): void
    {
        Http::fake([
            self::CAR_URL.'/*' => Http::response(['message' => 'Too Many Attempts.'], 429),
            self::SLACK_URL => Http::response('ok', 200),
        ]);

        try {
            (new CarService())->getItem('c1');
            $this->fail('expected a 429');
        } catch (ShekelInvalidArgumentException $e) {
            $this->assertSame(429, $e->getCode());
        }

        $this->assertSame(UpstreamThrottle::ATTEMPTS, $this->carCalls());
        $this->assertSame(0, $this->slackPosts());
    }

    public function test_other_failures_are_not_retried_and_still_alert(): void
    {
        Http::fake([
            self::CAR_URL.'/*' => Http::response(['message' => 'boom'], 500),
            self::SLACK_URL => Http::response('ok', 200),
        ]);

        try {
            (new CarService())->getItem('c1');
            $this->fail('expected a 500');
        } catch (ShekelInvalidArgumentException $e) {
            $this->assertSame(500, $e->getCode());
        }

        $this->assertSame(1, $this->carCalls());
        $this->assertSame(1, $this->slackPosts());
    }
}
