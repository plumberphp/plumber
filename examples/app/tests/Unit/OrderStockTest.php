<?php

declare(strict_types=1);

use App\Stock\Enum\StockStatus;
use App\Stock\Error\{OrderBusy, OrderNotFound, OutOfStock, WrongStatus};
use App\Stock\{OrderStock, TransactionRetry};
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Database;
use Plumber\Database\Driver\Sqlite;
use Plumber\Database\ValueObject\Row;
use Plumber\Result\Result;

use function Plumber\Result\ok;

/**
 * OrderStock on a SQLite file: database/006_stock.sql is portable SQL, so the migration itself builds the tables. A
 * file, not :memory:, so a second connection can hold the order's lock.
 */
describe('OrderStock', function (): void {
    beforeEach(function (): void {
        $this->path = sys_get_temp_dir() . '/example-stock-' . getmypid() . '.sqlite';
        is_file($this->path) && unlink($this->path);
        $this->db = new Database(new Sqlite($this->path));
        $this->db->script((string) file_get_contents(__DIR__ . '/../../database/006_stock.sql'));
        $this->db->script(
            <<<'SQL'
                INSERT INTO orders (id) VALUES (1), (2), (3), (4);
                INSERT INTO products (id, stock) VALUES (10, 5), (20, 1);
                INSERT INTO order_lines VALUES (1, 10, 2), (1, 20, 1), (2, 10, 1), (2, 20, 1), (3, 10, 1), (4, 10, 1);
                SQL,
        );
        $this->stock = new OrderStock($this->db);
        $this->until = new DateTimeImmutable('2026-01-01 12:15:00', new DateTimeZone('Europe/Budapest'));
        $this->stocks = fn(): array => array_map(
            static fn(Row $row): int => $row->int('stock'),
            $this->db->fetchAll('SELECT stock FROM products ORDER BY id'),
        );
        $this->order = fn(int $id): Row => $this->db
            ->fetchOne('SELECT status, reserved_until FROM orders WHERE id = ?', [$id])
            ->unwrap();
    });

    afterEach(function (): void {
        $this->db->disconnect();
        is_file($this->path) && unlink($this->path);
    });

    it('reserves every line until the given time, stored in UTC, and answers WrongStatus to a second try', function (): void {
        expect($this->stock->reserve(1, $this->until)->unwrap())->toBeNull()
            ->and(($this->stocks)())->toBe([3, 0])
            ->and(($this->order)(1)->columns)->toBe(['status' => 'reserved', 'reserved_until' => '2026-01-01 11:15:00'])
            ->and($this->stock->reserve(1, $this->until)->unwrapErr())->toEqual(new WrongStatus(1, StockStatus::Reserved))
            ->and(($this->stocks)())->toBe([3, 0]);
    });

    it('rolls back the claim and the lines taken before a short one, saying what is left', function (): void {
        $this->stock->reserve(1, $this->until)->unwrap(); // takes the last unit of product 20

        expect($this->stock->reserve(2, $this->until)->unwrapErr())->toEqual(new OutOfStock(20, 1, 0))
            ->and(($this->stocks)())->toBe([3, 0]) // product 10's unit came back
            ->and(($this->order)(2)->string('status'))->toBe('pending');
    });

    it('answers OrderNotFound for an order that does not exist', function (): void {
        expect($this->stock->reserve(99, $this->until)->unwrapErr())->toEqual(new OrderNotFound(99))
            ->and($this->stock->confirm(99)->unwrapErr())->toEqual(new OrderNotFound(99));
    });

    it('confirms a reserved order once, and nothing else', function (): void {
        $this->stock->reserve(1, $this->until)->unwrap();

        expect($this->stock->confirm(2)->unwrapErr())->toEqual(new WrongStatus(2, StockStatus::Pending))
            ->and($this->stock->confirm(1)->unwrap())->toBeNull()
            ->and(($this->order)(1)->columns)->toBe(['status' => 'paid', 'reserved_until' => null])
            ->and($this->stock->confirm(1)->unwrapErr())->toEqual(new WrongStatus(1, StockStatus::Paid))
            ->and($this->stock->release(1)->unwrapErr())->toEqual(new WrongStatus(1, StockStatus::Paid))
            ->and(($this->stocks)())->toBe([3, 0]); // sold, not returned
    });

    it('returns the stock of a released order once, and refuses to confirm it afterwards', function (): void {
        $this->stock->reserve(1, $this->until)->unwrap();

        expect($this->stock->release(1)->unwrap())->toBeNull()
            ->and(($this->stocks)())->toBe([5, 1])
            ->and($this->stock->release(1)->unwrapErr())->toEqual(new WrongStatus(1, StockStatus::Released))
            ->and(($this->stocks)())->toBe([5, 1])
            ->and($this->stock->confirm(1)->unwrapErr())->toEqual(new WrongStatus(1, StockStatus::Released));
    });

    it('releases only the holds that ran out, and leaves paid orders alone', function (): void {
        $this->stock->reserve(1, $this->until)->unwrap();
        $this->stock->reserve(3, $this->until->modify('+1 hour'))->unwrap();
        $this->stock->reserve(4, $this->until)->unwrap();
        $this->stock->confirm(4)->unwrap();

        expect($this->stock->releaseExpired($this->until->modify('+1 minute')))->toBe(1)
            ->and(($this->order)(1)->string('status'))->toBe('released')
            ->and(($this->order)(3)->string('status'))->toBe('reserved')
            ->and(($this->order)(4)->string('status'))->toBe('paid')
            ->and(($this->stocks)())->toBe([3, 1]) // order 1's 2 + 1 came back; 3 and 4 hold one each
            ->and($this->stock->releaseExpired($this->until->modify('+1 minute')))->toBe(0);
    });

    it('answers OrderBusy without running the work while another connection holds the order', function (): void {
        $other = new Database(new Sqlite($this->path));
        $stock = new OrderStock($this->db, lockTimeout: 0);

        $busy = $other->lock('order-3', static fn(): Result => ok($stock->reserve(3, new DateTimeImmutable())))->unwrap();
        $skipped = $other->lock(
            'order-3',
            static fn(): Result => ok($stock->releaseExpired(new DateTimeImmutable('2030-01-01'))),
        );
        $other->disconnect();

        expect($busy->unwrapErr())->toEqual(new OrderBusy(3))
            ->and(($this->order)(3)->string('status'))->toBe('pending')
            ->and($skipped->unwrap())->toBe(0)
            ->and($stock->reserve(3, new DateTimeImmutable())->isOk())->toBeTrue(); // free again
    });
});

