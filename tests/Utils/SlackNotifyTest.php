<?php

namespace Shekel\ShekelLib\Tests\Utils;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Shekel\ShekelLib\Tests\TestCase;
use Shekel\ShekelLib\Utils\SlackNotify;

class SlackNotifyTest extends TestCase
{
    private const HOOK = 'https://hooks.slack.test/services/T/B/X';

    protected function setUp(): void
    {
        parent::setUp();
        config(['shekel.slack_webhook' => self::HOOK]);
        Http::fake();
    }

    /**
     * @dataProvider productionEnvironments
     */
    public function test_it_posts_to_error_alerts_in_production(string $env): void
    {
        config(['app.env' => $env]);

        SlackNotify::sendMessage(['service' => 'X', 'message' => 'boom']);

        Http::assertSent(function (Request $request) {
            return $request->url() === self::HOOK
                && $request['channel'] === '#error-alerts';
        });
        Http::assertSentCount(1);
    }

    public static function productionEnvironments(): array
    {
        return [
            'production' => ['production'],
            'prod' => ['prod'],
        ];
    }

    /**
     * @dataProvider nonProductionEnvironments
     */
    public function test_it_does_not_post_outside_production(?string $env): void
    {
        config(['app.env' => $env]);

        $result = SlackNotify::sendMessage(['service' => 'X', 'message' => 'boom']);

        $this->assertNull($result);
        Http::assertNothingSent();
    }

    public static function nonProductionEnvironments(): array
    {
        return [
            'dev' => ['dev'],
            'staging' => ['staging'],
            'testing' => ['testing'],
            'local' => ['local'],
            'unset' => [null],
            'unexpected value' => ['qa'],
            'case mismatch' => ['Production'],
        ];
    }
}
