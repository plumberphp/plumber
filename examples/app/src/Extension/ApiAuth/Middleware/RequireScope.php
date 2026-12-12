<?php

declare(strict_types=1);

namespace App\Extension\ApiAuth\Middleware;

use App\Extension\ApiAuth\ValueObject\Principal;
use LogicException;
use Plumber\Http\Enum\Method;
use Plumber\Http\Exception\HttpException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Group or route middleware: the authenticated principal must hold the scope for the request's method, or the answer
 * is 403. Safe methods (GET, HEAD, OPTIONS) need the read scope, the rest the write scope:
 *
 *     $app->group('/v1', $routes, middleware: [
 *         Authenticate::class,
 *         new RequireScope(read: 'users:read', write: 'users:write'),
 *     ]);
 */
final readonly class RequireScope implements MiddlewareInterface
{
    private const array SAFE = [Method::Get->value, Method::Head->value, Method::Options->value];

    public function __construct(
        private string $read,
        private string $write,
    ) {}

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // @mago-expect analysis:mixed-assignment
        $principal = $request->getAttribute(Principal::class);
        if (!$principal instanceof Principal) {
            throw new LogicException('RequireScope needs Authenticate to run first, on the route or its group.');
        }

        $scope = in_array($request->getMethod(), self::SAFE, strict: true) ? $this->read : $this->write;
        if (!$principal->can($scope)) {
            throw new HttpException(403, "This API key lacks the {$scope} scope.", [
                'WWW-Authenticate' => "Bearer realm=\"api\", error=\"insufficient_scope\", scope=\"{$scope}\"",
            ]);
        }

        return $handler->handle($request);
    }
}
