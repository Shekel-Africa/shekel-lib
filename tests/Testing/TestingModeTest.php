<?php

namespace Shekel\ShekelLib\Tests\Testing;

use Illuminate\Support\Facades\Log;
use Shekel\ShekelLib\Testing\TestingMode;

class TestingModeTest extends TestingModeTestCase
{
    /** @dataProvider allowedEnvironments */
    public function test_the_right_token_in_an_allowed_environment_activates(string $env): void
    {
        config()->set('app.env', $env);

        $this->assertTrue(TestingMode::enabled());
        $this->assertTrue(TestingMode::activate(self::TOKEN));
        $this->assertTrue(TestingMode::active());
        $this->assertSame(self::TOKEN, TestingMode::token());
    }

    public function test_a_wrong_token_does_not_activate(): void
    {
        $this->assertFalse(TestingMode::activate('wrong-token'));
        $this->assertFalse(TestingMode::active());
        $this->assertNull(TestingMode::token());
    }

    public function test_a_wrong_token_clears_an_earlier_activation(): void
    {
        TestingMode::activate(self::TOKEN);

        $this->assertFalse(TestingMode::activate('wrong-token'));
        $this->assertFalse(TestingMode::active());
    }

    public function test_a_missing_or_empty_token_does_not_activate(): void
    {
        $this->assertFalse(TestingMode::activate(null));
        $this->assertFalse(TestingMode::activate(''));
    }

    /** @dataProvider emptyDigests */
    public function test_an_empty_digest_means_off($digest): void
    {
        config()->set('shekel.testing_mode.token_sha256', $digest);

        $this->assertFalse(TestingMode::enabled());
        // sha256('') must not match an empty digest either.
        $this->assertFalse(TestingMode::activate(''));
        $this->assertFalse(TestingMode::activate(self::TOKEN));
    }

    public static function emptyDigests(): array
    {
        return [[null], [''], ['   '], [false], [['x']]];
    }

    /** @dataProvider notTrue */
    public function test_enabled_must_be_boolean_true($enabled): void
    {
        config()->set('shekel.testing_mode.enabled', $enabled);

        $this->assertFalse(TestingMode::enabled());
        $this->assertFalse(TestingMode::activate(self::TOKEN));
    }

    public static function notTrue(): array
    {
        return [['true'], [1], ['1'], ['on'], [false], [null]];
    }

    /** @dataProvider refusedEnvironments */
    public function test_refused_environments_are_off_even_with_a_valid_token_and_digest($env): void
    {
        config()->set('app.env', $env);

        $this->assertFalse(TestingMode::enabled());
        $this->assertFalse(TestingMode::activate(self::TOKEN));
        $this->assertFalse(TestingMode::active());
        $this->assertNull(TestingMode::token());
    }

    public static function refusedEnvironments(): array
    {
        return [
            'production' => ['production'],
            'prod' => ['prod'],
            'local' => ['local'],
            'testing' => ['testing'],
            'unlisted' => ['qa'],
            'empty' => [''],
            'null' => [null],
            'boolean' => [true],
            'uppercase staging' => ['Staging'],
            'uppercase dev' => ['Dev'],
            'padded staging' => ['staging '],
            'padded dev' => ['dev '],
        ];
    }

    public function test_active_rechecks_the_config(): void
    {
        TestingMode::activate(self::TOKEN);
        config()->set('app.env', 'production');

        $this->assertFalse(TestingMode::active());
        $this->assertNull(TestingMode::token());
    }

    public function test_reset_clears_the_state(): void
    {
        TestingMode::activate(self::TOKEN);
        TestingMode::reset();

        $this->assertFalse(TestingMode::active());
        $this->assertNull(TestingMode::token());
    }

    public function test_bcc_keeps_only_valid_shekel_africa_addresses(): void
    {
        Log::spy();
        config()->set('shekel.testing_mode.bcc', [
            'qa+staging-testing@shekel.africa',
            'Dev@SHEKEL.AFRICA',
            'someone@example.test',
            'qa@shekel.africa.example.test',
            'qa@evilshekel.africa',
            'qa@sub.shekel.africa',
            'not-an-address',
            '',
            "qa@shekel.africa\r\nBcc: x@example.test",
        ]);

        $this->assertSame(['qa+staging-testing@shekel.africa', 'Dev@SHEKEL.AFRICA'], TestingMode::bccAddresses());
        Log::shouldHaveReceived('warning')->once()->withArgs(function ($message, $context = []) {
            return str_contains($message, 'BCC') && ($context['dropped'] ?? null) === 6;
        });
    }

    public function test_bcc_accepts_a_comma_separated_string(): void
    {
        config()->set('shekel.testing_mode.bcc', ' qa@shekel.africa , dev@shekel.africa ');

        $this->assertSame(['qa@shekel.africa', 'dev@shekel.africa'], TestingMode::bccAddresses());
    }
}
