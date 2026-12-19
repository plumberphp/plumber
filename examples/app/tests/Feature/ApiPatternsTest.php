<?php

declare(strict_types=1);

use App\Extension\Idempotency\Contract\IdempotencyStoreInterface as IdempotencyStore;
use App\Extension\Idempotency\Error\{KeyReused, RequestInProgress};
use App\Extension\Idempotency\Middleware\Idempotent;
use App\Extension\Idempotency\Store\{InMemoryIdempotencyStore, PdoIdempotencyStore};
use App\Extension\Idempotency\ValueObject\StoredResponse;
use App\Extension\RateLimit\Contract\RateLimitStoreInterface as RateLimitStore;
use App\Extension\RateLimit\Store\{InMemoryRateLimitStore, PdoRateLimitStore};
use App\Extension\Webhooks\Contract\{SeenSetInterface as SeenSet, WebhookTransportInterface as WebhookTransport};
use App\Extension\Webhooks\Error\{DeliveryFailed, InvalidSignature};
use App\Extension\Webhooks\Middleware\VerifyWebhook;
use App\Extension\Webhooks\Store\{InMemorySeenSet, PdoSeenSet, RedisSeenSet};
use App\Extension\Webhooks\Transport\CurlTransport;
use App\Extension\Webhooks\ValueObject\WebhookSecret;
use App\Extension\Webhooks\WebhookSender;
use App\Shared\Contract\ClockInterface as Clock;
use Plumber\{App, Database\Database, Database\Driver\Sqlite, Result\Result, Tests\Support\Requests};
use Plumber\{Database\ValueObject\Row, Http\Factory\HttpFactory, Tests\Support\CallbackHandler};
use Predis\Client;
use Psr\Http\Message\ResponseInterface as Response;

use function Plumber\{Result\err, Result\ok};

/**
 * Idempotency-Key, rate limits and signed webhooks: through bootstrap.php for what a client sees, on the stores
 * directly (both implementations, the PDO ones on SQLite) for what they promise.
 */
const EXAMPLE_WEBHOOK_SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';

function exampleFixedClock(App $app, string $at = '2026-12-11 10:00:10'): void
{
    $app->container->set(Clock::class, static fn(): Clock => new readonly class($at) implements Clock {
        public function __construct(
            private string $at,
        ) {}

        public function now(): DateTimeImmutable
        {
            return new DateTimeImmutable($this->at);
        }
    });
}

/** A clock the test moves on, for services that keep the clock they were built with. */
final class ExampleSettableClock implements Clock
{
    public function __construct(
        public int $now,
    ) {}

    #[Override]
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable("@{$this->now}");
    }
}

/**
 * @param array<string, string> $headers
 */
function exampleCreateUser(App $app, string $email, array $headers = []): Response
{
    return exampleV1Write($app, 'POST', '/v1/users', ['name' => 'Ada', 'email' => $email], headers: $headers);
}

function exampleSqlite(string $schema): Database
{
    $db = new Database(new Sqlite());
    $db->execute($schema)->expect('A new database accepts the table.');

    return $db;
}

/**
 * Starts tests/Support/slow-receiver.php, which answers one request as $answer says.
 *
 * @return array{resource, string} the process, and the URL it takes the request at
 */
function exampleReceiver(string $answer): array
{
    $process = proc_open([PHP_BINARY, __DIR__ . '/../Support/slow-receiver.php', $answer], [1 => ['pipe', 'w']], $pipes);
    $port = trim((string) fgets($pipes[1]));

    return [$process, "http://127.0.0.1:{$port}/hooks"];
}

