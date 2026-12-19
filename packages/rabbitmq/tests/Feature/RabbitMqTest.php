<?php

declare(strict_types=1);

use Plumber\App;
use Plumber\Container\Container;
use Plumber\Contract\JobInterface;
use Plumber\RabbitMq\Connection;
use Plumber\RabbitMq\EventPublisher;
use Plumber\RabbitMq\Internal\Publisher;
use Plumber\RabbitMq\Jobs;
use Plumber\RabbitMq\RabbitMq;
use Plumber\RabbitMq\Subscriber;
use Plumber\RabbitMq\Tests\Support\Fixture\Orders\AcceptOrder;
use Plumber\RabbitMq\Tests\Support\Fixture\Orders\IntakeOrder;
use Plumber\RabbitMq\Tests\Support\Fixture\Orders\OrderStore;
use Plumber\RabbitMq\Tests\Support\Fixture\Orders\Webhook;
use Plumber\RabbitMq\Worker;
use Plumber\Tests\Support\RecordingLogger;
use Plumber\Tests\Support\Requests;
use Plumber\Tests\Support\TestApp;
use Plumber\ValueObject\RetryPolicy;

require_once __DIR__ . '/../Support/rabbitmq.php';

final class Recorder
{
    /** @var list<array<array-key, mixed>> */
    public static array $seen = [];
}

final class Record implements JobInterface
{
    public function __invoke(array $payload): void
    {
        Recorder::$seen[] = $payload;
    }
}

final class Explode implements JobInterface
{
    public static int $runs = 0;

    public function __invoke(array $payload): never
    {
        ++self::$runs;

        throw new RuntimeException('boom');
    }
}

beforeEach(function (): void {
    $this->connection = rabbitmqConnection() ?? $this->markTestSkipped(
        'No RabbitMQ: docker compose -f compose.services.yaml up -d --wait',
    );
    Recorder::$seen = [];
    Explode::$runs = 0;
    $this->app = TestApp::make($this->logger = new RecordingLogger());
    $this->app->extend(new RabbitMq(rabbitmqConfig(), new RetryPolicy(maxAttempts: 3, backoffMs: 20)));
    $this->app->container->instance(Connection::class, $this->connection);
    $this->jobs = $this->app->container->get(Jobs::class);
    $this->worker = $this->app->container->get(Worker::class);
    $this->queues = [];
});

afterEach(function (): void {
    if (!isset($this->connection)) {
        return;
    }

    $channel = $this->connection->channel();
    foreach ([
        ...$this->queues,
        'orders.intake',
        'orders.accept',
        'orders.intake.failed',
        'orders.accept.failed',
    ] as $queue) {
        $channel->queue_delete($queue);
    }

    $this->connection->close();
});

it('binds the connection, jobs and worker, shared', function (): void {
    $container = $this->app->container;

    expect($container->get(Jobs::class))
        ->toBe($container->get(Jobs::class))
        ->and($container->get(Worker::class))
        ->toBeInstanceOf(Worker::class);
});

it('runs a dispatched job with its payload', function (): void {
    $this->queues = [$queue = rabbitmqQueueName('jobs')];

    $id = $this->jobs->dispatch(Record::class, ['n' => 1], $queue);

    expect($this->worker->run($queue, maxJobs: 1, idle: 3.0))
        ->toBe(1)
        ->and(Recorder::$seen)
        ->toBe([['n' => 1]])
        ->and($id)
        ->not->toBe('');
});

it('stops when the queue stays empty', function (): void {
    $this->queues = [$queue = rabbitmqQueueName('idle')];

    expect($this->worker->run($queue, idle: 0.3))->toBe(0);
});

it('holds a delayed job back', function (): void {
    $this->queues = [$queue = rabbitmqQueueName('delayed')];
    $this->jobs->dispatch(Record::class, ['late' => true], $queue, delayMs: 400);

    expect($this->worker->run($queue, idle: 0.1))
        ->toBe(0)
        ->and($this->worker->run($queue, maxJobs: 1, idle: 3.0))
        ->toBe(1)
        ->and(Recorder::$seen)
        ->toBe([['late' => true]]);
    $this->connection->channel()->queue_delete("{$queue}.delay.400");
});

