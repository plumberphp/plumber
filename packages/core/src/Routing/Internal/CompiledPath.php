<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Routing\Internal;

/**
 * A route path compiled once, at registration.
 *
 * @internal
 */
final readonly class CompiledPath
{
    /**
     * @param string $regex the anchored regex with named groups, for matching this route alone
     * @param ?string $pattern the unanchored body with positional groups, for combining with other
     *                         routes; null when a constraint has capture groups of its own
     * @param list<string> $parameters parameter names, in group order
     */
    public function __construct(
        public string $regex,
        public ?string $pattern,
        public array $parameters,
    ) {}

    public function isStatic(): bool
    {
        return $this->parameters === [];
    }
}
