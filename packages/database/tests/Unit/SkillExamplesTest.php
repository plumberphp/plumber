<?php

declare(strict_types=1);

namespace Plumber\Database\Tests\Unit\SkillExamples;

use Generator;
use Plumber\Result\Result;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Database;
use Plumber\Database\Driver\MySql;
use Plumber\Database\Driver\Postgres;
use Plumber\Database\Driver\Sqlite;
use Plumber\Database\Enum\SslMode;
use Plumber\Database\Error\ConstraintViolation;
use Plumber\Database\Error\LockNotAcquired;
use Plumber\Database\Error\RowNotFound;
use Plumber\Database\Exception\InvalidConfiguration;
use Plumber\Database\ValueObject\Row;

use function Plumber\Result\err;
use function Plumber\Result\gen;
use function Plumber\Result\ok;

// The samples of packages/database/skills/plumber-database/SKILL.md, run on SQLite, with the answers it prints.
// Change a sample there and change it here.

enum Role: string
{
    case Member = 'member';
    case Admin = 'admin';
}

final readonly class User
{
    public function __construct(
        public int $id,
        public string $name,
        public string $email,
    ) {}
}

final readonly class NewUser
{
    public function __construct(
        public string $name,
        public string $email,
    ) {}

    /** @return array{name: string, email: string} */
    public function toParams(): array
    {
        return ['name' => $this->name, 'email' => $this->email];
    }
}

final readonly class UserNotFound
{
    public function __construct(
        public int $id,
    ) {}
}

final readonly class EmailTaken
{
    public function __construct(
        public string $email,
    ) {}
}

final readonly class InsufficientFunds
{
    public function __construct(
        public int $account,
    ) {}
}

final readonly class TeamNotFound
{
    public function __construct(
        public int $id,
    ) {}
}

final readonly class UserRepository
{
    public function __construct(
        private DatabaseInterface $db,
    ) {}

    /** @return Result<User, UserNotFound> */
    public function find(int $id): Result
    {
        return $this->db
            ->fetchOne(
                <<<'SQL'
                    SELECT id, name, email
                    FROM users
                    WHERE id = :id
                    SQL,
                ['id' => $id],
            )
            ->map(self::hydrate(...))
            ->mapErr(static fn(RowNotFound $_): UserNotFound => new UserNotFound($id));
    }

    /** @return Result<User, EmailTaken> */
    public function add(NewUser $user): Result
    {
        return $this->db
            ->execute('INSERT INTO users (name, email) VALUES (:name, :email)', $user->toParams())
            ->map(fn(): User => new User($this->db->lastInsertId(), $user->name, $user->email))
            ->mapErr(static fn(ConstraintViolation $_): EmailTaken => new EmailTaken($user->email));
    }

    /** @return Result<null, UserNotFound> */
    public function rename(int $id, string $name): Result
    {
        $rows = $this->db
            ->execute('UPDATE users SET name = :name WHERE id = :id', ['name' => $name, 'id' => $id])
            ->expect('Renaming a user cannot violate a constraint.');

        return $rows === 1 ? ok(null) : err(new UserNotFound($id));
    }

    /** @return list<User> */
    public function page(int $afterId, int $limit): array
    {
        return array_map(self::hydrate(...), $this->db->fetchAll(
            <<<'SQL'
                SELECT id, name, email
                FROM users
                WHERE id > :after
                ORDER BY id
                LIMIT :limit
                SQL,
            ['after' => $afterId, 'limit' => $limit],
        ));
    }

    private static function hydrate(Row $row): User
    {
        return new User($row->int('id'), $row->string('name'), $row->string('email'));
    }
}

function skillDatabase(): Database
{
    $db = new Database(new Sqlite());
    (void) $db->execute(
        'CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT NOT NULL UNIQUE)',
    );

    return $db;
}

