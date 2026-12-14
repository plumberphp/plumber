<?php

declare(strict_types=1);

namespace Plumber\Routing\Internal;

use InvalidArgumentException;
use Plumber\Http\Internal\UriSyntax;

use function count;
use function preg_last_error_msg;
use function preg_match;
use function restore_error_handler;
use function set_error_handler;
use function strlen;
use function strspn;

/**
 * What a route path may contain. A route that breaks these rules would register fine and fail on a request, or
 * never match; they throw at registration instead.
 *
 * @internal
 */
final class PathSyntax
{
    // A name PCRE accepts for a group: `(?P<1a>…)` does not compile.
    private const string NAME = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    // Every byte UriSyntax::PATH accepts but "%" (which needs two hex digits after it): a literal made of these
    // alone is legal, found by one strspn() instead of a regex. A test holds it to UriSyntax::PATH.
    public const string PLAIN = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~!\$&'()*+,;=:@/";

    /**
     * @throws InvalidArgumentException when PCRE cannot use the name for a group.
     */
    public static function assertName(string $name, string $path): void
    {
        if (preg_match(self::NAME, $name) !== 1) {
            throw new InvalidArgumentException("Invalid route pattern {$path}: invalid parameter name {$name}.");
        }
    }

    /**
     * Matching runs on the percent-encoded path, so a literal that the request path would carry encoded (a space,
     * "é", a stray "%") can never match as written, and a brace left over is a placeholder gone wrong.
     *
     * @throws InvalidArgumentException when the text outside the placeholders can never occur in a request path.
     */
    public static function assertLiteral(string $text, string $path): void
    {
        if (strspn($text, self::PLAIN) === strlen($text)) {
            return;
        }

        $illegal = [];
        if (preg_match(UriSyntax::PATH, $text, $illegal) !== 1) {
            return;
        }

        throw new InvalidArgumentException(
            $illegal[0] === '{' || $illegal[0] === '}'
                ? "Invalid route pattern {$path}: unbalanced or malformed '{' or '}'."
                : "Invalid route pattern {$path}: write \"{$text}\" percent-encoded as \""
                . UriSyntax::encode($text, UriSyntax::PATH)
                . '", the way a request path carries it.',
        );
    }

    /**
     * Capture groups inside a user constraint. Compiling it here also makes a broken constraint
     * fail at registration, not on a request.
     *
     * @throws InvalidArgumentException on an invalid constraint.
     */
    public static function groupCount(string $constraint, string $path): int
    {
        $groups = [];
        $warning = null;
        // The warning, not preg_last_error_msg() ("Internal error"), says what is wrong with the pattern.
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning = $message;

            return true;
        });

        try {
            // "|" lets it match the empty subject, and UNMATCHED_AS_NULL then reports every group.
            $result = preg_match(
                PathCompiler::DELIMITER . "(?:{$constraint})|" . PathCompiler::DELIMITER,
                subject: '',
                matches: $groups,
                flags: PREG_UNMATCHED_AS_NULL,
            );
        } finally {
            restore_error_handler();
        }

        if ($result === false) {
            $reason = preg_last_error_msg();
            $found = [];
            // The offset it reports counts into the wrapped pattern, not into the constraint.
            if ($warning !== null && preg_match('/failed: (.+) at offset \d+$/', $warning, $found) === 1) {
                $reason = $found[1];
            }

            throw new InvalidArgumentException("Invalid route pattern {$path}: {$reason}");
        }

        return count($groups) - 1;
    }
}
