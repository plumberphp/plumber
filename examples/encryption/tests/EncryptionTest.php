<?php

declare(strict_types=1);

use Marketplace\Crypto\Exception\DecryptionFailed;
use Marketplace\Crypto\Keyring;
use Marketplace\Crypto\ValueObject\Sealed;
use Marketplace\DriverFromEnvironment;
use Marketplace\Order\Error\AlreadyStored;
use Marketplace\Order\Error\InvalidOrder;
use Marketplace\Order\Error\OrderNotFound;
use Marketplace\Order\MarketplaceOrders;
use Marketplace\Order\ValueObject\NewOrder;
use Marketplace\Order\ValueObject\Order;
use Plumber\App;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Database;
use Plumber\Database\Error\LockNotAcquired;
use Plumber\Result\Result;
use Plumber\Tests\Support\Requests;

use function Plumber\Result\ok;

/**
 * SQLite always runs. MySQL, MariaDB and PostgreSQL run against the servers of the example's compose.yaml, started by
 * tests/run.sh (PLUMBER_ENCRYPTION_SERVERS=1); without them those cases are skipped.
 */
dataset('encryption drivers', ['sqlite', 'mysql', 'mariadb', 'pgsql']);

function encryptionKey(): string
{
    return base64_encode(random_bytes(32));
}

/**
 * @return array<string, string>
 */
function encryptionEnv(string $driver, string $keys, string $indexKey): array
{
    $server = ['DB_HOST' => '127.0.0.1', 'DB_DATABASE' => 'app', 'DB_USERNAME' => 'app', 'DB_PASSWORD' => 'secret'];

    return ['ENCRYPTION_KEYS' => $keys, 'BLIND_INDEX_KEY' => $indexKey] + match ($driver) {
        'sqlite' => ['DB_DRIVER' => 'sqlite', 'DB_PATH' => (string) tempnam(sys_get_temp_dir(), 'encryption-')],
        'mysql' => ['DB_DRIVER' => 'mysql', 'DB_PORT' => '23306'] + $server,
        'mariadb' => ['DB_DRIVER' => 'mysql', 'DB_PORT' => '23307'] + $server,
        'pgsql' => ['DB_DRIVER' => 'pgsql', 'DB_PORT' => '25432'] + $server,
    };
}

/**
 * An empty marketplace_orders table, the schema applied twice: bin/migrate.php applies it on every start.
 *
 * @param array<string, string> $env
 */
function encryptionDatabase(array $env): DatabaseInterface
{
    $pdo = DriverFromEnvironment::make($env)->connect();
    $pdo->exec('DROP TABLE IF EXISTS marketplace_orders');
    $schema = (string) file_get_contents(__DIR__ . "/../database/schema/{$env['DB_DRIVER']}.sql");
    $pdo->exec($schema);
    $pdo->exec($schema);

    return new Database(DriverFromEnvironment::make($env));
}

/**
 * @return array{DatabaseInterface, MarketplaceOrders, array<string, string>}
 */
function encryptionOrders(string $driver, string $keys = '', string $indexKey = ''): array
{
    if ($driver !== 'sqlite' && getenv('PLUMBER_ENCRYPTION_SERVERS') !== '1') {
        test()->markTestSkipped('needs the servers of examples/encryption/compose.yaml: tests/run.sh');
    }

    $env = encryptionEnv($driver, $keys === '' ? '1:' . encryptionKey() : $keys, $indexKey === '' ? encryptionKey() : $indexKey);
    $db = encryptionDatabase($env);

    return [$db, new MarketplaceOrders($db, Keyring::fromEnvironment($env)), $env];
}

/**
 * @return array<string, mixed>
 */
function encryptionTemuOrder(string $sn = 'PO-211-0001', string $email = 'ada@example.com'): array
{
    return [
        'order_sn' => $sn,
        'total' => 2_599,
        'currency' => 'EUR',
        'buyer' => ['name' => 'Ada Lovelace', 'email' => $email, 'phone' => '+36 1 234 5678'],
        'shipping_address' => ['line1' => '12 Example Street', 'city' => 'Budapest', 'postcode' => '1052', 'country' => 'HU'],
    ];
}

function encryptionNewOrder(string $sn = 'PO-211-0001', string $email = 'ada@example.com'): NewOrder
{
    return NewOrder::fromTemu(encryptionTemuOrder($sn, $email))->expect('a valid order');
}

