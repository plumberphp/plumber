<?php

declare(strict_types=1);

use Plumber\App;
use Plumber\Codegen\Internal\Cli;
use Plumber\Codegen\Tests\Support\Fixture\Http\UserController;
use Plumber\Codegen\Tests\Support\Fixture\Routed\InvoiceController;
use Plumber\Container\Container;
use Plumber\Http\Enum\Method;
use Plumber\Routing\Router;
use Plumber\Tests\Support\RecordingLogger;
use Psr\Log\LoggerInterface;

// The samples of packages/codegen/skills/plumber-codegen/SKILL.md, run with the commands it names.
// Change a sample there and change it here.

function codegenSkillTmp(): string
{
    $dir = sys_get_temp_dir() . '/plumber-codegen-skill-' . bin2hex(random_bytes(4));
    mkdir($dir);

    return $dir;
}

function codegenSkillApp(): App
{
    $container = new Container();
    $container->instance(LoggerInterface::class, new RecordingLogger());

    return new App($container);
}

describe('plumber-codegen skill: actions', function (): void {
    it('registers a route with the generated constant instead of the [class, method] array', function (): void {
        $target = codegenSkillTmp();
        $fixtures = dirname(__DIR__) . '/Support/Fixture/Http';

        expect(Cli::main(['plumber-codegen', 'actions', $fixtures, $target, 'Plumber\\Codegen\\Tests\\SkillGenerated']))
            ->toBe(0);
        require "{$target}/User.php";

        $app = codegenSkillApp();
        $route = $app->post('/users', Plumber\Codegen\Tests\SkillGenerated\User::store);

        expect($route->handler)
            ->toBe([UserController::class, 'store'])
            ->and(Plumber\Codegen\Tests\SkillGenerated\User::store)
            ->toBe([UserController::class, 'store'])
            ->and((string) file_get_contents("{$target}/User.php"))
            ->toContain('@generated')
            ->and(is_file("{$target}/Health.php"))
            ->toBeFalse();
    });

    it('exits 1 under --check when the target is stale, 0 when current', function (): void {
        $target = codegenSkillTmp();
        $fixtures = dirname(__DIR__) . '/Support/Fixture/Http';
        $check = ['plumber-codegen', 'actions', '--check', $fixtures, $target, 'App'];

        expect(Cli::main($check))->toBe(1);
        Cli::main(['plumber-codegen', 'actions', $fixtures, $target, 'App']);
        expect(Cli::main($check))->toBe(0);
    });

    it('rewrites only files that carry the @generated header', function (): void {
        $target = codegenSkillTmp();
        file_put_contents("{$target}/Mine.php", '<?php // handwritten');
        Cli::main(['plumber-codegen', 'actions', dirname(__DIR__) . '/Support/Fixture/Http', $target, 'App']);

        expect((string) file_get_contents("{$target}/Mine.php"))->toBe('<?php // handwritten');
    });
});

describe('plumber-codegen skill: routes', function (): void {
    it('registers every #[Route] with (require routes.php)($app), also inside a group', function (): void {
        $source = dirname(__DIR__) . '/Support/Fixture/Routed';
        $target = codegenSkillTmp() . '/Generated/routes.php';

        expect(Cli::main(['plumber-codegen', 'routes', $source, $target]))->toBe(0);

        $app = codegenSkillApp();
        (require $target)($app);
        $grouped = codegenSkillApp();
        $grouped->group('/api', static function (Router $routes) use ($target): void {
            (require $target)($routes);
        });

        expect(array_map(static fn(Plumber\Routing\RouteDefinition $r): string => $r->path, $app->router->routes))
            ->toBe(['/invoices/{id}', '/orders', '/orders/{id}'])
            ->and($app->router->routes[0]->handler)
            ->toBe([InvoiceController::class, 'show'])
            ->and($app->router->routes[0]->methods)
            ->toBe([Method::Get, Method::Head])
            ->and($grouped->router->routes[1]->path)
            ->toBe('/api/orders');
    });

    it('exits 1 under --check when stale, and refuses to overwrite a file it did not write', function (): void {
        $source = dirname(__DIR__) . '/Support/Fixture/Routed';
        $target = codegenSkillTmp() . '/routes.php';

        expect(Cli::main(['plumber-codegen', 'routes', '--check', $source, $target]))->toBe(1);
        Cli::main(['plumber-codegen', 'routes', $source, $target]);
        expect(Cli::main(['plumber-codegen', 'routes', '--check', $source, $target]))->toBe(0);

        $mine = codegenSkillTmp() . '/mine.php';
        file_put_contents($mine, '<?php // handwritten');

        expect(Cli::main(['plumber-codegen', 'routes', $source, $mine]))
            ->toBe(1)
            ->and((string) file_get_contents($mine))
            ->toBe('<?php // handwritten');
    });
});
