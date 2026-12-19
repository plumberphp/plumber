<?php

declare(strict_types=1);

namespace App\Tests\Feature\Cookbook;

use PDOException;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Database;
use Plumber\Database\Driver\Sqlite;

/**
 * The php blocks typed on the docs/cookbook/*.md pages, by page. A recipe imports its code from a tested example; the
 * few blocks a page types itself run here, so they can't drift from the packages either.
 *
 * @return array<string, list<string>>
 */
function cookbookBlocks(): array
{
    $blocks = [];
    foreach (glob(__DIR__ . '/../../../../docs/cookbook/*.md') ?: [] as $page) {
        $name = basename($page, '.md');
        $inCode = false;
        foreach (explode("\n", (string) file_get_contents($page)) as $line) {
            if (!$inCode && $line === '```php') {
                $inCode = true;
                $blocks[$name][] = '';
            } elseif ($inCode && $line === '```') {
                $inCode = false;
            } elseif ($inCode) {
                $blocks[$name][array_key_last($blocks[$name])] .= $line . "\n";
            }
        }
    }

    return $blocks;
}

/**
 * The names a block's `use` lines import, group uses expanded: [kind, fully qualified name], kind '' or 'function'.
 *
 * @return list<array{string, string}>
 */
function cookbookImports(string $block): array
{
    $names = [];
    preg_match_all('/^use (?:(function|const) )?([^;]+);$/m', $block, $uses, PREG_SET_ORDER);
    foreach ($uses as [, $kind, $clause]) {
        $members = preg_match('/^(.+?)\\\\\{(.+)\}$/', $clause, $group) === 1
            ? array_map(static fn(string $member): string => $group[1] . '\\' . trim($member), explode(',', $group[2]))
            : [$clause];
        foreach ($members as $member) {
            $names[] = [$kind, trim(explode(' as ', $member)[0])];
        }
    }

    return $names;
}

describe('cookbook', function (): void {
    it('runs every php block a recipe page types', function (): void {
        // A page that gains a block needs a test below, and a line here.
        expect(array_map(count(...), cookbookBlocks()))->toBe(['index' => 1, 'schema-and-migrations' => 1]);
    });

    it('lists use lines on the index that all name something real', function (): void {
        $block = cookbookBlocks()['index'][0];
        $imports = cookbookImports($block);
        $script = tempnam(sys_get_temp_dir(), 'cookbook-index-');
        file_put_contents($script, "<?php\n\ndeclare(strict_types=1);\n\n{$block}");

        try {
            require $script; // it parses: imports alone run nothing
        } finally {
            unlink($script);
        }

        expect(count($imports))->toBeGreaterThan(5)
            ->and(preg_match_all('/^use .+;$/m', $block))->toBe(count(array_filter(explode("\n", $block))));
        foreach ($imports as [$kind, $name]) {
            $exists = $kind === 'function'
                ? function_exists($name)
                : class_exists($name) || interface_exists($name) || enum_exists($name);
            expect($exists)->toBeTrue("{$name} does not exist");
        }
    });
});

describe('cookbook: schema and migrations', function (): void {
    beforeEach(function (): void {
        // The block runs as <root>/bin/migrate.php, so its dirname(__DIR__) . '/database' is <root>/database.
        $this->root = sys_get_temp_dir() . '/cookbook-migrate-' . bin2hex(random_bytes(4));
        mkdir("{$this->root}/bin", recursive: true);
        mkdir("{$this->root}/database");
        $block = cookbookBlocks()['schema-and-migrations'][0];
        file_put_contents("{$this->root}/bin/migrate.php", "<?php\n\ndeclare(strict_types=1);\n\n{$block}");
        file_put_contents(
            "{$this->root}/database/001_products.sql",
            "CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT NOT NULL);\n"
            . "INSERT INTO products (name) VALUES ('kettle');\n",
        );
        file_put_contents(
            "{$this->root}/database/002_stock.sql",
            "ALTER TABLE products ADD COLUMN stock INTEGER NOT NULL DEFAULT 0;\n",
        );

        $this->db = new Database(new Sqlite(':memory:'));
        $this->migrate = function (): void {
            $db = $this->db;
            require "{$this->root}/bin/migrate.php";
        };
        $this->ran = fn(): array => array_map(
            static fn($row): string => $row->string('name'),
            $this->db->fetchAll('SELECT name FROM migrations ORDER BY name'),
        );
    });

    afterEach(function (): void {
        array_map(unlink(...), [...glob("{$this->root}/database/*") ?: [], "{$this->root}/bin/migrate.php"]);
        array_map(rmdir(...), ["{$this->root}/database", "{$this->root}/bin", $this->root]);
    });

    it('applies each file once, in name order, and a new file on the next run', function (): void {
        /** @var DatabaseInterface $db */
        $db = $this->db;
        ($this->migrate)();
        ($this->migrate)(); // 001 again would fail: the table exists; 002 again: the column exists

        expect(($this->ran)())->toBe(['001_products.sql', '002_stock.sql'])
            ->and($db->fetchAll('SELECT name, stock FROM products'))->toHaveCount(1);

        file_put_contents("{$this->root}/database/003_mug.sql", "INSERT INTO products (name, stock) VALUES ('mug', 5);\n");
        ($this->migrate)();

        expect(($this->ran)())->toBe(['001_products.sql', '002_stock.sql', '003_mug.sql'])
            ->and($db->fetchAll('SELECT id FROM products'))->toHaveCount(2);
    });

    it('stops at a failing file, keeps its statements before the failure on SQLite, and records nothing', function (): void {
        file_put_contents("{$this->root}/database/003_broken.sql", "CREATE TABLE tags (id INTEGER);\nNOT SQL;\n");

        expect(fn() => ($this->migrate)())->toThrow(PDOException::class);
        expect(($this->ran)())->toBe(['001_products.sql', '002_stock.sql'])
            ->and($this->db->fetchAll('SELECT id FROM tags'))->toBe([]);
    });
});