describe('Keyring', function (): void {
    beforeEach(function (): void {
        $this->keyring = Keyring::fromEnvironment(['ENCRYPTION_KEYS' => '1:' . encryptionKey(), 'BLIND_INDEX_KEY' => encryptionKey()]);
    });

    it('opens what it sealed, and seals the same value differently every time', function (): void {
        $a = $this->keyring->encrypt('secret', 'row-1');
        $b = $this->keyring->encrypt('secret', 'row-1');

        expect($a->ciphertext)->not->toBe($b->ciphertext);
        expect($this->keyring->decrypt($a, 'row-1'))->toBe('secret');
        expect($this->keyring->decrypt($b, 'row-1'))->toBe('secret');
    });

    it('refuses a value that was changed, moved to another row, relabelled or sealed with a retired key', function (Closure $change): void {
        $sealed = $this->keyring->encrypt('secret', 'row-1');
        [$changed, $context] = $change($sealed);

        expect(fn() => $this->keyring->decrypt($changed, $context))->toThrow(DecryptionFailed::class);
    })->with([
        'a flipped byte' => [static function (Sealed $s): array {
            $raw = (string) base64_decode($s->ciphertext, true);
            $raw[30] = chr(ord($raw[30]) ^ 1);

            return [new Sealed($s->keyId, base64_encode($raw)), 'row-1'];
        }],
        'truncated' => [static fn(Sealed $s): array => [new Sealed($s->keyId, substr($s->ciphertext, 0, 40)), 'row-1']],
        'not base64' => [static fn(Sealed $s): array => [new Sealed($s->keyId, '***'), 'row-1']],
        'another row' => [static fn(Sealed $s): array => [$s, 'row-2']],
        'an unknown key id' => [static fn(Sealed $s): array => [new Sealed(9, $s->ciphertext), 'row-1']],
    ]);

    it('opens values of every key it holds, and seals with the first', function (): void {
        $old = encryptionKey();
        $index = encryptionKey();
        $before = Keyring::fromEnvironment(['ENCRYPTION_KEYS' => "1:{$old}", 'BLIND_INDEX_KEY' => $index]);
        $after = Keyring::fromEnvironment(['ENCRYPTION_KEYS' => '2:' . encryptionKey() . ",1:{$old}", 'BLIND_INDEX_KEY' => $index]);

        $sealed = $before->encrypt('secret', 'row-1');

        expect($after->decrypt($sealed, 'row-1'))->toBe('secret');
        expect($after->currentKeyId)->toBe(2);
        expect($after->encrypt('secret', 'row-1')->keyId)->toBe(2);
        expect($after->blindIndex('a'))->toBe($before->blindIndex('a'));
    });

    it('refuses to start with a missing or malformed key', function (array $env, string $message): void {
        expect(fn() => Keyring::fromEnvironment($env))->toThrow(InvalidArgumentException::class, $message);
    })->with([
        'no keys' => [['BLIND_INDEX_KEY' => base64_encode(str_repeat('k', 32))], 'each entry is `id:base64key`'],
        'no id' => [['ENCRYPTION_KEYS' => base64_encode(str_repeat('k', 32))], 'each entry is `id:base64key`'],
        'a short key' => [['ENCRYPTION_KEYS' => '1:' . base64_encode('short')], 'must be 32 random bytes'],
        'an id twice' => [['ENCRYPTION_KEYS' => '1:' . base64_encode(str_repeat('k', 32)) . ',1:' . base64_encode(str_repeat('j', 32))], 'appears twice'],
        'no index key' => [['ENCRYPTION_KEYS' => '1:' . base64_encode(str_repeat('k', 32))], 'BLIND_INDEX_KEY'],
        'the index key is the encryption key' => [['ENCRYPTION_KEYS' => '1:a2tra2tra2tra2tra2tra2tra2tra2tra2tra2tra2s=', 'BLIND_INDEX_KEY' => 'a2tra2tra2tra2tra2tra2tra2tra2tra2tra2tra2s='], 'a key of its own'],
        'the index key is an older encryption key' => [['ENCRYPTION_KEYS' => '2:' . base64_encode(str_repeat('j', 32)) . ',1:a2tra2tra2tra2tra2tra2tra2tra2tra2tra2tra2s=', 'BLIND_INDEX_KEY' => 'a2tra2tra2tra2tra2tra2tra2tra2tra2tra2tra2s='], 'a key of its own'],
        // Strict base64_decode() skips whitespace and ignores the unused bits of the last character.
        'the index key is the encryption key, spaced out' => [['ENCRYPTION_KEYS' => '1:a2tra2tra2tra2tra2tra2tra2tra2tra2tra2tra2s=', 'BLIND_INDEX_KEY' => 'a2tra2tra2t ra2tra2tra2 tra2tra2tra2 tra2tra2s='], 'a key of its own'],
        'the index key is the encryption key, its spare bits set' => [['ENCRYPTION_KEYS' => '1:a2tra2tra2tra2tra2tra2tra2tra2tra2tra2tra2s=', 'BLIND_INDEX_KEY' => 'a2tra2tra2tra2tra2tra2tra2tra2tra2tra2tra2t='], 'a key of its own'],
    ]);
});

