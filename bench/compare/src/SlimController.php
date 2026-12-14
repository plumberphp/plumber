<?php

declare(strict_types=1);

namespace Bench;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final readonly class SlimController
{
    public function __construct(
        private Greeter $greeter,
    ) {}

    /** @param array<string, string> $args */
    public function show(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];

        return self::json($response, ['id' => $id, 'greeting' => $this->greeter->greet("user {$id}")]);
    }

    /** @param array<string, string> $args */
    public function create(Request $request, Response $response, array $args): Response
    {
        /** @var array{name: string} $body */
        $body = $request->getParsedBody();

        return self::json($response, [
            'id' => 1,
            'name' => $body['name'],
            'greeting' => $this->greeter->greet($body['name']),
        ]);
    }

    /** @param array<string, mixed> $data */
    public static function json(Response $response, array $data): Response
    {
        $response->getBody()->write(json_encode($data, JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json');
    }
}
