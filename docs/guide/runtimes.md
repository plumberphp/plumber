# Runtimes

The app is a PSR-15 handler; a runtime feeds it requests and emits the responses. The entry script
picks one. Nothing in the app checks which environment it is in.

| Runtime | Use with | Boot |
|---|---|---|
| `SapiRuntime` | php-fpm, mod_php, the built-in server, FrankenPHP without a worker | once per request |
| `FrankenPhpWorkerRuntime` | a FrankenPHP worker script | once per worker, then a request loop |

```php
new SapiRuntime()->run($app);

new FrankenPhpWorkerRuntime(maxRequests: 10_000)->run($app); // restart the worker every 10k requests; 0 = never
```

Both runtimes build the request with `ServerRequestCreator::fromGlobals()`, which never throws on client
input (a malformed Host falls back to `SERVER_NAME`, then `localhost`), and send it with `SapiEmitter`.
Both have a last guard: a failure outside the app's own error handling, such as a misconfigured
container, is logged and answered with a bare 500, and in worker mode never takes the worker down.

<ArchifyDiagram name="runtimes" title="Classic vs worker runtime" :height="320" />

## Worker mode

Which script FrankenPHP runs as a worker is a deployment decision. The production image sets:

```txt
# docker/caddy/worker.caddyfile, imported inside php_server {}
worker {
    file /var/www/html/example/worker.php
    match *
}
```

What changes in worker mode:

- the container, router and compiled route tables are built once and reused;
- `set()` services live across requests, so per-request state belongs on the request;
- database connections persist, see [long-lived workers](./database#long-lived-workers);
- [about three times the throughput](/reference/benchmarks#a-whole-request) of booting per request.

## The emitter

`SapiEmitter` sends headers (`Set-Cookie` never folded), the status line, then the body in 8 KiB chunks.
It leaves message framing to the server: `Transfer-Encoding` is dropped, and bodiless responses (1xx,
204, 205, 304) get no body and, except 304, no `Content-Length`. It refuses to run once headers were
sent.
