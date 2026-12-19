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

/** The secrets the marketplaces sign their order webhooks with in these tests: bootstrap.php reads them. */
const ORDERS_SECRETS = [
    'WOOCOMMERCE_WEBHOOK_SECRET' => 'test-woocommerce-secret',
    'TEMU_WEBHOOK_SECRET' => 'test-temu-secret',
    'KAUFLAND_WEBHOOK_SECRET' => 'test-kaufland-secret',
];

/** The signature a marketplace sends: base64 of an HMAC-SHA256 of the raw body. */
function ordersSign(string $body, string $secret): string
{
    return base64_encode(hash_hmac('sha256', $body, $secret, binary: true));
}

/**
 * POSTs the order signed with its marketplace's test secret, or with $signature when given ('' sends none).
 */
function ordersWebhook(
    Plumber\App $app,
    string $marketplace,
    array $body,
    ?string $signature = null,
): Psr\Http\Message\ResponseInterface {
    $json = json_encode($body, JSON_THROW_ON_ERROR);
    $signature ??= ordersSign($json, ORDERS_SECRETS[strtoupper($marketplace) . '_WEBHOOK_SECRET'] ?? '');
    $headers = ['Content-Type' => 'application/json'] + ($signature === '' ? [] : ['X-Signature' => $signature]);

    return exampleSend($app, Requests::make('POST', "/webhooks/orders/{$marketplace}", $headers, $json));
}

/** GET /orders/… with the API key exampleApp() sets. */
function ordersGet(Plumber\App $app, string $path): Psr\Http\Message\ResponseInterface
{
    return exampleSend($app, Requests::make('GET', $path, ['Authorization' => 'Bearer ci-key']));
}

function ordersServiceUp(string $url): bool
{
    $parts = parse_url($url);

    return @fsockopen($parts['host'] ?? '', $parts['port'] ?? 0, timeout: 0.5) !== false;
}

beforeEach(function (): void {
    foreach (ORDERS_SECRETS as $name => $secret) {
        putenv("{$name}={$secret}");
    }
});

afterEach(function (): void {
    putenv('REDIS_URL');
    putenv('RABBITMQ_URL');
    foreach (array_keys(ORDERS_SECRETS) as $name) {
        putenv($name);
    }
});

