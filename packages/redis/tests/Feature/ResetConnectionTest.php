<?php

declare(strict_types=1);

use Plumber\Contract\JobInterface;
use Plumber\Redis\Middleware\ResetConnection;
use Plumber\Redis\Queue;
use Plumber\Redis\Redis;
use Plumber\Tests\Support\CallbackHandler;
use Plumber\Tests\Support\Requests;
use Plumber\Tests\Support\TestApp;
use Predis\Client;
use Predis\ClientInterface;
use Predis\Command\RawCommand;
use Predis\Connection\Parameters;
use Predis\Connection\StreamConnection;

require_once __DIR__ . '/../Support/redis.php';

final class RedisResetMail implements JobInterface
{
    public function __invoke(array $payload): void {}
}

/** A request served the way a worker serves it: by the same app as every request before it. */
function redisResetGet(Plumber\App $app, string $path): array
{
    return Requests::decode($app->handle(Requests::make('GET', $path)));
}

describe('in a worker', function (): void {
    beforeEach(function (): void {
        $this->redis = redisTestClient() ?? $this->markTestSkipped(
            'No Redis: docker compose -f compose.services.yaml up -d --wait',
        );
        $this->prefix = $prefix = 'test:' . bin2hex(random_bytes(4)) . ':';
        $this->database = (int) ($this->redis->getConnection()->getParameters()->database ?? 0);
        $this->other = ($this->database + 1) % 16;
        $this->redis->set("{$prefix}greeting", 'hello');

        $this->app = TestApp::make()->extend(new Redis(redisDsn(), prefix: $prefix));
        $this->app->outerMiddleware(ResetConnection::class);
        $this->app->get('/b', static fn(ClientInterface $redis): array => [
            'b sees' => (string) $redis->get("{$prefix}greeting"),
        ]);
        $this->app->get('/id', static fn(ClientInterface $redis): array => ['id' => $redis->client('ID')]);
    });

    afterEach(function (): void {
        if (!isset($this->redis)) {
            return;
        }

        foreach ([$this->other, $this->database] as $database) {
            $this->redis->select($database);
            $keys = $this->redis->keys("{$this->prefix}*");
            $keys === [] || $this->redis->del($keys);
        }
    });

    it('discards the MULTI a failed request left open: the next request reads and writes', function (): void {
        $prefix = $this->prefix;
        $this->app->get('/a', static function (ClientInterface $redis) use ($prefix): never {
            $redis->multi();
            $redis->set("{$prefix}half-done", 'x');

            throw new RuntimeException('failed inside the transaction');
        });
        $this->app->get('/c', static fn(ClientInterface $redis): array => ['set' => (string) $redis->set("{$prefix}c", '1')]);

        expect($this->app->handle(Requests::make('GET', '/a'))->getStatusCode())->toBe(500)
            ->and(redisResetGet($this->app, '/b'))->toBe(['b sees' => 'hello'])
            ->and(redisResetGet($this->app, '/c'))->toBe(['set' => 'OK'])
            ->and($this->redis->get("{$prefix}c"))->toBe('1')
            ->and($this->redis->exists("{$prefix}half-done"))->toBe(0);
    });

    it('selects the DSN database again: a job dispatched after a SELECT lands where the workers read', function (): void {
        $other = $this->other;
        $this->app->get('/report', static function (ClientInterface $redis) use ($other): never {
            $redis->select($other);

            throw new RuntimeException('the report failed');
        });
        $this->app->get('/signup', static fn(Queue $queue): array => [
            'job' => $queue->dispatch(RedisResetMail::class, ['to' => 'ada']),
        ]);

        $this->app->handle(Requests::make('GET', '/report'));
        $this->app->handle(Requests::make('GET', '/signup'));

        expect($this->redis->llen("{$this->prefix}queue:default"))->toBe(1);
        $this->redis->select($other);
        expect($this->redis->keys("{$this->prefix}*"))->toBe([]);
    });

    it('unwatches what a failed request watched: the next transaction commits', function (): void {
        $prefix = $this->prefix;
        $this->app->get('/hold', static function (ClientInterface $redis) use ($prefix): never {
            $redis->watch("{$prefix}stock");

            throw new RuntimeException('gave up before MULTI');
        });
        $this->app->get('/buy', static function (ClientInterface $redis) use ($prefix): array {
            $redis->transaction(static function ($tx) use ($prefix): void {
                $tx->set("{$prefix}sold", '1');
            });

            return ['sold' => true];
        });

        $this->app->handle(Requests::make('GET', '/hold'));
        $this->redis->set("{$prefix}stock", '9'); // another client changes the key the dead request watched

        expect(redisResetGet($this->app, '/buy'))->toBe(['sold' => true])
            ->and($this->redis->get("{$prefix}sold"))->toBe('1');
    });

    it('drops a connection a request left subscribed', function (): void {
        $prefix = $this->prefix;
        $this->app->get('/listen', static function (ClientInterface $redis) use ($prefix): never {
            $redis->subscribe("{$prefix}channel");

            throw new RuntimeException('nobody listens here');
        });

        $this->app->handle(Requests::make('GET', '/listen'));

        expect(redisResetGet($this->app, '/b'))->toBe(['b sees' => 'hello']);
    });

    it('drops a connection whose replies are out of step with its commands', function (): void {
        // A reply nobody read, on a connection left in MULTI: every reply after it answers the command before.
        $this->app->get('/raw', static function (ClientInterface $redis): array {
            $redis->getConnection()->writeRequest(RawCommand::create('MULTI'));

            return [];
        });

        $this->app->handle(Requests::make('GET', '/raw'));

        expect(redisResetGet($this->app, '/b'))->toBe(['b sees' => 'hello']);
    });

    it('keeps a clean connection, and never connects for a request that did not use Redis', function (): void {
        $this->app->get('/up', static fn(): array => ['up' => true]);
        $client = $this->app->container->get(ClientInterface::class);

        redisResetGet($this->app, '/up');
        expect($client->getConnection()->isConnected())->toBeFalse();

        expect(redisResetGet($this->app, '/id'))->toBe(redisResetGet($this->app, '/id'));
    });

    it('drops a cluster or replication connection, which it cannot check node by node', function (): void {
        $client = new Client([redisDsn()], ['cluster' => 'predis']);
        $app = TestApp::make();
        $app->container->instance(ClientInterface::class, $client);
        $app->extend(new Redis())->outerMiddleware(ResetConnection::class);
        $app->get('/b', static fn(ClientInterface $redis): array => ['exists' => $redis->exists('nothing')]);

        expect(redisResetGet($app, '/b'))->toBe(['exists' => 0])
            ->and($client->getConnection()->isConnected())->toBeFalse();
    });
});

