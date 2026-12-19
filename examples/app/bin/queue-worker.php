#!/usr/bin/env php
<?php

/**
 * Queue worker: runs the jobs of one queue, in its own process (the compose `worker-*` services).
 *
 *   php bin/queue-worker.php orders.intake
 *   php bin/queue-worker.php orders.accept
 *
 * Needs RABBITMQ_URL. Exits after 1000 jobs, or when idle for a minute; the container restarts it, which bounds
 * its memory. Two queues, two processes: they scale and fail apart.
 */

declare(strict_types=1);

use Plumber\RabbitMq\Worker;

// @mago-expect analysis:mixed-assignment
$app = require __DIR__ . '/../bootstrap.php';
assert($app instanceof Plumber\App);

$queue = $argv[1] ?? '';
if ($queue === '' || getenv('RABBITMQ_URL') === false) {
    fwrite(STDERR, "Usage: RABBITMQ_URL=amqp://... php bin/queue-worker.php <queue>\n");
    exit(2);
}

// @mago-expect analysis:mixed-assignment
$worker = $app->container->get(Worker::class);
assert($worker instanceof Worker);
$handled = $worker->run($queue, maxJobs: 1_000, idle: 60.0);
fwrite(STDERR, "{$queue}: {$handled} job(s) handled.\n");
