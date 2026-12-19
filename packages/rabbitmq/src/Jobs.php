<?php

declare(strict_types=1);

namespace Plumber\RabbitMq;

use InvalidArgumentException;
use JsonException;
use Plumber\Contract\JobInterface;
use Plumber\RabbitMq\Internal\Publisher;
use Symfony\Component\Uid\Uuid;

/**
 * Puts jobs on durable queues. A job is a JobInterface class the container builds, plus a JSON payload it is called
 * with; the message is persistent, so it survives a broker restart. A delayed job waits in `<queue>.delay.<ms>`: a
 * delay rounds up to 100 ms below a second, to the whole second above.
 */
final readonly class Jobs
{
    private Publisher $publisher;

    public function __construct(Connection $connection)
    {
        $this->publisher = new Publisher($connection);
    }

    /**
     * @param class-string<JobInterface> $job built by the container and called with $payload, in a worker
     * @param array<array-key, mixed> $payload must be JSON-encodable
     *
     * @return string the job id
     *
     * @throws InvalidArgumentException when $job is not a JobInterface class.
     * @throws JsonException when the payload is not JSON-encodable.
     */
    public function dispatch(string $job, array $payload = [], string $queue = 'default', int $delayMs = 0): string
    {
        if (!is_a($job, JobInterface::class, allow_string: true)) {
            throw new InvalidArgumentException("{$job} is not a job: implement " . JobInterface::class . '.');
        }

        $id = Uuid::v7()->toRfc4122();
        $this->publisher->publish([
            'id' => $id,
            'job' => $job,
            'payload' => $payload,
            'queue' => $queue,
            'attempts' => 0,
        ], $delayMs);

        return $id;
    }
}
