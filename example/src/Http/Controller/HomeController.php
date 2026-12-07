<?php

declare(strict_types=1);

namespace App\Http\Controller;

use App\Http\Middleware\RequestId;
use App\Shared\Contract\ClockInterface;
use App\Shared\Enum\TimeFormat;
use NandorDudas\Plumber\Http\Enum\Method;
use NandorDudas\Plumber\Routing\Attribute\Route;
use Psr\Http\Message\ServerRequestInterface;

final readonly class HomeController
{
    /**
     * Handler arguments: the request by type.
     *
     * @return array{name: string, php: string, request_id: mixed}
     */
    #[Route(Method::Get, '/', name: 'home')]
    public function index(ServerRequestInterface $request): array
    {
        return [
            'name' => 'plumber',
            'php' => PHP_VERSION,
            'request_id' => $request->getAttribute(RequestId::ATTRIBUTE),
        ];
    }

    /**
     * Handler arguments: an optional route parameter falls back to the default value.
     *
     * @return array{message: string}
     */
    #[Route(Method::Get, '/hello/{name?}', name: 'hello')]
    public function hello(string $name = 'world'): array
    {
        return ['message' => "Hello, {$name}!"];
    }

    /**
     * Handler arguments: a backed enum route parameter (unknown values are a 404) and an
     * interface (ClockInterface) injected by the container per method call.
     *
     * @return array{format: string, now: string|int}
     */
    #[Route(Method::Get, '/time/{format}', name: 'time')]
    public function time(TimeFormat $format, ClockInterface $clock): array
    {
        return ['format' => $format->value, 'now' => $format->format($clock->now())];
    }
}
