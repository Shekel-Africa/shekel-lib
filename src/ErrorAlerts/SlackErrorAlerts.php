<?php

namespace Shekel\ShekelLib\ErrorAlerts;

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Config;
use Shekel\ShekelLib\Utils\SlackNotify;
use Throwable;
use WeakMap;

/**
 * Posts logged records of level error and above to #dev-error-alerts. Laravel's exception handler
 * logs what it reports, so unhandled exceptions arrive here too.
 *
 * Only a short masked text leaves the service: no stack trace, request body or log context.
 */
class SlackErrorAlerts
{
    public const LEVELS = ['error', 'critical', 'alert', 'emergency'];
    public const CHANNEL = '#dev-error-alerts';
    public const WINDOW_SECONDS = 3600;
    public const PER_MINUTE = 10;
    public const TIMEOUT_SECONDS = 2;
    public const TEXT_LIMIT = 300;

    private const OFF = [false, 0, '0', 'false', 'off', 'no'];

    /** True while an alert is being built or sent, so its own log records are ignored. */
    private static bool $busy = false;

    private static ?WeakMap $posted = null;

    public static function active(): bool
    {
        $env = strtolower((string) Config::get('app.env'));

        return !in_array($env, SlackNotify::PRODUCTION_ENVIRONMENTS, true)
            && !in_array($env, SlackNotify::SILENT_ENVIRONMENTS, true)
            && !in_array(Config::get('shekel.error_alerts.enabled', true), self::OFF, true);
    }

    /**
     * Marks an exception whose failure was already posted to Slack, so that logging or reporting it
     * (or an exception that wraps it) does not post again.
     */
    public static function alreadyPosted(Throwable $exception): Throwable
    {
        self::$posted ??= new WeakMap();
        self::$posted[$exception] = true;

        return $exception;
    }

    public function handle(MessageLogged $event): void
    {
        if (self::$busy) {
            return;
        }
        self::$busy = true;
        try {
            if (in_array(strtolower((string) $event->level), self::LEVELS, true)
                && self::active() && Config::get('shekel.slack_webhook')) {
                $this->post($event);
            }
        } catch (Throwable $ignored) {
            // Alerting must never break the request or job that logged.
        } finally {
            self::$busy = false;
        }
    }

    private function post(MessageLogged $event): void
    {
        $exception = $this->exceptionIn($event);
        if ($exception !== null && $this->wasPosted($exception)) {
            return;
        }

        $service = (string) (Config::get('shekel.service_name') ?: Config::get('app.name'));
        $env = (string) Config::get('app.env');
        $level = strtolower((string) $event->level);
        $class = $exception === null ? '' : explode("\0", get_class($exception))[0];
        $location = $exception === null ? $this->caller() : $this->thrownAt($exception);
        $text = $this->text($event, $exception);

        $state = $this->state();
        $fingerprint = sha1(implode('|', [$service, $env, $level, $class, $location, ErrorTextMask::normalise($text)]));
        $repeats = $state->admit(
            $fingerprint,
            (int) Config::get('shekel.error_alerts.window', self::WINDOW_SECONDS),
            (int) Config::get('shekel.error_alerts.per_minute', self::PER_MINUTE)
        );
        if ($repeats === null) {
            return;
        }

        $message = array_filter([
            'Service' => $service,
            'Environment' => $env,
            'Level' => $level,
            'Exception' => $class,
            'Location' => $location,
            'Message' => mb_strimwidth($text, 0, self::TEXT_LIMIT, '...'),
            'Repeated' => $repeats > 0 ? "$repeats more since the last post" : '',
        ], fn (string $value) => $value !== '');
        // Slack reads <...> as a link or mention.
        $message = array_map(
            fn (string $value) => str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $value),
            $message
        );

        $response = SlackNotify::sendMessage($message, 'error', self::CHANNEL, self::TIMEOUT_SECONDS);
        if ($response === null || !$response->successful()) {
            $state->release($fingerprint, $repeats);
        }
    }

    private function exceptionIn(MessageLogged $event): ?Throwable
    {
        // The exception handler puts the exception under 'exception'; others use any key.
        foreach (array_merge([$event->context['exception'] ?? null], array_values($event->context)) as $value) {
            if ($value instanceof Throwable) {
                return $value;
            }
        }

        return null;
    }

    private function wasPosted(Throwable $exception): bool
    {
        for (; self::$posted !== null && $exception !== null; $exception = $exception->getPrevious()) {
            if (isset(self::$posted[$exception])) {
                return true;
            }
        }

        return false;
    }

    /** The masked log message, followed by the exception's message when that says something else. */
    private function text(MessageLogged $event, ?Throwable $exception): string
    {
        $logged = (string) $event->message;
        $thrown = $exception === null ? '' : $exception->getMessage();
        $parts = array_unique([$logged, $thrown]);
        $parts = array_filter(array_map([ErrorTextMask::class, 'mask'], $parts), 'strlen');

        return implode(' | ', $parts);
    }

    /** Where it was thrown; for a throw inside vendor/, the service's line that led there. */
    private function thrownAt(Throwable $exception): string
    {
        $frames = array_merge([['file' => $exception->getFile(), 'line' => $exception->getLine()]], $exception->getTrace());
        foreach ($frames as $frame) {
            if (isset($frame['file']) && !str_contains($frame['file'], DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR)) {
                return $this->location($frame);
            }
        }

        return $this->location($frames[0]);
    }

    /** The line that logged: the first frame outside the framework, Monolog and this class. */
    private function caller(): string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40) as $frame) {
            if (isset($frame['file']) && $frame['file'] !== __FILE__
                && !preg_match('#[/\\\\]vendor[/\\\\](laravel[/\\\\]framework|illuminate|monolog)[/\\\\]#', $frame['file'])) {
                return $this->location($frame);
            }
        }

        return '';
    }

    private function location(array $frame): string
    {
        $file = $frame['file'];
        $base = base_path().DIRECTORY_SEPARATOR;
        if (str_starts_with($file, $base)) {
            $file = substr($file, strlen($base));
        }

        return $file.':'.($frame['line'] ?? 0);
    }

    private function state(): ErrorAlertState
    {
        $user = function_exists('posix_geteuid') ? posix_geteuid() : get_current_user();

        return new ErrorAlertState([
            (string) (Config::get('shekel.error_alerts.state_file') ?: storage_path('framework/shekel-error-alerts.json')),
            // For a process user that cannot write the first file.
            sys_get_temp_dir().'/shekel-error-alerts-'.md5(base_path()).'-'.$user.'.json',
        ]);
    }
}
