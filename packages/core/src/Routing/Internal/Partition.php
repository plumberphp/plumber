<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Routing\Internal;

use NandorDudas\Plumber\Routing\Route;
use NandorDudas\Plumber\Routing\ValueObject\RouteMatch;

/**
 * Dynamic routes that can share one first path segment: combinable ones in a few alternation regexes tagged with
 * (*MARK), the rest matched one by one. A lookup returns the lowest-index match below a bound.
 *
 * @internal
 *
 * @phpstan-type Entry array{int, Route}
 * @phpstan-type Chunk array{regex: string, entries: non-empty-list<Entry>}
 */
final readonly class Partition
{
    // Alternatives per combined regex: few preg_match calls, far below PCRE's pattern size limit.
    private const int CHUNK_SIZE = 64;

    /**
     * @param list<Chunk> $chunks in index order
     * @param list<Entry> $standalone in index order
     */
    private function __construct(
        private array $chunks,
        private array $standalone,
    ) {}

    /**
     * @param list<Entry> $entries in index order
     */
    public static function of(array $entries): self
    {
        $combinable = array_values(array_filter(
            $entries,
            static fn(array $entry): bool => $entry[1]->compiled->pattern !== null,
        ));
        $standalone = array_values(array_filter(
            $entries,
            static fn(array $entry): bool => $entry[1]->compiled->pattern === null,
        ));

        return new self(array_map(self::chunk(...), array_chunk($combinable, self::CHUNK_SIZE)), $standalone);
    }

    /**
     * @return array{int, RouteMatch}|null the lowest-index match, if its index is below $before
     */
    public function find(string $path, int $before): ?array
    {
        // "/" also reaches a route whose segments are all optional ("/{page?}"): its body is empty.
        $best = $this->dynamic($path, $before) ?? ($path === '/' ? $this->dynamic('', $before) : null);
        $limit = $best[0] ?? $before;

        foreach ($this->standalone as [$index, $route]) {
            if ($index >= $limit) {
                break;
            }

            $params = $route->matches($path);
            if ($params !== null) {
                return [$index, new RouteMatch($route, $params)];
            }
        }

        return $best;
    }

    /**
     * @return array{int, RouteMatch}|null the first match across the chunks below $before
     */
    private function dynamic(string $path, int $before): ?array
    {
        foreach ($this->chunks as $chunk) {
            if ($chunk['entries'][0][0] >= $before) {
                return null;
            }

            $groups = [];
            if (!PathCompiler::match($chunk['regex'], $path, $groups)) {
                continue;
            }

            [$index, $route] = $chunk['entries'][(int) $groups['MARK']];
            if ($index >= $before) {
                return null;
            }

            $params = [];
            foreach ($route->compiled->parameters as $position => $name) {
                $value = $groups[$position + 1] ?? null;
                if ($value !== null) {
                    $params[$name] = rawurldecode($value);
                }
            }

            return [$index, new RouteMatch($route, $params)];
        }

        return null;
    }

    /**
     * @param non-empty-list<Entry> $entries
     *
     * @return Chunk
     */
    private static function chunk(array $entries): array
    {
        $alternatives = array_map(
            static fn(int $position, array $entry): string => "{$entry[1]->compiled->pattern}(*MARK:{$position})",
            array_keys($entries),
            $entries,
        );

        // (?|...) restarts group numbers in every alternative, so parameters are positional.
        $delimiter = PathCompiler::DELIMITER;

        return [
            'regex' => $delimiter . '^(?|' . implode('|', $alternatives) . ')$' . $delimiter . 'D',
            'entries' => $entries,
        ];
    }
}