it('retries a failing job with backoff, then parks it in the failed queue', function (): void {
    $this->queues = [$queue = rabbitmqQueueName('flaky'), "{$queue}.failed"];
    $this->jobs->dispatch(Explode::class, [], $queue);

    // Three runs in total (maxAttempts), two retries through the delay queues (20 ms, then 40 ms).
    expect($this->worker->run($queue, maxJobs: 3, idle: 3.0))
        ->toBe(3)
        ->and(Explode::$runs)
        ->toBe(3)
        ->and($this->logger->records)
        ->not->toBeEmpty();

    [$message] = $this->connection->channel()->basic_get("{$queue}.failed", true) === null ? [null] : [true];
    expect($message)->toBeTrue();
    $this->connection->channel()->queue_delete("{$queue}.delay.100");
});

it('counts a redelivered job as a crashed run: at the last attempt it is parked, the handler untouched', function (): void {
    $this->queues = [$queue = rabbitmqQueueName('crash'), "{$queue}.failed"];
    new Publisher($this->connection)->publish([
        'id' => 'j-1',
        'job' => Explode::class,
        'payload' => [],
        'queue' => $queue,
        'attempts' => 2,
    ]);
    rabbitmqRedeliver($this->connection, $queue);

    expect($this->worker->run($queue, maxJobs: 1, idle: 3.0))
        ->toBe(1)
        ->and(Explode::$runs)
        ->toBe(0)
        ->and(json_decode($this->connection->channel()->basic_get("{$queue}.failed", true)?->getBody() ?? '', true))
        ->toMatchArray(['id' => 'j-1', 'attempts' => 3]);
});

it('republishes a redelivered job with one more attempt, without running it', function (): void {
    $this->queues = [$queue = rabbitmqQueueName('crash-retry'), "{$queue}.failed"];
    new Publisher($this->connection)->publish([
        'id' => 'j-2',
        'job' => Explode::class,
        'payload' => [],
        'queue' => $queue,
        'attempts' => 0,
    ]);
    rabbitmqRedeliver($this->connection, $queue);

    expect($this->worker->run($queue, maxJobs: 1, idle: 3.0))
        ->toBe(1)
        ->and(Explode::$runs)
        ->toBe(0);

    // Back through the 20 ms delay queue, one attempt heavier: now it runs.
    expect($this->worker->run($queue, maxJobs: 1, idle: 3.0))
        ->toBe(1)
        ->and(Explode::$runs)
        ->toBe(1);
    $this->connection->channel()->queue_delete("{$queue}.delay.100");
});

it('refuses to dispatch a class that is not a job', function (): void {
    expect(fn() => $this->jobs->dispatch(ArrayObject::class))
        ->toThrow(InvalidArgumentException::class, 'ArrayObject is not a job: implement Plumber\\Contract\\JobInterface.');
});

it('parks a message naming a class that is not a job, without asking the container for it', function (): void {
    $this->queues = [$queue = rabbitmqQueueName('bad'), "{$queue}.failed"];
    $container = new class implements Psr\Container\ContainerInterface {
        /** @var list<string> */
        public array $asked = [];

        public function get(string $id): mixed
        {
            $this->asked[] = $id;

            return new ArrayObject();
        }

        public function has(string $id): bool
        {
            return true;
        }
    };
    new Publisher($this->connection)->publish(['id' => 'x', 'job' => ArrayObject::class, 'payload' => [], 'queue' => $queue, 'attempts' => 0]);
    $worker = new Worker($this->connection, $container, $this->logger, new RetryPolicy(maxAttempts: 1));

    expect($worker->run($queue, maxJobs: 1, idle: 3.0))->toBe(1)
        ->and($container->asked)->toBe([])
        ->and(json_decode($this->connection->channel()->basic_get("{$queue}.failed", true)?->getBody() ?? '', true))
        ->toMatchArray(['id' => 'x', 'error' => 'ArrayObject is not a job: it does not implement Plumber\\Contract\\JobInterface.']);
});

