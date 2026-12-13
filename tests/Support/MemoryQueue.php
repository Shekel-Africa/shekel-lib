<?php

namespace Shekel\ShekelLib\Tests\Support;

use Illuminate\Contracts\Queue\Job as JobContract;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\Jobs\Job;
use Illuminate\Queue\Queue;

/**
 * An async (non-sync) queue held in memory, for running jobs through the real Worker in tests.
 * Register with: Queue::extend('memory', fn () => new MemoryQueueConnector()).
 */
class MemoryQueueConnector implements ConnectorInterface
{
    public function connect(array $config)
    {
        return new MemoryQueue();
    }
}

class MemoryQueue extends Queue implements QueueContract
{
    public static array $jobs = [];

    public function size($queue = null)
    {
        return count(self::$jobs);
    }

    public function push($job, $data = '', $queue = null)
    {
        return $this->pushRaw($this->createPayload($job, $queue ?? 'default', $data), $queue);
    }

    public function pushRaw($payload, $queue = null, array $options = [])
    {
        self::$jobs[] = $payload;

        return count(self::$jobs);
    }

    public function later($delay, $job, $data = '', $queue = null)
    {
        return $this->push($job, $data, $queue);
    }

    public function pop($queue = null)
    {
        $payload = array_shift(self::$jobs);

        return $payload === null ? null : new MemoryJob($this->container, $payload, $this->connectionName, $queue ?? 'default');
    }
}

class MemoryJob extends Job implements JobContract
{
    public function __construct($container, private string $payload, $connectionName, $queue)
    {
        $this->container = $container;
        $this->connectionName = $connectionName;
        $this->queue = $queue;
    }

    public function getJobId()
    {
        return $this->payload()['uuid'] ?? 'memory';
    }

    public function getRawBody()
    {
        return $this->payload;
    }

    public function attempts()
    {
        return 1;
    }
}
