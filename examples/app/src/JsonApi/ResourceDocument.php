<?php

declare(strict_types=1);

namespace App\JsonApi;

use App\Shared\Error\InvalidInput;
use App\Shared\Validation\Validation;
use Psr\Http\Message\ServerRequestInterface;
use Respect\Validation\ValidatorBuilder as v;

/**
 * The request document of a write: {"data": {"type": "users", "attributes": {...}}}.
 */
final class ResourceDocument
{
    /**
     * The document's attributes, once it is a resource object of this type, with the URL's id on a PATCH and none on a
     * POST, for a server that makes the ids. Respect checks the shape (422, pointing at the member); the spec gives
     * type and id their own statuses.
     *
     * @return array<array-key, mixed>
     *
     * @throws ApiProblem 422 for a malformed document, 409 for another type or another id, 403 for a client-made id
     */
    public static function attributes(ServerRequestInterface $request, string $type, ?string $id): array
    {
        $rules = v::key('data', v::named('data', v::arrayType()
            ->key('type', v::named('type', v::stringType()))
            ->keyOptional('id', v::named('id', v::stringType()))
            ->key('attributes', v::named('attributes', v::arrayType()))));

        /** @var array{data: array{type: string, id?: string, attributes: array<array-key, mixed>}} $document */
        $document = Validation::check($rules, $request->getParsedBody() ?? [])->unwrapOrElse(
            static fn(InvalidInput $e): never => throw ApiProblem::invalid($e, pointer: ''),
        );
        $data = $document['data'];

        if ($data['type'] !== $type) {
            throw self::conflict('/data/type', "This collection holds \"{$type}\", not \"{$data['type']}\".");
        }
        if ($id === null && array_key_exists('id', $data)) {
            throw new ApiProblem(403, 'Forbidden', 'This server makes the ids: leave out data.id.', [
                ['detail' => 'Client-generated ids are not supported.', 'source' => ['pointer' => '/data/id']],
            ]);
        }
        if ($id !== null && ($data['id'] ?? null) !== $id) {
            throw self::conflict('/data/id', "data.id must be \"{$id}\", the id in the URL.");
        }

        return $data['attributes'];
    }

    private static function conflict(string $pointer, string $detail): ApiProblem
    {
        return new ApiProblem(409, 'Conflict', $detail, [['detail' => $detail, 'source' => ['pointer' => $pointer]]]);
    }
}
