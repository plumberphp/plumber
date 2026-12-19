<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Plumber\Http\Enum\Status;
use Plumber\Http\Exception\HttpException;
use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Psr\Http\Server\{MiddlewareInterface as Middleware, RequestHandlerInterface as Handler};

/**
 * Route/group middleware: requires `Authorization: Bearer <key>`. The key is configuration, so
 * bootstrap.php registers an explicit factory for this class instead of relying on autowiring.
 */
final readonly class RequireApiKey implements Middleware
{
    public function __construct(
        #[\SensitiveParameter]
        private string $apiKey,
    ) {}

    #[\Override]
    public function process(Request $request, Handler $handler): Response
    {
        $m = [];
        $presented = preg_match('/^Bearer +(\S+)$/iD', $request->getHeaderLine('authorization'), $m) === 1
            ? $m[1]
            : null;

        // An empty key disables the routes rather than opening them.
        if ($this->apiKey === '' || $presented === null || !hash_equals($this->apiKey, $presented)) {
            throw new HttpException(Status::Unauthorized, headers: ['www-authenticate' => 'Bearer']);
        }

        return $handler->handle($request);
    }
}