describe('MarketplaceOrders', function (): void {
    it('stores the buyer encrypted, and reads it back', function (string $driver): void {
        [$db, $orders] = encryptionOrders($driver);

        $id = $orders->store(encryptionNewOrder())->expect('a new order');
        $order = $orders->find($id)->expect('the stored order');

        expect($order->externalId)->toBe('PO-211-0001');
        expect($order->buyer->name)->toBe('Ada Lovelace');
        expect($order->buyer->address['line1'])->toBe('12 Example Street');

        $row = $db->fetchOne('SELECT buyer, buyer_email_index FROM marketplace_orders WHERE id = ?', [$id])->expect('the row');
        foreach (['Ada', 'ada@example.com', '234 5678', 'Budapest'] as $plaintext) {
            expect($row->string('buyer'))->not->toContain($plaintext);
        }
        expect($row->string('buyer_email_index'))->toMatch('/^[0-9a-f]{64}$/');
    })->with('encryption drivers');

    it('answers an order sent again with the id it was stored under', function (string $driver): void {
        [, $orders] = encryptionOrders($driver);

        $id = $orders->store(encryptionNewOrder())->expect('a new order');

        expect($orders->store(encryptionNewOrder())->unwrapErr())->toEqual(new AlreadyStored($id));
    })->with('encryption drivers');

    it('answers OrderNotFound for an id that has no order', function (string $driver): void {
        [, $orders] = encryptionOrders($driver);

        expect($orders->find(404)->unwrapErr())->toEqual(new OrderNotFound(404));
    })->with('encryption drivers');

    it('finds every order of a buyer by email, whatever its case, and only those', function (string $driver): void {
        [, $orders] = encryptionOrders($driver);
        (void) $orders->store(encryptionNewOrder('PO-1', 'ada@example.com'))->expect('stored');
        (void) $orders->store(encryptionNewOrder('PO-2', 'grace@example.com'))->expect('stored');
        (void) $orders->store(encryptionNewOrder('PO-3', 'Ada@Example.com'))->expect('stored');

        $found = $orders->findByBuyerEmail(' ADA@example.COM ');

        expect(array_map(static fn(Order $o): string => $o->externalId, $found))->toBe(['PO-1', 'PO-3']);
        expect($orders->findByBuyerEmail('nobody@example.com'))->toBe([]);
    })->with('encryption drivers');

    it('moves every order to the new key, in batches, and the old key can go', function (string $driver): void {
        $old = '1:' . encryptionKey();
        $new = '2:' . encryptionKey();
        $index = encryptionKey();
        [$db, $before, $env] = encryptionOrders($driver, $old, $index);
        foreach (['PO-1', 'PO-2', 'PO-3'] as $sn) {
            (void) $before->store(encryptionNewOrder($sn))->expect('stored');
        }

        $after = new MarketplaceOrders($db, Keyring::fromEnvironment(['ENCRYPTION_KEYS' => "{$new},{$old}"] + $env));
        (void) $after->store(encryptionNewOrder('PO-4'))->expect('stored under the new key');

        expect($after->keyUsage())->toBe([1 => 3, 2 => 1]);
        expect($after->rotate(batch: 2)->unwrap())->toBe(3);
        expect($after->keyUsage())->toBe([2 => 4]);
        expect($after->rotate()->unwrap())->toBe(0);

        $only = new MarketplaceOrders($db, Keyring::fromEnvironment(['ENCRYPTION_KEYS' => $new] + $env));
        expect($only->findByBuyerEmail('ada@example.com'))->toHaveCount(4);
        expect(fn() => $before->find(1))->toThrow(DecryptionFailed::class);
    })->with('encryption drivers');

    it('lets one rotation run at a time', function (string $driver): void {
        [$db, $orders, $env] = encryptionOrders($driver);
        $other = new Database(DriverFromEnvironment::make($env));

        $inner = $other->lock(
            'marketplace-orders-rotate',
            static fn(DatabaseInterface $_): Result => ok($orders->rotate()),
        )->unwrap();

        expect($inner->unwrapErr())->toBeInstanceOf(LockNotAcquired::class);
        expect($db->fetchOne('SELECT 1 AS one')->isOk())->toBeTrue();
    })->with('encryption drivers');
});

