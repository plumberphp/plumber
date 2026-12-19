<?php

declare(strict_types=1);

namespace Plumber\RabbitMq\Tests\Feature\SkillExamples;

use ArrayObject;
use InvalidArgumentException;
use Plumber\Contract\JobInterface;
use Plumber\Events\Events;
use Plumber\RabbitMq\Connection;
use Plumber\RabbitMq\EventPublisher;
use Plumber\RabbitMq\Jobs;
use Plumber\RabbitMq\RabbitMq;
use Plumber\RabbitMq\Subscriber;
use Plumber\RabbitMq\Worker;
use Plumber\Tests\Support\RecordingLogger;
use Plumber\Tests\Support\TestApp;
use Plumber\ValueObject\RetryPolicy;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;

require_once __DIR__ . '/../Support/rabbitmq.php';

// The samples of packages/rabbitmq/skills/plumber-rabbitmq/SKILL.md, run against the broker of compose.services.yaml.
// Change a sample there and change it here.

final class Mailer
{
    /** @var list<int> */
    public array $sent = [];
}

final readonly class SendInvoice implements JobInterface
{
    public function __construct(
        private Mailer $mailer,
    ) {}

    #[\Override]
    public function __invoke(array $payload): void
    {
        /** @var array{order: int} $payload */
        $this->mailer->sent[] = $payload['order'];
    }
}

final readonly class AlwaysFails implements JobInterface
{
    #[\Override]
    public function __invoke(array $payload): never
    {
        throw new RuntimeException('boom');
    }
}

final readonly class OrderAccepted
{
    public function __construct(
        public string $externalId,
        public float $total,
    ) {}
}

beforeEach(function (): void {
    $this->connection = rabbitmqConnection() ?? $this->markTestSkipped(
        'No RabbitMQ: docker compose -f compose.services.yaml up -d --wait',
    );
    $this->mailer = new Mailer();
    $this->app = TestApp::make(new RecordingLogger());
    $this->app->container->instance(Connection::class, $this->connection);
    $this->app->container->instance(Mailer::class, $this->mailer);
    $this->app->extend(new RabbitMq(rabbitmqConfig(), new RetryPolicy(maxAttempts: 2, backoffMs: 20, maxBackoffMs: 100)));
    $this->queues = [];
});

afterEach(function (): void {
    if (!isset($this->connection)) {
        return;
    }

    $channel = $this->connection->channel();
    foreach ($this->queues as $queue) {
        $channel->queue_delete($queue);
    }

    $this->connection->close();
});

describe('plumber-rabbitmq skill: jobs', function (): void {
    it('dispatches a job and runs it in a worker built from the container', function (): void {
        $this->queues = [$queue = rabbitmqQueueName('skill')];
        $jobs = $this->app->container->get(Jobs::class);

        $jobs->dispatch(SendInvoice::class, ['order' => 7], queue: $queue, delayMs: 0);
        $worker = $this->app->container->get(Worker::class);

        expect($worker->run($queue, maxJobs: 1_000, idle: 1.0))
            ->toBe(1)
            ->and($this->mailer->sent)
            ->toBe([7]);
    });

    it('refuses a class that is not a job', function (): void {
        $jobs = $this->app->container->get(Jobs::class);

        expect(static fn() => $jobs->dispatch(ArrayObject::class))->toThrow(InvalidArgumentException::class);
    });

    it('retries a failing job, then parks it in <queue>.failed', function (): void {
        $this->queues = [$queue = rabbitmqQueueName('skill-fail'), "{$queue}.failed", "{$queue}.delay.100"];
        $this->app->container->get(Jobs::class)->dispatch(AlwaysFails::class, [], $queue);

        $handled = $this->app->container->get(Worker::class)->run($queue, maxJobs: 2, idle: 3.0);
        $parked = $this->connection->channel()->basic_get("{$queue}.failed", true);

        expect($handled)
            ->toBe(2)
            ->and($parked)
            ->not->toBeNull();
    });
});

describe('plumber-rabbitmq skill: events', function (): void {
    it('publishes an event through EventPublisher and a subscriber bound to #.OrderAccepted hears it', function (): void {
        $this->queues = [$queue = rabbitmqQueueName('skill-events')];
        $this->app->extend(new Events()->listen(OrderAccepted::class, EventPublisher::class));
        $subscriber = new Subscriber($this->connection);
        // Declare and bind first: a topic exchange drops what no queue wants yet.
        $subscriber->run($queue, '#.OrderAccepted', static fn() => null, idle: 0.2);

        $this->app->container->get(EventDispatcherInterface::class)->dispatch(new OrderAccepted('T-1', 9.5));

        $heard = [];
        $count = $subscriber->run(
            $queue,
            '#.OrderAccepted',
            static function (string $event, array $data) use (&$heard): void {
                $heard[] = [$event, $data];
            },
            maxEvents: 1,
            idle: 3.0,
        );

        expect($count)
            ->toBe(1)
            ->and($heard)
            ->toBe([[OrderAccepted::class, ['externalId' => 'T-1', 'total' => 9.5]]]);
    });

    it('parks an event whose callback throws in <queue>.failed and goes on', function (): void {
        $this->queues = [$queue = rabbitmqQueueName('skill-poison'), "{$queue}.failed"];
        $this->app->extend(new Events()->listen(OrderAccepted::class, EventPublisher::class));
        $subscriber = new Subscriber($this->connection);
        $subscriber->run($queue, '#.OrderAccepted', static fn() => null, idle: 0.2);
        $this->app->container->get(EventDispatcherInterface::class)->dispatch(new OrderAccepted('T-2', 1.0));

        $count = $subscriber->run(
            $queue,
            '#.OrderAccepted',
            static fn() => throw new RuntimeException('no'),
            maxEvents: 1,
            idle: 3.0,
        );

        expect($count)
            ->toBe(1)
            ->and($this->connection->channel()->basic_get("{$queue}.failed", true))
            ->not->toBeNull();
    });
});
