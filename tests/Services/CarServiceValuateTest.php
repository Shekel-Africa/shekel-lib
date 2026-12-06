<?php

namespace Shekel\ShekelLib\Tests\Services;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase;
use Shekel\ShekelLib\Exceptions\ShekelInvalidArgumentException;
use Shekel\ShekelLib\Services\v3\CarService;

class CarServiceValuateTest extends TestCase
{
    private const CAR_API = 'https://car-api.example.test/api';
    private const SECRET  = 'car-test-secret-value';
    private const REF     = '9b1c3f0e-6a2d-4c1e-9f7a-2b8d5e4c1bbb';

    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('shekel.car', self::CAR_API);
        $app['config']->set('shekel.car-secret', self::SECRET);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function spec(): array
    {
        return [
            'brand'      => 'Toyota',
            'model'      => 'Camry',
            'trim'       => 'SE',
            'year'       => 2026,
            'mileage_km' => 25000,
            'condition'  => 'foreign_used',
            'fuel_type'  => 'Petrol',
            'gear_type'  => 'Automatic',
            'colour'     => 'Black',
            'region'     => 'Nigeria',
        ];
    }

    // -------------------------------------------------------------------------
    // valuate
    // -------------------------------------------------------------------------

    public function test_valuate_posts_to_the_by_spec_endpoint(): void
    {
        Http::fake([
            self::CAR_API.'/v3/admin/valuation/by-spec' => Http::response([
                'reference' => self::REF,
                'status'    => 'PENDING',
            ]),
        ]);

        (new CarService())->valuate($this->spec());

        Http::assertSent(fn (Request $req) =>
            $req->url() === self::CAR_API.'/v3/admin/valuation/by-spec'
            && $req->method() === 'POST'
        );
    }

    public function test_valuate_sends_the_full_spec(): void
    {
        Http::fake([
            self::CAR_API.'/v3/admin/valuation/by-spec' => Http::response([
                'reference' => self::REF,
                'status'    => 'PENDING',
            ]),
        ]);

        (new CarService())->valuate($this->spec());

        Http::assertSent(fn (Request $req) =>
            $req['brand']      === 'Toyota'
            && $req['model']   === 'Camry'
            && $req['trim']    === 'SE'
            && $req['year']    === 2026
            && $req['region']  === 'Nigeria'
        );
    }

    public function test_valuate_sends_the_service_secret(): void
    {
        Http::fake([
            self::CAR_API.'/v3/admin/valuation/by-spec' => Http::response([
                'reference' => self::REF,
                'status'    => 'PENDING',
            ]),
        ]);

        (new CarService())->valuate($this->spec());

        Http::assertSent(fn (Request $req) =>
            $req->hasHeader('s2s', self::SECRET)
            && $req->hasHeader('s2sName', 'car')
        );
    }

    public function test_valuate_returns_pending_response(): void
    {
        Http::fake([
            self::CAR_API.'/v3/admin/valuation/by-spec' => Http::response([
                'reference' => self::REF,
                'status'    => 'PENDING',
            ]),
        ]);

        $response = (new CarService())->valuate($this->spec());

        $this->assertTrue($response->successful());
        $this->assertSame(self::REF, $response->json('reference'));
        $this->assertSame('PENDING', $response->json('status'));
    }

    public function test_valuate_returns_cached_completed_valuation(): void
    {
        Http::fake([
            self::CAR_API.'/v3/admin/valuation/by-spec' => Http::response([
                'reference'      => self::REF,
                'status'         => 'COMPLETED',
                'estimate_price' => 80000000,
                'currency'       => 'NGN',
            ]),
        ]);

        $response = (new CarService())->valuate($this->spec());

        $this->assertSame('COMPLETED', $response->json('status'));
        $this->assertSame(80000000, $response->json('estimate_price'));
    }