describe('order intake, inline (no RABBITMQ_URL)', function (): void {
    it('answers 202 and has the order accepted', function (): void {
        $app = exampleApp();

        $response = ordersWebhook($app, 'woocommerce', ['id' => 301, 'total' => '12.00']);

        expect($response->getStatusCode())->toBe(202);
        expect(Requests::decode(ordersGet($app, '/orders/woocommerce/301')))
            ->toBe(['marketplace' => 'woocommerce', 'id' => '301', 'total' => 12.0, 'status' => 'accepted']);
    });

    it('reads each marketplace in its own shape', function (string $marketplace, array $body, string $id, float $total): void {
        $app = exampleApp();
        ordersWebhook($app, $marketplace, $body);

        expect(Requests::decode(ordersGet($app, "/orders/{$marketplace}/{$id}")))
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

    it('answers 401 for an unknown marketplace (no secret), 404 for an unknown order, and 422 for a payload missing its fields', function (): void {
        $app = exampleApp();

        expect(ordersWebhook($app, 'amazon', ['id' => 1])->getStatusCode())->toBe(401)
            ->and(ordersGet($app, '/orders/temu/nope')->getStatusCode())->toBe(404)
            ->and(ordersWebhook($app, 'temu', ['amount' => '1'])->getStatusCode())->toBe(422);
    });
});

describe('order webhook signatures', function (): void {
    it('refuses an order the marketplace did not sign, and stores nothing', function (Closure $signature): void {
        $app = exampleApp();
        $body = ['id' => 302, 'total' => '0.01'];

        expect(ordersWebhook($app, 'woocommerce', $body, $signature(json_encode($body)))->getStatusCode())->toBe(401)
            ->and(ordersGet($app, '/orders/woocommerce/302')->getStatusCode())->toBe(404);
    })->with([
        'unsigned' => [static fn(string $json): string => ''],
        'signed with another secret' => [static fn(string $json): string => ordersSign($json, 'guessed')],
        'signed with another marketplace\'s secret' => [
            static fn(string $json): string => ordersSign($json, ORDERS_SECRETS['TEMU_WEBHOOK_SECRET']),
        ],
        'signed over other bytes of the same JSON' => [
            static fn(string $json): string => ordersSign(" {$json}", ORDERS_SECRETS['WOOCOMMERCE_WEBHOOK_SECRET']),
        ],
        'the right HMAC, hex-encoded' => [
            static fn(string $json): string => hash_hmac('sha256', $json, ORDERS_SECRETS['WOOCOMMERCE_WEBHOOK_SECRET']),
        ],
        'signed with an empty key' => [static fn(string $json): string => ordersSign($json, '')],
    ]);

    it('refuses an order whose fields are not in the body it signed', function (string $type): void {
        $app = exampleApp();
        // PHP reads a multipart body into $_POST and leaves the body itself empty: a signature of nothing would let
        // any fields through, so an empty body is refused whatever its parsed body holds.
        $request = Requests::make('POST', '/webhooks/orders/woocommerce', [
            'Content-Type' => $type,
            'X-Signature' => ordersSign('', ORDERS_SECRETS['WOOCOMMERCE_WEBHOOK_SECRET']),
        ], '')->withParsedBody(['id' => '305', 'total' => '0.01']);

        expect(exampleSend($app, $request)->getStatusCode())->toBe(401)
            ->and(ordersGet($app, '/orders/woocommerce/305')->getStatusCode())->toBe(404);
    })->with([
        'multipart' => ['multipart/form-data; boundary=x'],
        'form' => ['application/x-www-form-urlencoded'],
        'JSON' => ['application/json'],
    ]);

    it('keeps the signed order when a forged one for the same id comes first', function (): void {
        $app = exampleApp();

        $forged = ordersWebhook($app, 'woocommerce', ['id' => 303, 'total' => '0.01'], signature: '');
        $genuine = ordersWebhook($app, 'woocommerce', ['id' => 303, 'total' => '99.00']);

        expect([$forged->getStatusCode(), $genuine->getStatusCode()])->toBe([401, 202])
            ->and(Requests::decode(ordersGet($app, '/orders/woocommerce/303')))->toMatchArray(['total' => 99.0]);
    });

    it('refuses every order for a marketplace without a secret, even one signed with an empty key', function (): void {
        putenv('TEMU_WEBHOOK_SECRET');
        $app = exampleApp();
        $body = ['parent_order_sn' => 'PO-2', 'amount' => '1.00'];

        expect(ordersWebhook($app, 'temu', $body, ordersSign(json_encode($body), ''))->getStatusCode())->toBe(401)
            ->and(ordersWebhook($app, 'temu', $body, signature: '')->getStatusCode())->toBe(401)
            ->and(ordersGet($app, '/orders/temu/PO-2')->getStatusCode())->toBe(404);
    });

    it('shows an order only to an API key holder', function (): void {
        $app = exampleApp();
        ordersWebhook($app, 'woocommerce', ['id' => 304, 'total' => '5.00']);
        $show = static fn(array $headers): int => exampleSend(
            $app,
            Requests::make('GET', '/orders/woocommerce/304', $headers),
        )->getStatusCode();

        expect([$show([]), $show(['Authorization' => 'Bearer wrong']), $show(['Authorization' => 'Bearer ci-key'])])
            ->toBe([401, 401, 200]);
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
        $store = new RedisRateLimitStore($this->redis, prefix: $this->prefix);

        expect($store->hit('key', 100, 60))->toBe(1)
            ->and($store->hit('key', 100, 60))->toBe(2)
            ->and($store->hit('key', 160, 60))->toBe(1)
            ->and($this->redis->ttl("{$this->prefix}key:100"))->toBeGreaterThan(0);
    });

    it('keeps a rate limit counter for the whole window it is given, however long', function (int $window): void {
        $store = new RedisRateLimitStore($this->redis, prefix: $this->prefix);

        $store->hit('key', 1_200, $window);

        expect($this->redis->ttl("{$this->prefix}key:1200"))->toBeGreaterThanOrEqual($window);
    })->with(['a minute' => [60], 'ten minutes' => [600], 'an hour' => [3_600]]);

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
            ->and(Requests::decode(ordersGet($app, '/orders/woocommerce/777'))['status'])->toBe('accepted');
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
            ->and(ordersGet($this->app, "/orders/woocommerce/{$this->external}")->getStatusCode())->toBe(404)
            ->and($worker->run('orders.intake', maxJobs: 1, idle: 3.0))->toBe(1)
            ->and(Requests::decode(ordersGet($this->app, "/orders/woocommerce/{$this->external}"))['status'])->toBe('received')
            ->and($worker->run('orders.accept', maxJobs: 1, idle: 3.0))->toBe(1)
            ->and(Requests::decode(ordersGet($this->app, "/orders/woocommerce/{$this->external}"))['status'])->toBe('accepted');
    });

    it('parks a payload it cannot read, and goes on with the next order', function (): void {
        ordersWebhook($this->app, 'kaufland', ['id_order' => 'K-bad']); // no price_cents
        ordersWebhook($this->app, 'woocommerce', ['id' => $this->external, 'total' => '2.00']);
        $worker = $this->app->container->get(Worker::class);

        // Five attempts for the bad one (the RetryPolicy in bootstrap.php), with a 2 s backoff: only the good one is taken here.
        expect($worker->run('orders.intake', maxJobs: 2, idle: 3.0))->toBeGreaterThanOrEqual(2)
            ->and(ordersGet($this->app, "/orders/woocommerce/{$this->external}")->getStatusCode())->toBe(200);
    });
});
