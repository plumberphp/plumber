<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Routing\Internal;

use InvalidArgumentException;
use RuntimeException;

/**
 * Parses and compiles route paths: `/users/{id}`, `{id:\d+}`, optional `{slug?}` / `{year?:\d{4}}`,
 * catch-all `{path:.+}`.
 *
 * @internal
 *
 * @phpstan-type Placeholder array{start: int, length: int, slash: string, name: string, pattern: ?string, optional: bool}
 */
final class PathCompiler
{
    // A delimiter that cannot occur in a user's constraint.
    public const string DELIMITER = "\x01";

    // The default constraint: one path segment. Known valid and group-free, so never probed.
    private const string SEGMENT = '[^/]+';

    private const string PLACEHOLDER = '~(?<slash>/?)\{(?<name>\w+)(?<optional>\?)?(?::(?<pattern>(?:[^{}]++|\{[^{}]*+\})++))?\}~';

    private string $regex = '';

    private string $pattern = '';

    private bool $combinable = true;

    // The open path segment: everything since the last "/".
    private string $segmentRegex = '';

    private string $segmentPattern = '';

    /** @var list<string|array{name: string, optional: bool}> the open segment's text and placeholders */
    private array $tokens = [];

    // Whether the open segment can be a SplitSegment: default placeholders only, none behind an optional "/".
    private bool $splittable = true;

    /** @var list<array{string, ?SplitSegment}> group name and, for a split segment, how to cut it */
    private array $captures = [];

    /** @var list<array{string, null}> */
    private array $segmentCaptures = [];

    /** @var list<string> every parameter name, which a split segment's group name must not reuse */
    private array $names = [];

    private function __construct() {}

    /**
     * @throws InvalidArgumentException on a duplicate parameter or an invalid constraint.
     */
    public static function compile(string $path): CompiledPath
    {
        $out = new self();
        $offset = 0;
        $names = [];
        $placeholders = self::placeholders($path);
        $out->names = array_column($placeholders, 'name');
        foreach ($placeholders as $placeholder) {
            $name = $placeholder['name'];
            if (in_array($name, $names, strict: true)) {
                throw new InvalidArgumentException("Invalid route pattern {$path}: duplicate parameter {$name}.");
            }

            $names[] = $name;
            $out->literal(substr($path, $offset, $placeholder['start'] - $offset));
            $offset = $placeholder['start'] + $placeholder['length'];
            $constraint = $placeholder['pattern'] ?? self::SEGMENT;
            // A backtracking control verb such as (*ACCEPT) would also skip the (*MARK) that tags a combined route.
            $out->combinable =
                $out->combinable
                && (
                    $constraint === self::SEGMENT
                    || !str_contains($constraint, '(*')
                    && self::groupCount($constraint, $path) === 0
                );
            $out->placeholder($placeholder, $constraint);
        }

        $out->literal(substr($path, $offset));
        $out->flush();

        // D: a trailing "\n" must not satisfy "$".
        return new CompiledPath(
            self::DELIMITER . '^' . $out->regex . '$' . self::DELIMITER . 'D',
            $out->combinable ? $out->pattern : null,
            $names,
            $out->captures,
        );
    }

    /**
     * @return list<Placeholder>
     */
    public static function placeholders(string $path): array
    {
        $matches = [];
        $result = preg_match_all(
            self::PLACEHOLDER,
            $path,
            $matches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL,
        );
        if ($result === false) {
            // Not "no placeholders": the path would silently compile to a literal.
            throw new InvalidArgumentException("Invalid route pattern {$path}: " . preg_last_error_msg());
        }

        return array_map(
            /**
             * @param array<array-key, array{0: ?string, 1: int}> $match
             *
             * @return Placeholder
             */
            static fn(array $match): array => [
                'start' => (int) $match[0][1],
                'length' => strlen((string) $match[0][0]),
                'slash' => (string) $match['slash'][0],
                'name' => (string) $match['name'][0],
                'pattern' => $match['pattern'][0] ?? null,
                'optional' => ($match['optional'][0] ?? null) !== null,
            ],
            $matches,
        );
    }

