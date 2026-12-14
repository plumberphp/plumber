<?php

declare(strict_types=1);

namespace Plumber\Http\ValueObject;

use InvalidArgumentException;

use function array_key_exists;
use function array_values;
use function implode;
use function is_array;
use function is_int;
use function is_string;
use function sprintf;
use function strcspn;
use function strlen;
use function strspn;
use function strtolower;
use function trim;

/**
 * Immutable, case-insensitive header map that remembers the original header name casing.
 */
final readonly class Headers
{
    /** RFC 9110 tchar: a header name is one or more of these. strspn() and strcspn() beat a regex per header. */
    private const string TCHAR = "!#$%&'*+-.^_`|~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz";

    /** Control characters other than tab, which no header value may contain. */
    private const string CONTROL =
        "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x0A\x0B\x0C\x0D\x0E\x0F"
            . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F";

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
        $entries = [];

        foreach ($headers as $name => $value) {
            self::add($entries, (string) $name, self::values((string) $name, $value));
        }

        return new self($entries);
    }

    /**
     * Keeps the headers that are valid HTTP and drops the rest: for client input, which must not make anything throw.
     *
     * @param array<array-key, mixed> $headers
     */
    public static function valid(array $headers): self
    {
        $entries = [];

        foreach ($headers as $name => $value) {
            try {
                self::add($entries, (string) $name, self::values((string) $name, $value));
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        return new self($entries);
    }

    /**
     * Entries already normalized by the caller (a lowercase key, the original name, a list of trimmed valid values).
     *
     * @internal
     *
     * @param array<string, array{0: string, 1: list<string>}> $entries
     */
    public static function fromEntries(array $entries): self
    {
        return new self($entries);
    }

    public static function isToken(string $name): bool
    {
        return $name !== '' && strspn($name, self::TCHAR) === strlen($name);
    }

    /**
     * Whether a header value holds no control character other than tab.
     */
    public static function isValue(string $value): bool
    {
        return strcspn($value, self::CONTROL) === strlen($value);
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
        $entries = $this->entries;
        self::add($entries, $name, self::values($name, $value));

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

        $values = [];
        foreach ($items as $item) {
            if (!is_string($item) && !is_int($item)) {
                throw new InvalidArgumentException(sprintf('Header "%s" values must be strings.', $name));
            }

            $item = trim((string) $item, characters: " \t");

            if (strcspn($item, self::CONTROL) !== strlen($item)) {
                throw new InvalidArgumentException(sprintf('Header "%s" contains invalid characters.', $name));
            }

            $values[] = $item;
        }

        return $values;
    }

    /**
     * Adds in place: a by-value array would be copied on every header.
     *
     * @param array<string, array{0: string, 1: list<string>}> $entries
     * @param non-empty-list<string> $values
     */
    private static function add(array &$entries, string $name, array $values): void
    {
        $key = strtolower($name);
        $entries[$key] = array_key_exists($key, $entries)
            ? [$entries[$key][0], [...$entries[$key][1], ...$values]]
            : [$name, $values];
    }
}
