<?php

declare(strict_types=1);

namespace Plumber\Contract;

/**
 * A queued job: the class plumberphp/redis and plumberphp/rabbitmq dispatch by name and their workers run. A worker
 * builds it through the container, so its services are constructor parameters; the payload is the JSON-safe array
 * given to dispatch(). Delivery is at least once, so a job must be idempotent. Throw to fail the attempt: the queue
 * retries it with a backoff, then parks it with the failed ones.
 */
interface JobInterface
{
    /**
     * A job can't narrow the parameter (`array{order: int}`): a parameter type may only widen. Name the shape it
     * dispatches with a `@var` on the first line instead.
     *
     * @param array<array-key, mixed> $payload
     */
    public function __invoke(array $payload): void;
}
