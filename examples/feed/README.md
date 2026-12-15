# Streaming a large XML feed

A Plumber PHP API that streams every product of a SQLite table as one RSS/Google Merchant XML feed: XMLWriter
flushed batch by batch, rows read by keyset, flat memory, a download that starts at once and lasts as long as the
slowest client needs. `bin/build-feed.php` writes the same feed to a file the web server serves with `Range`, for
downloads that must resume.

The walkthrough and the reasons behind each choice: <https://plumberphp.dev/database/feed>.

```sh
docker compose up --build --wait   # seeds 1,000,000 products on the first start (SEED_ROWS)
curl -OJ --compressed http://127.0.0.1:8080/feeds/products
```