it('caps the delay of a retry at maxBackoffMs, however many attempts came before', function (): void {
    $this->queues = [$queue = rabbitmqQueueName('cap'), "{$queue}.delay.2000"];
    new Publisher($this->connection)->publish(['id' => 'c', 'job' => Explode::class, 'payload' => [], 'queue' => $queue, 'attempts' => 24]);
    $worker = new Worker(
        $this->connection,
        $this->app->container,
        $this->logger,
        new RetryPolicy(maxAttempts: 100, backoffMs: 1_000, maxBackoffMs: 2_000),
    );

    expect($worker->run($queue, maxJobs: 1, idle: 3.0))->toBe(1)
        ->and(json_decode($this->connection->channel()->basic_get("{$queue}.delay.2000", true)?->getBody() ?? '', true))
        ->toMatchArray(['id' => 'c', 'attempts' => 25]);
});

it('keeps a connection the app bound before extend(), and hands it to Jobs and Worker', function (): void {
    $app = TestApp::make();
    $app->container->instance(Connection::class, $this->connection);
    $app->extend(new RabbitMq('amqp://nobody:nothing@127.0.0.1:1'));
    $this->queues = [$queue = rabbitmqQueueName('mine')];

    $app->container->get(Jobs::class)->dispatch(Record::class, ['n' => 7], $queue);

    expect($app->container->get(Connection::class))->toBe($this->connection)
        ->and($app->container->get(Worker::class)->run($queue, maxJobs: 1, idle: 3.0))->toBe(1)
        ->and(Recorder::$seen)->toBe([['n' => 7]]);
});

it('publishes events to a topic exchange and a subscriber hears the ones it bound', function (): void {
    $this->queues = [$queue = rabbitmqQueueName('events')];
    $subscriber = new Subscriber($this->connection);
    // Declare and bind first: a topic exchange drops what no queue wants yet.
    expect($subscriber->run($queue, 'Plumber.RabbitMq.#', static fn() => null, idle: 0.2))->toBe(0);

    $publisher = $this->app->container->make(EventPublisher::class);
    $publisher(new \Plumber\RabbitMq\Tests\Support\Fixture\Orders\OrderAccepted('temu', 'T-1', 9.5));

    $heard = [];
    $count = $subscriber->run(
        $queue,
        'Plumber.RabbitMq.#',
        static function (string $event, array $data) use (&$heard): void {
            $heard[] = [$event, $data];
        },
        maxEvents: 1,
        idle: 3.0,
    );

    expect($count)
        ->toBe(1)
        ->and($heard)
        ->toBe([[
            \Plumber\RabbitMq\Tests\Support\Fixture\Orders\OrderAccepted::class,
            ['marketplace' => 'temu', 'externalId' => 'T-1', 'total' => 9.5],
        ]]);
});

it('parks an event whose callback throws and keeps listening', function (): void {
    $this->queues = [$queue = rabbitmqQueueName('poison'), "{$queue}.failed"];
    $subscriber = new Subscriber($this->connection);
    $subscriber->run($queue, '#', static fn() => null, idle: 0.2);
    $this->app->container->make(EventPublisher::class)(new stdClass());

    expect($subscriber->run($queue, '#', static fn() => throw new RuntimeException('no'), maxEvents: 1, idle: 3.0))->toBe(1);
    expect($this->connection->channel()->basic_get($queue))->toBeNull()
        ->and($this->connection->channel()->basic_get("{$queue}.failed", true))->not->toBeNull();
});