    /**
     * preg_match() that fails loudly: a PCRE error (backtrack or JIT stack limit, usually a catastrophic
     * constraint) must not pass for "no match" and fall through to another route or a 404.
     *
     * @param array<array-key, ?string> $groups
     *
     * @param-out array<array-key, ?string> $groups
     *
     * @throws RuntimeException on a PCRE error.
     */
    public static function match(string $regex, string $subject, ?array &$groups): bool
    {
        $result = preg_match($regex, $subject, $groups, PREG_UNMATCHED_AS_NULL);

        return $result === false
            ? throw new RuntimeException('Route matching failed: ' . preg_last_error_msg())
            : $result === 1;
    }

    /**
     * Appends literal text: every "/" in it closes the current segment.
     */
    private function literal(string $text): void
    {
        foreach (explode('/', $text) as $i => $piece) {
            if ($i > 0) {
                $this->flush();
                $this->regex .= '/';
                $this->pattern .= '/';
            }

            $quoted = preg_quote($piece, self::DELIMITER);
            $this->segmentRegex .= $quoted;
            $this->segmentPattern .= $quoted;
            $this->tokens[] = $piece;
        }
    }

    /**
     * @param Placeholder $placeholder
     */
    private function placeholder(array $placeholder, string $constraint): void
    {
        ['name' => $name, 'optional' => $optional] = $placeholder;
        $slash = $placeholder['slash'] !== '';
        if ($slash) {
            // Skipped, an optional one leaves the segment open to whatever follows it.
            $this->flush(closed: !$optional);
        }

        $prefix = $slash ? '/' : '';
        $this->segmentRegex .= self::optional("{$prefix}(?P<{$name}>{$constraint})", $optional);
        $this->segmentPattern .= self::optional("{$prefix}({$constraint})", $optional);
        $this->segmentCaptures[] = [$name, null];
        $this->splittable = $this->splittable && $constraint === self::SEGMENT && !($slash && $optional);
        array_push($this->tokens, ...$slash ? ['/'] : [], ...[['name' => $name, 'optional' => $optional]]);
    }

    /**
     * Closes the current segment. One that holds two or more default placeholders and is followed by a "/" or the
     * end of the path is matched as a SplitSegment, in linear time; a regex per placeholder there ("/{a}-{b}",
     * "/{name}.{ext}") retries every split once the rest of the path fails, so a few KiB of "-" hit the
     * backtrack limit.
     *
     * @param bool $closed whether a "/" or the end of the path is certain to follow
     */
    private function flush(bool $closed = true): void
    {
        $split = $closed && $this->splittable ? SplitSegment::of($this->tokens) : null;
        [$regex, $pattern, $captures] = $split?->compile(count($this->captures), $this->names) ?? [
            $this->segmentRegex,
            $this->segmentPattern,
            $this->segmentCaptures,
        ];
        $this->regex .= $regex;
        $this->pattern .= $pattern;
        array_push($this->captures, ...$captures);

        $this->segmentRegex = '';
        $this->segmentPattern = '';
        $this->segmentCaptures = [];
        $this->tokens = [];
        $this->splittable = true;
    }

    private static function optional(string $group, bool $optional): string
    {
        return $optional ? "(?:{$group})?" : $group;
    }

    /**
     * Capture groups inside a user constraint. Compiling it here also makes a broken constraint
     * fail at registration, not on a request.
     *
     * @throws InvalidArgumentException on an invalid constraint.
     */
    private static function groupCount(string $constraint, string $path): int
    {
        $groups = [];
        // "|" lets it match the empty subject, and UNMATCHED_AS_NULL then reports every group.
        // @mago-expect lint:no-error-control-operator
        $result = @preg_match(
            self::DELIMITER . "(?:{$constraint})|" . self::DELIMITER,
            subject: '',
            matches: $groups,
            flags: PREG_UNMATCHED_AS_NULL,
        );
        if ($result === false) {
            throw new InvalidArgumentException("Invalid route pattern {$path}: " . preg_last_error_msg());
        }

        return count($groups) - 1;
    }
}
