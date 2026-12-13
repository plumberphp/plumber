<?php

declare(strict_types=1);

namespace App\Extension\ApiAuth\ValueObject;

use InvalidArgumentException;

/**
 * The API keys the app accepts, each with a name and scopes. Only a SHA-256 of each key is kept: a lookup by the
 * hash of the presented token compares no secret byte by byte, and a memory dump holds no usable key.
 */
final readonly class ApiKeys
{
    /**
     * @param array<string, Principal> $byHash sha256(key) => principal
     */
    private function __construct(
        private array $byHash,
    ) {}

    /**
     * "name:key:scope scope;name:key:scope": entries split by ";", each into name, key and space-separated scopes
     * (a scope may hold a colon, "users:write"). Meant for an environment variable:
     *
     *     API_KEYS='ci:3f9a…:users:read users:write;dashboard:77c1…:users:read'
     *
     * @throws InvalidArgumentException when an entry has no name or key, or two entries share a key: a broken
     *         setting must stop the boot, not lock everyone out at the first request.
     */
    public static function parse(string $setting): self
    {
        $byHash = [];
        foreach (array_filter(array_map(trim(...), explode(';', $setting))) as $entry) {
            $parts = explode(':', $entry, limit: 3);
            if (count($parts) < 2 || $parts[0] === '' || $parts[1] === '') {
                throw new InvalidArgumentException(
                    "API key entry \"{$parts[0]}\" needs a name and a key: name:key:scopes.",
                );
            }

            $hash = hash('sha256', $parts[1]);
            if (array_key_exists($hash, $byHash)) {
                throw new InvalidArgumentException(
                    "API keys \"{$byHash[$hash]->name}\" and \"{$parts[0]}\" are the same key.",
                );
            }

            $scopes = array_values(array_filter(explode(' ', $parts[2] ?? '')));
            $byHash[$hash] = new Principal($parts[0], $scopes);
        }

        return new self($byHash);
    }

    /**
     * One key with the given scopes, for a setting that holds the bare key: nothing in it is parsed, so ":" and ";"
     * are plain key characters.
     *
     * @param list<string> $scopes
     */
    public static function single(string $name, string $key, array $scopes): self
    {
        return new self([hash('sha256', $key) => new Principal($name, $scopes)]);
    }

    public function find(string $key): ?Principal
    {
        return $key === '' ? null : $this->byHash[hash('sha256', $key)] ?? null;
    }
}