describe('NewOrder::fromTemu', function (): void {
    it('names every field that is wrong', function (): void {
        $error = NewOrder::fromTemu([
            'order_sn' => '',
            'total' => -1,
            'currency' => 'eur',
            'buyer' => ['name' => ' ', 'email' => 'nope', 'phone' => 5],
            'shipping_address' => ['line1' => ''],
        ])->unwrapErr();

        expect($error)->toBeInstanceOf(InvalidOrder::class);
        expect(array_keys($error->errors))->toBe([
            'order_sn',
            'total',
            'currency',
            'buyer.name',
            'buyer.email',
            'buyer.phone',
            'shipping_address',
        ]);
        expect(NewOrder::fromTemu('not an object')->isErr())->toBeTrue();
    });
});

/**
 * The example is its own Composer project (examples/encryption/vendor), so here its bootstrap runs on the root
 * autoloader: the one line that requires its own is dropped. Its settings are read at boot, then put back.
 */
function encryptionApp(): App
{
    $env = encryptionEnv('sqlite', '1:' . encryptionKey(), encryptionKey()) + ['API_KEY' => 'ci-key'];
    (void) encryptionDatabase($env);
    $saved = array_map(getenv(...), array_combine(array_keys($env), array_keys($env)));
    foreach ($env as $name => $value) {
        putenv("{$name}={$value}");
    }

    $source = (string) file_get_contents(__DIR__ . '/../bootstrap.php');
    $bootstrap = str_replace("require __DIR__ . '/vendor/autoload.php';", '', $source, $count);
    expect($count)->toBe(1);
    $script = (string) tempnam(sys_get_temp_dir(), 'encryption-bootstrap-');
    file_put_contents($script, $bootstrap);

    try {
        return require $script;
    } finally {
        unlink($script);
        foreach ($saved as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }
}

describe('the API', function (): void {
    it('stores a Temu order, answers a resend with the same id, and reads it back by id', function (): void {
        $app = encryptionApp();
        $post = static fn(array $body): Psr\Http\Message\ResponseInterface => $app->handle(
            Requests::json('POST', '/temu/orders', $body)->withHeader('Authorization', 'Bearer ci-key'),
        );

        $created = $post(encryptionTemuOrder());
        expect($created->getStatusCode())->toBe(201);
        $id = Requests::decode($created)['id'];

        $again = $post(encryptionTemuOrder());
        expect($again->getStatusCode())->toBe(200);
        expect(Requests::decode($again)['id'])->toBe($id);

        $get = static fn(string $uri): Psr\Http\Message\ResponseInterface => $app->handle(
            Requests::make('GET', $uri)->withHeader('Authorization', 'Bearer ci-key'),
        );
        expect(Requests::decode($get("/orders/{$id}"))['buyer']['email'])->toBe('ada@example.com');
        expect($get('/orders/999')->getStatusCode())->toBe(404);
        expect($post(['order_sn' => 'x'])->getStatusCode())->toBe(422);
    });

    it('finds a buyer\'s orders by an email in the body, never by one in the URL', function (): void {
        $app = encryptionApp();
        $send = static fn(Psr\Http\Message\ServerRequestInterface $request): Psr\Http\Message\ResponseInterface => $app->handle(
            $request->withHeader('Authorization', 'Bearer ci-key'),
        );
        $search = static fn(array $body): Psr\Http\Message\ResponseInterface => $send(Requests::json('POST', '/orders/search', $body));
        $send(Requests::json('POST', '/temu/orders', encryptionTemuOrder()));

        $found = $search(['email' => ' ADA@example.com ']);
        $none = $search(['email' => 'eve@example.com']);

        expect([$found->getStatusCode(), $none->getStatusCode()])->toBe([200, 200])
            ->and(array_map(static fn(array $order): string => $order['buyer']['email'], Requests::decode($found)))->toBe(['ada@example.com'])
            ->and(Requests::decode($none))->toBe([])
            ->and($search([])->getStatusCode())->toBe(422)
            ->and($search(['email' => ['ada@example.com']])->getStatusCode())->toBe(422)
            ->and($search(['email' => ' '])->getStatusCode())->toBe(422)
            ->and($send(Requests::make('GET', '/orders?email=ada@example.com'))->getStatusCode())->toBe(404);
    });

    it('answers 401 without the API key, except on /up', function (): void {
        $app = encryptionApp();

        expect($app->handle(Requests::json('POST', '/orders/search', ['email' => 'a@b.c']))->getStatusCode())->toBe(401);
        expect($app->handle(Requests::json('POST', '/temu/orders', encryptionTemuOrder()))->getStatusCode())->toBe(401);
        expect($app->handle(Requests::make('GET', '/up'))->getStatusCode())->toBe(200);
    });
});
