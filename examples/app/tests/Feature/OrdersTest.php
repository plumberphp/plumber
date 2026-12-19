<?php

declare(strict_types=1);

use App\Extension\RateLimit\Store\RedisRateLimitStore;
use App\Extension\Webhooks\Contract\SeenSetInterface as SeenSet;
use App\Extension\Webhooks\Store\RedisSeenSet;
use App\Order\Entity\Order;
use App\Order\Enum\{Marketplace, OrderStatus};
use App\Order\Repository\RedisOrderRepository;
use Plumber\{RabbitMq\Worker, Tests\Support\Requests};
use Predis\Client;

require_once __DIR__ . '/ExampleAppTest.php';

function ordersWebhook(Plumber\App $app, string $marketplace, array $body): Psr\Http\Message\ResponseInterface
{
    return exampleSend($app, Requests::json('POST', "/webhooks/orders/{$marketplace}", $body));
}

function ordersServiceUp(string $url): bool
{
    $parts = parse_url($url);

    return @fsockopen($parts['host'] ?? '', $parts['port'] ?? 0, timeout: 0.5) !== false;
}

afterEach(function (): void {
    putenv('REDIS_URL');
    putenv('RABBITMQ_URL');
});

describe('order intake, inline (no RABBITMQ_URL)', function (): void {
    it('answers 202 and has the order accepted', function (): void {
        $app = exampleApp();

        $response = ordersWebhook($app, 'woocommerce', ['id' => 301, 'total' => '12.00']);

        expect($response->getStatusCode())->toBe(202);
        expect(Requests::decode(exampleSend($app, Requests::make('GET', '/orders/woocommerce/301'))))
            ->toBe(['marketplace' => 'woocommerce', 'id' => '301', 'total' => 12.0, 'status' => 'accepted']);
    });

    it('reads each marketplace in its own shape', function (string $marketplace, array $body, string $id, float $total): void {
        $app = exampleApp();
        ordersWebhook($app, $marketplace, $body);

        expect(Requests::decode(exampleSend($app, Requests::make('GET', "/orders/{$marketplace}/{$id}"))))
            ->toMatchArray(['id' => $id, 'total' => $total]);
    })->with([
        'temu' => ['temu', ['parent_order_sn' => 'PO-1', 'amount' => '19.90'], 'PO-1', 19.9],
        'kaufland' => ['kaufland', ['id_order' => 'K-7', 'price_cents' => 4_590], 'K-7', 45.9],
    ]);

    it('takes a webhook that is sent twice once', function (): void {
        $app = exampleApp();
        $body = ['id' => 5, 'total' => '3.00'];

        expect(ordersWebhook($app, 'woocommerce', $body)->getStatusCode())->toBe(202)
            ->and(ordersWebhook($app, 'woocommerce', $body)->getStatusCode())->toBe(202);
    });

    it('answers 404 for an unknown marketplace or order, and 422 for a payload missing its fields', function (): void {
        $app = exampleApp();

        expect(ordersWebhook($app, 'amazon', ['id' => 1])->getStatusCode())->toBe(404)
            ->and(exampleSend($app, Requests::make('GET', '/orders/temu/nope'))->getStatusCode())->toBe(404)
            ->and(ordersWebhook($app, 'temu', ['amount' => '1'])->getStatusCode())->toBe(422);
    });
});

