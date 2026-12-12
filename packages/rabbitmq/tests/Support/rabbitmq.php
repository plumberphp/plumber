<?php

declare(strict_types=1);

use Plumber\RabbitMq\Connection;
use Plumber\RabbitMq\ValueObject\Config;

function rabbitmqConfig(): Config
{
    return Config::fromDsn(getenv('RABBITMQ_URL') ?: 'amqp://plumber:plumber@127.0.0.1:55672');
}

/** A connection to the test broker (compose.services.yaml), or null when none answers: those tests are skipped. */
function rabbitmqConnection(): ?Connection
{
    static $available = null;
    $config = rabbitmqConfig();
    $available ??= @fsockopen($config->host, $config->port, timeout: 0.5) !== false;

    return $available ? new Connection($config) : null;
}

function rabbitmqQueueName(string $stem): string
{
    return 'test.' . $stem . '.' . bin2hex(random_bytes(4));
}
