<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Middleware;

use Closure;
use NandorDudas\Plumber\Routing\Route;
use Override;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Runs the middleware in order, then the final handler. Immutable: each step is a new Pipeline one position on.
 *
 * @phpstan-import-type MiddlewareSpec from Route
 */
final readonly class Pipeline implements RequestHandlerInterface
{
    /**
     * @param list<MiddlewareInterface> $middleware
     * @param Closure(ServerRequestInterface): ResponseInterface $final
     */
    public function __construct(
        private array $middleware,
        private Closure $final,
        private int $position = 0,
    ) {}

    /**
     * @param list<MiddlewareSpec> $specs instances, closures and class names (resolved from the container later)
     * @param Closure(ServerRequestInterface): ResponseInterface $final
     */
    public static function of(ContainerInterface $container, array $specs, Closure $final): self
    {
        $middleware = [];
        foreach ($specs as $spec) {
            $middleware[] = match (true) {
                $spec instanceof MiddlewareInterface => $spec,
                $spec instanceof Closure => new CallableMiddleware($spec),
                default => new LazyMiddleware($container, $spec),
            };
        }

        return new self($middleware, $final);
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $middleware = $this->middleware[$this->position] ?? null;

        return (
            $middleware?->process($request, clone($this, ['position' => $this->position + 1])) ?? ($this->final)(
                $request,
            )
        );
    }
}
