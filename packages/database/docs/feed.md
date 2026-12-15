---
description: "A worked example: a product feed of any size streamed as XML from the database, in flat memory, that a browser or curl downloads for as long as a slow line takes."
---

# Example: streaming a large XML feed

A marketplace or a price comparison site fetches your whole catalogue as one XML file: a million products is
about 300 MB. Building it in memory first would hold all of it, and make the client wait for the first byte until
the last row is read. This example streams it instead: the download starts at once, memory stays flat, and it
keeps going for as long as the slowest client takes.

The whole app is [`examples/feed`](https://github.com/plumberphp/plumber/tree/main/examples/feed): SQLite seeded with
fake products, the streamed route, a script that writes the same feed to a file, and its tests.

<ArchifyDiagram name="database-feed" title="GET /feeds/products: a 304, or the feed batch by batch" :height="1040" />

## The XML: XMLWriter, flushed batch by batch

Printing a header, echoing items from a loop and printing a footer works until a title holds a `&` or the loop
throws halfway. XMLWriter builds the document instead: every element is closed, every value escaped. In memory
mode, `flush()` returns what it wrote so far and empties its buffer, so the feed comes out in pieces:

<<< @/examples/feed/src/ProductFeed.php

- **The opening tags are their own piece**, made before any query, and every batch after them is one more piece.
  The first batch is a primary-key range, so the client has its headers and starts the download within
  milliseconds (5 ms for the first byte here).
- **Rows are read by keyset**, `id > :after ORDER BY id LIMIT 1000`. `OFFSET` would reread every skipped row, and
  one query for everything is held whole in memory by MySQL's PDO (a buffered query). The same SQL runs on
  MySQL, MariaDB and PostgreSQL.
- **Text is cleaned**: XMLWriter escapes markup, but writes an invalid UTF-8 byte or a control character as it is,
  and one of those makes the whole feed unreadable to a strict parser.
- **It is not a snapshot.** Each batch sees the rows as they are when it runs. A snapshot would need one
  transaction open for the whole download, which keeps old row versions (or SQLite's WAL) growing for an hour.

## The body: a stream that flushes

Core's `SapiEmitter` echoes what the body's `read()` returns and never flushes. `ChunkedBody` is a PSR-7 stream
over the generator that flushes what went out before it asks for the next piece, and stops asking once the client
is gone:

<<< @/examples/feed/src/ChunkedBody.php

Both buffers have to be flushed: PHP's own (`output_buffering`, on in most images) with `ob_flush()`, then the
server's with `flush()`. Without the first, `flush()` finds nothing to send.

**The first flush waits for 1 KiB.** A compressing proxy decides on the first flush whether to compress at all:
Caddy's `encode` sends the whole response uncompressed when fewer than 512 bytes are there by then. Flushing the
300-byte opening tags on their own cost exactly that. With the first flush held back, the million-product feed
goes over the wire as 15.8 MB with gzip and 8 MB with zstd (what Chrome asks for) instead of 310 MB: on a slow
line, that is the difference between minutes and an hour.

## The route

<<< @/examples/feed/bootstrap.php

- **`Content-Disposition: attachment`** makes Chrome save it as a download; `curl -OJ` and
  `wget --content-disposition` name the file `products.xml`.
- **No `Content-Length`**: the size isn't known until the end, so the response goes out chunked. The browser shows
  the bytes received, not a percentage.
- **`set_time_limit(0)`, and put back.** Under FrankenPHP, `max_execution_time` counts wall-clock time: with the
  limit at 5 seconds and the client reading at 3 MB/s, the download was cut after 21 MB. The limit is a setting of
  the worker, which keeps it for the requests after this one, so the generator's `finally` restores it however the
  stream ends.
- **No `.xml` in the path**: the serversideup image's Caddyfile adds a `Cache-Control` of its own to `*.xml` paths,
  meant for static files.
- **`X-Accel-Buffering: no`** tells an nginx in front to pass the stream on as it comes.

The image's Caddy compresses the response when the client asks for it (`Accept-Encoding`); the app writes plain
XML.

## Downloading it only when it changed

A client that fetches the feed every hour shouldn't get 310 MB every hour. The route answers with validators, and
a client that sends them back for a feed that hasn't changed gets `304 Not Modified`: no body, no product read,
no worker held for an hour.

The validators must be known before the first byte, without building the feed, so they can't be a hash of the
body. The schema keeps a version instead: one `feed_version` row that a trigger on `products` moves forward on
every insert, update and delete, with the time it moved:

<<< @/examples/feed/database/schema.sql

`ProductFeed::version()` reads that row (one primary-key lookup) and `FeedVersion` turns it into headers and
answers the request's conditions:

<<< @/examples/feed/src/FeedVersion.php

| Header | Value | Why |
|---|---|---|
| `ETag` | `W/"<hash of format, shop URL and version>"` | weak: a download that runs while products change picks up newer rows, so one tag is the same feed, not promised the same bytes; the format and the URL are in it because they change the bytes too |
| `Last-Modified` | when the version last moved, as an HTTP-date | for clients that only keep a date |
| `Cache-Control` | `no-cache` | a browser or a proxy may keep the feed, but must ask before reusing it: one 304 instead of the body |

`If-None-Match` decides when the request has one (RFC 9110 §13.2.2): weak comparison, so a tag that a proxy
handed back strong still matches, and `*` matches any. Otherwise `If-Modified-Since` decides, to the second. The
ETag is the better one: two changes within the second after a download share a `Last-Modified`.

Caddy's compression keeps the tag as it is (it is already weak), and both kinds of revalidation answer 304 through
it. `HEAD` gets the same headers and no body: `App` drops the body unread, so no product is read either.

The prebuilt file needs none of this: Caddy serves it with a strong ETag, `Last-Modified` and `Accept-Ranges`, and
honours `If-Range`, so a resumed download only continues when the file is still the same one.

## What a stream can't do

- **Resume.** A broken streamed download starts over: there is no length or `Range` to continue from. For a feed
  that is fetched on a slow or flaky line, write it to a file on a schedule, `php bin/build-feed.php
  public/files/products.xml`, and let the web server serve it: it answers `Range`, so `curl -C -`, `wget -c` and
  Chrome's Resume continue where they stopped. The script writes next to the target and renames, so a client never
  reads a half-written file.
- **Report an error after the first byte.** The status is already 200. A failure halfway (a lost database, a fatal
  error) ends the response early, and curl still exits 0: the chunked stream was closed properly. What gives it
  away is the XML: the closing tags are missing, so a parser rejects the file. Clients should parse it before
  they trust it.
- **Free its worker.** Each download holds a PHP worker until its last byte, an hour on a slow line. Size the pool
  for the downloads you expect at once, or serve the file.

## Running it

```sh
cd examples/feed
docker compose up --build --wait     # seeds 1,000,000 products on the first start (SEED_ROWS)
curl -OJ http://127.0.0.1:8080/feeds/products                    # streamed, about 310 MB
curl -o /dev/null --limit-rate 200k http://127.0.0.1:8080/feeds/products   # a slow line: half an hour
docker compose exec app php bin/build-feed.php public/files/products.xml
curl -C - -O http://127.0.0.1:8080/files/products.xml            # the file, resumable
```

On a laptop the million products stream in about 3 to 6 seconds, the first byte after about 5 ms.
