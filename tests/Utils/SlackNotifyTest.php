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
    public function test_production_posts_to_the_real_channel(string $env): void
    {
        config(['app.env' => $env]);

        SlackNotify::sendMessage(['service' => 'X', 'message' => 'boom']);

        $this->assertSentToChannel('#error-alerts');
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
    public function test_non_production_posts_to_the_dev_channel(?string $env): void
    {
        config(['app.env' => $env]);

        SlackNotify::sendMessage(['service' => 'X', 'message' => 'boom']);

        $this->assertSentToChannel('#dev-error-alerts');
    }

    public static function nonProductionEnvironments(): array
    {
        return [
            'dev' => ['dev'],
            'staging' => ['staging'],
            'unset' => [null],
            'unexpected value' => ['qa'],
            'case mismatch' => ['Production'],
        ];
    }

    /**
     * @dataProvider silentEnvironments
     */
    public function test_testing_and_local_post_nothing(string $env): void
    {
        config(['app.env' => $env]);

        $result = SlackNotify::sendMessage(['service' => 'X', 'message' => 'boom']);

        $this->assertNull($result);
        Http::assertNothingSent();
    }

    public static function silentEnvironments(): array
    {
        return [
            'testing' => ['testing'],
            'local' => ['local'],
        ];
    }

    public function test_a_custom_channel_gets_the_dev_prefix_outside_production(): void
    {
        config(['app.env' => 'staging']);

        SlackNotify::sendMessage(['a' => 'b'], 'success', '#shipping-payments');

        $this->assertSentToChannel('#dev-shipping-payments');
    }

    public function test_a_channel_already_prefixed_is_not_prefixed_twice(): void
    {
        config(['app.env' => 'dev']);

        SlackNotify::sendMessage(['a' => 'b'], 'success', '#dev-shipping-payments');

        $this->assertSentToChannel('#dev-shipping-payments');
    }

    public function test_a_custom_channel_is_untouched_in_production(): void
    {
        config(['app.env' => 'production']);

        SlackNotify::sendMessage(['a' => 'b'], 'success', '#shipping-payments');

        $this->assertSentToChannel('#shipping-payments');
    }

    private function assertSentToChannel(string $channel): void
    {
        Http::assertSent(function (Request $request) use ($channel) {
            return $request->url() === self::HOOK && $request['channel'] === $channel;
        });
        Http::assertSentCount(1);
    }
}