describe('Idempotency-Key', function (): void {
    it('answers a retry with the first response, and runs the request once', function (): void {
        $app = exampleApp();

        $first = exampleCreateUser($app, 'ada@example.com', ['Idempotency-Key' => 'k1']);
        $retry = exampleCreateUser($app, 'ada@example.com', ['Idempotency-Key' => 'k1']);
        $another = exampleCreateUser($app, 'grace@example.com', ['Idempotency-Key' => 'k2']);

        expect($first->getStatusCode())->toBe(201)
            ->and($first->hasHeader('Idempotent-Replayed'))->toBeFalse()
            ->and($retry->getStatusCode())->toBe(201)
            ->and($retry->getHeaderLine('Idempotent-Replayed'))->toBe('true')
            ->and($retry->getHeaderLine('Location'))->toBe('/v1/users/1')
            ->and((string) $retry->getBody())->toBe((string) $first->getBody())
            ->and($another->getHeaderLine('Location'))->toBe('/v1/users/2')
            ->and(exampleV1Ids(exampleV1Get($app, '/v1/users')))->toBe(['1', '2']);
    });

    it('refuses a key sent with another request, and one that is too long', function (): void {
        $app = exampleApp();
        exampleCreateUser($app, 'ada@example.com', ['Idempotency-Key' => 'k1']);

        $reused = exampleCreateUser($app, 'grace@example.com', ['Idempotency-Key' => 'k1']);
        $long = exampleCreateUser($app, 'grace@example.com', ['Idempotency-Key' => str_repeat('k', 256)]);

        expect($reused->getStatusCode())->toBe(422)
            ->and(Requests::decode($reused)['errors'][0]['detail'])->toContain('was sent with another request')
            ->and($long->getStatusCode())->toBe(400);
    });

    it('frees the key of a request that failed, so the fixed retry runs', function (): void {
        $app = exampleApp();

        $invalid = exampleV1Write($app, 'POST', '/v1/users', ['name' => '', 'email' => 'ada@'], headers: ['Idempotency-Key' => 'k1']);
        $fixed = exampleCreateUser($app, 'ada@example.com', ['Idempotency-Key' => 'k1']);

        expect($invalid->getStatusCode())->toBe(422)
            ->and($fixed->getStatusCode())->toBe(201)
            ->and($fixed->hasHeader('Idempotent-Replayed'))->toBeFalse();
    });

    it('keeps each API key\'s keys apart', function (): void {
        putenv('API_KEYS=a:key-a:users:read users:write;b:key-b:users:read users:write');
        $app = exampleApp();
        putenv('API_KEYS');
        $create = static fn(string $apiKey, string $email): Response => exampleSend($app, exampleV1(
            Requests::json('POST', '/v1/users', ['data' => ['type' => 'users', 'attributes' => ['name' => 'Ada', 'email' => $email]]], EXAMPLE_JSON_API)
                ->withHeader('Idempotency-Key', 'same'),
            $apiKey,
        ));

        expect($create('key-a', 'a@example.com')->getStatusCode())->toBe(201)
            ->and($create('key-b', 'b@example.com')->getHeaderLine('Location'))->toBe('/v1/users/2');
    });

    it('refuses to run without Authenticate before it, so callers never share keys', function (): void {
        $idempotent = new Idempotent(
            new InMemoryIdempotencyStore(),
            new ExampleSettableClock(1_000),
            new HttpFactory(),
            new HttpFactory(),
        );
        $handler = new CallbackHandler();
        $post = Requests::make('POST', '/v1/users', ['Idempotency-Key' => 'k1'], '{}');

        expect(static fn(): Response => $idempotent->process($post, $handler))
            ->toThrow(LogicException::class, 'Idempotent needs Authenticate')
            ->and($idempotent->process(Requests::make('GET', '/v1/users'), $handler)->getStatusCode())->toBe(200)
            ->and($handler->requests)->toHaveCount(1);
    });
});

dataset('idempotency stores', [
    'in memory' => [static fn(): IdempotencyStore => new InMemoryIdempotencyStore()],
    'pdo (sqlite)' => [static fn(): IdempotencyStore => new PdoIdempotencyStore(exampleSqlite(
        <<<'SQL'
            CREATE TABLE idempotency_keys (
                principal TEXT NOT NULL,
                idempotency_key TEXT NOT NULL,
                fingerprint TEXT NOT NULL,
                status INTEGER NULL,
                headers TEXT NULL,
                body TEXT NULL,
                created_at INTEGER NOT NULL,
                PRIMARY KEY (principal, idempotency_key)
            )
            SQL,
    ))],
]);