describe('with Redis', function (): void {
    beforeEach(function (): void {
        $this->url = getenv('REDIS_URL') ?: 'redis://127.0.0.1:56379/15';
        ordersServiceUp($this->url) || $this->markTestSkipped('No Redis: docker compose -f compose.services.yaml up -d --wait');
        $this->redis = new Client($this->url);
        $this->prefix = 'test:' . bin2hex(random_bytes(4)) . ':';
    });

    afterEach(function (): void {
        if (!isset($this->redis)) {
            return; // the test was skipped: no server, no client
        }

        $keys = $this->redis->keys($this->prefix . '*');
        $keys === [] || $this->redis->del($keys);
    });

    it('stores an order once: the second receive loses the SET NX', function (): void {
        $orders = new RedisOrderRepository($this->redis, $this->prefix);
        $order = new Order(Marketplace::Temu, 'PO-9', 9.5);

        expect($orders->receive($order))->toBeTrue()
            ->and($orders->receive($order))->toBeFalse()
            ->and($orders->find(Marketplace::Temu, 'PO-9')?->status)->toBe(OrderStatus::Received);

        $orders->save($order->accepted());

        expect($orders->find(Marketplace::Temu, 'PO-9')?->status)->toBe(OrderStatus::Accepted)
            ->and($orders->find(Marketplace::Temu, 'missing'))->toBeNull();
    });

    it('counts rate limit hits per window and lets the key expire', function (): void {
        $store = new RedisRateLimitStore($this->redis, window: 1, prefix: $this->prefix);

        expect($store->hit('key', 100))->toBe(1)
            ->and($store->hit('key', 100))->toBe(2)
            ->and($store->hit('key', 160))->toBe(1)
            ->and($this->redis->ttl("{$this->prefix}key:100"))->toBeGreaterThan(0);
    });

    it('takes a webhook id once, and keeps it KEEP_SECONDS', function (): void {
        $seen = new RedisSeenSet($this->redis, $this->prefix);

        expect($seen->add('msg_1', 1_000))->toBeTrue()
            ->and($seen->add('msg_1', 1_030))->toBeFalse()
            ->and($seen->add('MSG_1', 1_030))->toBeTrue()
            ->and($this->redis->ttl("{$this->prefix}msg_1"))->toBeGreaterThan(SeenSet::KEEP_SECONDS - 60)
            ->toBeLessThanOrEqual(SeenSet::KEEP_SECONDS);

        $seen->forget('msg_1');

        expect($seen->add('msg_1', 1_031))->toBeTrue();
    });

    it('runs the whole app on Redis', function (): void {
        putenv("REDIS_URL={$this->url}");
        $app = exampleApp();

        expect(ordersWebhook($app, 'woocommerce', ['id' => 777, 'total' => '1.00'])->getStatusCode())->toBe(202)
            ->and(Requests::decode(exampleSend($app, Requests::make('GET', '/orders/woocommerce/777')))['status'])->toBe('accepted');
        $this->redis->del(['example:order:woocommerce:777']);
    });
});

describe('with RabbitMQ', function (): void {
    beforeEach(function (): void {
        $this->url = getenv('RABBITMQ_URL') ?: 'amqp://plumber:plumber@127.0.0.1:55672';
        ordersServiceUp($this->url) || $this->markTestSkipped('No RabbitMQ: docker compose -f compose.services.yaml up -d --wait');
        putenv("RABBITMQ_URL={$this->url}");
        $this->app = exampleApp();
        $this->external = 'Q-' . bin2hex(random_bytes(3));
    });

    afterEach(function (): void {
        if (!isset($this->app)) {
            return; // the test was skipped: no broker, no app
        }

        $channel = $this->app->container->get(Plumber\RabbitMq\Connection::class)->channel();
        foreach (['orders.intake', 'orders.accept', 'orders.intake.failed', 'orders.accept.failed'] as $queue) {
            $channel->queue_delete($queue);
        }
    });

    it('queues the webhook, then intake and acceptance run as separate worker stages', function (): void {
        $response = ordersWebhook($this->app, 'woocommerce', ['id' => $this->external, 'total' => '8.00']);
        $worker = $this->app->container->get(Worker::class);

        expect($response->getStatusCode())->toBe(202)
            // Nothing happened yet: the order is not even stored.
            ->and(exampleSend($this->app, Requests::make('GET', "/orders/woocommerce/{$this->external}"))->getStatusCode())->toBe(404)
            ->and($worker->run('orders.intake', maxJobs: 1, idle: 3.0))->toBe(1)
            ->and(Requests::decode(exampleSend($this->app, Requests::make('GET', "/orders/woocommerce/{$this->external}")))['status'])->toBe('received')
            ->and($worker->run('orders.accept', maxJobs: 1, idle: 3.0))->toBe(1)
            ->and(Requests::decode(exampleSend($this->app, Requests::make('GET', "/orders/woocommerce/{$this->external}")))['status'])->toBe('accepted');
    });

    it('parks a payload it cannot read, and goes on with the next order', function (): void {
        ordersWebhook($this->app, 'kaufland', ['id_order' => 'K-bad']); // no price_cents
        ordersWebhook($this->app, 'woocommerce', ['id' => $this->external, 'total' => '2.00']);
        $worker = $this->app->container->get(Worker::class);

        // Five attempts for the bad one (the RetryPolicy in bootstrap.php), with a 2 s backoff: only the good one is taken here.
        expect($worker->run('orders.intake', maxJobs: 2, idle: 3.0))->toBeGreaterThanOrEqual(2)
            ->and(exampleSend($this->app, Requests::make('GET', "/orders/woocommerce/{$this->external}"))->getStatusCode())->toBe(200);
    });
});