describe('plumber-database skill: query, Row and parameters', function (): void {
    it('reads typed columns, an enum and a nullable column from a Row', function (): void {
        $db = new Database(new Sqlite());
        (void) $db->execute('CREATE TABLE users (id INTEGER PRIMARY KEY, role TEXT NOT NULL, nick TEXT)');
        (void) $db->execute('INSERT INTO users (id, role, nick) VALUES (?, ?, ?)', [1, Role::Member, null]);

        $row = $db->fetchOne('SELECT id, role, nick FROM users WHERE id = ?', [1])->unwrap();

        expect($row->int('id'))
            ->toBe(1)
            ->and($row->enum('role', Role::class))
            ->toBe(Role::Member)
            ->and($row->isNull('nick') ? null : $row->string('nick'))
            ->toBeNull();
    });

    it('keeps only the last of two columns with one name, with no error', function (): void {
        $db = new Database(new Sqlite());

        $row = $db->fetchOne('SELECT 1 AS id, 2 AS id')->unwrap();

        expect($row->columns)->toBe(['id' => 2]);
    });

    it('binds a nowdoc query by name', function (): void {
        $db = skillDatabase();
        (void) $db->execute('INSERT INTO users (name, email) VALUES (?, ?)', ['Ada', 'ada@example.com']);
        $email = 'ada@example.com';

        $row = $db->fetchOne(
            <<<'SQL'
                SELECT id, name, email
                FROM users
                WHERE email = :email
                LIMIT 1
                SQL,
            ['email' => $email],
        );

        expect($row->unwrap()->string('name'))->toBe('Ada');
    });
});

describe('plumber-database skill: sort keys and LIKE', function (): void {
    it('states the match for a sort key and the LIKE escape these runs check', function (): void {
        $skill = (string) file_get_contents(__DIR__ . '/../../skills/plumber-database/SKILL.md');

        expect($skill)->toContain("strtr(\$term, ['!' => '!!', '%' => '!%', '_' => '!_'])")
            ->toContain("LIKE :pattern ESCAPE '!'")
            ->toContain('`ORDER BY`')
            ->toContain('`match`');
    });

    it('finds %, _ and ! literally, and sorts only by SQL the match wrote', function (): void {
        $db = new Database(new Sqlite());
        $db->script("CREATE TABLE products (name TEXT NOT NULL); INSERT INTO products VALUES ('Model 500'), ('Discount 50%'), ('snake_case'), ('snakeXcase'), ('Bang!');");
        $find = static fn(string $term): array => array_map(
            static fn(Row $row): string => $row->string('name'),
            $db->fetchAll("SELECT name FROM products WHERE 1=1 AND name LIKE :pattern ESCAPE '!'", [
                'pattern' => '%' . strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%',
            ]),
        );
        $orderBy = static fn(string $sort): string => match ($sort) {
            'name' => 'name',
            default => 'rowid',
        };

        expect($find('50%'))->toBe(['Discount 50%'])
            ->and($find('_'))->toBe(['snake_case'])
            ->and($find('!'))->toBe(['Bang!'])
            ->and($orderBy('name; DROP TABLE products'))->toBe('rowid')
            ->and($db->fetchAll('SELECT name FROM products ORDER BY ' . $orderBy('name'))[0]->string('name'))->toBe('Bang!');
    });
});

describe('plumber-database skill: a repository', function (): void {
    it('adds, finds, renames and pages users, turning database errors into the domain\'s own', function (): void {
        $users = new UserRepository(skillDatabase());

        $ada = $users->add(new NewUser('Ada', 'ada@example.com'))->unwrap();
        $duplicate = $users->add(new NewUser('Ada 2', 'ada@example.com'));
        $users->add(new NewUser('Grace', 'grace@example.com'))->unwrap();

        expect($ada->id)
            ->toBe(1)
            ->and($duplicate->isErr() ? $duplicate->error : null)
            ->toEqual(new EmailTaken('ada@example.com'))
            ->and($users->find(1)->unwrap()->name)
            ->toBe('Ada')
            ->and($users->find(9)->isErr() ? $users->find(9)->error : null)
            ->toEqual(new UserNotFound(9))
            ->and($users->rename(1, 'Ada L.')->isOk())
            ->toBeTrue()
            ->and($users->rename(9, 'Nobody')->isErr())
            ->toBeTrue()
            ->and(array_map(static fn(User $user): int => $user->id, $users->page(0, 10)))
            ->toBe([1, 2])
            ->and(array_map(static fn(User $user): int => $user->id, $users->page(1, 10)))
            ->toBe([2])
            ->and($users->page(5, 10))
            ->toBe([]);
    });

    it('counts a rename to the same name as a match', function (): void {
        $users = new UserRepository(skillDatabase());
        $users->add(new NewUser('Ada', 'ada@example.com'))->unwrap();

        expect($users->rename(1, 'Ada')->isOk())->toBeTrue();
    });

    it('answers the lines of the "Test a repository" sample', function (): void {
        $db = new Database(new Sqlite()); // in-memory
        $db->script('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT NOT NULL UNIQUE)');
        $users = new UserRepository($db);

        expect($users->add(new NewUser('Ada', 'ada@example.com'))->unwrap()->id)
            ->toBe(1)
            ->and($users->add(new NewUser('Ada 2', 'ada@example.com'))->error)
            ->toBeInstanceOf(EmailTaken::class)
            ->and($users->find(9)->error)
            ->toBeInstanceOf(UserNotFound::class);
    });

    it('turns "inserted nothing" into the domain error with ensure()', function (): void {
        $db = skillDatabase();
        $name = 'Ada';
        $email = 'ada@example.com';
        $insert = static fn(): Result => $db
            ->execute('INSERT OR IGNORE INTO users (name, email) VALUES (?, ?)', [$name, $email])
            ->ensure(static fn(int $rows): bool => $rows === 1, static fn(): EmailTaken => new EmailTaken($email));

        $first = $insert();
        $second = $insert();

        expect($first->unwrap())
            ->toBe(1)
            ->and($second->isErr() ? $second->error : null)
            ->toEqual(new EmailTaken($email));
    });
});

