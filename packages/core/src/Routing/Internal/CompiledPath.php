<?php

declare(strict_types=1);

namespace Plumber\Routing\Internal;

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
     * @param list<string> $parameters parameter names, in path order
     * @param list<array{string, ?SplitSegment}> $captures the groups in order: a parameter's name, or the group
     *                                                      name of a segment holding several and how to split it
     */
    public function __construct(
        public string $regex,
        public ?string $pattern,
        public array $parameters,
        public array $captures = [],
    ) {}

    /**
     * A path without placeholders, compiled without parsing: static routes are looked up by their text, and in
     * classic mode every request compiles every route again.
     *
     * @throws \InvalidArgumentException when the path can never occur in a request path.
     */
    public static function literal(string $path): self
    {
        PathSyntax::assertLiteral($path, $path);
        $quoted = preg_quote($path, PathCompiler::DELIMITER);

        return new self(PathCompiler::DELIMITER . '^' . $quoted . '$' . PathCompiler::DELIMITER . 'D', $quoted, []);
    }

    public function isStatic(): bool
    {
        return $this->parameters === [];
    }

    /**
     * @param array<array-key, ?string> $groups what preg_match() captured with the regex
     *
     * @return array<string, string> the decoded parameters that matched something
     */
    public function namedValues(array $groups): array
    {
        return $this->values(array_map(
            static fn(array $capture): ?string => $groups[$capture[0]] ?? null,
            $this->captures,
        ));
    }

    /**
     * @param array<array-key, ?string> $groups what preg_match() captured with the pattern, numbered from 1
     *
     * @return array<string, string> the decoded parameters that matched something
     */
    public function positionalValues(array $groups): array
    {
        return $this->values(array_map(
            static fn(int $position): ?string => $groups[$position + 1] ?? null,
            array_keys($this->captures),
        ));
    }

    /**
     * @param list<?string> $groups the captured text of each capture, in order
     *
     * @return array<string, string>
     */
    private function values(array $groups): array
    {
        $values = [];
        foreach ($this->captures as $position => [$name, $split]) {
            $value = $groups[$position] ?? null;
            if ($value === null) {
                continue;
            }

            foreach ($split === null ? [$name => $value] : $split->split($value) as $parameter => $raw) {
                $values[$parameter] = rawurldecode($raw);
            }
        }

        return $values;
    }
}
