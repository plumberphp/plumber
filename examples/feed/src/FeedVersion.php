<?php

declare(strict_types=1);

namespace Feed;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ServerRequestInterface;

/**
 * What a client needs to revalidate its copy of the feed instead of downloading it again: an ETag and a Last-Modified,
 * both known before a single product is read.
 *
 * The ETag is weak (W/"…"): a download that runs while products change picks up the newer rows, so two bodies under
 * one tag mean the same feed but aren't promised to be the same bytes.
 */
final readonly class FeedVersion
{
    /** An HTTP-date (RFC 9110 §5.6.7). Spelled out: PHP 8.5 deprecates DATE_RFC7231. */
    private const string HTTP_DATE = 'D, d M Y H:i:s \G\M\T';

    public function __construct(
        public string $etag,
        public DateTimeImmutable $lastModified,
    ) {}

    /**
     * Whether the client's copy is this version, so a 304 answers it (RFC 9110 §13.2.2): If-None-Match decides when
     * it is there, compared weakly (a proxy may hand a tag back as W/"…"), `*` matching any; otherwise
     * If-Modified-Since, to the second. An If-Modified-Since that isn't an HTTP-date is ignored.
     */
    public function isKnownBy(ServerRequestInterface $request): bool
    {
        if ($request->hasHeader('If-None-Match')) {
            $tags = array_map(self::opaque(...), explode(',', $request->getHeaderLine('If-None-Match')));

            return in_array('*', $tags, strict: true) || in_array(self::opaque($this->etag), $tags, strict: true);
        }

        $since = DateTimeImmutable::createFromFormat(
            '!' . self::HTTP_DATE,
            $request->getHeaderLine('If-Modified-Since'),
            new DateTimeZone('UTC'),
        );

        return $since !== false && $this->lastModified <= $since;
    }

    /**
     * The headers a 200 and a 304 both carry. `no-cache` lets a browser or a proxy keep the feed, but makes it ask
     * every time: an unchanged feed then costs one 304 instead of the whole body.
     *
     * @return array{ETag: string, Last-Modified: string, Cache-Control: string}
     */
    public function headers(): array
    {
        return [
            'ETag' => $this->etag,
            'Last-Modified' => $this->lastModified->setTimezone(new DateTimeZone('UTC'))->format(self::HTTP_DATE),
            'Cache-Control' => 'no-cache',
        ];
    }

    private static function opaque(string $tag): string
    {
        $tag = trim($tag);

        return str_starts_with($tag, 'W/') ? substr($tag, offset: 2) : $tag;
    }
}
