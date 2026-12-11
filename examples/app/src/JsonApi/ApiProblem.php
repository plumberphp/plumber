<?php

declare(strict_types=1);

namespace App\JsonApi;

use App\Shared\Error\InvalidInput;
use Plumber\Http\Exception\HttpException;
use RuntimeException;

/**
 * A failure the client should see, with what to point at. JsonApiMiddleware renders it as JSON:API error objects
 * or, when the client asks for it, as RFC 9457 problem details: one exception, two wire formats.
 *
 * @phpstan-type Source array{pointer?: string, parameter?: string, header?: string}
 * @phpstan-type Issue array{detail: string, code?: string, source?: Source}
 */
final class ApiProblem extends RuntimeException
{
    /**
     * @param int<400, 599> $status
     * @param list<Issue> $issues one per thing that is wrong; empty when the title and detail say it all
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $title,
        string $detail = '',
        public readonly array $issues = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($detail !== '' ? $detail : $title);
    }

    /**
     * 422, one issue per invalid field, each pointing into the request document ("/data/attributes/email").
     */
    public static function invalid(InvalidInput $error, string $pointer = '/data/attributes'): self
    {
        $issues = [];
        foreach ($error->errors as $field => $message) {
            $issues[] = ['detail' => $message, 'source' => ['pointer' => "{$pointer}/{$field}"]];
        }

        return new self(422, 'Invalid input', 'The request document has invalid members.', $issues);
    }

    /**
     * 400 for a query parameter ("page[size]").
     */
    public static function parameter(string $name, string $detail): self
    {
        return new self(400, 'Invalid query parameter', $detail, [[
            'detail' => $detail,
            'source' => ['parameter' => $name],
        ]]);
    }

    /**
     * The same answer for an HttpException from code that knows nothing of JSON:API (routing, a shared middleware).
     */
    public static function fromHttp(HttpException $e): self
    {
        return new self($e->status, $e->getMessage(), headers: $e->headers);
    }
}
