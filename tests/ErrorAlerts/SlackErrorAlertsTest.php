<?php

namespace Shekel\ShekelLib\Tests\ErrorAlerts;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Shekel\ShekelLib\ErrorAlerts\ErrorAlertsServiceProvider;
use Shekel\ShekelLib\ErrorAlerts\ErrorAlertState;
use Shekel\ShekelLib\Services\CarService as LegacyCarService;
use Shekel\ShekelLib\Services\v3\CarService;
use Shekel\ShekelLib\Tests\TestCase;
use Shekel\ShekelLib\Utils\SlackNotify;

class SlackErrorAlertsTest extends TestCase
{
    private const HOOK = 'https://hooks.slack.test/services/T/B/X';
    private const CAR_URL = 'https://car-api.test';

    private string $stateFile;

    /** Timeouts of each call to Slack. */
    private array $calls = [];

    protected function getPackageProviders($app)
    {
        return [ErrorAlertsServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);
        $this->stateFile = sys_get_temp_dir().'/error-alerts-test-'.bin2hex(random_bytes(6)).'.json';
        $app['config']->set('app.env', 'staging');
        $app['config']->set('app.name', 'car-api');
        $app['config']->set('logging.default', 'null');
        $app['config']->set('shekel.slack_webhook', self::HOOK);
        $app['config']->set('shekel.error_alerts.state_file', $this->stateFile);
        $app['config']->set('shekel.car', self::CAR_URL);
        $app['config']->set('shekel.car-secret', 'test-s2s-secret');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->forgetState();
    }

    protected function tearDown(): void
    {
        $this->forgetState();
        parent::tearDown();
    }

    private function forgetState(): void
    {
        foreach ([$this->stateFile, $this->fallbackFile()] as $file) {
            @unlink($file);
        }
    }

    private function fallbackFile(): string
    {
        return sys_get_temp_dir().'/shekel-error-alerts-'.md5(base_path()).'-'.posix_geteuid().'.json';
    }

    private function fakeSlack(?callable $answer = null): void
    {
        Http::fake([
            self::HOOK => function ($request, array $options) use ($answer) {
                $this->calls[] = [$options['timeout'] ?? null, $options['connect_timeout'] ?? null];

                return $answer ? $answer() : Http::response('ok', 200);
            },
            self::CAR_URL.'/*' => Http::response(['message' => 'upstream boom'], 500),
        ]);
    }

    /** The text of each post to Slack. */
    private function posts(): array
    {
        return Http::recorded(fn ($request) => $request->url() === self::HOOK)
            ->map(fn (array $pair) => $pair[0]['attachments'][0]['fields'][0]['value'])
            ->values()->all();
    }

    private function logTwice(string $message): void
    {
        for ($i = 0; $i < 2; $i++) {
            Log::error($message);
        }
    }