describe('TransactionRetry', function (): void {
    $failWith = static function (string $sqlState): PDOException {
        $e = new PDOException('failed');
        new ReflectionProperty(Exception::class, 'code')->setValue($e, $sqlState);

        return $e;
    };

    it('runs the work again after a serialization failure, and commits', function () use ($failWith): void {
        $db = new Database(new Sqlite());
        $db->execute('CREATE TABLE t (id INTEGER)')->unwrap();
        $runs = 0;

        $result = TransactionRetry::run($db, function (DatabaseInterface $db) use (&$runs, $failWith): Result {
            $db->execute('INSERT INTO t VALUES (1)')->unwrap();
            if (++$runs === 1) {
                throw $failWith('40001');
            }

            return ok($runs);
        });

        expect($result->unwrap())->toBe(2)
            ->and($db->fetchAll('SELECT id FROM t'))->toHaveCount(1); // the first attempt was rolled back
    });

    it('throws anything else at once, and gives up after the last attempt', function () use ($failWith): void {
        $db = new Database(new Sqlite());
        $runs = 0;
        $fail = static function (string $sqlState) use (&$runs, $failWith): callable {
            return static function () use ($sqlState, &$runs, $failWith): never {
                ++$runs;

                throw $failWith($sqlState);
            };
        };

        expect(fn(): Result => TransactionRetry::run($db, $fail('42S02')))->toThrow(PDOException::class);
        expect($runs)->toBe(1);
        $runs = 0;
        expect(fn(): Result => TransactionRetry::run($db, $fail('40P01'), attempts: 2))->toThrow(PDOException::class);
        expect($runs)->toBe(2);
    });
});
