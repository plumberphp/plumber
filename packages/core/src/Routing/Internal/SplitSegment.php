<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Routing\Internal;

use LogicException;

/**
 * A path segment holding two or more default placeholders ("/{name}.{ext}", "/{slug}-{id}", "/{a}-{b}.json").
 *
 * As one regex per placeholder, such a segment backtracks polynomially: every split of the segment is retried
 * before a match fails (or before the one that succeeds), so a few KiB of path exhaust pcre.backtrack_limit. Here
 * the regex only decides whether the segment fits, in linear time, and captures it whole; split() then cuts it
 * the way the per-placeholder regex would have: every placeholder as long as the rest still fits.
 *
 * @internal
 */
final readonly class SplitSegment
{
    /**
     * @param non-empty-list<string> $literals the text around the variables: before the first, between each pair,
     *                                         after the last (count($variables) + 1 entries, any of them empty)
     * @param non-empty-list<array{string, int<0, 1>}> $variables name and minimum length (0 when optional)
     */
    private function __construct(
        private array $literals,
        private array $variables,
    ) {}

    /**
     * @param list<string|array{name: string, optional: bool}> $tokens the segment: literal text and default,
     *                                                                 slash-free placeholders
     */
    public static function of(array $tokens): ?self
    {
        $literals = [''];
        $variables = [];
        foreach ($tokens as $token) {
            if (is_string($token)) {
                $literals[array_key_last($literals)] .= $token;
                continue;
            }

            $variables[] = [$token['name'], $token['optional'] ? 0 : 1];
            $literals[] = '';
        }

        return count($variables) < 2 ? null : new self($literals, $variables);
    }

    /**
     * The segment as PathCompiler appends it: one group around regex(), named for the route's own regex (a name no
     * parameter of the path takes) and positional for the combined one.
     *
     * @param int $position the group's position among the path's captures
     * @param list<string> $taken the path's parameter names
     *
     * @return array{string, string, list<array{string, self}>} named regex, positional pattern, the capture
     */
    public function compile(int $position, array $taken): array
    {
        $name = "segment{$position}";
        while (in_array($name, $taken, strict: true)) {
            $name .= '_';
        }

        $regex = $this->regex();

        return ["(?P<{$name}>{$regex})", "({$regex})", [[$name, $this]]];
    }

    /**
     * The segment's language, matched without backtracking into it. Each literal between two variables is taken at
     * its leftmost fit, which leaves the most room for the rest, so committing to it (an atomic group) loses no
     * match; the last variable runs to the end of the segment.
     */
    public function regex(): string
    {
        $last = count($this->variables) - 1;
        $regex = self::quote($this->literals[0]);
        foreach ($this->variables as $i => [, $min]) {
            $class = $min === 0 ? '[^/]*' : '[^/]+';
            $literal = $this->literals[$i + 1];
            $regex .= match (true) {
                $i < $last => "(?>{$class}?" . self::quote($literal) . ')',
                $literal === '' => "{$class}+",
                // At least the variable's minimum and the literal are left, and the segment ends with the literal.
                default => '(?=[^/]{' . ($min + strlen($literal)) . '})[^/]*+(?<=' . self::quote($literal) . ')',
            };
        }

        return $regex;
    }

    /**
     * Cuts a segment that matched regex() into its variables, from the right: every literal at its rightmost fit.
     * That is what greedy per-placeholder groups yield, the first variable as long as possible, then the second.
     *
     * @return array<string, string> the variables that matched something, in path order, still percent-encoded
     */
    public function split(string $segment): array
    {
        $values = [];
        $end = strlen($segment) - strlen($this->literals[count($this->variables)]);
        for ($i = count($this->variables) - 1; $i >= 0; $i--) {
            [$name, $min] = $this->variables[$i];
            $literal = $this->literals[$i];
            $start = $i === 0 ? strlen($literal) : $this->literalEnd($segment, $literal, $end - $min);

            if ($end > $start) {
                $values[$name] = substr($segment, $start, $end - $start);
            }

            $end = $start - strlen($literal);
        }

        return array_reverse($values, preserve_keys: true);
    }

    /**
     * Where the rightmost $literal that ends by $limit ends.
     */
    private function literalEnd(string $segment, string $literal, int $limit): int
    {
        $at = $literal === '' ? $limit : strrpos(substr($segment, offset: 0, length: max(0, $limit)), $literal);

        return $at === false || $at < 0
            ? throw new LogicException("The segment {$segment} does not match its pattern.")
            : $at + strlen($literal);
    }

    private static function quote(string $literal): string
    {
        return preg_quote($literal, PathCompiler::DELIMITER);
    }
}
