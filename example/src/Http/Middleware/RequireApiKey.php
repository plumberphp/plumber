<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use NandorDudas\Plumber\Http\Exception\HttpException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Route/group middleware: requires `Authorization: Bearer <key>`. The key is configuration, so
 * bootstrap.php registers an explicit factory for this class instead of relying on autowiring.
 */
final readonly class RequireApiKey implements MiddlewareInterface
{
    public function __construct(
        #[\SensitiveParameter]
        private string $apiKey,
    ) {}

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $presented = preg_replace('/^Bearer\s+/i', '', $request->getHeaderLine('authorization'));

        if ($this->apiKey === '' || !is_string($presented) || !hash_equals($this->apiKey, $presented)) {
            throw new HttpException(401, headers: ['www-authenticate' => 'Bearer']);
        }

        return $handler->handle($request);
    }
}
