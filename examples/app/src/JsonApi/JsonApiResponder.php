<?php

declare(strict_types=1);

namespace App\JsonApi;

use Plumber\Http\Responder;
use Psr\Http\Message\ResponseInterface;

/**
 * Writes JSON:API documents (https://jsonapi.org/format/1.1/): one resource, a page of them with links and meta,
 * or error objects. RFC 9457 problem details are the alternative error format, for clients that ask for it.
 */
final readonly class JsonApiResponder
{
    public const string MEDIA_TYPE = 'application/vnd.api+json';

    public const string PROBLEM_TYPE = 'application/problem+json';

    public function __construct(
        private Responder $responder,
    ) {}

    /**
     * @param array<string, string> $headers
     */
    public function resource(ResourceObject $resource, int $status = 200, array $headers = []): ResponseInterface
    {
        return $this->document(['data' => $resource, 'links' => ['self' => $resource->self]], $status, $headers);
    }

    /**
     * @param list<ResourceObject> $resources
     * @param array<string, string|null> $links self, first, prev, next: null when there is no such page
     * @param array<string, mixed> $meta
     */
    public function collection(array $resources, array $links, array $meta = []): ResponseInterface
    {
        return $this->document(['data' => $resources, 'links' => $links, 'meta' => $meta], 200, []);
    }

    /**
     * {"errors": [...]}: one error object per issue, each with the status as a string (the spec's rule), or a
     * single one from the title and detail when the problem has no issues.
     */
    public function errors(ApiProblem $problem): ResponseInterface
    {
        $base = ['status' => (string) $problem->status, 'title' => $problem->title];
        $errors = $problem->issues === []
            ? [[...$base, 'detail' => $problem->getMessage()]]
            : array_map(
                /**
                 * @param array{detail: string, code?: string, source?: array<string, string>} $issue
                 *
                 * @return array<string, mixed>
                 */
                static fn(array $issue): array => [...$base, ...$issue],
                $problem->issues,
            );

        return $this->document(['errors' => $errors], $problem->status, $problem->headers);
    }

    /**
     * RFC 9457: {"type", "title", "status", "detail", "instance"}, plus an "errors" extension member with the issues.
     */
    public function problem(ApiProblem $problem, string $instance): ResponseInterface
    {
        $body = [
            'type' => 'about:blank',
            'title' => $problem->title,
            'status' => $problem->status,
            'detail' => $problem->getMessage(),
            'instance' => $instance,
        ];
        if ($problem->issues !== []) {
            $body['errors'] = $problem->issues;
        }

        return $this->responder
            ->json($body, $problem->status, $problem->headers)
            ->withHeader('Content-Type', self::PROBLEM_TYPE);
    }

    /**
     * @param array<string, mixed> $document
     * @param array<string, string> $headers
     */
    private function document(array $document, int $status, array $headers): ResponseInterface
    {
        return $this->responder
            ->json(['jsonapi' => ['version' => '1.1'], ...$document], $status, $headers)
            ->withHeader('Content-Type', self::MEDIA_TYPE);
    }
}
