<?php

declare(strict_types=1);

use Plumber\Codegen\Actions;
use Plumber\Codegen\Cli;
use Plumber\Codegen\Tests\Support\Fixture\Http\UserController;

function codegenTmp(): string
{
    $dir = sys_get_temp_dir() . '/plumber-codegen-' . bin2hex(random_bytes(4));
    mkdir($dir);

    return $dir;
}

function codegenFixtures(): string
{
    return dirname(__DIR__) . '/Support/Fixture/Http';
}

describe('Actions', function (): void {
    it('writes one class per controller, constants for its own public instance methods only', function (): void {
        $target = codegenTmp();

        $result = new Actions()->generate(codegenFixtures(), $target, 'Plumber\\Codegen\\Tests\\Generated');

        expect($result->unwrap())->toBe(["{$target}/User.php"]);
        $code = (string) file_get_contents("{$target}/User.php");
        expect($code)
            ->toContain('namespace Plumber\\Codegen\\Tests\\Generated;', 'final class User')
            ->toContain("public const array destroy = [\\" . UserController::class . "::class, 'destroy'];")
            ->toContain("public const array store = [\\" . UserController::class . "::class, 'store'];")
            ->not->toContain('inherited', 'make', 'hidden', '__construct');
        expect(strpos($code, 'destroy'))->toBeLessThan(strpos($code, 'store'));

        require $target . '/User.php';
        expect(Plumber\Codegen\Tests\Generated\User::store)->toBe([UserController::class, 'store']);
    });

    it('removes stale generated files and leaves other files alone', function (): void {
        $target = codegenTmp();
        file_put_contents("{$target}/Old.php", '<?php // ' . Actions::MARKER);
        file_put_contents("{$target}/Mine.php", '<?php // handwritten');

        new Actions()->generate(codegenFixtures(), $target, 'Plumber\\Codegen\\Tests\\Generated');

        expect(is_file("{$target}/Old.php"))->toBeFalse()->and(is_file("{$target}/Mine.php"))->toBeTrue();
    });

    it('leaves an unchanged file untouched', function (): void {
        $target = codegenTmp();
        new Actions()->generate(codegenFixtures(), $target, 'Plumber\\Codegen\\Tests\\Generated');
        touch("{$target}/User.php", 1_000_000);
        clearstatcache();

        new Actions()->generate(codegenFixtures(), $target, 'Plumber\\Codegen\\Tests\\Generated');
        clearstatcache();

        expect(filemtime("{$target}/User.php"))->toBe(1_000_000);
    });

    it('check mode writes nothing and fails while the target is stale', function (): void {
        $target = codegenTmp();
        $actions = new Actions();

        expect($actions->generate(codegenFixtures(), $target, 'App', check: true)->isErr())
            ->toBeTrue()
            ->and(is_file("{$target}/User.php"))
            ->toBeFalse();

        $actions->generate(codegenFixtures(), $target, 'App');
        file_put_contents("{$target}/Old.php", '<?php // ' . Actions::MARKER);

        expect($actions->generate(codegenFixtures(), $target, 'App', check: true)->unwrapErr()->message)
            ->toContain('Old.php');

        unlink("{$target}/Old.php");

        expect($actions->generate(codegenFixtures(), $target, 'App', check: true)->isOk())->toBeTrue();
    });

    it('fails and names the path when the target cannot be written', function (): void {
        $target = codegenTmp();
        chmod($target, 0o555);

        $result = new Actions()->generate(codegenFixtures(), $target, 'App');
        chmod($target, 0o755);

        expect($result->isErr())->toBeTrue()->and($result->unwrapErr()->message)->toContain("{$target}/User.php");
    });

    it('fails and names the path when the target directory cannot be created', function (): void {
        $locked = codegenTmp();
        chmod($locked, 0o555);
        $target = "{$locked}/nested/Gen";

        $result = new Actions()->generate(codegenFixtures(), $target, 'App');
        chmod($locked, 0o755);

        expect($result->isErr())->toBeTrue()->and($result->unwrapErr()->message)->toContain($target);
    });

    it('fails and names the path when a stale file cannot be removed', function (): void {
        $target = codegenTmp();
        file_put_contents("{$target}/Old.php", '<?php // ' . Actions::MARKER);
        chmod($target, 0o555);

        $result = new Actions()->generate(codegenFixtures(), $target, 'App');
        chmod($target, 0o755);

        expect($result->isErr())->toBeTrue()->and($result->unwrapErr()->message)->toContain("{$target}/Old.php");
    });

    it('fails on a missing source directory', function (): void {
        $result = new Actions()->generate('/nope', codegenTmp(), 'App');

        expect($result->unwrapErr()->message)->toContain('does not exist');
    });

    it('fails on a class that does not autoload', function (): void {
        $source = codegenTmp();
        file_put_contents("{$source}/Ghost.php", "<?php\nnamespace Ghost;\nfinal class GhostController {}\n");

        $result = new Actions()->generate($source, codegenTmp(), 'App');

        expect($result->unwrapErr()->message)->toContain('Ghost\\GhostController')->toContain('does not autoload');
    });
});

describe('Cli', function (): void {
    it('prints usage and exits 2 on bad arguments', function (): void {
        expect(Cli::main(['plumber-codegen']))->toBe(2);
    });

    it('generates and exits 0', function (): void {
        $target = codegenTmp();

        expect(Cli::main(['plumber-codegen', 'actions', codegenFixtures(), $target, '\\App\\Gen']))
            ->toBe(0)
            ->and(is_file("{$target}/User.php"))
            ->toBeTrue();
    });

    it('--check exits 0 when current and 1 when stale', function (): void {
        $target = codegenTmp();
        $args = ['plumber-codegen', 'actions', '--check', codegenFixtures(), $target, 'App'];

        expect(Cli::main($args))->toBe(1);
        Cli::main(['plumber-codegen', 'actions', codegenFixtures(), $target, 'App']);
        expect(Cli::main($args))->toBe(0);
    });

    it('exits 1 when the target cannot be written', function (): void {
        $target = codegenTmp();
        chmod($target, 0o555);

        $code = Cli::main(['plumber-codegen', 'actions', codegenFixtures(), $target, 'App']);
        chmod($target, 0o755);

        expect($code)->toBe(1);
    });

    it('exits 1 with the error', function (): void {
        expect(Cli::main(['plumber-codegen', 'actions', '/nope', codegenTmp(), 'App']))->toBe(1);
    });
});
