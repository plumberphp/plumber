<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Plumber\Http\Enum\Status;
use Plumber\Http\Exception\HttpException;
use Plumber\Routing\ValueObject\RouteMatch;
use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Psr\Http\Server\{MiddlewareInterface as Middleware, RequestHandlerInterface as Handler};

/**
 * Route middleware of the order webhook: the marketplace named in the path must have signed the raw body with its
 * secret, or the answer is 401 and the order is not read. The signature here is WooCommerce's shape, base64 of an
 * HMAC-SHA256 of the body, sent in X-Signature; each real marketplace names and encodes its own. A marketplace
 * without a secret is refused: an HMAC with an empty key is one anybody can compute. So is an empty body: PHP reads a
 * multipart body into the parsed body and leaves the body empty, and a signature of nothing would let any fields in.
 */
final readonly class VerifyOrderSignature implements Middleware
{
    /**
     * @param array<string, string> $secrets marketplace (the path segment) => the secret it signs with
     */
    public function __construct(
        #[\SensitiveParameter]
        private array $secrets,
    ) {}

    #[\Override]
    public function process(Request $request, Handler $handler): Response
    {
        // @mago-expect analysis:mixed-assignment
        $match = $request->getAttribute(RouteMatch::class);
        $secret = $this->secrets[$match instanceof RouteMatch ? $match->params['marketplace'] ?? '' : ''] ?? '';
        $body = (string) $request->getBody();
        $expected = base64_encode(hash_hmac('sha256', $body, $secret, binary: true));

        if ($secret === '' || $body === '' || !hash_equals($expected, $request->getHeaderLine('X-Signature'))) {
            throw new HttpException(Status::Unauthorized, 'The order must be signed by its marketplace.', [
                'WWW-Authenticate' => 'HMAC-SHA256 realm="orders"',
            ]);
        }

        return $handler->handle($request);
    }
}
