<?php

declare(strict_types=1);

namespace App\Extension\Webhooks\Middleware;

use App\Extension\Webhooks\Contract\SeenSetInterface as SeenSet;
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
use Throwable;

/**
 * Lets through only messages the secret signed, within five minutes: 400 for anything else. It verifies the raw
 * body, the bytes that were signed, never a re-encoding of the parsed one. A message whose webhook-id it has let
 * through already, a sender's retry or a replay, is acknowledged with 204 and not handled again; unless the handler
 * failed (it threw, or answered 5xx): then the id is forgotten, and the sender's retry is handled.
 */
final readonly class VerifyWebhook implements Middleware
{
    public function __construct(
        #[\SensitiveParameter]
        private WebhookSecret $secret,
        private Clock $clock,
        private SeenSet $seen,
        private ResponseFactory $responses,
    ) {}

    // #region verify
    #[\Override]
    public function process(Request $request, Handler $handler): Response
    {
        $id = $request->getHeaderLine('webhook-id');
        $now = $this->clock->now()->getTimestamp();
        $this->secret
            ->verify(
                $id,
                $request->getHeaderLine('webhook-timestamp'),
                $request->getHeaderLine('webhook-signature'),
                (string) $request->getBody(),
                $now,
            )
            ->unwrapOrElse(
                static fn(InvalidSignature $e): never => throw new HttpException(Status::BadRequest, $e->reason),
            );

        // The id alone: a sender's retry keeps it, but is signed again with a new timestamp.
        if (!$this->seen->add($id, $now)) {
            return $this->responses->createResponse(Status::NoContent->value); // handled already
        }

        try {
            $response = $handler->handle($request);
        } catch (Throwable $e) {
            $this->seen->forget($id);

            throw $e;
        }

        if ($response->getStatusCode() >= 500) {
            $this->seen->forget($id);
        }

        return $response;
    }

    // #endregion verify
}