describe('IdempotencyStore', function (): void {
    it('claims a key once, then reports it running, then replays it', function (Closure $make): void {
        /** @var IdempotencyStore $store */
        $store = $make();
        $response = new StoredResponse(201, ['Location' => ['/v1/users/1']], '{"data":{}}');

        expect($store->claim('ci', 'k', 'f', 1_000)->unwrap())->toBeNull()
            ->and($store->claim('ci', 'k', 'f', 1_001)->unwrapErr())->toEqual(new RequestInProgress())
            ->and($store->claim('ci', 'k', 'other', 1_001)->unwrapErr())->toEqual(new KeyReused())
            ->and($store->claim('other caller', 'k', 'f', 1_001)->unwrap())->toBeNull();

        $store->complete('ci', 'k', $response);

        expect($store->claim('ci', 'k', 'f', 1_002)->unwrap())->toEqual($response);
    })->with('idempotency stores');

    it('frees a released key, and one older than a day', function (Closure $make): void {
        /** @var IdempotencyStore $store */
        $store = $make();

        expect($store->claim('ci', 'k', 'f', 1_000)->unwrap())->toBeNull();
        $store->release('ci', 'k');
        expect($store->claim('ci', 'k', 'other', 1_000)->unwrap())->toBeNull()
            ->and($store->claim('ci', 'k', 'f', 1_000 + IdempotencyStore::KEEP_SECONDS)->unwrap())->toBeNull();
    })->with('idempotency stores');

    it('forgets keys once they are KEEP_SECONDS old, in memory too', function (): void {
        $store = new InMemoryIdempotencyStore();
        foreach (range(1, 1_000) as $key) {
            $store->claim('ci', "k{$key}", 'f', 1_000)->unwrap();
        }
        $store->claim('ci', 'k1', 'f', 1_000 + IdempotencyStore::KEEP_SECONDS)->unwrap(); // claimed again: kept
        $store->claim('ci', 'later', 'f', 1_000 + IdempotencyStore::KEEP_SECONDS)->unwrap();

        expect(count($store))->toBe(2);
    });
});

describe('rate limit', function (): void {
    it('counts per API key, then answers 429 with Retry-After until the window resets', function (): void {
        putenv('RATE_LIMIT=2');
        $app = exampleApp();
        putenv('RATE_LIMIT');
        exampleFixedClock($app, '2026-12-11 10:00:10');

        $first = exampleV1Get($app, '/v1/users');
        exampleV1Get($app, '/v1/users');
        $limited = exampleV1Get($app, '/v1/users');

        expect($first->getHeaderLine('RateLimit-Policy'))->toBe('"default";q=2;w=60')
            ->and($first->getHeaderLine('RateLimit'))->toBe('"default";r=1;t=50')
            ->and($limited->getStatusCode())->toBe(429)
            ->and($limited->getHeaderLine('Retry-After'))->toBe('50')
            ->and($limited->getHeaderLine('RateLimit'))->toBe('"default";r=0;t=50')
            ->and(Requests::decode($limited)['errors'][0]['status'])->toBe('429');
    });
});

dataset('rate limit stores', [
    'in memory' => [static fn(): RateLimitStore => new InMemoryRateLimitStore()],
    'pdo (sqlite)' => [static fn(): RateLimitStore => new PdoRateLimitStore(exampleSqlite(
        'CREATE TABLE rate_limits (bucket TEXT NOT NULL PRIMARY KEY, window_start INTEGER NOT NULL, hits INTEGER NOT NULL)',
    ))],
]);