    public function test_valuate_throws_on_validation_error(): void
    {
        Http::fake([
            self::CAR_API.'/v3/admin/valuation/by-spec' => Http::response(
                ['message' => 'The brand field is required.'],
                422,
            ),
        ]);

        $spec = $this->spec();
        unset($spec['brand']);

        try {
            (new CarService())->valuate($spec);
            $this->fail('Expected ShekelInvalidArgumentException to be thrown.');
        } catch (ShekelInvalidArgumentException $e) {
            $this->assertSame('The brand field is required.', $e->getMessage());
            $this->assertSame(422, $e->getCode());
        }
    }

    public function test_valuate_throws_when_upstream_fails(): void
    {
        Http::fake([
            self::CAR_API.'/v3/admin/valuation/by-spec' => Http::response(
                ['message' => 'Estimator did not return a reference id.'],
                502,
            ),
        ]);

        try {
            (new CarService())->valuate($this->spec());
            $this->fail('Expected ShekelInvalidArgumentException to be thrown.');
        } catch (ShekelInvalidArgumentException $e) {
            $this->assertSame('Estimator did not return a reference id.', $e->getMessage());
            $this->assertSame(502, $e->getCode());
        }
    }

    // -------------------------------------------------------------------------
    // pollValuation
    // -------------------------------------------------------------------------

    public function test_poll_valuation_gets_the_by_spec_reference_endpoint(): void
    {
        Http::fake([
            self::CAR_API.'/v3/admin/valuation/by-spec/'.self::REF => Http::response([
                'reference' => self::REF,
                'status'    => 'PROCESSING',
            ]),
        ]);

        (new CarService())->pollValuation(self::REF);

        Http::assertSent(fn (Request $req) =>
            $req->url() === self::CAR_API.'/v3/admin/valuation/by-spec/'.self::REF
            && $req->method() === 'GET'
        );
    }

    public function test_poll_valuation_sends_the_service_secret(): void
    {
        Http::fake([
            self::CAR_API.'/v3/admin/valuation/by-spec/'.self::REF => Http::response([
                'reference' => self::REF,
                'status'    => 'PROCESSING',
            ]),
        ]);

        (new CarService())->pollValuation(self::REF);

        Http::assertSent(fn (Request $req) =>
            $req->hasHeader('s2s', self::SECRET)
            && $req->hasHeader('s2sName', 'car')
        );
    }

    public function test_poll_valuation_returns_completed_response(): void
    {
        Http::fake([
            self::CAR_API.'/v3/admin/valuation/by-spec/'.self::REF => Http::response([
                'reference'      => self::REF,
                'status'         => 'COMPLETED',
                'brand'          => 'Toyota',
                'model'          => 'Camry',
                'estimate_price' => 80000000,
                'currency'       => 'NGN',
            ]),
        ]);

        $response = (new CarService())->pollValuation(self::REF);

        $this->assertTrue($response->successful());
        $this->assertSame('COMPLETED', $response->json('status'));
        $this->assertSame(80000000, $response->json('estimate_price'));
        $this->assertSame('NGN', $response->json('currency'));
    }

    public function test_poll_valuation_returns_pending_response(): void
    {
        Http::fake([
            self::CAR_API.'/v3/admin/valuation/by-spec/'.self::REF => Http::response([
                'reference' => self::REF,
                'status'    => 'PROCESSING',
            ]),
        ]);

        $response = (new CarService())->pollValuation(self::REF);

        $this->assertSame('PROCESSING', $response->json('status'));
    }

    public function test_poll_valuation_throws_when_upstream_fails(): void
    {
        Http::fake([
            self::CAR_API.'/v3/admin/valuation/by-spec/'.self::REF => Http::response(
                ['message' => 'Valuation reference not found.'],
                404,
            ),
        ]);

        try {
            (new CarService())->pollValuation(self::REF);
            $this->fail('Expected ShekelInvalidArgumentException to be thrown.');
        } catch (ShekelInvalidArgumentException $e) {
            $this->assertSame('Valuation reference not found.', $e->getMessage());
            $this->assertSame(404, $e->getCode());
        }
    }
}
