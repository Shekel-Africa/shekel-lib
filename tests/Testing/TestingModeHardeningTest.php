<?php

namespace Shekel\ShekelLib\Tests\Testing;

require_once __DIR__.'/../Fakes/Telescope.php';

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Shekel\ShekelLib\ServiceAuth\Client\RedactsAuthorization;
use Shekel\ShekelLib\Services\v3\CarService;
use Shekel\ShekelLib\Testing\CapturesTestingMode;
use Shekel\ShekelLib\Testing\TestingMode;
use Shekel\ShekelLib\Testing\TestingModeServiceProvider;

class TestingModeHardeningTest extends TestingModeTestCase
{
    private const CAR_API = 'https://car-api.example.test/api';

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('shekel.car', self::CAR_API);
        $app['config']->set('shekel.car-secret', 'car-test-secret-value');
    }

    // 1. #[\SensitiveParameter] on every parameter that takes the raw token.

    /** @dataProvider tokenParameters */
    public function test_token_parameters_are_sensitive(string $class, string $method, string $parameter): void
    {
        $found = null;
        foreach ((new \ReflectionMethod($class, $method))->getParameters() as $p) {
            if ($p->getName() === $parameter) {
                $found = $p;
            }
        }
        $this->assertNotNull($found, "$class::$method has no \$$parameter");
        $this->assertCount(1, $found->getAttributes('SensitiveParameter'), "$class::$method(\$$parameter)");
    }

    public static function tokenParameters(): array
    {
        return [
            [TestingMode::class, 'activate', 'token'],
            [TestingMode::class, 'matches', 'token'],
            [CapturesTestingModeProbe::class, 'encryptTestingModeToken', 'token'],
        ];
    }

    // 2. The header never follows a redirect to another origin.

    public function test_the_header_is_stripped_on_a_cross_host_redirect(): void
    {
        $seen = $this->fakeRedirect('https://elsewhere.example.test/landing');
        TestingMode::activate(self::TOKEN);

        (new CarService())->getItem('one');

        $this->assertSame([
            'car-api.example.test' => [self::TOKEN],
            'elsewhere.example.test' => [],
        ], $seen->getArrayCopy());
    }

    public function test_the_header_is_stripped_on_a_scheme_or_port_change(): void
    {
        $seen = $this->fakeRedirect('https://car-api.example.test:8443/api/v3/landing');
        TestingMode::activate(self::TOKEN);

        (new CarService())->getItem('one');

        $this->assertSame([], $seen['car-api.example.test:8443']);
    }

    public function test_the_header_is_kept_on_a_same_origin_redirect(): void
    {
        $seen = $this->fakeRedirect('https://CAR-API.example.test/api/v3/landing');
        TestingMode::activate(self::TOKEN);

        (new CarService())->getItem('one');

        $this->assertSame([self::TOKEN], $seen['car-api.example.test:landing']);
    }

    // 3. Token length and digest format.

    public function test_tokens_shorter_than_32_characters_are_refused(): void
    {
        $short = str_repeat('s', 31);
        config()->set('shekel.testing_mode.token_sha256', hash('sha256', $short));

        $this->assertFalse(TestingMode::activate($short));

        $ok = str_repeat('s', 32);
        config()->set('shekel.testing_mode.token_sha256', hash('sha256', $ok));
        $this->assertTrue(TestingMode::activate($ok));
    }

    /** @dataProvider malformedDigests */
    public function test_a_malformed_digest_means_off(string $digest): void
    {
        config()->set('shekel.testing_mode.token_sha256', $digest);

        $this->assertFalse(TestingMode::enabled());
        $this->assertFalse(TestingMode::activate(self::TOKEN));
    }

    public static function malformedDigests(): array
    {
        $good = hash('sha256', self::TOKEN);

        return [
            'uppercase' => [strtoupper($good)],
            'padded' => [' '.$good],
            'too short' => [substr($good, 1)],
            'too long' => [$good.'0'],
            'not hex' => [substr($good, 1).'g'],
        ];
    }

    /** @dataProvider allowedEnvironments */
    public function test_boot_warns_about_a_malformed_digest_in_an_allowed_environment(string $env): void
    {
        config()->set('app.env', $env);
        config()->set('shekel.testing_mode.token_sha256', strtoupper(hash('sha256', self::TOKEN)));
        Log::spy();

        (new TestingModeServiceProvider($this->app))->boot();

        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message) => str_contains($message, '64 lowercase hex'));
    }

    public function test_boot_does_not_warn_about_a_malformed_digest_in_production(): void
    {
        config()->set('app.env', 'production');
        config()->set('shekel.testing_mode.token_sha256', 'invalid-digest');
        Log::spy();

        (new TestingModeServiceProvider($this->app))->boot();

        Log::shouldNotHaveReceived('warning');
    }

    // 4. Telescope: header hidden, cookie scrubbed.

    public function test_telescope_hides_the_header_and_scrubs_the_cookie(): void
    {
        $this->assertContains('x-shekel-testing', Telescope::$hiddenRequestHeaders);

        $entry = new IncomingEntry(['headers' => [
            'cookie' => 'session=abc; shekel_testing='.self::TOKEN,
            'accept' => 'application/json',
        ]]);
        foreach (Telescope::$filterUsing as $filter) {
            $this->assertTrue($filter($entry));
        }

        $this->assertStringNotContainsString(self::TOKEN, json_encode($entry->content));
        $this->assertStringContainsString('session=abc', $entry->content['headers']['cookie']);
    }

    // 5. Sentry before_send callable.

    public function test_redacts_authorization_before_send_scrubs_header_and_cookie(): void
    {
        $event = new class() {
            public array $request = [
                'headers' => ['X-Shekel-Testing' => ['fake-testing-token-for-unit-tests-only'], 'Cookie' => ['shekel_testing=fake-testing-token-for-unit-tests-only']],
                'cookies' => ['shekel_testing' => 'fake-testing-token-for-unit-tests-only'],
            ];

            public function getRequest(): array
            {
                return $this->request;
            }

            public function setRequest(array $request): void
            {
                $this->request = $request;
            }
        };

        $callable = 'Shekel\ShekelLib\ServiceAuth\Client\RedactsAuthorization::sentryBeforeSend';
        $this->assertTrue(is_callable($callable));
        $this->assertSame($event, call_user_func($callable, $event));
        $this->assertStringNotContainsString(self::TOKEN, json_encode($event->request));
        $this->assertSame(RedactsAuthorization::class.'::sentryBeforeSend', $callable);
    }

    /**
     * Car-api answers 302 to $location; whatever is there answers 200. Returns header values seen,
     * keyed by host (plus ":port" or ":landing" to tell requests apart).
     */
    private function fakeRedirect(string $location): \ArrayObject
    {
        $seen = new \ArrayObject();
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($seen, $location) {
            $uri = $request->toPsrRequest()->getUri();
            $key = strtolower($uri->getHost()).($uri->getPort() ? ':'.$uri->getPort() : '');
            if ($key === 'car-api.example.test' && str_ends_with($uri->getPath(), '/landing')) {
                $key .= ':landing';
            }
            $seen[$key] = $request->header(TestingMode::HEADER);

            return str_ends_with($uri->getPath(), '/one')
                ? Http::response('', 302, ['Location' => $location])
                : Http::response(['ok' => true]);
        });

        return $seen;
    }
}

class CapturesTestingModeProbe
{
    use CapturesTestingMode;
}
