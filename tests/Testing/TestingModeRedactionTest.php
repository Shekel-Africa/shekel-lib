<?php

namespace Shekel\ShekelLib\Tests\Testing;

use Shekel\ShekelLib\ServiceAuth\Client\RedactsAuthorization;
use Shekel\ShekelLib\Testing\TestingMode;
use Shekel\ShekelLib\Testing\TestingModeRedaction;

class TestingModeRedactionTest extends TestingModeTestCase
{
    public function test_request_data_loses_the_header_and_cookie(): void
    {
        $request = [
            'url' => 'https://staging.example.test/x',
            'headers' => [
                'x-shekel-testing' => [self::TOKEN],
                'X-Shekel-Testing' => self::TOKEN,
                'cookie' => ['session=abc; shekel_testing='.self::TOKEN.'; other=1'],
                'accept' => ['application/json'],
            ],
            'cookies' => ['shekel_testing' => self::TOKEN, 'session' => 'abc'],
        ];

        $scrubbed = TestingModeRedaction::request($request);

        $this->assertStringNotContainsString(self::TOKEN, json_encode($scrubbed));
        $this->assertSame(['application/json'], $scrubbed['headers']['accept']);
        $this->assertSame('abc', $scrubbed['cookies']['session']);
        $this->assertStringContainsString('session=abc', $scrubbed['headers']['cookie'][0]);
    }

    public function test_the_sentry_event_processor_scrubs_the_request(): void
    {
        $event = new class() {
            public array $request = ['headers' => ['X-Shekel-Testing' => ['fake-testing-token-for-unit-tests-only']]];

            public function getRequest(): array
            {
                return $this->request;
            }

            public function setRequest(array $request): void
            {
                $this->request = $request;
            }
        };

        $result = TestingModeRedaction::sentryEventProcessor($event);

        $this->assertSame($event, $result);
        $this->assertStringNotContainsString(self::TOKEN, json_encode($event->request));
    }

    public function test_log_redaction_covers_the_header_and_cookie(): void
    {
        $out = RedactsAuthorization::value([
            TestingMode::HEADER => self::TOKEN,
            TestingMode::COOKIE => self::TOKEN,
        ]);

        $this->assertStringNotContainsString(self::TOKEN, json_encode($out));
    }
}
