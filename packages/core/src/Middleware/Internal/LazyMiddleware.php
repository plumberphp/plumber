<?php

declare(strict_types=1);

namespace Plumber\Middleware\Internal;

use LogicException;
use Override;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Resolves the middleware from the container only when a request reaches it.
 *
 * @internal
 */
final readonly class LazyMiddleware implements MiddlewareInterface
{
    /**
     * @param class-string<MiddlewareInterface> $id
     */
    public function __construct(
        private ContainerInterface $container,
        private string $id,
    ) {}

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $middleware = $this->container->get($this->id);

        return $middleware instanceof MiddlewareInterface
            ? $middleware->process($request, $handler)
            : throw new LogicException("{$this->id} is not a PSR-15 middleware.");
    }
}
