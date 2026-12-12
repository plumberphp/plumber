---
description: "Recipes index: how the snippets are written, the shared use lines, and four topic pages: requests and validation, auth and CORS, headers caching and uploads, events and realtime."
---

# Recipes

Each recipe is one problem and a snippet for `bootstrap.php`, after `$app = new App($container)`. Names
the page doesn't define (`ArticleRepository`, `MailerInterface`, `User`, `UserRepository`) stand for your
own classes. The [example app](https://github.com/plumberphp/plumber/tree/main/examples/app) puts several recipes
together; [API patterns](/guide/api-patterns) walks through its `/v1` API (JSON:API, pagination, idempotency,
rate limits, webhooks, a state machine).

The snippets leave out the `use` lines of these core and PSR classes. A class from another package comes
with its `use` line.

```php
use Plumber\App;
use Plumber\Container\Container;
use Plumber\Http\Exception\HttpException;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Http\Message\Stream;
use Plumber\Http\Responder;
use Plumber\Middleware\JsonBodyParser;
use Plumber\Routing\Router;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
```

Pick a topic:

- [Requests and validation](/guide/recipes/requests): send a request without a server, a health check, input validation, a duplicate as a 409.
- [Auth and CORS](/guide/recipes/auth): bearer tokens on a group of routes, per-request state in workers, CORS.
- [Headers, caching and uploads](/guide/recipes/http): a timing header, conditional GET with an ETag, image upload.
- [Events and realtime](/guide/recipes/realtime): side effects as events, SSE and WebSockets, a realtime collection.
