<?php

declare(strict_types=1);

namespace App\Extension\Idempotency\Middleware;

use App\Extension\ApiAuth\ValueObject\Principal;
use App\Extension\Idempotency\Contract\IdempotencyStoreInterface;
use App\Extension\Idempotency\Error\KeyReused;
use App\Extension\Idempotency\Error\RequestInProgress;
use App\Extension\Idempotency\ValueObject\StoredResponse;
use App\Shared\Contract\ClockInterface;
use Plumber\Http\Exception\HttpException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * Makes POST and PATCH safe to retry (the IETF Idempotency-Key header draft): a request sent again with the same
 * Idempotency-Key gets the first response again, with Idempotent-Replayed: true, instead of running twice. Keys
 * are per caller (the API key's Principal), so two clients can't collide or read each other's responses.
 *
 * - the same key with another request: 422;
 * - while the first request still runs: 409 with Retry-After;
 * - a request that throws or answers 5xx frees its key, so the retry runs it again.
 *
 * Errors are thrown inside the group, so only responses are kept: a fixed retry of a 422 can reuse its key.
 * Requests without the header pass through.
 */
final readonly class Idempotent implements MiddlewareInterface
{
    public const string HEADER = 'Idempotency-Key';

    private const int MAX_LENGTH = 255;

    public function __construct(
        private IdempotencyStoreInterface $store,
        private ClockInterface $clock,
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
    ) {}

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $key = $request->getHeaderLine(self::HEADER);
        if ($key === '' || !in_array($request->getMethod(), ['POST', 'PATCH'], strict: true)) {
            return $handler->handle($request);
        }
        if (strlen($key) > self::MAX_LENGTH) {
            throw new HttpException(400, 'Idempotency-Key must be at most ' . self::MAX_LENGTH . ' characters.');
        }

        // @mago-expect analysis:mixed-assignment
        $principal = $request->getAttribute(Principal::class);
        $caller = $principal instanceof Principal ? $principal->name : '';
        // The same key must come with the same request: method, path and body, byte for byte.
        $fingerprint = hash('sha256', "{$request->getMethod()} {$request->getUri()->getPath()}\n{$request->getBody()}");

        $earlier = $this->store
            ->claim($caller, $key, $fingerprint, $this->clock->now()->getTimestamp())
            ->unwrapOrElse(
                static fn(RequestInProgress|KeyReused $e): never => throw match (true) {
                    $e instanceof RequestInProgress => new HttpException(
                        409,
                        'A request with this Idempotency-Key is still running: retry it later.',
                        ['Retry-After' => '1'],
                    ),
                    $e instanceof KeyReused => new HttpException(
                        422,
                        'This Idempotency-Key was sent with another request: use a new key for each request.',
                    ),
                },
            );

        if ($earlier !== null) {
            return $earlier->toResponse($this->responses, $this->streams)->withHeader('Idempotent-Replayed', 'true');
        }

        try {
            $response = $handler->handle($request);
        } catch (Throwable $e) {
            $this->store->release($caller, $key);

            throw $e;
        }

        if ($response->getStatusCode() >= 500) {
            $this->store->release($caller, $key);

            return $response;
        }

        $this->store->complete($caller, $key, StoredResponse::of($response));

        return $response;
    }
}
