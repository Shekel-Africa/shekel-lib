<?php

namespace Shekel\ShekelLib\Tests\Testing;

use Orchestra\Testbench\TestCase as Orchestra;
use Shekel\ShekelLib\Testing\TestingMode;
use Shekel\ShekelLib\Testing\TestingModeServiceProvider;

/**
 * Staging, enabled, digest of TOKEN set. Each test can override with config()->set before acting.
 */
abstract class TestingModeTestCase extends Orchestra
{
    // Obviously fake: never a real token.
    public const TOKEN = 'fake-testing-token-for-unit-tests-only';
    public const BCC = ['qa+staging-testing@shekel.africa', 'dev+staging-testing@shekel.africa'];

    public static function allowedEnvironments(): array
    {
        return ['staging' => ['staging'], 'dev' => ['dev']];
    }

    protected function setUp(): void
    {
        parent::setUp();
        TestingMode::reset();
    }

    protected function tearDown(): void
    {
        TestingMode::reset();
        parent::tearDown();
    }

    protected function getPackageProviders($app)
    {
        return [TestingModeServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('app.env', 'staging');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('mail.default', 'array');
        $app['config']->set('mail.mailers.array', ['transport' => 'array']);
        $app['config']->set('shekel.testing_mode', [
            'enabled' => true,
            'token_sha256' => hash('sha256', self::TOKEN),
            'bcc' => self::BCC,
        ]);
    }
}
