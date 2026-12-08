<?php

declare(strict_types=1);

namespace Plumber\Tests\Support\Fixture;

use Plumber\Http\Enum\Method;
use Plumber\Http\Responder;
use Plumber\Routing\Attribute\Route;
use Psr\Http\Message\ResponseInterface;

/** Controller with autowired dependencies and #[Route] attributes. */
final readonly class GreetingController
{
    public function __construct(
        private Greeter $greeter,
        private Responder $respond,
    ) {}

    #[Route(Method::Get, '/greet/{name}', name: 'greet')]
    public function greet(string $name): ResponseInterface
    {
        return $this->respond->text($this->greeter->greet($name));
    }

    #[Route(Method::Post, '/greet', middleware: [TraceMiddleware::class])]
    public function create(): ResponseInterface
    {
        return $this->respond->json(['created' => true], 201);
    }

    #[Route(Method::Get, '/color/{color}')]
    public function color(Color $color): array
    {
        return ['color' => $color->value];
    }
}
