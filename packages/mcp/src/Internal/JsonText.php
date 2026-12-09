<?php

declare(strict_types=1);

namespace Plumber\Mcp\Internal;

/**
 * Bytes as JSON can carry them: json_encode() fails on the whole response for one invalid UTF-8 sequence.
 *
 * @internal used by AppTools
 */
final class JsonText
{
    /**
     * The first $limit bytes of a body: text cut before a character the limit would split, or, when that is not
     * UTF-8, the raw bytes in base64.
     *
     * @param positive-int $limit
     *
     * @return array{body: string, encoding: 'utf-8'|'base64'}
     */
    public static function body(string $content, int $limit): array
    {
        $text = substr($content, offset: 0, length: $limit);
        if (strlen($content) > $limit) {
            // A UTF-8 character is at most 4 bytes: stepping back over at most 3 continuation bytes reaches its start.
            for ($i = 0; $i < 3 && (ord($content[strlen($text)]) & 0xC0) === 0x80; $i++) {
                $text = substr($text, offset: 0, length: -1);
            }
        }

        return (
            preg_match('//u', $text) === 1
                ? ['body' => $text, 'encoding' => 'utf-8']
                : ['body' => base64_encode(substr($content, offset: 0, length: $limit)), 'encoding' => 'base64']
        );
    }

    /**
     * A header value as it is, or, when it is not UTF-8 (a Latin-1 filename), with its non-ASCII bytes as octal
     * escapes (`caf\351`).
     */
    public static function header(string $value): string
    {
        return preg_match('//u', $value) === 1 ? $value : addcslashes($value, characters: "\x80..\xff");
    }
}
