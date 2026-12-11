<?php

declare(strict_types=1);

namespace App\Extension\ApiAuth\Middleware;

use App\Extension\ApiAuth\ValueObject\ApiKeys;
use App\Extension\ApiAuth\ValueObject\Principal;
use Plumber\Http\Exception\HttpException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Bearer authentication (RFC 6750) against ApiKeys: a known key puts its Principal on the request, anything else is
 * a 401 that says how to authenticate.
 */
final readonly class Authenticate implements MiddlewareInterface
{
    public function __construct(
        private ApiKeys $keys,
    ) {}

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $header = $request->getHeaderLine('Authorization');
        $m = [];
        $token = preg_match('/^Bearer\s+(\S+)$/i', $header, $m) === 1 ? $m[1] : '';
        $principal = $this->keys->find($token);

        if ($principal === null) {
            // No token: just the challenge. A wrong one: invalid_token, so the client knows to stop retrying it.
            $challenge = $header === '' ? 'Bearer realm="api"' : 'Bearer realm="api", error="invalid_token"';

            throw new HttpException(401, 'A valid API key is required.', ['WWW-Authenticate' => $challenge]);
        }

        return $handler->handle($request->withAttribute(Principal::class, $principal));
    }
}
