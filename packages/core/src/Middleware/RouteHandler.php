<?php

declare(strict_types=1);

namespace Plumber\Middleware;

use LogicException;
use Override;
use Plumber\Routing\HandlerInvoker;
use Plumber\Routing\ValueObject\RouteMatch;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Dispatches the matched route: its own middleware first, then the handler.
 */
final readonly class RouteHandler implements RequestHandlerInterface
{
    public function __construct(
        private ContainerInterface $container,
        private HandlerInvoker $invoker,
    ) {}

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $match = $request->getAttribute(RouteMatch::class);
        if (!$match instanceof RouteMatch) {
            throw new LogicException('No route was matched: add RoutingMiddleware before RouteHandler.');
        }

        if ($match->route->middleware === []) {
            return $this->invoker->invoke($match->route->handler, $request, $match->params);
        }

        return Pipeline::of(
            $this->container,
            $match->route->middleware,
            fn(ServerRequestInterface $request): ResponseInterface => $this->invoker->invoke(
                $match->route->handler,
                $request,
                $match->params,
            ),
        )->handle($request);
    }
}
