<?php

declare(strict_types=1);

namespace Plumber\Middleware\Internal;

use Closure;
use Override;
use Plumber\Routing\RouteDefinition;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Runs the middleware in order, then the final handler. Immutable, and linked once at construction: each node holds its
 * middleware and the node after it, so handling a request allocates nothing.
 *
 * @phpstan-import-type MiddlewareSpec from RouteDefinition
 *
 * @internal
 */
final readonly class Pipeline implements RequestHandlerInterface
{
    private ?MiddlewareInterface $current;

    private ?self $next;

    /**
     * @param list<MiddlewareInterface> $middleware
     * @param Closure(ServerRequestInterface): ResponseInterface $final
     */
    public function __construct(
        array $middleware,
        private Closure $final,
    ) {
        $this->current = array_shift($middleware);
        // The last middleware's successor is a node without middleware: it calls the final handler.
        $this->next = $this->current === null ? null : new self($middleware, $final);
    }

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
        return $this->current === null || $this->next === null
            ? ($this->final)($request)
            : $this->current->process($request, $this->next);
    }
}