/**
 * A connection that answers the reset from a script, and records whether it was dropped: no server needed.
 *
 * @param array<string, Closure(RawCommand): mixed> $replies by command, else OK (ECHO: its argument)
 */
function redisResetScripted(array $replies = []): StreamConnection
{
    return new class (new Parameters(['host' => '127.0.0.1', 'port' => 1, 'database' => '3']), $replies) extends StreamConnection {
        public int $dropped = 0;

        /** @var list<string> */
        public array $sent = [];

        public function __construct(Parameters $parameters, private readonly array $replies)
        {
            parent::__construct($parameters);
        }

        public function isConnected(): bool
        {
            return $this->dropped === 0;
        }

        public function write(string $buffer): void
        {
            $this->sent[] = $buffer;
        }

        public function readResponse(Predis\Command\CommandInterface $command): mixed
        {
            $reply = $this->replies[$command->getId()] ?? null;

            return match (true) {
                $reply !== null => $reply($command),
                $command->getId() === 'ECHO' => $command->getArgument(0),
                default => new Predis\Response\Status('OK'),
            };
        }

        public function disconnect(): void
        {
            ++$this->dropped;
        }
    };
}

describe('the check, reply by reply', function (): void {
    it('keeps a connection whose every reply is the expected one, and sends the DSN database', function (): void {
        $connection = redisResetScripted();

        new ResetConnection(new Client($connection))->process(Requests::make('GET', '/'), new CallbackHandler());

        expect($connection->dropped)->toBe(0)
            ->and(implode('', $connection->sent))->toContain("SELECT\r\n$1\r\n3\r\n");
    });

    it('keeps a connection that had no MULTI open: DISCARD answers its one expected error', function (): void {
        $connection = redisResetScripted([
            'DISCARD' => static fn(): Predis\Response\Error => new Predis\Response\Error('ERR DISCARD without MULTI'),
        ]);

        new ResetConnection(new Client($connection))->process(Requests::make('GET', '/'), new CallbackHandler());

        expect($connection->dropped)->toBe(0);
    });

    it('drops a connection on any other answer to DISCARD, and still answers the request', function (Closure $reply): void {
        $connection = redisResetScripted(['DISCARD' => $reply]);

        $response = new ResetConnection(new Client($connection))->process(
            Requests::make('GET', '/'),
            new CallbackHandler(),
        );

        expect($response->getStatusCode())->toBe(200)
            ->and((string) $response->getBody())->toBe('ok')
            ->and($connection->dropped)->toBe(1);
    })->with([
        'refused by the ACL' => [static fn(): Predis\Response\Error => new Predis\Response\Error(
            "NOPERM User app has no permissions to run the 'discard' command",
        )],
        'a reply meant for another command' => [static fn(): string => 'hello'],
        'the server went away' => [static fn(): never => throw new Predis\Connection\ConnectionException(
            redisResetScripted(),
            'Error while reading line from the server.',
        )],
    ]);

    it('drops a connection whose UNWATCH or SELECT fails', function (string $command): void {
        $connection = redisResetScripted([
            $command => static fn(): Predis\Response\Error => new Predis\Response\Error('ERR something else'),
        ]);

        new ResetConnection(new Client($connection))->process(Requests::make('GET', '/'), new CallbackHandler());

        expect($connection->dropped)->toBe(1);
    })->with(['UNWATCH', 'SELECT']);
});