    private function later(int $seconds): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
    }

    /**
     * @dataProvider alertLevels
     */
    public function test_error_and_above_are_posted_to_the_dev_channel(string $level): void
    {
        $this->fakeSlack();

        Log::$level('Payment sync failed'); $line = __LINE__;

        Http::assertSent(fn ($request) => $request['channel'] === '#dev-error-alerts');
        $post = $this->posts()[0];
        $this->assertStringContainsString("Service: car-api\n", $post);
        $this->assertStringContainsString("Environment: staging\n", $post);
        $this->assertStringContainsString("Level: {$level}\n", $post);
        $this->assertStringContainsString("SlackErrorAlertsTest.php:{$line}\n", $post);
        $this->assertStringContainsString("Message: Payment sync failed\n", $post);
    }

    public static function alertLevels(): array
    {
        return ['error' => ['error'], 'critical' => ['critical'], 'alert' => ['alert'], 'emergency' => ['emergency']];
    }

    public function test_lower_levels_are_not_posted(): void
    {
        $this->fakeSlack();

        Log::warning('Shekel testing mode is enabled on this service');
        Log::notice('notice');
        Log::info('info');
        Log::debug('debug');

        Http::assertNothingSent();
    }

    public function test_the_configured_service_name_wins_over_the_app_name(): void
    {
        $this->fakeSlack();
        config(['shekel.service_name' => 'loan-api']);

        Log::error('boom');

        $this->assertStringContainsString("Service: loan-api\n", $this->posts()[0]);
    }

    public function test_an_unhandled_exception_is_posted_with_class_and_line_and_no_trace(): void
    {
        $this->fakeSlack();
        $line = 0;
        Route::get('/boom', function () use (&$line) {
            $line = __LINE__ + 1;
            throw new RuntimeException('Ledger is out of balance');
        });

        $this->get('/boom?email=jane%40example.com')->assertStatus(500);

        $this->assertCount(1, $this->posts());
        $post = $this->posts()[0];
        $this->assertStringContainsString("Exception: RuntimeException\n", $post);
        $this->assertStringContainsString("SlackErrorAlertsTest.php:{$line}\n", $post);
        $this->assertStringContainsString("Message: Ledger is out of balance\n", $post);
        $this->assertStringNotContainsString('#0', $post);
        $this->assertStringNotContainsString('jane', $post);
    }

    public function test_an_exception_thrown_inside_vendor_names_the_line_that_led_there(): void
    {
        $this->fakeSlack();

        try {
            $line = __LINE__ + 1;
            collect([])->firstOrFail();
        } catch (\Throwable $e) {
            report($e);
        }

        $this->assertStringContainsString("SlackErrorAlertsTest.php:{$line}\n", $this->posts()[0]);
    }

    public function test_the_log_context_is_left_out(): void
    {
        $this->fakeSlack();

        Log::error('Order failed', ['customer' => 'Jane Doe', 'request' => ['phone' => '08012345678']]);

        $this->assertStringNotContainsString('Jane', $this->posts()[0]);
        $this->assertStringNotContainsString('0801', $this->posts()[0]);
    }

    public function test_a_logged_message_keeps_the_exception_message_beside_it(): void
    {
        $this->fakeSlack();

        Log::error('Sync failed', ['exception' => new RuntimeException('no route to host for jane@example.com')]);

        $this->assertStringContainsString('Message: Sync failed | no route to host for [email]', $this->posts()[0]);
    }

    public function test_an_exception_logged_as_the_message_has_no_stack_trace(): void
    {
        $this->fakeSlack();

        Log::error(new RuntimeException('Disk is full'));

        $this->assertStringContainsString('Message: RuntimeException: Disk is full', $this->posts()[0]);
        $this->assertStringNotContainsString('#0', $this->posts()[0]);
    }

    public function test_long_text_is_cut_and_slack_markup_is_escaped(): void
    {
        $this->fakeSlack();

        Log::error('<!channel> & '.str_repeat('word ', 200));

        $post = $this->posts()[0];
        $this->assertStringContainsString('&lt;!channel&gt; &amp; word', $post);
        $this->assertStringContainsString('...', $post);
        $this->assertLessThan(600, strlen($post));
    }

    /**
     * @dataProvider quietEnvironments
     */
    public function test_production_testing_and_local_behave_as_before(string $env): void
    {
        $this->fakeSlack();
        config(['app.env' => $env]);

        Log::error('boom');
        report(new RuntimeException('boom'));

        Http::assertNothingSent();
        $this->assertFileDoesNotExist($this->stateFile);

        Event::forget(MessageLogged::class);
        (new ErrorAlertsServiceProvider($this->app))->boot();
        $this->assertFalse(Event::hasListeners(MessageLogged::class));
    }

    public static function quietEnvironments(): array
    {
        return [
            'production' => ['production'],
            'prod' => ['prod'],
            'capitalised' => ['Production'],
            'testing' => ['testing'],
            'local' => ['local'],
        ];
    }

    public function test_slack_notify_keeps_its_default_timeout_unless_one_is_given(): void
    {
        $this->fakeSlack();
        config(['app.env' => 'production']);

        SlackNotify::sendMessage(['a' => 'b']);
        SlackNotify::sendMessage(['a' => 'b'], 'error', '#error-alerts', 2);

        $this->assertNotSame(2, $this->calls[0][0]);
        $this->assertNotSame(1, $this->calls[0][1]);
        $this->assertSame([2, 1], $this->calls[1]);
    }

    /**
     * @dataProvider offValues
     */
    public function test_one_setting_switches_it_off($value): void
    {
        $this->fakeSlack();
        config(['shekel.error_alerts.enabled' => $value]);

        Log::error('boom');

        Http::assertNothingSent();
    }

    public static function offValues(): array
    {
        return ['false' => [false], 'string false' => ['false'], 'zero' => ['0'], 'off' => ['off']];
    }

    public function test_the_setting_comes_from_the_environment_and_is_on_by_default(): void
    {
        $read = fn () => (require __DIR__.'/../../resources/config/shekel.php')['error_alerts']['enabled'];

        $this->assertTrue($read());
        putenv('SLACK_ERROR_ALERTS_ENABLED=false');
        $off = $read();
        putenv('SLACK_ERROR_ALERTS_ENABLED');

        $this->assertFalse($off);
    }

    public function test_nothing_happens_without_a_webhook(): void
    {
        $this->fakeSlack();
        config(['shekel.slack_webhook' => false]);

        Log::error('boom');

        Http::assertNothingSent();
    }

    public function test_repeats_that_differ_in_ids_numbers_and_dates_are_posted_once_per_window(): void
    {
        $this->fakeSlack();
        $fail = fn (string $id, string $loan, string $date) => Log::error("Loan {$loan} for {$id} failed on {$date}");

        $fail('4f1c2a9e-1111-4222-8333-444455556666', '17', '2027-01-01');
        $fail('9b8d7c6e-2222-4333-8444-555566667777', '90210', '2027-01-02 10:15:00');
        $this->later(1800);
        $fail('01HZX3J9K2M4N6P8Q0R2S4T6V8', '5', '01/02/2027');

        $this->assertCount(1, $this->posts());
        $this->assertStringNotContainsString('Repeated', $this->posts()[0]);

        $this->later(1801);
        $fail('4f1c2a9e-1111-4222-8333-444455556666', '18', '2027-01-03');

        $this->assertCount(2, $this->posts());
        $this->assertStringContainsString('Repeated: 2 more since the last post', $this->posts()[1]);
    }

    public function test_different_errors_are_posted_separately(): void
    {
        $this->fakeSlack();

        Log::error('Payment failed');
        Log::error('Upload failed');
        Log::critical('Upload failed');

        $this->assertCount(3, $this->posts());
    }

    public function test_posts_are_capped_per_minute_and_held_errors_are_counted(): void
    {
        $this->fakeSlack();
        $names = range('a', 'o');
        $fail = fn (string $name) => Log::error("Job {$name} failed");

        array_map($fail, $names);
        $this->assertCount(10, $this->posts());

        $this->later(60);
        $fail('o');

        $this->assertCount(11, $this->posts());
        $this->assertStringContainsString('Job o failed', $this->posts()[10]);
        $this->assertStringContainsString('Repeated: 1 more since the last post', $this->posts()[10]);
    }

    public function test_logging_while_an_alert_is_sent_does_not_recurse(): void
    {
        Event::listen(RequestSending::class, fn () => Log::error('listener failed while sending'));
        $this->fakeSlack(function () {
            Log::error('cache is down');
            Log::critical('Slack is down');

            return Http::response('no', 500);
        });

        Log::error('boom');

        $this->assertCount(1, $this->calls);
    }

    public function test_a_slack_outage_never_reaches_the_caller_and_costs_one_short_timeout_a_minute(): void
    {
        $down = true;
        $this->fakeSlack(function () use (&$down) {
            if ($down) {
                throw new ConnectionException('timed out');
            }

            return Http::response('ok', 200);
        });

        $fail = fn (string $what) => Log::error("{$what} failure");
        array_map($fail, ['first', 'second', 'third']);

        $this->assertSame([[2, 1]], $this->calls);

        $down = false;
        $this->later(61);
        $fail('first');

        $this->assertCount(2, $this->calls);
        $posts = $this->posts();
        $this->assertStringContainsString('Repeated: 1 more since the last post', end($posts));
    }

    public function test_a_broken_cache_store_changes_nothing(): void
    {
        $this->fakeSlack();
        config([
            'cache.default' => 'client_redis',
            'cache.stores.client_redis' => ['driver' => 'redis', 'connection' => 'missing'],
        ]);

        $this->logTwice('boom');

        $this->assertCount(1, $this->posts());
    }

    public function test_an_unwritable_state_file_falls_back_to_the_temp_directory(): void
    {
        $this->fakeSlack();
        config(['shekel.error_alerts.state_file' => '/nonexistent/state.json']);

        $this->logTwice('boom');

        $this->assertCount(1, $this->posts());
        $this->assertFileExists($this->fallbackFile());
    }

    public function test_a_corrupt_state_file_is_replaced(): void
    {
        $this->fakeSlack();
        file_put_contents($this->stateFile, '{not json');

        $this->logTwice('boom');

        $this->assertCount(1, $this->posts());
    }

    public function test_with_no_writable_file_one_process_still_posts_once(): void
    {
        $state = new ErrorAlertState(['/nonexistent/a.json', '/nonexistent/b.json']);
        $fingerprint = bin2hex(random_bytes(8));

        $this->assertSame(0, $state->admit($fingerprint, 3600, 1000));
        $this->assertNull($state->admit($fingerprint, 3600, 1000));
    }

    public function test_processes_that_fail_at_once_post_once_between_them(): void
    {
        $code = 'require $argv[1]; $state = new Shekel\ShekelLib\ErrorAlerts\ErrorAlertState([$argv[2]]);'
            .'echo $state->admit("same-error", 3600, 100) === null ? "held" : "post";';
        $command = [PHP_BINARY, '-d', 'display_errors=0', '-r', $code, '--', realpath(__DIR__.'/../../vendor/autoload.php'), $this->stateFile];

        $processes = [];
        for ($i = 0; $i < 8; $i++) {
            $process = proc_open($command, [1 => ['pipe', 'w']], $pipes);
            $processes[] = [$process, $pipes[1]];
        }
        $answers = [];
        foreach ($processes as [$process, $output]) {
            $answers[] = stream_get_contents($output);
            proc_close($process);
        }

        sort($answers);
        $this->assertSame(array_merge(array_fill(0, 7, 'held'), ['post']), $answers);
    }

    public function test_a_failed_upstream_call_is_not_posted_again_when_its_exception_is_logged(): void
    {
        $this->fakeSlack();

        try {
            (new CarService())->getItem('c1');
            $this->fail('expected a 500');
        } catch (\Throwable $e) {
            report($e);
            report(new RuntimeException('valuation failed', 0, $e));
            Log::error('valuation failed', ['error' => $e]);
        }

        $this->assertCount(1, $this->posts());
        $this->assertStringContainsString('message: upstream boom', $this->posts()[0]);
    }

    public function test_the_same_holds_for_the_legacy_service_client(): void
    {
        $this->fakeSlack();

        try {
            (new LegacyCarService())->getItem('c1');
            $this->fail('expected a 500');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(500, $e->getStatusCode());
            Log::error('car lookup failed', ['exception' => $e]);
        }

        $this->assertCount(1, $this->posts());
    }
}
