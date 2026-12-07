<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Middleware;

use NandorDudas\Plumber\Http\Enum\Method;
use NandorDudas\Plumber\Http\Exception\HttpException;
use NandorDudas\Plumber\Routing\Contract\RouterInterface;
use NandorDudas\Plumber\Routing\Error\MethodNotAllowed;
use NandorDudas\Plumber\Routing\Error\RouteNotFound;
use NandorDudas\Plumber\Routing\ValueObject\RouteMatch;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Matches the request and stores the RouteMatch as the `RouteMatch::class` request attribute.
 * Unknown method: 501. No route: 404. Wrong method: 405 with an Allow header.
 */
final readonly class RoutingMiddleware implements MiddlewareInterface
{
    public function __construct(
        private RouterInterface $router,
    ) {}

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $method = Method::tryFrom($request->getMethod()) ?? throw new HttpException(501);
        $path = $request->getUri()->getPath();

        $match = $this->router
            ->match($method, $path === '' ? '/' : $path)
            ->unwrapOrElse(
                static fn(RouteNotFound|MethodNotAllowed $error): never => throw match (true) {
                    $error instanceof RouteNotFound => new HttpException(404),
                    default => new HttpException(405, headers: ['Allow' => self::allow($error)]),
                },
            );

        return $handler->handle($request->withAttribute(RouteMatch::class, $match));
    }

    private static function allow(MethodNotAllowed $error): string
    {
        $methods = array_map(static fn(Method $method): string => $method->value, $error->allowed);

        return implode(', ', in_array('GET', $methods, strict: true) ? array_unique([...$methods, 'HEAD']) : $methods);
    }
}
