<?php

declare(strict_types=1);

namespace App\Extension\ApiAuth\Middleware;

use App\{Extension\ApiAuth\ValueObject\ApiKeys, Extension\ApiAuth\ValueObject\Principal};
use Plumber\Http\Enum\Status;
use Plumber\Http\Exception\HttpException;
use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Psr\Http\Server\{MiddlewareInterface as Middleware, RequestHandlerInterface as Handler};

/**
 * Bearer authentication (RFC 6750) against ApiKeys: a known key puts its Principal on the request, anything else is
 * a 401 that says how to authenticate.
 */
final readonly class Authenticate implements Middleware
{
    public function __construct(
        private ApiKeys $keys,
    ) {}

    // #region authenticate
    #[\Override]
    public function process(Request $request, Handler $handler): Response
    {
        $header = $request->getHeaderLine('Authorization');
        $m = [];
        $token = preg_match('/^Bearer\s+(\S+)$/i', $header, $m) === 1 ? $m[1] : '';
        $principal = $this->keys->find($token);

        if ($principal === null) {
            // No token: just the challenge. A wrong one: invalid_token, so the client knows to stop retrying it.
            $challenge = $header === '' ? 'Bearer realm="api"' : 'Bearer realm="api", error="invalid_token"';

            throw new HttpException(Status::Unauthorized, 'A valid API key is required.', [
                'WWW-Authenticate' => $challenge,
            ]);
        }

        return $handler->handle($request->withAttribute(Principal::class, $principal));
    }

    // #endregion authenticate
}
