<?php

declare(strict_types=1);

namespace Plumber\Codegen\Internal;

use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Names the classes declared in a directory's PHP files. Reads tokens, so nothing is loaded or run.
 *
 * @internal
 */
final class ClassLocator
{
    /**
     * @return list<class-string> sorted
     */
    public static function in(string $directory): array
    {
        $found = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            $directory,
            RecursiveDirectoryIterator::SKIP_DOTS,
        ));

        foreach ($files as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                array_push($found, ...self::declared((string) file_get_contents($file->getPathname())));
            }
        }

        sort($found);

        return $found;
    }

    /**
     * @return list<class-string>
     */
    private static function declared(string $code): array
    {
        $tokens = array_values(array_filter(
            PhpToken::tokenize($code),
            static fn(PhpToken $t): bool => !$t->isIgnorable(),
        ));
        $namespace = '';
        $classes = [];

        foreach ($tokens as $i => $token) {
            $next = $tokens[$i + 1] ?? null;

            if ($token->is(T_NAMESPACE) && $next?->is([T_NAME_QUALIFIED, T_STRING])) {
                $namespace = $next->text . '\\';
            } elseif ($token->is(T_CLASS) && $next?->is(T_STRING) && !($tokens[$i - 1] ?? null)?->is(T_DOUBLE_COLON)) {
                /** @var class-string $class */
                $class = $namespace . $next->text;
                $classes[] = $class;
            }
        }

        return $classes;
    }
}