it('parks an event whose callback fails with a message that is not UTF-8, once, and keeps listening', function (): void {
    $this->queues = [$queue = rabbitmqQueueName('cut'), "{$queue}.failed"];
    $subscriber = new Subscriber($this->connection);
    $subscriber->run($queue, '#', static fn() => null, idle: 0.2);
    $this->app->container->make(EventPublisher::class)(new stdClass());
    $runs = 0;
    // A listener quoting user input cut mid-character: 'é' is two bytes, substr() keeps the first.
    $listener = static function () use (&$runs): never {
        ++$runs;

        throw new RuntimeException('Unknown SKU ' . substr('aé', 0, 2));
    };

    expect($subscriber->run($queue, '#', $listener, maxEvents: 1, idle: 3.0))->toBe(1)
        ->and($runs)->toBe(1)
        ->and($this->connection->channel()->basic_get($queue))->toBeNull()
        ->and(json_decode($this->connection->channel()->basic_get("{$queue}.failed", true)?->getBody() ?? '', true))
        ->toMatchArray(['error' => "RuntimeException: Unknown SKU a\u{FFFD}"]);
});

it('parks a job that fails with a message that is not UTF-8 with its error, not as a crashed run', function (): void {
    $this->queues = [$queue = rabbitmqQueueName('cut-job'), "{$queue}.failed"];
    $this->app->container->instance(Explode::class, new class implements JobInterface {
        public function __invoke(array $payload): never
        {
            ++Explode::$runs;

            throw new RuntimeException('Unknown SKU ' . substr('aé', 0, 2));
        }
    });
    $this->jobs->dispatch(Explode::class, [], $queue);
    $worker = new Worker($this->connection, $this->app->container, $this->logger, new RetryPolicy(maxAttempts: 1));

    expect($worker->run($queue, maxJobs: 1, idle: 3.0))->toBe(1)
        ->and(Explode::$runs)->toBe(1)
        ->and(json_decode($this->connection->channel()->basic_get("{$queue}.failed", true)?->getBody() ?? '', true))
        ->toMatchArray(['error' => "RuntimeException: Unknown SKU a\u{FFFD}", 'attempts' => 1]);
});

it('reconnects after the connection is closed', function (): void {
    $first = $this->connection->channel();
    $this->connection->close();

    expect($this->connection->channel())->not->toBe($first);
});

describe('order intake from marketplaces', function (): void {
    it('accepts the webhook fast, then intake and acceptance run as separate queued stages', function (): void {
        $store = new OrderStore();
        $app = $this->app;
        $app->container->instance(OrderStore::class, $store);
        $app->post('/webhooks/{marketplace}', Webhook::class);
        $subscriber = new Subscriber($this->connection);
        $this->queues = ['warehouse.orders'];
        $subscriber->run('warehouse.orders', '#.OrderAccepted', static fn() => null, idle: 0.2);

        $webhooks = [
            ['temu', ['parent_order_sn' => 'PO-1', 'amount' => '19.90']],
            ['kaufland', ['id_order' => 'K-7', 'price_cents' => 4_590]],
            ['woocommerce', ['id' => 301, 'total' => '12.00']],
            ['temu', ['parent_order_sn' => 'PO-1', 'amount' => '19.90']], // the marketplace retried
        ];
        foreach ($webhooks as [$marketplace, $body]) {
            $response = $app->handle(Requests::json('POST', "/webhooks/{$marketplace}", $body));
            // Answered before any order logic ran: nothing is stored yet.
            expect($response->getStatusCode())->toBe(200);
        }

        expect($store->received)->toBe([]);

        // Stage 2: intake. Four webhooks, three distinct orders, one duplicate swallowed.
        expect($app->container->make(Worker::class)->run('orders.intake', maxJobs: 4, idle: 3.0))
            ->toBe(4)
            ->and(array_keys($store->received))
            ->toBe(['temu:PO-1', 'kaufland:K-7', 'woocommerce:301'])
            ->and($store->duplicates)
            ->toBe(1)
            ->and($store->accepted)
            ->toBe([]);

        // Stage 3: acceptance, which announces each accepted order as an event.
        expect($app->container->make(Worker::class)->run('orders.accept', maxJobs: 3, idle: 3.0))
            ->toBe(3)
            ->and($store->accepted)
            ->toBe(['temu:PO-1', 'kaufland:K-7', 'woocommerce:301']);

        $heard = [];
        $subscriber->run(
            'warehouse.orders',
            '#.OrderAccepted',
            static function (string $event, array $data) use (&$heard): void {
                $heard[] = "{$data['marketplace']}:{$data['externalId']}";
            },
            maxEvents: 3,
            idle: 3.0,
        );

        expect($heard)->toBe(['temu:PO-1', 'kaufland:K-7', 'woocommerce:301']);
    });

    it('keeps a poison payload out of the way: retried, then parked, the rest still flows', function (): void {
        $store = new OrderStore();
        $this->app->container->instance(OrderStore::class, $store);
        $this->app->post('/webhooks/{marketplace}', Webhook::class);
        $this->app->handle(Requests::json('POST', '/webhooks/kaufland', ['id_order' => 'K-9', 'price_cents' => 'abc']));
        $this->app->handle(Requests::json('POST', '/webhooks/kaufland', ['id_order' => 'K-8', 'price_cents' => 100]));

        $worker = new Worker(
            $this->connection,
            $this->app->container,
            $this->logger,
            new RetryPolicy(maxAttempts: 2, backoffMs: 20),
        );
        $handled = $worker->run('orders.intake', maxJobs: 3, idle: 3.0);

        expect($handled)
            ->toBe(3) // the malformed order twice, the good one once
            ->and(array_keys($store->received))
            ->toBe(['kaufland:K-8'])
            ->and($this->connection->channel()->basic_get('orders.intake.failed', true))
            ->not->toBeNull();
        $this->connection->channel()->queue_delete('orders.intake.delay.100');
    });
});