describe('RateLimitStore', function (): void {
    it('counts the hits of each bucket, and starts again in a new window', function (Closure $make): void {
        /** @var RateLimitStore $store */
        $store = $make();

        expect([$store->hit('a', 60, 60), $store->hit('a', 60, 60), $store->hit('b', 60, 60), $store->hit('a', 120, 60)])
            ->toBe([1, 2, 1, 1]);
    })->with('rate limit stores');

    it('forgets the counters of ended windows, and keeps those still counting', function (): void {
        $store = new InMemoryRateLimitStore();
        foreach (range(1, 1_000) as $caller) {
            $store->hit("ip:{$caller}", 60, 60);
        }
        $store->hit('hour', 0, 3_600);
        $store->hit('last', 120, 60);
        $store->hit('now', 180, 60); // the windows starting at 60 and 120 have ended; the hour hasn't

        expect(count($store))->toBe(2)
            ->and([$store->hit('hour', 0, 3_600), $store->hit('now', 180, 60)])->toBe([2, 2]);
    });

    it('deletes the rows of ended windows from rate_limits when a new caller comes', function (): void {
        $db = exampleSqlite(
            'CREATE TABLE rate_limits (bucket TEXT NOT NULL PRIMARY KEY, window_start INTEGER NOT NULL, hits INTEGER NOT NULL)',
        );
        $store = new PdoRateLimitStore($db);
        foreach (range(1, 50) as $caller) {
            $store->hit("ip:{$caller}", 60, 60);
        }
        $store->hit('last', 120, 60);
        $store->hit('now', 180, 60); // the windows starting at 60 and 120 have ended
        $store->hit('also now', 180, 60);
        $buckets = array_map(
            static fn(Row $row): string => $row->string('bucket'),
            $db->fetchAll('SELECT bucket FROM rate_limits ORDER BY bucket'),
        );

        expect($buckets)->toBe(['also now', 'now'])
            ->and($store->hit('now', 180, 60))->toBe(2);
    });
});

$seenSets = [
    'in memory' => [static fn(): SeenSet => new InMemorySeenSet()],
    'pdo (sqlite)' => [static function (): SeenSet {
        $db = new Database(new Sqlite());
        $db->script((string) file_get_contents(__DIR__ . '/../../database/007_webhook_seen.sql'));

        return new PdoSeenSet($db);
    }],
];
dataset('seen sets', $seenSets);
// Redis keeps an id for KEEP_SECONDS by its own clock, not the $now it is given: only the tests that stay inside that
// time take it. null when there is no Redis to connect to.
dataset('seen sets, Redis too', [...$seenSets, 'redis' => [static function (): ?SeenSet {
    $url = getenv('REDIS_URL') ?: 'redis://127.0.0.1:56379/15';
    $parts = parse_url($url);

    return @fsockopen($parts['host'] ?? '', $parts['port'] ?? 0, timeout: 0.5) === false
        ? null
        : new RedisSeenSet(new Client($url), 'test:' . bin2hex(random_bytes(4)) . ':');
}]]);

describe('SeenSet', function (): void {
    it('takes each id once, until it is KEEP_SECONDS old', function (Closure $make): void {
        /** @var SeenSet $seen */
        $seen = $make();
        $keep = SeenSet::KEEP_SECONDS;

        expect([
            $seen->add('msg_1', 1_000),
            $seen->add('msg_1', 1_030),
            $seen->add('MSG_1', 1_030),
            $seen->add('msg_2', 1_030),
            $seen->add('msg_1', 1_000 + $keep - 1),
            $seen->add('msg_1', 1_000 + $keep),
            $seen->add('msg_2', 1_000 + $keep),
        ])->toBe([true, false, true, true, false, true, false]);
    })->with('seen sets');

    it('takes any id the signature covers: long, binary or numeric', function (Closure $make): void {
        /** @var SeenSet $seen */
        $seen = $make();
        $ids = [str_repeat('x', 1_000), "\xff\x00msg", '42'];

        expect(array_map(static fn(string $id): bool => $seen->add($id, 1_000), $ids))->toBe([true, true, true])
            ->and(array_map(static fn(string $id): bool => $seen->add($id, 1_001), $ids))->toBe([false, false, false]);
    })->with('seen sets');

    it('takes a forgotten id again', function (Closure $make): void {
        /** @var SeenSet $seen */
        $seen = $make();
        $seen->add('msg_1', 1_000);
        $seen->forget('msg_1');
        $seen->forget('never seen');

        expect([$seen->add('msg_1', 1_001), $seen->add('msg_1', 1_002)])->toBe([true, false]);
    })->with('seen sets');
});

