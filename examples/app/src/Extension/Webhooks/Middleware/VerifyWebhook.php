<?php

declare(strict_types=1);

namespace App\Extension\Webhooks\Middleware;

use App\Extension\Webhooks\Error\InvalidSignature;
use App\Extension\Webhooks\ValueObject\WebhookSecret;
use App\Shared\Contract\ClockInterface;
use Plumber\Http\Exception\HttpException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Lets through only messages the secret signed, within five minutes: 400 for anything else. It verifies the raw
 * body, the bytes that were signed, never a re-encoding of the parsed one.
 */
final readonly class VerifyWebhook implements MiddlewareInterface
{
    public function __construct(
        #[\SensitiveParameter]
        private WebhookSecret $secret,
        private ClockInterface $clock,
    ) {}

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->secret
            ->verify(
                $request->getHeaderLine('webhook-id'),
                $request->getHeaderLine('webhook-timestamp'),
                $request->getHeaderLine('webhook-signature'),
                (string) $request->getBody(),
                $this->clock->now()->getTimestamp(),
            )
            ->unwrapOrElse(static fn(InvalidSignature $e): never => throw new HttpException(400, $e->reason));

        return $handler->handle($request);
    }
}