it('parks a message that is not a job envelope and keeps going', function (): void {
    $this->queues = [$queue = rabbitmqQueueName('junk'), "{$queue}.failed"];
    $channel = $this->connection->channel();
    $channel->queue_declare($queue, durable: true, auto_delete: false);
    foreach (['not json', '{}'] as $body) {
        $channel->basic_publish(new PhpAmqpLib\Message\AMQPMessage($body), '', $queue);
    }
    $channel->wait_for_pending_acks();

    expect($this->worker->run($queue, maxJobs: 2, idle: 3.0))
        ->toBe(2)
        ->and($channel->basic_get("{$queue}.failed", true))
        ->not->toBeNull()->and($channel->basic_get("{$queue}.failed", true))
        ->not->toBeNull()->and($this->logger->records ?? true)
        ->not->toBeEmpty();
});

it('parks a message with a negative attempt count without running it, redelivered or not', function (int $attempts, bool $redelivered): void {
    $this->queues = [$queue = rabbitmqQueueName('negative'), "{$queue}.failed"];
    $body = json_encode(['id' => 'n', 'job' => Explode::class, 'payload' => [], 'queue' => $queue, 'attempts' => $attempts]);
    $channel = $this->connection->channel();
    $channel->queue_declare($queue, false, true, false, false);
    $channel->basic_publish(new PhpAmqpLib\Message\AMQPMessage($body), '', $queue);
    $channel->wait_for_pending_acks();
    $redelivered && rabbitmqRedeliver($this->connection, $queue);

    expect($this->worker->run($queue, maxJobs: 1, idle: 3.0))->toBe(1)
        ->and(Explode::$runs)->toBe(0)
        ->and(json_decode($channel->basic_get("{$queue}.failed", true)?->getBody() ?? '', true))
        ->toMatchArray(['queue' => $queue, 'raw' => base64_encode($body)]);
})->with([
    'minus one' => [-1, false],
    'PHP_INT_MIN' => [PHP_INT_MIN, false],
    'minus one, redelivered' => [-1, true],
]);

