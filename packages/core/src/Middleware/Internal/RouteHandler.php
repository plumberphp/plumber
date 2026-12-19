<?php

declare(strict_types=1);

namespace Plumber\Middleware\Internal;

use LogicException;
use Override;
use Plumber\Routing\Internal\HandlerInvoker;
use Plumber\Routing\RouteDefinition;
use Plumber\Routing\ValueObject\RouteMatch;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use WeakMap;

/**
 * Dispatches the matched route: its own middleware first, then the handler.
 *
 * @internal
 */
final readonly class RouteHandler implements RequestHandlerInterface
{
    /** @var WeakMap<RouteDefinition, array{list<mixed>, Pipeline}> the middleware of each route with some and its pipeline, built on its first request */
    private WeakMap $pipelines;

    public function __construct(
        private ContainerInterface $container,
        private HandlerInvoker $invoker,
    ) {
        $this->pipelines = new WeakMap();
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $match = self::matched($request);
        $route = $match->route;
        if ($route->middleware === []) {
            return $this->invoker->invoke($route->handler, $request, $match->params);
        }

        // Linked once per route, so a request allocates nothing for it; rebuilt if the route got more middleware
        // since (the same array, unchanged, compares identical at once). Class-name middleware stays lazy: the
        // container resolves it on every process(). The final step captures the invoker and the route's handler, never $this (the
        // WeakMap, held by $this, would make a cycle), the RouteDefinition (its key) nor a request; it reads the parameters
        // from the request's match.
        $cached = $this->pipelines[$route] ?? null;
        if ($cached === null || $cached[0] !== $route->middleware) {
            $invoker = $this->invoker;
            $handler = $route->handler;
            $cached =
                $this->pipelines[$route] = [
                    $route->middleware,
                    Pipeline::of(
                        $this->container,
                        $route->middleware,
                        static function (ServerRequestInterface $request) use ($invoker, $handler): ResponseInterface {
                            $match = self::matched($request);
                            // The handler is the matched route's, fixed here: a middleware may change the parameters, not
                            // send the request to another route's handler past that route's own middleware.
                            if ($match->route->handler !== $handler) {
                                throw new LogicException(
                                    'The RouteMatch was replaced by a middleware: it belongs to another route.',
                                );
                            }

                            return $invoker->invoke($handler, $request, $match->params);
                        },
                    ),
                ];
        }

        return $cached[1]->handle($request);
    }

    private static function matched(ServerRequestInterface $request): RouteMatch
    {
        $match = $request->getAttribute(RouteMatch::class);

        return $match instanceof RouteMatch
            ? $match
            : throw new LogicException('No route was matched: add RoutingMiddleware before RouteHandler.');
    }
}
