<?php

declare(strict_types=1);

use Plumber\App;
use Plumber\Container\Exception\NotFoundException;
use Plumber\Mcp\Internal\AppTools;

// The answers packages/mcp/skills/plumber-mcp/SKILL.md quotes. Change them there and change them here.

describe('the plumber-mcp skill', function (): void {
    it('quotes the container\'s own message for an unbound id', function (): void {
        $answer = new AppTools(new App(), 'bootstrap.php')->resolveService('Nope\Thing');

        expect($answer)->toBe([
            'id' => 'Nope\Thing',
            'has' => false,
            'error' => NotFoundException::class,
            'message' => 'No service registered for "Nope\Thing". If it is an interface, bind it with $container->set(Foo::class, fn() => …); if it is a class, check its spelling and the autoloader.',
        ]);
    });

    it('matches /users/abc for an unconstrained {id} that the handler then refuses as a 404', function (): void {
        $app = new App();
        $app->get('/users/{id}', static fn(int $id): array => ['id' => $id]);
        $tools = new AppTools($app, 'bootstrap.php');

        expect($tools->matchRoute('GET', '/users/abc')['status'])
            ->toBe(200)
            ->and($tools->sendRequest('GET', '/users/abc')['status'])
            ->toBe(404);
    });
});