it('parks a message it could not publish again, a number JSON cannot hold, without running it', function (): void {
    $this->queues = [$queue = rabbitmqQueueName('inf'), "{$queue}.failed"];
    // 1e400 decodes to INF, which json_encode() refuses: the retry would throw after the job ran, and the broker
    // would hand the message back to the head of the queue, for ever.
    $body = '{"id":"i","job":' . json_encode(Explode::class) . ',"payload":{"total":1e400},"queue":"' . $queue . '","attempts":0}';
    $channel = $this->connection->channel();
    $channel->queue_declare($queue, false, true, false, false);
    $channel->basic_publish(new PhpAmqpLib\Message\AMQPMessage($body), '', $queue);
    $channel->wait_for_pending_acks();

    expect($this->worker->run($queue, maxJobs: 1, idle: 3.0))->toBe(1)
        ->and(Explode::$runs)->toBe(0)
        ->and(json_decode($channel->basic_get("{$queue}.failed", true)?->getBody() ?? '', true))
        ->toMatchArray(['raw' => base64_encode($body)]);
});

it('retries and parks in the queue it consumed, whatever queue the message names', function (string $named): void {
    $this->queues = [$queue = rabbitmqQueueName('steer'), "{$queue}.failed", "{$queue}.delay.100"];
    str_starts_with($named, 'amq.') || array_push($this->queues, $named, "{$named}.failed", "{$named}.delay.100");
    new Publisher($this->connection)->publish(['id' => 's', 'job' => Explode::class, 'payload' => [], 'queue' => $queue, 'attempts' => 0]);
    $channel = $this->connection->channel();
    $message = $channel->basic_get($queue) ?? throw new RuntimeException('Nothing published.');
    $message->ack();
    $channel->basic_publish(new PhpAmqpLib\Message\AMQPMessage(str_replace(
        json_encode($queue),
        json_encode($named),
        $message->getBody(),
    )), '', $queue);
    $channel->wait_for_pending_acks();
    $worker = new Worker($this->connection, $this->app->container, $this->logger, new RetryPolicy(maxAttempts: 2, backoffMs: 20));

    expect($worker->run($queue, maxJobs: 2, idle: 3.0))->toBe(2)
        ->and(Explode::$runs)->toBe(2)
        ->and(json_decode($this->connection->channel()->basic_get("{$queue}.failed", true)?->getBody() ?? '', true))
        ->toMatchArray(['id' => 's', 'queue' => $queue, 'attempts' => 2]);
})->with([
    'another queue' => [rabbitmqQueueName('elsewhere')],
    'a reserved amq. name' => ['amq.forged'],
]);

it('parks a message naming a class that is not a job in the queue it consumed', function (): void {
    $this->queues = [$queue = rabbitmqQueueName('bad-steer'), "{$queue}.failed"];
    $channel = $this->connection->channel();
    $channel->queue_declare($queue, false, true, false, false);
    $channel->basic_publish(new PhpAmqpLib\Message\AMQPMessage(json_encode([
        'id' => 'b',
        'job' => ArrayObject::class,
        'payload' => [],
        'queue' => 'amq.forged',
        'attempts' => 0,
    ])), '', $queue);
    $channel->wait_for_pending_acks();

    expect($this->worker->run($queue, maxJobs: 1, idle: 3.0))->toBe(1)
        ->and(json_decode($channel->basic_get("{$queue}.failed", true)?->getBody() ?? '', true))
        ->toMatchArray(['id' => 'b', 'queue' => $queue]);
});

it('rounds a delay of a second or more up to the whole second', function (): void {
    $this->queues = [$queue = rabbitmqQueueName('bucket'), "{$queue}.delay.2000"];
    $this->jobs->dispatch(Record::class, [], $queue, delayMs: 1_001);

    expect($this->connection->channel()->queue_declare("{$queue}.delay.2000", passive: true))->not->toBeNull();
});

it('reconnects once when the connection died while idle', function (): void {
    $this->queues = [$queue = rabbitmqQueueName('stale')];
    $this->jobs->dispatch(Record::class, ['n' => 1], $queue);
    $this->connection->channel()->getConnection()->close();

    $this->jobs->dispatch(Record::class, ['n' => 2], $queue);

    expect($this->worker->run($queue, maxJobs: 2, idle: 3.0))->toBe(2);
});
