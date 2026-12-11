<?php

declare(strict_types=1);

namespace App\Extension\ApiAuth\ValueObject;

/**
 * Who is calling: the name of the API key that authenticated the request, and what it may do. Authenticate puts it
 * on the request as the attribute Principal::class.
 */
final readonly class Principal
{
    /**
     * @param list<string> $scopes
     */
    public function __construct(
        public string $name,
        public array $scopes,
    ) {}

    public function can(string $scope): bool
    {
        return in_array($scope, $this->scopes, strict: true);
    }
}
