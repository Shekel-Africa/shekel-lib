<?php

namespace Shekel\ShekelLib\Tests\Testing;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Shekel\ShekelLib\Services\v3\CarService;
use Shekel\ShekelLib\Testing\TestingMode;

class ServiceClientTestingHeaderTest extends TestingModeTestCase
{
    private const CAR_API = 'https://car-api.example.test/api';

    /** @var array<int, string[]> header values seen per request, in order */
    private array $seen = [];

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('shekel.car', self::CAR_API);
        $app['config']->set('shekel.car-secret', 'car-test-secret-value');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $this->seen[] = $request->header(TestingMode::HEADER);

            return Http::response(['ok' => true]);
        });
    }

    public function test_the_header_follows_the_state_on_one_cached_client(): void
    {
        // One instance for the whole sequence, like the singleton in ShekelServiceProvider.
        $service = new CarService();

        TestingMode::activate(self::TOKEN);
        $service->getItem('one');
        TestingMode::reset();
        $service->getItem('two');
        TestingMode::activate(self::TOKEN);
        $service->getItem('three');

        $this->assertSame([[self::TOKEN], [], [self::TOKEN]], $this->seen);
    }

    public function test_the_header_survives_set_token_rebuilding_the_client(): void
    {
        $service = new CarService();
        $service->setToken('');

        TestingMode::activate(self::TOKEN);
        $service->getItem('one');

        $this->assertSame([[self::TOKEN]], $this->seen);
    }

    public function test_the_header_is_never_sent_outside_staging(): void
    {
        $service = new CarService();
        TestingMode::activate(self::TOKEN);
        config()->set('app.env', 'production');

        $service->getItem('one');

        $this->assertSame([[]], $this->seen);
    }

    public function test_an_incoming_header_value_is_not_forwarded_when_inactive(): void
    {
        // A caller-supplied header on the pending request is removed when the mode is off.
        $service = new class() extends CarService {
            public function sendWithForgedHeader(): void
            {
                $this->handleRequest($this->client->withHeaders([TestingMode::HEADER => 'forged'])->get('/x'));
            }
        };

        $service->sendWithForgedHeader();

        $this->assertSame([[]], $this->seen);
    }
}