final class ExampleRecordingTransport implements WebhookTransport
{
    /** @var list<array{url: string, headers: array<string, string>, body: string}> */
    public array $sent = [];

    public function __construct(
        private readonly bool $fail = false,
    ) {}

    #[Override]
    public function post(string $url, array $headers, string $body): Result
    {
        $this->sent[] = ['url' => $url, 'headers' => $headers, 'body' => $body];

        return $this->fail ? err(new DeliveryFailed('receiver down')) : ok(null);
    }
}

describe('webhooks', function (): void {
    it('signs as the Standard Webhooks reference does', function (): void {
        $secret = WebhookSecret::fromString(EXAMPLE_WEBHOOK_SECRET);
        $body = '{"test": 2432232314}';

        expect($secret->sign('msg_p5jXN8AQM9LWM0D4loKWxJek', 1_614_265_330, $body))
            ->toBe('v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=');
    });

    it('verifies one of several signatures, and refuses a tampered, stale or incomplete message', function (): void {
        $secret = WebhookSecret::fromString(EXAMPLE_WEBHOOK_SECRET);
        $signature = $secret->sign('msg_1', 1_000, '{}');
        $verify = static fn(string $id, string $timestamp, string $signatures, string $body, int $now = 1_000): Result => $secret
            ->verify($id, $timestamp, $signatures, $body, $now);

        expect($verify('msg_1', '1000', "v1,old {$signature}", '{}')->isOk())->toBeTrue()
            ->and($verify('msg_1', '1000', $signature, '{"x":1}')->unwrapErr())->toEqual(new InvalidSignature('No webhook-signature matches.'))
            ->and($verify('msg_1', '1000', $signature, '{}', now: 1_301)->unwrapErr()->reason)->toContain('too far')
            ->and($verify('', '1000', $signature, '{}')->isErr())->toBeTrue()
            ->and($verify('msg_1', 'soon', $signature, '{}')->isErr())->toBeTrue();
    });

    it('refuses a secret that is not whsec_ and base64 of enough bytes', function (string $secret): void {
        expect(static fn(): WebhookSecret => WebhookSecret::fromString($secret))->toThrow(InvalidArgumentException::class);
    })->with(['plain' => ['secret'], 'not base64' => ['whsec_!!!'], 'short' => ['whsec_' . base64_encode('short')]]);

    it('sends each new user to WEBHOOK_URL, signed, and verifies an inbound one', function (): void {
        putenv('WEBHOOK_SECRET=' . EXAMPLE_WEBHOOK_SECRET);
        putenv('WEBHOOK_URL=https://receiver.example/hooks');
        $app = exampleApp();
        putenv('WEBHOOK_SECRET');
        putenv('WEBHOOK_URL');
        $transport = new ExampleRecordingTransport();
        $app->container->instance(WebhookTransport::class, $transport);

        expect(exampleRegister($app, 'Ada', 'ada@example.com')->getStatusCode())->toBe(201)
            ->and($transport->sent)->toHaveCount(1);

        // The message it sent is one this app accepts: the same secret on both ends.
        ['url' => $url, 'headers' => $headers, 'body' => $body] = $transport->sent[0];
        $inbound = static fn(string $body): Response => exampleSend($app, Requests::make('POST', '/webhooks/inbound', [
            'Content-Type' => 'application/json',
            'webhook-id' => $headers['webhook-id'],
            'webhook-timestamp' => $headers['webhook-timestamp'],
            'webhook-signature' => $headers['webhook-signature'],
        ], $body));

        expect($url)->toBe('https://receiver.example/hooks')
            ->and(json_decode($body, associative: true))->toMatchArray(['type' => 'user.registered', 'data' => ['id' => 1, 'name' => 'Ada', 'email' => 'ada@example.com', 'createdAt' => json_decode($body, associative: true)['data']['createdAt']]])
            ->and($inbound($body)->getStatusCode())->toBe(204)
            ->and($inbound(str_replace('Ada', 'Eve', $body))->getStatusCode())->toBe(400);
    });

    it('logs a failed delivery, and registers the user all the same', function (): void {
        putenv('WEBHOOK_SECRET=' . EXAMPLE_WEBHOOK_SECRET);
        putenv('WEBHOOK_URL=https://receiver.example/hooks');
        $app = exampleApp();
        putenv('WEBHOOK_SECRET');
        putenv('WEBHOOK_URL');
        $app->container->instance(WebhookTransport::class, new ExampleRecordingTransport(fail: true));

        $response = exampleSend($app, Requests::json('POST', '/users', ['name' => 'Ada', 'email' => 'ada@example.com']), $log);

        expect($response->getStatusCode())->toBe(201)
            ->and($log)->toContain('Webhook user.registered for user 1 failed: receiver down');
    });

    it('handles a message once: a sender\'s retry, re-signed later, and a replay are acknowledged, not handled', function (): void {
        putenv('WEBHOOK_SECRET=' . EXAMPLE_WEBHOOK_SECRET);
        $app = exampleApp();
        putenv('WEBHOOK_SECRET');
        $clock = new ExampleSettableClock(1_800_000_000);
        $app->container->instance(Clock::class, $clock);
        $secret = WebhookSecret::fromString(EXAMPLE_WEBHOOK_SECRET);
        $log = '';
        $deliver = static function (string $id, int $timestamp) use ($app, $secret, &$log): int {
            $response = exampleSend($app, Requests::make('POST', '/webhooks/inbound', [
                'Content-Type' => 'application/json',
                'webhook-id' => $id,
                'webhook-timestamp' => (string) $timestamp,
                'webhook-signature' => $secret->sign($id, $timestamp, '{}'),
            ], '{}'), $sent);
            $log .= $sent;

            return $response->getStatusCode();
        };
        $t = $clock->now;

        $statuses = [$deliver('msg_1', $t), $deliver('msg_1', $t)]; // the original, and a replay of it
        $clock->now = $t + 30;
        $statuses[] = $deliver('msg_1', $t + 30); // the sender's retry: same id, a new timestamp, signed again
        $statuses[] = $deliver('msg_1', $t); // the original, replayed after the retry
        $statuses[] = $deliver('msg_2', $t + 30); // another message
        $clock->now = $t + 125;
        $statuses[] = $deliver('msg_1', $t); // still within the five minutes the signature allows

        expect($statuses)->toBe([204, 204, 204, 204, 204, 204])
            ->and(substr_count($log, 'Webhook msg_1 received'))->toBe(1)
            ->and(substr_count($log, 'Webhook msg_2 received'))->toBe(1);
    });

    it('takes a message once, whichever store keeps its id: a re-signed retry and a later replay get 204', function (Closure $make): void {
        /** @var SeenSet $seen */
        $seen = $make() ?? $this->markTestSkipped('No Redis: docker compose -f compose.services.yaml up -d --wait');
        $secret = WebhookSecret::fromString(EXAMPLE_WEBHOOK_SECRET);
        $clock = new ExampleSettableClock(1_000);
        $verify = new VerifyWebhook($secret, $clock, $seen, new HttpFactory());
        $handler = new CallbackHandler(static fn(): Response => new HttpFactory()->createResponse(200));
        $deliver = static fn(string $id, int $timestamp): int => $verify->process(
            Requests::make('POST', '/webhooks/inbound', [
                'webhook-id' => $id,
                'webhook-timestamp' => (string) $timestamp,
                'webhook-signature' => $secret->sign($id, $timestamp, '{}'),
            ], '{}'),
            $handler,
        )->getStatusCode();

        $statuses = [$deliver('msg_1', 1_000)];
        $clock->now = 1_030;
        $statuses[] = $deliver('msg_1', 1_030); // the sender's retry: the same id, signed again
        $statuses[] = $deliver('msg_2', 1_030);
        $clock->now = 1_125;
        $statuses[] = $deliver('msg_1', 1_000); // the original replayed, inside the five minutes its signature has
        $seen->forget('msg_1');
        $seen->forget('msg_2');

        expect($statuses)->toBe([200, 204, 200, 204]);
    })->with('seen sets, Redis too');

    it('forgets a message whose handling failed, so the sender\'s retry handles it', function (Closure $fail, int $status): void {
        $secret = WebhookSecret::fromString(EXAMPLE_WEBHOOK_SECRET);
        $clock = new ExampleSettableClock(1_000);
        $verify = new VerifyWebhook($secret, $clock, new InMemorySeenSet(), new HttpFactory());
        $runs = 0;
        $handler = new CallbackHandler(static function () use (&$runs, $fail): Response {
            return ++$runs === 1 ? $fail() : new HttpFactory()->createResponse(200);
        });
        $deliver = static function (int $timestamp) use ($verify, $handler, $secret): int {
            try {
                return $verify->process(Requests::make('POST', '/webhooks/inbound', [
                    'webhook-id' => 'msg_1',
                    'webhook-timestamp' => (string) $timestamp,
                    'webhook-signature' => $secret->sign('msg_1', $timestamp, '{}'),
                ], '{}'), $handler)->getStatusCode();
            } catch (RuntimeException) {
                return 500;
            }
        };

        $first = $deliver(1_000);
        $clock->now = 1_005;

        expect([$first, $deliver(1_005), $deliver(1_005)])->toBe([$status, 200, 204])
            ->and($runs)->toBe(2);
    })->with([
        'it throws' => [static fn(): never => throw new RuntimeException('database down'), 500],
        'it answers 5xx' => [static fn(): Response => new HttpFactory()->createResponse(503), 503],
    ]);

    it('reports an unreachable receiver as a failed delivery', function (): void {
        $sender = new WebhookSender(WebhookSecret::fromString(EXAMPLE_WEBHOOK_SECRET), new CurlTransport(timeout: 1.0), 'http://127.0.0.1:1/hooks');

        expect($sender->send('ping', [], new DateTimeImmutable())->isErr())->toBeTrue();
    });

    it('gives a receiver one deadline for its whole answer, and reads no more of it than the status', function (string $answer, bool $delivered, float $within): void {
        [$receiver, $url] = exampleReceiver($answer);
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $started = hrtime(true);

        $sent = new CurlTransport(timeout: 1.0)->post($url, ['Content-Type' => 'application/json'], '{}');

        $seconds = (hrtime(true) - $started) / 1e9;
        $memory = memory_get_peak_usage() - $before;
        proc_terminate($receiver);
        proc_close($receiver);

        expect($sent->isOk())->toBe($delivered)
            ->and($seconds)->toBeLessThan($within)
            ->and($memory)->toBeLessThan(1_048_576);
    })->with([
        'a status line one byte at a time' => ['status-drip', false, 1.5],
        'a body one byte at a time' => ['body-drip', true, 1.0],
        'a 64 MiB body' => ['body-flood', true, 1.0],
        '8 MiB of headers' => ['header-flood', true, 1.0],
        'a 100 Continue first' => ['informational', true, 1.0],
        'a 503' => ['refusal', false, 1.0],
    ]);

    it('takes a timeout of 0 as the shortest there is, not as none', function (): void {
        [$receiver, $url] = exampleReceiver('status-drip');
        $started = hrtime(true);

        $sent = new CurlTransport(timeout: 0.0)->post($url, ['Content-Type' => 'application/json'], '{}');

        $seconds = (hrtime(true) - $started) / 1e9;
        proc_terminate($receiver);
        proc_close($receiver);

        expect($sent->isErr())->toBeTrue()
            ->and($seconds)->toBeLessThan(1.0);
    });
});
