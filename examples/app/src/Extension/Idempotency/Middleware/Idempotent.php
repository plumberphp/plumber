<?php

declare(strict_types=1);

namespace App\Extension\Idempotency\Middleware;

use App\Extension\ApiAuth\ValueObject\Principal;
use App\Extension\Idempotency\Contract\IdempotencyStoreInterface as IdempotencyStore;
use App\Extension\Idempotency\Error\{KeyReused, RequestInProgress};
use App\Extension\Idempotency\ValueObject\StoredResponse;
use App\Shared\Contract\ClockInterface as Clock;
use LogicException;
use Plumber\Http\Enum\Method;
use Plumber\Http\Enum\Status;
use Plumber\Http\Exception\HttpException;
use Psr\Http\Message\{
    ResponseFactoryInterface as ResponseFactory,
    ResponseInterface as Response,
    ServerRequestInterface as Request,
    StreamFactoryInterface as StreamFactory
};
use Psr\Http\Server\{MiddlewareInterface as Middleware, RequestHandlerInterface as Handler};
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
 * Requests without the header pass through. A keyed request that comes without a Principal (Authenticate isn't in
 * front) is a wiring mistake: it throws.
 */
final readonly class Idempotent implements Middleware
{
    public const string HEADER = 'Idempotency-Key';

    private const int MAX_LENGTH = 255;

    public function __construct(
        private IdempotencyStore $store,
        private Clock $clock,
        private ResponseFactory $responses,
        private StreamFactory $streams,
    ) {}

    // #region process
    #[\Override]
    public function process(Request $request, Handler $handler): Response
    {
        $key = $request->getHeaderLine(self::HEADER);
        if (
            $key === ''
            || !in_array($request->getMethod(), [Method::Post->value, Method::Patch->value], strict: true)
        ) {
            return $handler->handle($request);
        }
        if (strlen($key) > self::MAX_LENGTH) {
            throw new HttpException(
                Status::BadRequest,
                'Idempotency-Key must be at most ' . self::MAX_LENGTH . ' characters.',
            );
        }

        // Keys are per caller: without one, every client would share them, and read each other's responses.
        $caller = Principal::of($request)->name ?? throw new LogicException(
            'Idempotent needs Authenticate to run first, on the route or its group.',
        );
        // The same key must come with the same request: method, path and body, byte for byte.
        $fingerprint = hash('sha256', "{$request->getMethod()} {$request->getUri()->getPath()}\n{$request->getBody()}");

        $earlier = $this->store
            ->claim($caller, $key, $fingerprint, $this->clock->now()->getTimestamp())
            ->unwrapOrElse(
                static fn(RequestInProgress|KeyReused $e): never => throw match (true) {
                    $e instanceof RequestInProgress => new HttpException(
                        Status::Conflict,
                        'A request with this Idempotency-Key is still running: retry it later.',
                        ['Retry-After' => '1'],
                    ),
                    $e instanceof KeyReused => new HttpException(
                        Status::UnprocessableContent,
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

    // #endregion process
}
