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

    private const string PLACEHOLDER = '~(?<slash>/?)\{(?<name>\w+)(?<optional>\?)?(?::(?<pattern>(?:[^{}]++|\{[^{}]*\})+))?\}~';

    /**
     * @throws InvalidArgumentException on a duplicate parameter or an invalid constraint.
     */
    public static function compile(string $path): CompiledPath
    {
        $regex = '';
        $pattern = '';
        $combinable = true;
        $offset = 0;
        $names = [];
        foreach (self::placeholders($path) as $placeholder) {
            $name = $placeholder['name'];
            if (in_array($name, $names, strict: true)) {
                throw new InvalidArgumentException("Invalid route pattern {$path}: duplicate parameter {$name}.");
            }

            $names[] = $name;
            $literal = preg_quote(substr($path, $offset, $placeholder['start'] - $offset), self::DELIMITER);
            $offset = $placeholder['start'] + $placeholder['length'];
            $slash = $placeholder['slash'] === '' ? '' : '/';
            $constraint = $placeholder['pattern'] ?? self::SEGMENT;
            $combinable = $combinable && ($constraint === self::SEGMENT || self::groupCount($constraint, $path) === 0);
            $regex .= $literal . self::optional("{$slash}(?P<{$name}>{$constraint})", $placeholder['optional']);
            $pattern .= $literal . self::optional("{$slash}({$constraint})", $placeholder['optional']);
        }

        $tail = preg_quote(substr($path, $offset), self::DELIMITER);

        // D: a trailing "\n" must not satisfy "$".
        return new CompiledPath(
            self::DELIMITER . '^' . $regex . $tail . '$' . self::DELIMITER . 'D',
            $combinable ? $pattern . $tail : null,
            $names,
        );
    }

    /**
     * @return list<Placeholder>
     */
    public static function placeholders(string $path): array
    {
        $matches = [];
        preg_match_all(
            self::PLACEHOLDER,
            $path,
            $matches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL,
        );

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
