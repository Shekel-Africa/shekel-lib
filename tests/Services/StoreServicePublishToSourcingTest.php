<?php

namespace Shekel\ShekelLib\Tests\Services;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase;
use Shekel\ShekelLib\Exceptions\ShekelInvalidArgumentException;
use Shekel\ShekelLib\Services\v4\StoreService;

class StoreServicePublishToSourcingTest extends TestCase
{
    private const STORE_API = 'https://store-api.example.test/api';
    private const SECRET    = 'store-test-secret-value';
    private const CAR_ID    = '9b1c3f0e-6a2d-4c1e-9f7a-2b8d5e4c1aaa';

    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('shekel.store', self::STORE_API);
        $app['config']->set('shekel.store-secret', self::SECRET);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function fakeSuccess(): void
    {
        Http::fake([
            self::STORE_API.'/v4/sourcing/publish' => Http::response([
                'data' => ['id' => 'listing-1', 'car_id' => self::CAR_ID, 'status' => 'live'],
            ]),
        ]);
    }

    private function payload(): array
    {
        return [
            'car'             => ['id' => self::CAR_ID, 'brand' => 'Toyota', 'model' => 'Corolla'],
            'assessments'     => [],
            'features'        => [],
            'uploads'         => [],
            'auction'         => 'copart',
            'starting_price'  => 1_500_000,
            'selling_price'   => 6_000_000,
            'currency'        => 'NGN',
            'listing_type'    => 'auction',
            'allowed_clients' => [],
        ];
    }

    public function test_it_posts_to_the_sourcing_publish_endpoint(): void
    {
        $this->fakeSuccess();
        (new StoreService())->publishToSourcing($this->payload());

        Http::assertSent(fn (Request $req) =>
            $req->url()    === self::STORE_API.'/v4/sourcing/publish'
            && $req->method() === 'POST'
        );
    }

    public function test_it_sends_the_full_payload(): void
    {
        $this->fakeSuccess();
        $payload = $this->payload();
        (new StoreService())->publishToSourcing($payload);

        Http::assertSent(fn (Request $req) =>
            $req['car']['id']       === self::CAR_ID
            && $req['auction']        === 'copart'
            && $req['starting_price'] === 1_500_000
            && $req['selling_price']  === 6_000_000
            && $req['currency']       === 'NGN'
            && $req['listing_type']   === 'auction'
        );
    }

    public function test_it_sends_the_service_secret(): void
    {
        $this->fakeSuccess();
        (new StoreService())->publishToSourcing($this->payload());

        Http::assertSent(fn (Request $req) =>
            $req->hasHeader('s2s', self::SECRET)
            && $req->hasHeader('s2sName', 'store')
        );
    }

    public function test_it_returns_the_response(): void
    {
        $this->fakeSuccess();
        $response = (new StoreService())->publishToSourcing($this->payload());

        $this->assertTrue($response->successful());
        $this->assertSame(self::CAR_ID, $response->json('data.car_id'));
        $this->assertSame('live', $response->json('data.status'));
    }

    public function test_it_throws_422_when_required_field_is_missing(): void
    {
        Http::fake([
            self::STORE_API.'/v4/sourcing/publish' => Http::response(
                ['message' => 'The car.model field is required.'],
                422,
            ),
        ]);

        $payload = $this->payload();
        unset($payload['car']['model']);

        try {
            (new StoreService())->publishToSourcing($payload);
            $this->fail('Expected ShekelInvalidArgumentException to be thrown.');
        } catch (ShekelInvalidArgumentException $e) {
            $this->assertSame('The car.model field is required.', $e->getMessage());
            $this->assertSame(422, $e->getCode());
        }
    }

    public function test_it_throws_when_the_upstream_fails(): void
    {
        Http::fake([
            self::STORE_API.'/v4/sourcing/publish' => Http::response(
                ['message' => 'car not found'],
                404,
            ),
        ]);

        try {
            (new StoreService())->publishToSourcing($this->payload());
            $this->fail('Expected ShekelInvalidArgumentException to be thrown.');
        } catch (ShekelInvalidArgumentException $e) {
            $this->assertSame('car not found', $e->getMessage());
            $this->assertSame(404, $e->getCode());
        }
    }
}
