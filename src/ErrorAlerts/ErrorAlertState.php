<?php

namespace Shekel\ShekelLib\ErrorAlerts;

use Illuminate\Support\Carbon;

/**
 * What was posted and when, shared by a service's processes through a locked file. It does not use
 * the application cache, so a Redis outage or a tenant-scoped store cannot stop or duplicate alerts.
 * If no file can be written, the state lasts as long as the process.
 */
class ErrorAlertState
{
    private const PAUSE_SECONDS = 60;
    private const KEEP_SECONDS = 86400;
    private const MAX_ERRORS = 500;

    private static array $memory = [];

    /** @param string[] $paths tried in order */
    public function __construct(private array $paths)
    {
    }

    /**
     * Null: do not post this error now (it is counted). Otherwise post it; the number is how often
     * it was held back since its last post.
     */
    public function admit(string $fingerprint, int $window, int $perMinute): ?int
    {
        return $this->change(function (array &$state) use ($fingerprint, $window, $perMinute) {
            $now = Carbon::now()->getTimestamp();
            $error = $state['errors'][$fingerprint] ?? ['at' => 0, 'held' => 0];
            $error['seen'] = $now;

            if (($state['minute'] ?? null) !== intdiv($now, 60)) {
                $state['minute'] = intdiv($now, 60);
                $state['posts'] = 0;
            }

            $hold = $now - $error['at'] < $window
                || $state['posts'] >= $perMinute
                || $now < ($state['paused_until'] ?? 0);
            $held = $error['held'];
            if ($hold) {
                $error['held']++;
            } else {
                $state['posts']++;
                $error['at'] = $now;
                $error['held'] = 0;
            }
            $state['errors'][$fingerprint] = $error;
            $this->prune($state, $now);

            return $hold ? null : $held;
        });
    }

    /**
     * The post did not reach Slack: keep the error due, and leave Slack alone for a minute so that
     * an outage costs a request one timeout, not one per error.
     */
    public function release(string $fingerprint, int $held): void
    {
        $this->change(function (array &$state) use ($fingerprint, $held) {
            $now = Carbon::now()->getTimestamp();
            $state['paused_until'] = $now + self::PAUSE_SECONDS;
            $state['errors'][$fingerprint] = ['at' => 0, 'held' => $held + 1, 'seen' => $now];
        });
    }

    private function prune(array &$state, int $now): void
    {
        $state['errors'] = array_filter($state['errors'], fn (array $error) => $now - $error['seen'] < self::KEEP_SECONDS);
        if (count($state['errors']) > self::MAX_ERRORS) {
            uasort($state['errors'], fn (array $a, array $b) => $b['seen'] <=> $a['seen']);
            $state['errors'] = array_slice($state['errors'], 0, self::MAX_ERRORS, true);
        }
    }

    private function change(callable $change)
    {
        foreach ($this->paths as $path) {
            $isNew = !file_exists($path);
            if (is_link($path) || !($file = @fopen($path, 'c+'))) {
                continue;
            }
            try {
                if ($isNew) {
                    @chmod($path, 0664);
                }
                if (!flock($file, LOCK_EX)) {
                    continue;
                }
                $state = json_decode((string) stream_get_contents($file), true);
                $state = is_array($state) ? $state : [];
                $result = $change($state);
                $json = (string) json_encode($state);
                if (ftruncate($file, 0) && rewind($file) && @fwrite($file, $json) === strlen($json) && fflush($file)) {
                    return $result;
                }
            } finally {
                fclose($file); // also releases the lock
            }
        }

        return $change(self::$memory);
    }
}
