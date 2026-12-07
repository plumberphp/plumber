<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Http\ValueObject;

use InvalidArgumentException;

use function array_key_exists;
use function array_map;
use function array_values;
use function implode;
use function is_array;
use function is_int;
use function is_string;
use function preg_match;
use function sprintf;
use function strtolower;
use function trim;

/**
 * Immutable, case-insensitive header map that remembers the original header name casing.
 */
final readonly class Headers
{
    private const string NAME_PATTERN = "/^[!#$%&'*+.^_`|~0-9A-Za-z-]+$/D";

    private const string VALUE_PATTERN = '/^[\x09\x20-\x7E\x80-\xFF]*$/D';

    /**
     * @param array<string, array{0: string, 1: list<string>}> $entries lowercase name => [original name, values]
     */
    private function __construct(
        private array $entries = [],
    ) {}

    public static function none(): self
    {
        return new self();
    }

    /**
     * @param array<array-key, mixed> $headers
     *
     * @throws InvalidArgumentException
     */
    public static function from(array $headers): self
    {
        $result = new self();

        foreach ($headers as $name => $value) {
            $result = $result->withAdded((string) $name, $value);
        }

        return $result;
    }

    public static function isToken(string $name): bool
    {
        return preg_match(self::NAME_PATTERN, $name) === 1;
    }

    /**
     * @throws InvalidArgumentException
     */
    #[\NoDiscard]
    public function with(string $name, mixed $value): self
    {
        $entries = $this->entries;
        $entries[strtolower($name)] = [$name, self::values($name, $value)];

        return new self($entries);
    }

    /**
     * @throws InvalidArgumentException
     */
    #[\NoDiscard]
    public function withAdded(string $name, mixed $value): self
    {
        $values = self::values($name, $value);
        $key = strtolower($name);
        $entries = $this->entries;

        $entries[$key] = array_key_exists($key, $entries)
            ? [$entries[$key][0], [...$entries[$key][1], ...$values]]
            : [$name, $values];

        return new self($entries);
    }

    /**
     * Sets a header and moves it in front of every other header (PSR-7 requires Host to come first).
     *
     * @throws InvalidArgumentException
     */
    #[\NoDiscard]
    public function withFirst(string $name, string $value): self
    {
        $values = self::values($name, $value);

        return new self([strtolower($name) => [$name, $values]] + $this->without($name)->entries);
    }

    #[\NoDiscard]
    public function without(string $name): self
    {
        $entries = $this->entries;
        unset($entries[strtolower($name)]);

        return new self($entries);
    }

    public function has(string $name): bool
    {
        return array_key_exists(strtolower($name), $this->entries);
    }

    /**
     * @return list<string>
     */
    public function get(string $name): array
    {
        return $this->entries[strtolower($name)][1] ?? [];
    }

    public function line(string $name): string
    {
        return implode(', ', $this->get($name));
    }

    /**
     * @return array<array-key, list<string>> original name => values; PHP turns a numeric name ("123") into an int
     *                                        key, so cast a key before passing it on as a string
     */
    public function all(): array
    {
        $all = [];

        foreach ($this->entries as [$name, $values]) {
            $all[$name] = $values;
        }

        return $all;
    }

    /**
     * @return non-empty-list<string>
     *
     * @throws InvalidArgumentException
     */
    private static function values(string $name, mixed $value): array
    {
        if (!self::isToken($name)) {
            throw new InvalidArgumentException(sprintf('Invalid header name "%s".', $name));
        }

        $items = is_array($value) ? array_values($value) : [$value];

        if ($items === []) {
            throw new InvalidArgumentException(sprintf('Header "%s" needs at least one value.', $name));
        }

        return array_map(static function (mixed $item) use ($name): string {
            if (!is_string($item) && !is_int($item)) {
                throw new InvalidArgumentException(sprintf('Header "%s" values must be strings.', $name));
            }

            $item = trim((string) $item, characters: " \t");

            if (preg_match(self::VALUE_PATTERN, $item) !== 1) {
                throw new InvalidArgumentException(sprintf('Header "%s" contains invalid characters.', $name));
            }

            return $item;
        }, $items);
    }
}
