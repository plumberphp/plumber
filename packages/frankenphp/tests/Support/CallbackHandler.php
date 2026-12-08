<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\FrankenPhp\Tests\Support;

use Closure;
use NandorDudas\Plumber\Http\Factory\HttpFactory;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** A PSR-15 handler that records the requests it gets and answers with a callback (default: 200 "ok"). */
final class CallbackHandler implements RequestHandlerInterface
{
    /** @var list<ServerRequestInterface> */
    public array $requests = [];

    /**
     * @param (Closure(ServerRequestInterface): ResponseInterface)|null $callback
     */
    public function __construct(
        private readonly ?Closure $callback = null,
    ) {}

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;

        return $this->callback !== null
            ? ($this->callback)($request)
            : new HttpFactory()->createResponse(200)->withBody(new HttpFactory()->createStream('ok'));
    }

    public function last(): ServerRequestInterface
    {
        return $this->requests[array_key_last($this->requests)] ?? throw new \LogicException('Handler never called.');
    }
}
