<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * A job still running after `retry_after` seconds is handed to another worker as if it was lost,
 * so a long backup or a big question change would run twice at once. Laravel's rule: retry_after
 * must be longer than the longest job timeout.
 */
class QueueTimeoutsTest extends TestCase
{
    public function test_the_queue_waits_longer_than_the_longest_job_may_run(): void
    {
        $timeouts = [];
        $longest = 0;
        foreach (glob(app_path('Jobs/*.php')) ?: [] as $file) {
            $class = 'App\\Jobs\\'.basename($file, '.php');
            $this->assertTrue(class_exists($class), $class);
            $defaults = (new \ReflectionClass($class))->getDefaultProperties();
            $timeouts[$class] = (int) ($defaults['timeout'] ?? 0);
            $longest = max($longest, $timeouts[$class]);
        }
        $this->assertGreaterThan(0, $longest, 'the jobs say how long they may run');

        $this->assertGreaterThan($longest, (int) config('queue.connections.database.retry_after'),
            'retry_after must be longer than the longest job: '.json_encode($timeouts));
    }
}
