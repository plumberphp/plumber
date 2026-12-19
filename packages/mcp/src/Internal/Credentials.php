<?php

declare(strict_types=1);

namespace Plumber\Mcp\Internal;

/**
 * A tool's answer lands in the model's context, so the credentials an exception's text carries (a DSN in a container
 * error, a debug app's error body) are masked before it leaves: a URL's userinfo and the value of a password key. It
 * recognises these shapes, it is no secret scanner: an API key in a sentence passes.
 *
 * @internal used by AppTools
 */
final class Credentials
{
    /** What a text becomes when PCRE gives up on it (a backtracking limit): never the text itself. */
    public const string UNCHECKED = '[hidden: plumber-mcp could not check this text for credentials]';

    private const string MASK = '***';

    /**
     * A URL's userinfo, `mysql://user:password@`, `redis://:password@`, `https://token@` or scheme-relative
     * `//user:password@`, slashes JSON-escaped or not, up to the last `@` before the path: an unencoded `@` in the
     * password is masked too. The second branch takes an unencoded `/` in the password (base64 makes them), unless
     * what follows the `:` is a port: a host, a port and an `@` in the path stay. The third is a trace argument PHP
     * cut short (`'redis://:passw...'`), which has no `@` left. Possessive runs only, so a long body costs one pass,
     * never a backtracking limit.
     */
    private const string USERINFO = <<<'REGEX'
        ~(?<![a-z0-9+.\-])(?<scheme>(?:[a-z][a-z0-9+.\-]*+:)?(?://|\\/\\/))
        (?:(?:[^\s/"'<>`@]*+@)++
          |[^\s/"'<>`@:\[\]]*+:(?![0-9]*+(?:/|\\/))(?:[^\s"'<>`@]*+@)++
          |[^\s/"'<>`@:]*+:[^\s/"'<>`@]*+(?<=\.\.\.)(?='))~ix
        REGEX;

    /**
     * The value of a password key (`DB_PASSWORD`, `dbPass`, `PWD` and `password_confirmation` too) in a DSN, a query
     * string, an environment variable, a header, JSON, var_export(), print_r() or var_dump(): quoted, in ODBC's
     * braces or up to `;`, `&` or a space. `pass` counts alone, after `_`, `-` or `.`, or capitalised after a letter
     * or digit (`dbPass`), so `compass` and `bypass` don't. After a quoted key (JSON) a bare value is a number or a
     * word, never true, false or null; an array or an object there is left whole, never cut open.
     */
    private const string VALUE = <<<'REGEX'
        ~(?<![a-z0-9_.\-])
        (?<lead>(?:pass(?![a-z0-9_.\-])|[a-z0-9_.\-]++(?<=password|passwd|passphrase|pwd|[_.\-]pass|password2
            |(?-i:[A-Za-z0-9]Pass)|password_confirm|passwordconfirm|password_confirmation|passwordconfirmation))
            (?<cq>\\?"|')?(?:(?::(?:"[^"\]]*+":|[\w\\]++:)?(?:protected|private))?\])?
            \s*+(?:=>|=|:(?!:))\s*+(?:string\(\d++\)\s*+)?)
        (?:(?|(?<vq>")[^"\\\n]*+(?:\\.[^"\\\n]*+)*+(?<vc>")?
            |(?<vq>')[^'"\\\n]*+(?:\\.[^'"\\\n]*+)*+(?<vc>')?
            |(?<vq>\\")[^"\\\n]*+(?:\\[^"\n][^"\\\n]*+)*+(?<vc>\\")?
            |(?(<cq>)(?!))(?<vq>\{)[^}"\n]*+(?<vc>\})?)
          |(?(<cq>)(?<word>(?![\[{])(?!(?:true|false|null)\b)[^\s,;&}\]"'<>`]++)
            |(?=[^\s;&"'<>`])[^\s;&"'<>`\\]*+(?:\\.[^\s;&"'<>`\\]*+)*+))~ix
        REGEX;

    public static function mask(string $text): string
    {
        return preg_replace_callback_array(
            [self::USERINFO => self::userinfo(...), self::VALUE => self::value(...)],
            $text,
            flags: PREG_UNMATCHED_AS_NULL,
        ) ?? self::UNCHECKED;
    }

    /**
     * @param array<array-key, ?string> $match
     */
    private static function userinfo(array $match): string
    {
        $cut = !str_ends_with($match[0] ?? '', '@'); // the trace argument branch: its `...` stays

        return ($match['scheme'] ?? '') . self::MASK . ($cut ? '...' : '@');
    }

    /**
     * @param array<array-key, ?string> $match
     */
    private static function value(array $match): string
    {
        return ($match['lead'] ?? '') . match (true) {
            $match['vq'] !== null => $match['vq'] . self::MASK . ($match['vc'] ?? ''),
            $match['word'] !== null => ($match['cq'] ?? '') . self::MASK . ($match['cq'] ?? ''),
            default => self::MASK,
        };
    }
}
