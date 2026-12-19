<?php

declare(strict_types=1);

namespace App\Extension\Webhooks\Middleware;

use App\Extension\RateLimit\Contract\RateLimitStoreInterface as RateLimitStore;
use App\Extension\Webhooks\Error\InvalidSignature;
use App\Extension\Webhooks\ValueObject\WebhookSecret;
use App\Shared\Contract\ClockInterface as Clock;
use Plumber\Http\Enum\Status;
use Plumber\Http\Exception\HttpException;
use Psr\Http\Message\{
    ResponseFactoryInterface as ResponseFactory,
    ResponseInterface as Response,
    ServerRequestInterface as Request
};
use Psr\Http\Server\{MiddlewareInterface as Middleware, RequestHandlerInterface as Handler};

/**
 * Lets through only messages the secret signed, within five minutes: 400 for anything else. It verifies the raw
 * body, the bytes that were signed, never a re-encoding of the parsed one. A message it has passed already (same
 * webhook-id and timestamp, which the signature covers) is acknowledged with 204 and not handled again: the
 * hit counter of the rate limit store, one bucket per message, is the seen-set.
 */
final readonly class VerifyWebhook implements Middleware
{
    public function __construct(
        #[\SensitiveParameter]
        private WebhookSecret $secret,
        private Clock $clock,
        private RateLimitStore $seen,
        private ResponseFactory $responses,
    ) {}

    // #region verify
    #[\Override]
    public function process(Request $request, Handler $handler): Response
    {
        $this->secret
            ->verify(
                $request->getHeaderLine('webhook-id'),
                $request->getHeaderLine('webhook-timestamp'),
                $request->getHeaderLine('webhook-signature'),
                (string) $request->getBody(),
                $this->clock->now()->getTimestamp(),
            )
            ->unwrapOrElse(
                static fn(InvalidSignature $e): never => throw new HttpException(Status::BadRequest, $e->reason),
            );

        $id = $request->getHeaderLine('webhook-id');
        $timestamp = (int) $request->getHeaderLine('webhook-timestamp');
        if ($this->seen->hit("webhook:{$id}", $timestamp) > 1) {
            return $this->responses->createResponse(Status::NoContent->value); // delivered twice: the first one did the work
        }

        return $handler->handle($request);
    }

    // #endregion verify
}
