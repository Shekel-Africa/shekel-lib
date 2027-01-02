<?php

namespace Shekel\ShekelLib\Tests\Config;

use Illuminate\Support\ServiceProvider;
use Orchestra\Testbench\TestCase;
use Shekel\ShekelLib\ErrorAlerts\ErrorAlertsServiceProvider;
use Shekel\ShekelLib\ShekelServiceProvider;

/**
 * Services force-publish the laravel-assets tag on `composer update`, so config under that tag
 * overwrote each service's own config.
 */
class ConfigPublishingTest extends TestCase
{
    private const FILES = ['shekel', 'tenant', 'amplitude', 'n8nworkflow'];

    protected function getPackageProviders($app)
    {
        return [ShekelServiceProvider::class];
    }

    private function published(string $tag): array
    {
        return array_values(ServiceProvider::pathsToPublish(ShekelServiceProvider::class, $tag));
    }

    public function test_the_tag_services_force_publish_leaves_their_config_alone(): void
    {
        foreach (self::FILES as $file) {
            $this->assertNotContains(config_path("{$file}.php"), $this->published('laravel-assets'), $file);
        }
    }

    public function test_config_can_still_be_published_on_request(): void
    {
        foreach (self::FILES as $file) {
            $this->assertContains(config_path("{$file}.php"), $this->published('shekel-config'), $file);
        }
    }

    public function test_a_service_without_a_published_config_gets_the_library_defaults(): void
    {
        foreach (self::FILES as $file) {
            $defaults = require __DIR__."/../../resources/config/{$file}.php";

            // Other library providers add their own keys under shekel.
            $this->assertSame([], array_diff(array_keys($defaults), array_keys((array) config($file))), $file);
        }
    }

    public function test_a_service_gets_the_error_alerts_without_doing_anything(): void
    {
        $this->assertTrue($this->app->providerIsLoaded(ErrorAlertsServiceProvider::class));
        $this->assertTrue(config('shekel.error_alerts.enabled'));
    }

    public function test_the_store_secret_is_the_storefront_service_secret(): void
    {
        putenv('STORE_SERVICE_SECRET=store-value');
        putenv('LOAN_SERVICE_SECRET=loan-value');

        $config = require __DIR__.'/../../resources/config/shekel.php';

        putenv('STORE_SERVICE_SECRET');
        putenv('LOAN_SERVICE_SECRET');

        $this->assertSame('store-value', $config['store-secret']);
    }
}