describe('plumber-database skill: transactions and locks', function (): void {
    it('rolls the transfer back when the first statement breaks a CHECK, and commits otherwise', function (): void {
        $db = new Database(new Sqlite());
        (void) $db->execute('CREATE TABLE accounts (id INTEGER PRIMARY KEY, balance INTEGER NOT NULL CHECK (balance >= 0))');
        (void) $db->execute('INSERT INTO accounts (id, balance) VALUES (1, 100), (2, 0)');
        $from = 1;
        $to = 2;
        $transfer = static fn(int $amount): Result => $db->transaction(static fn(DatabaseInterface $db): Result => $db
            ->execute('UPDATE accounts SET balance = balance - :amount WHERE id = :id', [
                'amount' => $amount,
                'id' => $from,
            ])
            ->mapErr(static fn(ConstraintViolation $_): InsufficientFunds => new InsufficientFunds($from))
            ->andThen(static fn(): Result => $db->execute(
                'UPDATE accounts SET balance = balance + :amount WHERE id = :id',
                ['amount' => $amount, 'id' => $to],
            )));
        $balances = static fn(): array => array_map(
            static fn(Row $row): int => $row->int('balance'),
            $db->fetchAll('SELECT balance FROM accounts ORDER BY id'),
        );

        expect($transfer(30)->isOk())
            ->toBeTrue()
            ->and($balances())
            ->toBe([70, 30])
            ->and($transfer(500)->unwrapErr())
            ->toEqual(new InsufficientFunds(1))
            ->and($balances())
            ->toBe([70, 30]);
    });

    it('ends a gen() transaction at the first Err, rolling the earlier insert back', function (): void {
        $db = skillDatabase();
        (void) $db->execute('CREATE TABLE teams (id INTEGER PRIMARY KEY)');
        (void) $db->execute(
            'CREATE TABLE memberships (user_id INTEGER NOT NULL REFERENCES users (id), team_id INTEGER NOT NULL REFERENCES teams (id))',
        );
        $user = new NewUser('Ada', 'ada@example.com');
        $work = static fn(int $teamId): Result => $db->transaction(static fn(DatabaseInterface $db): Result => gen(
            static function () use ($db, $user, $teamId): Generator {
                $id = yield from $db
                    ->execute('INSERT INTO users (name, email) VALUES (:name, :email)', $user->toParams())
                    ->map(static fn(): int => $db->lastInsertId())
                    ->mapErr(static fn(ConstraintViolation $_): EmailTaken => new EmailTaken($user->email))
                    ->bind();
                yield from $db
                    ->execute('INSERT INTO memberships (user_id, team_id) VALUES (:user, :team)', [
                        'user' => $id,
                        'team' => $teamId,
                    ])
                    ->mapErr(static fn(ConstraintViolation $_): TeamNotFound => new TeamNotFound($teamId)) // foreign key
                    ->bind();

                return ok($id);
            },
        ));
        (void) $db->execute('INSERT INTO teams (id) VALUES (1)');

        $missingTeam = $work(42);
        $users = count($db->fetchAll('SELECT * FROM users'));
        $stored = $work(1);

        expect($missingTeam->unwrapErr())
            ->toEqual(new TeamNotFound(42))
            ->and($users)
            ->toBe(0)
            ->and($stored->unwrap())
            ->toBe(1);
    });

    it('runs the work of a free lock, and answers LockNotAcquired to a second connection without running it', function (): void {
        $path = sys_get_temp_dir() . '/plumber-skill-' . bin2hex(random_bytes(4)) . '.db';
        $first = new Database(new Sqlite($path));
        $second = new Database(new Sqlite($path));
        $printed = '';
        $second->connect();

        try {
            $result = $first->lock('nightly', static fn(): Result => ok('ran'), timeout: 0);
            $blocked = $first->lock('nightly', static function () use ($second, &$printed): Result {
                $inner = $second->lock('nightly', static fn(): Result => ok('ran twice'), timeout: 0);
                $inner->match(
                    ok: static function (string $done) use (&$printed): void {
                        $printed = $done;
                    },
                    err: static function (LockNotAcquired $e) use (&$printed): void {
                        $printed = "{$e->name} is already running\n";
                    },
                );

                return ok('outer');
            });
        } finally {
            @unlink($path);
        }

        expect($result->unwrap())
            ->toBe('ran')
            ->and($blocked->unwrap())
            ->toBe('outer')
            ->and($printed)
            ->toBe("nightly is already running\n");
    });

    it('holds a lock around a transaction', function (): void {
        $db = skillDatabase();

        $result = $db->lock('audit-archive', static fn(DatabaseInterface $db): Result => $db->transaction(
            static fn(DatabaseInterface $db): Result => ok('archived'),
        ), timeout: 5);

        expect($result->unwrap())->toBe('archived');
    });
});

