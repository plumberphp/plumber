<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Http\Internal;

use InvalidArgumentException;
use NandorDudas\Plumber\Http\Message\UploadedFile;
use Psr\Http\Message\UploadedFileInterface;

use function is_array;
use function is_int;
use function is_string;

use const UPLOAD_ERR_NO_FILE;

/**
 * Normalises the shape of `$_FILES` (including the transposed layout PHP uses for nested field names) into a tree
 * of UploadedFile objects that mirrors the field names. Malformed entries are dropped, never thrown on.
 *
 * @internal
 */
final class UploadedFiles
{
    /**
     * @param array<array-key, mixed> $files
     *
     * @return array<array-key, mixed>
     */
    public static function normalize(array $files): array
    {
        $tree = [];

        foreach ($files as $field => $spec) {
            $node = is_array($spec) ? self::node($spec) : null;

            if ($node !== null) {
                $tree[$field] = $node;
            }
        }

        return $tree;
    }

    /**
     * @param array<array-key, mixed> $spec
     *
     * @return UploadedFileInterface|array<array-key, mixed>|null
     */
    private static function node(array $spec): UploadedFileInterface|array|null
    {
        $tmpName = $spec['tmp_name'] ?? null;

        return match (true) {
            is_array($tmpName) => self::children($spec, $tmpName),
            is_string($tmpName) => self::file($tmpName, $spec),
            default => null,
        };
    }

    /**
     * @param array<array-key, mixed> $spec
     * @param array<array-key, mixed> $tmpNames
     *
     * @return array<array-key, mixed>
     */
    private static function children(array $spec, array $tmpNames): array
    {
        $children = [];

        foreach ($tmpNames as $key => $tmpName) {
            $child = self::node([
                'tmp_name' => $tmpName,
                'size' => self::at($spec['size'] ?? null, $key),
                'error' => self::at($spec['error'] ?? null, $key),
                'name' => self::at($spec['name'] ?? null, $key),
                'type' => self::at($spec['type'] ?? null, $key),
            ]);

            if ($child !== null) {
                $children[$key] = $child;
            }
        }

        return $children;
    }

    /**
     * @param array<array-key, mixed> $spec
     */
    private static function file(string $tmpName, array $spec): UploadedFileInterface
    {
        $size = $spec['size'] ?? null;
        $error = $spec['error'] ?? null;
        $name = $spec['name'] ?? null;
        $type = $spec['type'] ?? null;

        try {
            return new UploadedFile(
                $tmpName,
                is_int($size) ? $size : null,
                is_int($error) ? $error : UPLOAD_ERR_NO_FILE,
                is_string($name) ? $name : null,
                is_string($type) ? $type : null,
                fromSapi: true,
            );
        } catch (InvalidArgumentException) {
            return new UploadedFile($tmpName, error: UPLOAD_ERR_NO_FILE, fromSapi: true);
        }
    }

    private static function at(mixed $list, int|string $key): mixed
    {
        return is_array($list) ? $list[$key] ?? null : null;
    }
}
