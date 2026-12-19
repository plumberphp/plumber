---
description: "Stream a product feed of any size as XML straight from the database, in flat memory, with a 304 for a client whose copy is current."
---

# Stream a large feed

Return a body that pulls the feed from a generator while the client reads it: the download starts at once, and
memory stays flat however many rows there are.

<<< @/examples/feed/bootstrap.php#route{php}

<ArchifyDiagram name="database-feed" title="GET /feeds/products: a 304, or the feed batch by batch" :height="1040" />

`ProductFeed` reads the rows by keyset, a batch at a time, and yields what `XMLWriter` wrote for each batch:

<<< @/examples/feed/src/ProductFeed.php#keyset{php}

`ChunkedBody` flushes what went out before it asks for the next piece, and stops once the client is gone:

<<< @/examples/feed/src/ChunkedBody.php#pull{php}

- `OFFSET` rereads every skipped row, and one query for everything is held whole in memory by MySQL's PDO.
- The first flush waits for 1 KiB: a compressing proxy decides then whether to compress at all.
- A trigger moves a version row on every change, so the `ETag` and `Last-Modified` are known before any product is
  read, and an unchanged feed is a 304.
- A stream can't resume, nor report an error after its first byte. For a slow line, write the feed to a file on a
  schedule and let the web server serve it with `Range`.

Full code: [`examples/feed`](https://github.com/plumberphp/plumber/tree/main/examples/feed).