describe('plumber-database skill: bind it once', function (): void {
    it('throws, naming it, for a missing or unusable setting of the Bind it once sample', function (): void {
        $boot = static fn(array $env): MySql => MySql::fromEnvironment($env);
        $env = ['DB_DATABASE' => 'app', 'DB_USERNAME' => 'app', 'DB_PASSWORD' => 'secret'];

        expect($boot($env)->port)
            ->toBe(3_306)
            ->and($boot($env)->host)
            ->toBe('localhost')
            ->and($boot($env)->charset)
            ->toBe('utf8mb4')
            ->and(static fn() => $boot(['DB_DATABASE' => 'app']))
            ->toThrow(InvalidConfiguration::class, 'Set the DB_USERNAME environment variable.')
            ->and(static fn() => $boot($env + ['DB_PORT' => '0']))
            ->toThrow(InvalidConfiguration::class, 'The DB_PORT environment variable must be a port number, 1 to 65535.');
    });

    it('throws, naming DB_SSL_CA, for a host off this machine without TLS settings, and lets DB_SSLMODE=disable in', function (): void {
        $env = ['DB_DATABASE' => 'app', 'DB_USERNAME' => 'app', 'DB_PASSWORD' => 'secret', 'DB_HOST' => 'db'];

        expect(static fn() => MySql::fromEnvironment($env))->toThrow(InvalidConfiguration::class, 'Set the DB_SSL_CA environment variable')
            ->and(static fn() => Postgres::fromEnvironment($env))->toThrow(InvalidConfiguration::class, 'Set the DB_SSL_CA environment variable')
            ->and(MySql::fromEnvironment($env + ['DB_SSLMODE' => 'disable'])->sslCa)->toBeNull()
            ->and(Postgres::fromEnvironment($env + ['DB_SSLMODE' => 'disable'])->sslMode)->toBe(SslMode::Disable)
            ->and(Postgres::fromEnvironment(['DB_HOST' => '/var/run/postgresql'] + $env)->sslMode)->toBeNull()
            ->and(static fn() => MySql::fromEnvironment($env + ['DB_SSLMODE' => 'verify']))
            ->toThrow(InvalidConfiguration::class, 'Set the DB_SSL_CA environment variable.')
            ->and(static fn() => Postgres::fromEnvironment($env + ['DB_SSLMODE' => 'disable', 'DB_SSL_CA' => '/ca.pem']))
            ->toThrow(InvalidConfiguration::class, 'must not be disable next to DB_SSL_CA')
            ->and(new MySql('app', 'app', '', host: 'db')->sslCa)->toBeNull();
    });
});
