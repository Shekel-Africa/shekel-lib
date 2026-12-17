<?php

namespace Shekel\ShekelLib\Tests\Middleware;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Shekel\ShekelLib\Middleware\ActivityLogMiddleware;
use Shekel\ShekelLib\Middleware\v3\ActivityLogMiddleware as V3ActivityLogMiddleware;
use Shekel\ShekelLib\Models\ActivityLog;
use Shekel\ShekelLib\Models\v3\ActivityLog as V3ActivityLog;
use Shekel\ShekelLib\Tests\Support\TestKeys;
use Shekel\ShekelLib\Tests\Support\Tokens;
use Shekel\ShekelLib\Tests\TestCase;
use Shekel\ShekelLib\Utils\TenantClient;

/**
 * S20-5072: every request with a bearer token gets an activity_logs row, whatever the token is,
 * and a failed insert is logged without request data.
 */
class ActivityLogMiddlewareTest extends TestCase
{
    private const USER_ID = '88888888-8888-4888-8888-888888888888';
    private const ACTOR_ID = '77777777-7777-4777-8777-777777777777';
    private const SECRET_BODY_VALUE = 'synthetic-secret-body-value';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake([self::OP_JWKS => Http::response(['keys' => [TestKeys::jwk(TestKeys::rsa(), Tokens::KID)]])]);
        $this->createActivityLogsTableAsDeployed();
        (require __DIR__.'/../../database/migrations/2026_12_17_00000_make_activity_logs_initiator_id_nullable.php')->up();
    }

    /** activity_logs as deployed before S20-5072 (NOT NULL columns checked on staging). */
    private function createActivityLogsTableAsDeployed(): void
    {
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('log')->default('default');
            $table->string('description')->nullable();
            $table->text('url');
            $table->json('headers')->nullable();
            $table->text('ip')->nullable();
            $table->foreignUuid('initiator_id');
            $table->foreignUuid('actor_id')->nullable();
            $table->string('status');
            $table->json('properties');
            $table->json('response_data');
            $table->timestamps();
            $table->text('user_agent')->nullable();
            $table->string('client_id')->nullable();
            $table->json('device')->nullable();
            $table->json('ip_geo_location')->nullable();
            $table->uuid('app_client_id')->nullable();
        });
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
    }

    public static function middlewares(): array
    {
        return [
            'v1' => [ActivityLogMiddleware::class, ActivityLog::class],
            'v3' => [V3ActivityLogMiddleware::class, V3ActivityLog::class],
        ];
    }

    private function userToken(array $overrides = []): string
    {
        $now = Carbon::now()->getTimestamp();

        return Tokens::rs256(array_merge([
            'aud' => '99999999-9999-4999-8999-999999999999',
            'jti' => 'user-token-'.bin2hex(random_bytes(4)),
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + 3600,
            'sub' => self::USER_ID,
            'scopes' => ['loan.read'],
        ], $overrides));
    }

    private function terminate(string $middleware, string $token, array $headers = [], int $status = 200): void
    {
        $request = Request::create('/api/v3/authenticated', 'GET', ['field' => self::SECRET_BODY_VALUE]);
        $request->headers->set('Authorization', 'Bearer '.$token);
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        $this->app->make($middleware)->terminate($request, new Response('{}', $status));
    }

    private function rows()
    {
        return DB::table('activity_logs')->get();
    }

    /** @dataProvider middlewares */
    public function test_a_verified_user_token_records_the_user(string $middleware): void
    {
        Log::spy();

        $this->terminate($middleware, $this->userToken());

        $this->assertCount(1, $this->rows());
        $this->assertSame(self::USER_ID, $this->rows()->first()->initiator_id);
        Log::shouldNotHaveReceived('error');
    }

    /** @dataProvider middlewares */
    public function test_an_expired_token_still_records_the_request_with_no_initiator(string $middleware): void
    {
        Log::spy();

        $this->terminate($middleware, $this->userToken(['exp' => Carbon::now()->getTimestamp() - 60]), [], 401);

        $this->assertCount(1, $this->rows());
        $this->assertNull($this->rows()->first()->initiator_id);
        $this->assertSame('401', (string) $this->rows()->first()->status);
        Log::shouldNotHaveReceived('error');
    }

    /** @dataProvider middlewares */
    public function test_a_malformed_token_still_records_the_request_with_no_initiator(string $middleware): void
    {
        Log::spy();

        $this->terminate($middleware, 'not-a-jwt', [], 401);

        $this->assertCount(1, $this->rows());
        $this->assertNull($this->rows()->first()->initiator_id);
        Log::shouldNotHaveReceived('error');
    }

    /** @dataProvider middlewares */
    public function test_a_token_without_a_user_subject_records_no_initiator(string $middleware): void
    {
        // Client-credentials tokens carry an empty subject; service tokens a non-uuid one.
        foreach (['', 'service:loan-api'] as $subject) {
            $this->terminate($middleware, $this->userToken(['sub' => $subject]));
        }

        $this->assertCount(2, $this->rows());
        $this->assertSame([null, null], $this->rows()->pluck('initiator_id')->all());
    }

    /** @dataProvider middlewares */
    public function test_an_x_token_actor_is_recorded_only_when_it_is_a_user(string $middleware): void
    {
        $this->terminate($middleware, $this->userToken(), ['x-token' => $this->userToken(['sub' => self::ACTOR_ID])]);
        $this->terminate($middleware, $this->userToken(), ['x-token' => $this->userToken(['sub' => 'service:loan-api'])]);

        $this->assertSame([self::ACTOR_ID, null], $this->rows()->pluck('actor_id')->all());
    }

    public function test_v3_records_the_x_auth_client_id_only_when_it_is_a_uuid(): void
    {
        Log::spy();
        $clientId = '66666666-6666-4666-8666-666666666666';

        $this->terminate(V3ActivityLogMiddleware::class, $this->userToken(), ['x-auth' => base64_encode($clientId.':synthetic-secret')]);
        // A non-uuid client id failed the uuid app_client_id column with SQLSTATE 22P02 on Postgres.
        $this->terminate(V3ActivityLogMiddleware::class, $this->userToken(), ['x-auth' => base64_encode('12:synthetic-secret')]);

        $this->assertSame([$clientId, null], $this->rows()->pluck('app_client_id')->all());
        Log::shouldNotHaveReceived('error');
    }

    public function test_v1_does_not_store_the_x_auth_client_id(): void
    {
        // client_id is not fillable on the v1 model; HasClient sets it from the tenant instead.
        $this->terminate(ActivityLogMiddleware::class, $this->userToken(), ['x-auth' => base64_encode('12:synthetic-secret')]);

        $this->assertCount(1, $this->rows());
        $this->assertNull($this->rows()->first()->client_id);
    }

    /** @dataProvider middlewares */
    public function test_a_tenant_client_id_is_recorded_only_when_it_is_a_uuid(string $middleware): void
    {
        Log::spy();
        $tenant = '55555555-5555-4555-8555-555555555555';

        TenantClient::setClientId($tenant);
        $this->terminate($middleware, $this->userToken());
        // CheckClientMiddleware stores the raw x-client-id header; a non-uuid one failed the uuid
        // client_id column with SQLSTATE 22P02 on Postgres.
        TenantClient::setClientId('s20-5072-not-a-uuid');
        $this->terminate($middleware, $this->userToken());

        $this->assertSame([$tenant, null], $this->rows()->pluck('client_id')->all());
        $this->assertSame('s20-5072-not-a-uuid', TenantClient::getClientId(), 'tenant restored after the insert');
        Log::shouldNotHaveReceived('error');
    }

    /** @dataProvider middlewares */
    public function test_a_not_null_failure_logs_the_column_and_no_request_data(string $middleware, string $model): void
    {
        $message = 'SQLSTATE[23502]: Not null violation: 7 ERROR:  null value in column "status" of relation '
            .'"activity_logs" violates not-null constraint DETAIL:  Failing row contains ('.self::SECRET_BODY_VALUE.')';

        $context = $this->contextLoggedFor($middleware, $model, $message, '23502');

        $this->assertSame('status', $context['column']);
        $this->assertSame('23502', $context['code']);
        $this->assertSame('api/v3/authenticated', $context['path']);
        $this->assertStringNotContainsString(self::SECRET_BODY_VALUE, json_encode($context));
    }

    /** @dataProvider middlewares */
    public function test_a_column_name_that_is_not_an_activity_logs_column_is_not_logged(string $middleware, string $model): void
    {
        $message = 'SQLSTATE[23502]: Not null violation: 7 ERROR:  null value in column "'.self::SECRET_BODY_VALUE
            .'" violates not-null constraint';

        $context = $this->contextLoggedFor($middleware, $model, str_replace('-', '_', $message), '23502');

        $this->assertSame('unknown', $context['column']);
    }

    /** @dataProvider middlewares */
    public function test_other_failures_log_no_column(string $middleware, string $model): void
    {
        $message = 'SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type uuid: "'
            .self::SECRET_BODY_VALUE.'"';

        $context = $this->contextLoggedFor($middleware, $model, $message, '22P02');

        $this->assertArrayNotHasKey('column', $context);
        $this->assertSame('22P02', $context['code']);
        $this->assertStringNotContainsString(self::SECRET_BODY_VALUE, json_encode($context));
    }

    /** @dataProvider middlewares */
    public function test_column_text_inside_a_quoted_value_is_not_read_as_the_column(string $middleware, string $model): void
    {
        $message = 'SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type uuid: '
            .'"null value in column "status""';

        $context = $this->contextLoggedFor($middleware, $model, $message, '22P02');

        $this->assertArrayNotHasKey('column', $context);
    }

    /** @dataProvider middlewares */
    public function test_a_not_null_message_after_the_driver_text_is_not_read_as_the_column(string $middleware, string $model): void
    {
        // Same SQLSTATE, but the column phrase only appears inside a value, not in the diagnostic.
        $message = 'SQLSTATE[23502]: Not null violation: 7 ERROR:  something else DETAIL: x null value in column "status"';

        $context = $this->contextLoggedFor($middleware, $model, $message, '23502');

        $this->assertArrayNotHasKey('column', $context);
    }

    /** @dataProvider middlewares */
    public function test_a_non_database_exception_logs_no_column(string $middleware, string $model): void
    {
        $failing = \Mockery::mock($model);
        $failing->shouldReceive('create')->andThrow(new \RuntimeException('null value in column "status"'));
        $logged = null;
        Log::shouldReceive('error')->once()->withArgs(function ($msg, $context) use (&$logged) {
            $logged = $context;

            return $msg === 'Activity log write failed';
        });

        $this->app->instance($model, $failing);
        $this->terminate($middleware, $this->userToken());

        $this->assertArrayNotHasKey('column', $logged);
        $this->assertSame(\RuntimeException::class, $logged['exception']);
    }

    private function contextLoggedFor(string $middleware, string $model, string $message, string $sqlState): array
    {
        // What PDO raises for Postgres: a string SQLSTATE as the code.
        $pdo = new class($message, $sqlState) extends \PDOException {
            public function __construct(string $message, string $sqlState)
            {
                parent::__construct($message);
                $this->code = $sqlState;
                $this->errorInfo = [$sqlState, 7, $message];
            }
        };
        $exception = new QueryException('insert into "activity_logs" values (?)', [self::SECRET_BODY_VALUE], $pdo);

        $failing = \Mockery::mock($model);
        $failing->shouldReceive('create')->andThrow($exception);
        $logged = null;
        Log::shouldReceive('error')->once()->withArgs(function ($msg, $context) use (&$logged) {
            $logged = $context;

            return $msg === 'Activity log write failed';
        });

        $this->app->instance($model, $failing);
        $this->terminate($middleware, $this->userToken());

        return $logged;
    }
}
