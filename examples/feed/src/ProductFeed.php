<?php

declare(strict_types=1);

namespace Feed;

use DateTimeImmutable;
use DateTimeZone;
use Generator;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\ValueObject\Row;
use XMLWriter;

/**
 * Every product as an RSS 2.0 feed with Google Merchant fields (the g: namespace), produced piece by piece.
 *
 * XMLWriter builds the document, so every element is closed and every value escaped; in memory mode, flush() hands
 * over what it wrote so far and empties its buffer. The products are read in batches by keyset (`id > :after`), never
 * with OFFSET, which rereads every skipped row, and never in one query, which MySQL's PDO buffers whole. Memory
 * holds one batch of rows and its XML, whether the table has a thousand rows or ten million.
 */
final readonly class ProductFeed
{
    private const string GOOGLE = 'http://base.google.com/ns/1.0';

    /** Bump it when the XML changes shape: every client's ETag then misses, and fetches the new layout. */
    private const string FORMAT = '1';

    public function __construct(
        private DatabaseInterface $db,
        private string $shopUrl,
        private int $batch = 1_000,
    ) {}

    /**
     * The feed's version, from the row the triggers on products move forward: one primary-key read, no product read.
     * The tag also covers the format and the shop URL, which change the bytes without a product changing.
     */
    public function version(): FeedVersion
    {
        $row = $this->db
            ->fetchOne(<<<'SQL'
                SELECT
                  version,
                  changed_at
                FROM
                  feed_version
                WHERE 1=1
                  AND id = 1
                SQL)
            ->expect('the schema inserts the one feed_version row');

        return new FeedVersion(
            sprintf('W/"%s"', hash('xxh128', self::FORMAT . "\0{$this->shopUrl}\0" . $row->int('version'))),
            new DateTimeImmutable($row->string('changed_at'), new DateTimeZone('UTC')),
        );
    }

    /**
     * Pieces of one XML document, in order. The first (the prolog and the opening tags) comes before any query runs,
     * so a client gets the response and starts its download at once; then one piece per batch, then the closing tags.
     *
     * Not a snapshot: a long download sees the rows as each batch finds them. A snapshot would need one transaction
     * held open for the whole download, which keeps old row versions (MySQL, PostgreSQL) or the WAL (SQLite) growing.
     *
     * @return Generator<int, string>
     */
    public function chunks(): Generator
    {
        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('rss');
        $xml->writeAttribute('version', '2.0');
        $xml->writeAttribute('xmlns:g', self::GOOGLE);
        $xml->startElement('channel');
        $xml->writeElement('title', 'Products');
        $xml->writeElement('link', $this->shopUrl);
        $xml->writeElement('description', 'Every product of the shop');
        yield (string) $xml->flush();

        // #region keyset
        $after = 0;
        do {
            $rows = $this->db->fetchAll(
                <<<'SQL'
                    SELECT
                      id,
                      sku,
                      title,
                      description,
                      price_minor,
                      currency,
                      stock
                    FROM
                      products
                    WHERE 1=1
                      AND id > :after
                    ORDER BY
                      id
                    LIMIT
                      :batch
                    SQL,
                ['after' => $after, 'batch' => $this->batch],
            );
            foreach ($rows as $row) {
                $this->item($xml, $row);
                $after = $row->int('id');
            }

            if ($rows !== []) {
                yield (string) $xml->flush();
            }
        } while (count($rows) === $this->batch);
        // #endregion keyset

        $xml->endElement(); // channel
        $xml->endElement(); // rss
        $xml->endDocument();
        yield (string) $xml->flush();
    }

    private function item(XMLWriter $xml, Row $row): void
    {
        $price = $row->int('price_minor');
        $sku = $row->string('sku');

        $xml->startElement('item');
        $xml->writeElementNs('g', 'id', null, self::text($sku));
        $xml->writeElement('title', self::text($row->string('title')));
        $xml->writeElement('description', self::text($row->string('description')));
        $xml->writeElement('link', "{$this->shopUrl}/products/" . rawurlencode($sku));
        $xml->writeElementNs(
            'g',
            'price',
            null,
            sprintf('%d.%02d %s', intdiv($price, num2: 100), $price % 100, $row->string('currency')),
        );
        $xml->writeElementNs('g', 'availability', null, $row->int('stock') > 0 ? 'in_stock' : 'out_of_stock');
        $xml->endElement();
    }

    /**
     * XMLWriter escapes `<`, `&` and quotes, but writes any other byte as it is. Text pasted from a marketplace or a
     * spreadsheet can hold invalid UTF-8 or a control character that XML 1.0 forbids, and one of them makes the whole
     * feed unreadable to a strict parser: those are replaced or dropped.
     */
    private static function text(string $value): string
    {
        return (string) preg_replace(
            '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u',
            replacement: '',
            subject: mb_scrub($value, encoding: 'UTF-8'),
        );
    }
}
