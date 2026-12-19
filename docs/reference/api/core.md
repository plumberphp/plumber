---
description: "Every public type and signature of plumberphp/core, generated from the code."
---

# plumberphp/core API

Generated from the code by `bin/api-surface.php`: every type the package promises
([Versioning](/reference/versioning)), with its public members and the first paragraph of its docblock. What
a type inherits is listed on the page of the type it comes from.

## `Plumber`

### `App`

The application: a PSR-15 handler running outer middleware → error handling → global middleware → routing → route middleware → route handler. The entry script serves it with run(), which takes the runtime that feeds it requests (see Runtime\*).

```php
final class App implements \Psr\Http\Server\RequestHandlerInterface
{
    public protected(set) readonly Plumber\Container\Container $container;
    public protected(set) readonly bool $debug;
    public protected(set) readonly Plumber\Routing\Router $router;
    public function __construct(
        Plumber\Container\Container $container = new \Plumber\Container\Container(),
        bool $debug = false,
        Plumber\Routing\Router $router = new \Plumber\Routing\Router(),
    );
    public function extend(Plumber\Contract\ExtensionInterface ...$extensions): static;
    public function run(Plumber\Runtime\Contract\RuntimeInterface $runtime = new \Plumber\Runtime\SapiRuntime()): void;
    public function handle(Psr\Http\Message\ServerRequestInterface $request): Psr\Http\Message\ResponseInterface;
    public function middleware(Psr\Http\Server\MiddlewareInterface|Closure|string ...$middleware): static;
    public function outerMiddleware(Psr\Http\Server\MiddlewareInterface|Closure|string ...$middleware): static;
    public function map(Plumber\Http\Enum\Method|array $methods, string $path, Closure|array|string $handler): Plumber\Routing\RouteDefinition;
    public function get(string $path, Closure|array|string $handler): Plumber\Routing\RouteDefinition;
    public function post(string $path, Closure|array|string $handler): Plumber\Routing\RouteDefinition;
    public function put(string $path, Closure|array|string $handler): Plumber\Routing\RouteDefinition;
    public function patch(string $path, Closure|array|string $handler): Plumber\Routing\RouteDefinition;
    public function delete(string $path, Closure|array|string $handler): Plumber\Routing\RouteDefinition;
    public function any(string $path, Closure|array|string $handler): Plumber\Routing\RouteDefinition;
    public function group(string $prefix, Closure $routes, array $middleware = []): void;
    public function controllers(string ...$controllers): void;
}
```

## `Plumber\Container`

### `Container`

A small PSR-11 container with constructor autowiring.

```php
final class Container implements \Psr\Container\ContainerInterface
{
    public function set(string $id, Closure $factory): void;
    public function factory(string $id, Closure $factory): void;
    public function bind(string $id, string $target): void;
    public function share(string $id): void;
    public function fallback(array $factories): void;
    public function instance(string $id, mixed $value): void;
    public function has(string $id): bool;
    public function get(string $id): mixed;
    public function make(string $id): object;
}
```

## `Plumber\Container\Exception`

### `ContainerException`

A wiring defect: an unresolvable constructor parameter, a non-instantiable class or a dependency cycle.

```php
final class ContainerException extends \LogicException implements \Psr\Container\ContainerExceptionInterface {}
```

### `NotFoundException`

The id is neither registered nor a class that can be autowired.

```php
final class NotFoundException extends \LogicException implements \Psr\Container\NotFoundExceptionInterface, \Psr\Container\ContainerExceptionInterface
{
    public static function for(string $id): Plumber\Container\Exception\NotFoundException;
}
```

## `Plumber\Contract`

### `ExtensionInterface`

A package's way into an app: register() binds its services in `$app->container`, and may add middleware or routes. `$app->extend(...)` calls it once, at boot, before the first request.

```php
interface ExtensionInterface
{
    abstract public function register(Plumber\App $app): void;
}
```

### `JobInterface`

A queued job: the class plumberphp/redis and plumberphp/rabbitmq dispatch by name and their workers run. A worker builds it through the container, so its services are constructor parameters; the payload is the JSON-safe array given to dispatch(). Delivery is at least once, so a job must be idempotent. Throw to fail the attempt: the queue retries it with a backoff, then parks it with the failed ones.

```php
interface JobInterface
{
    abstract public function __invoke(array $payload): void;
}
```

## `Plumber\Http`

### `Responder`

Convenience over PSR-17 for the responses an API produces most.

```php
final readonly class Responder
{
    public function __construct(
        Psr\Http\Message\ResponseFactoryInterface $responses = new \Plumber\Http\Factory\HttpFactory(),
        Psr\Http\Message\StreamFactoryInterface $streams = new \Plumber\Http\Factory\HttpFactory(),
    );
    public function json(
        mixed $data,
        Plumber\Http\Enum\Status|int $status = \Plumber\Http\Enum\Status::Ok,
        array $headers = [],
    ): Psr\Http\Message\ResponseInterface;
    public function text(
        string $text,
        Plumber\Http\Enum\Status|int $status = \Plumber\Http\Enum\Status::Ok,
        array $headers = [],
    ): Psr\Http\Message\ResponseInterface;
    public function noContent(): Psr\Http\Message\ResponseInterface;
    public function redirect(
        string $location,
        Plumber\Http\Enum\Status|int $status = \Plumber\Http\Enum\Status::Found,
    ): Psr\Http\Message\ResponseInterface;
    public function from(mixed $value): Psr\Http\Message\ResponseInterface;
}
```

### `ServerRequestCreator`

Builds a ServerRequest from the PHP SAPI superglobals. Client input never makes this throw: whatever cannot be represented (bad Host, odd request URI, invalid header bytes, malformed $_FILES) is repaired or dropped.

```php
final readonly class ServerRequestCreator
{
    public function __construct(
        Plumber\Http\Factory\HttpFactory $factory = new \Plumber\Http\Factory\HttpFactory(),
    );
    public function fromGlobals(): Psr\Http\Message\ServerRequestInterface;
}
```

## `Plumber\Http\Enum`

### `FileMode`

How Stream::fromFile() opens a file: fopen()'s modes, named for what they do to it. Read and ReadWrite need the file to exist, WriteNew and ReadWriteNew need it not to, the others create it when it is missing. No case has `b` or `t`: files open as binary, PHP's default, with no Windows line-ending translation.

```php
enum FileMode: string
{
    case Read = 'r';
    case ReadWrite = 'r+';
    case WriteTruncate = 'w';
    case ReadWriteTruncate = 'w+';
    case Append = 'a';
    case ReadAppend = 'a+';
    case WriteNew = 'x';
    case ReadWriteNew = 'x+';
    case WriteCreate = 'c';
    case ReadWriteCreate = 'c+';
}
```

### `Method`

```php
enum Method: string
{
    case Get = 'GET';
    case Head = 'HEAD';
    case Post = 'POST';
    case Put = 'PUT';
    case Patch = 'PATCH';
    case Delete = 'DELETE';
    case Options = 'OPTIONS';
}
```

### `PhpStream`

PHP's own I/O streams, the php:// ones opened by name alone: pass `->value` to fopen() or Stream::fromFile(). PHP has no constants for them; for the CLI's standard streams it has the STDIN, STDOUT and STDERR resources.

```php
enum PhpStream: string
{
    case Input = 'php://input';
    case Output = 'php://output';
    case Temp = 'php://temp';
    case Memory = 'php://memory';
}
```

### `Status`

Registered HTTP status codes with their canonical reason phrases.

```php
enum Status: int
{
    case Continue = 100;
    case SwitchingProtocols = 101;
    case EarlyHints = 103;
    case Ok = 200;
    case Created = 201;
    case Accepted = 202;
    case NonAuthoritativeInformation = 203;
    case NoContent = 204;
    case ResetContent = 205;
    case PartialContent = 206;
    case MultipleChoices = 300;
    case MovedPermanently = 301;
    case Found = 302;
    case SeeOther = 303;
    case NotModified = 304;
    case TemporaryRedirect = 307;
    case PermanentRedirect = 308;
    case BadRequest = 400;
    case Unauthorized = 401;
    case PaymentRequired = 402;
    case Forbidden = 403;
    case NotFound = 404;
    case MethodNotAllowed = 405;
    case NotAcceptable = 406;
    case RequestTimeout = 408;
    case Conflict = 409;
    case Gone = 410;
    case LengthRequired = 411;
    case PreconditionFailed = 412;
    case ContentTooLarge = 413;
    case UriTooLong = 414;
    case UnsupportedMediaType = 415;
    case RangeNotSatisfiable = 416;
    case ExpectationFailed = 417;
    case UnprocessableContent = 422;
    case PreconditionRequired = 428;
    case TooManyRequests = 429;
    case RequestHeaderFieldsTooLarge = 431;
    case InternalServerError = 500;
    case NotImplemented = 501;
    case BadGateway = 502;
    case ServiceUnavailable = 503;
    case GatewayTimeout = 504;
    case HttpVersionNotSupported = 505;
    public function reasonPhrase(): string;
}
```

## `Plumber\Http\Exception`

### `HttpException`

An error the client should see with its status code, a 4xx or 5xx. Anything else renders as a 500. Without a message, the status code's reason phrase is the message ("Error" for a code &#123;@see Status&#125; does not know).

```php
final class HttpException extends \RuntimeException
{
    public protected(set) readonly int $status;
    public protected(set) readonly array $headers;
    public function __construct(
        Plumber\Http\Enum\Status|int $status,
        string $message = '',
        array $headers = [],
        ?Throwable $previous = null,
    );
}
```

## `Plumber\Http\Factory`

### `HttpFactory`

All six PSR-17 factories in one class.

```php
final class HttpFactory implements \Psr\Http\Message\RequestFactoryInterface, \Psr\Http\Message\ResponseFactoryInterface, \Psr\Http\Message\ServerRequestFactoryInterface, \Psr\Http\Message\StreamFactoryInterface, \Psr\Http\Message\UploadedFileFactoryInterface, \Psr\Http\Message\UriFactoryInterface
{
    public function createRequest(string $method, $uri): Psr\Http\Message\RequestInterface;
    public function createServerRequest(string $method, $uri, array $serverParams = []): Psr\Http\Message\ServerRequestInterface;
    public function createResponse(int $code = \Plumber\Http\Enum\Status::Ok->value, string $reasonPhrase = ''): Psr\Http\Message\ResponseInterface;
    public function createStream(string $content = ''): Psr\Http\Message\StreamInterface;
    public function createStreamFromFile(
        string $filename,
        Plumber\Http\Enum\FileMode|string $mode = \Plumber\Http\Enum\FileMode::Read,
    ): Psr\Http\Message\StreamInterface;
    public function createStreamFromResource($resource): Psr\Http\Message\StreamInterface;
    public function createUploadedFile(
        Psr\Http\Message\StreamInterface $stream,
        ?int $size = null,
        int $error = UPLOAD_ERR_OK,
        ?string $clientFilename = null,
        ?string $clientMediaType = null,
    ): Psr\Http\Message\UploadedFileInterface;
    public function createUri(string $uri = ''): Psr\Http\Message\UriInterface;
}
```

## `Plumber\Http\Message`

### `AbstractMessage`

Protocol version, headers and body shared by every PSR-7 message. Withers clone with the changed property; only the body stream is mutable.

```php
abstract readonly class AbstractMessage implements \Psr\Http\Message\MessageInterface
{
    public function __construct(
        Plumber\Http\ValueObject\Headers $headers,
        ?Psr\Http\Message\StreamInterface $body,
        string $protocolVersion,
    );
    public function getProtocolVersion(): string;
    public function withProtocolVersion(string $version): static;
    public function getHeaders(): array;
    public function hasHeader(string $name): bool;
    public function getHeader(string $name): array;
    public function getHeaderLine(string $name): string;
    public function withHeader(string $name, mixed $value): static;
    public function withAddedHeader(string $name, mixed $value): static;
    public function withoutHeader(string $name): static;
    public function getBody(): Psr\Http\Message\StreamInterface;
    public function withBody(Psr\Http\Message\StreamInterface $body): static;
}
```

### `AbstractRequest`

Method, request target and URI shared by client and server requests, including the PSR-7 Host header rules.

```php
abstract readonly class AbstractRequest extends \Plumber\Http\Message\AbstractMessage implements \Psr\Http\Message\RequestInterface
{
    public function __construct(
        string $method,
        Psr\Http\Message\UriInterface $uri,
        Plumber\Http\ValueObject\Headers $headers,
        ?Psr\Http\Message\StreamInterface $body,
        string $protocolVersion,
    );
    public function getRequestTarget(): string;
    public function withRequestTarget(string $requestTarget): static;
    public function getMethod(): string;
    public function withMethod(string $method): static;
    public function getUri(): Psr\Http\Message\UriInterface;
    public function withUri(Psr\Http\Message\UriInterface $uri, bool $preserveHost = false): static;
}
```

### `Request`

Immutable generic PSR-7 request.

```php
final readonly class Request extends \Plumber\Http\Message\AbstractRequest
{
    public function __construct(
        string $method,
        Psr\Http\Message\UriInterface|string $uri = '',
        array $headers = [],
        ?Psr\Http\Message\StreamInterface $body = null,
        string $protocolVersion = '1.1',
    );
}
```

### `Response`

Immutable PSR-7 response.

```php
final readonly class Response extends \Plumber\Http\Message\AbstractMessage implements \Psr\Http\Message\ResponseInterface
{
    public function __construct(
        Plumber\Http\Enum\Status|int $status = \Plumber\Http\Enum\Status::Ok,
        array $headers = [],
        ?Psr\Http\Message\StreamInterface $body = null,
        string $reasonPhrase = '',
        string $protocolVersion = '1.1',
    );
    public function getStatusCode(): int;
    public function withStatus(int $code, string $reasonPhrase = ''): static;
    public function getReasonPhrase(): string;
}
```

### `ServerRequest`

Immutable PSR-7 server request.

```php
final readonly class ServerRequest extends \Plumber\Http\Message\AbstractRequest implements \Psr\Http\Message\ServerRequestInterface
{
    public function __construct(
        string $method,
        Psr\Http\Message\UriInterface|string $uri = '',
        array $serverParams = [],
        Plumber\Http\ValueObject\Headers|array $headers = [],
        ?Psr\Http\Message\StreamInterface $body = null,
        string $protocolVersion = '1.1',
    );
    public function getServerParams(): array;
    public function getCookieParams(): array;
    public function withCookieParams(array $cookies): static;
    public function getQueryParams(): array;
    public function withQueryParams(array $query): static;
    public function getUploadedFiles(): array;
    public function withUploadedFiles(array $uploadedFiles): static;
    public function getParsedBody(): object|array|null;
    public function withParsedBody(mixed $data): static;
    public function getAttributes(): array;
    public function getAttribute(string $name, mixed $default = null): mixed;
    public function withAttribute(string $name, mixed $value): static;
    public function withoutAttribute(string $name): static;
}
```

### `Stream`

A PSR-7 stream over a PHP stream resource, or over a string.

```php
final class Stream implements \Psr\Http\Message\StreamInterface, \Stringable
{
    public function __construct($resource);
    public static function fromString(string $content = ''): Plumber\Http\Message\Stream;
    public static function fromFile(
        string $filename,
        Plumber\Http\Enum\FileMode $mode = \Plumber\Http\Enum\FileMode::Read,
    ): Plumber\Http\Message\Stream;
    public function __destruct();
    public function __toString(): string;
    public function close(): void;
    public function detach();
    public function getSize(): ?int;
    public function tell(): int;
    public function eof(): bool;
    public function isSeekable(): bool;
    public function seek(int $offset, int $whence = \SEEK_SET): void;
    public function rewind(): void;
    public function isWritable(): bool;
    public function write(string $string): int;
    public function isReadable(): bool;
    public function read(int $length): string;
    public function getContents(): string;
    public function getMetadata(?string $key = null);
}
```

### `UploadedFile`

A file received with the request: either a path (SAPI temp file, `$fromSapi`) or any readable stream.

```php
final class UploadedFile implements \Psr\Http\Message\UploadedFileInterface
{
    public function __construct(
        Psr\Http\Message\StreamInterface|string $source,
        ?int $size = null,
        int $error = UPLOAD_ERR_OK,
        ?string $clientFilename = null,
        ?string $clientMediaType = null,
        bool $fromSapi = false,
    );
    public function getStream(): Psr\Http\Message\StreamInterface;
    public function moveTo(string $targetPath): void;
    public function getSize(): ?int;
    public function getError(): int;
    public function getClientFilename(): ?string;
    public function getClientMediaType(): ?string;
}
```

### `Uri`

Immutable RFC 3986 URI.

```php
final readonly class Uri implements \Psr\Http\Message\UriInterface, \Stringable
{
    public function __construct(string $uri = '');
    public function getScheme(): string;
    public function getAuthority(): string;
    public function getUserInfo(): string;
    public function getHost(): string;
    public function getPort(): ?int;
    public function getPath(): string;
    public function getQuery(): string;
    public function getFragment(): string;
    public function withScheme(string $scheme): static;
    public function withUserInfo(string $user, ?string $password = null): static;
    public function withHost(string $host): static;
    public function withPort(?int $port): static;
    public function withPath(string $path): static;
    public function withQuery(string $query): static;
    public function withFragment(string $fragment): static;
    public function __toString(): string;
}
```

## `Plumber\Http\ValueObject`

### `Headers`

Immutable, case-insensitive header map that remembers the original header name casing.

```php
final readonly class Headers
{
    public static function none(): Plumber\Http\ValueObject\Headers;
    public static function from(array $headers): Plumber\Http\ValueObject\Headers;
    public static function valid(array $headers): Plumber\Http\ValueObject\Headers;
    public static function isToken(string $name): bool;
    public static function isValue(string $value): bool;
    public function with(string $name, mixed $value): Plumber\Http\ValueObject\Headers;
    public function withAdded(string $name, mixed $value): Plumber\Http\ValueObject\Headers;
    public function withFirst(string $name, string $value): Plumber\Http\ValueObject\Headers;
    public function without(string $name): Plumber\Http\ValueObject\Headers;
    public function has(string $name): bool;
    public function get(string $name): array;
    public function line(string $name): string;
    public function all(): array;
}
```

## `Plumber\Log`

### `ErrorLogger`

PSR-3 logger that writes one `[level] message` line per record through error_log() (stderr under the CLI and FrankenPHP). A Throwable in `$context['exception']` is appended with its stack trace and causes. Control characters in the message, context values and exception messages are escaped.

```php
final class ErrorLogger extends \Psr\Log\AbstractLogger
{
    public function log($level, Stringable|string $message, array $context = []): void;
}
```

## `Plumber\Middleware`

### `JsonBodyParser`

Decodes a JSON request body (`application/json` or `+json`) into the parsed body. Opt-in. A body over the size limit is a 413; malformed JSON, too deep JSON, or JSON that isn't an object or array, a 400. Integers beyond PHP_INT_MAX stay strings rather than losing precision as floats.

```php
final readonly class JsonBodyParser implements \Psr\Http\Server\MiddlewareInterface
{
    public function __construct(int $maxBytes = self::DEFAULT_MAX_BYTES, int $maxDepth = 64);
    public function process(
        Psr\Http\Message\ServerRequestInterface $request,
        Psr\Http\Server\RequestHandlerInterface $handler,
    ): Psr\Http\Message\ResponseInterface;
}
```

## `Plumber\Routing`

### `RouteDefinition`

A registered route. Path syntax: `/users/{id}`, `/users/{id:\d+}`, optional `/posts/{slug?}` (with a constraint: `{year?:\d{4}}`), catch-all `/files/{path:.+}`. Matching runs on the percent-encoded path; values are decoded.

```php
final class RouteDefinition
{
    final public private(set) ?string $name;
    final public private(set) array $middleware;
    public protected(set) readonly array $methods;
    public protected(set) readonly string $path;
    public protected(set) readonly Closure|array|string $handler;
    public function __construct(
        array $methods,
        string $path,
        Closure|array|string $handler,
        array $middleware = [],
    );
    public function name(string $name): static;
    public function middleware(Psr\Http\Server\MiddlewareInterface|Closure|string ...$middleware): static;
    public function allows(Plumber\Http\Enum\Method $method): bool;
    public function matches(string $path): ?array;
    public function url(array $params = []): string;
}
```

### `Router`

The first registered route matching the method and path wins; lookups go through a compiled matcher (rebuilt after registering a route). Their cost grows with the number of dynamic routes sharing a literal prefix (all routes under a wildcard first segment share one), not with the total.

```php
final class Router implements \Plumber\Routing\Contract\RouterInterface
{
    final public private(set) array $routes;
    public function map(Plumber\Http\Enum\Method|array $methods, string $path, Closure|array|string $handler): Plumber\Routing\RouteDefinition;
    public function get(string $path, Closure|array|string $handler): Plumber\Routing\RouteDefinition;
    public function post(string $path, Closure|array|string $handler): Plumber\Routing\RouteDefinition;
    public function put(string $path, Closure|array|string $handler): Plumber\Routing\RouteDefinition;
    public function patch(string $path, Closure|array|string $handler): Plumber\Routing\RouteDefinition;
    public function delete(string $path, Closure|array|string $handler): Plumber\Routing\RouteDefinition;
    public function any(string $path, Closure|array|string $handler): Plumber\Routing\RouteDefinition;
    public function group(string $prefix, Closure $routes, array $middleware = []): void;
    public function controllers(string ...$controllers): void;
    public function compile(): void;
    public function match(Plumber\Http\Enum\Method $method, string $path): Plumber\Result\Result;
    public function url(string $name, array $params = []): string;
}
```

## `Plumber\Routing\Attribute`

### `Route`

Maps a controller method to a route; register the class with App::controllers().

```php
final readonly class Route
{
    public protected(set) readonly array $methods;
    public protected(set) readonly string $path;
    public protected(set) readonly ?string $name;
    public protected(set) readonly array $middleware;
    public function __construct(
        Plumber\Http\Enum\Method|array $methods,
        string $path,
        ?string $name = null,
        array $middleware = [],
    );
}
```

## `Plumber\Routing\Contract`

### `RouterInterface`

The seam between request routing and URL generation, and whatever holds the routes.

```php
interface RouterInterface
{
    abstract public function match(Plumber\Http\Enum\Method $method, string $path): Plumber\Result\Result;
    abstract public function url(string $name, array $params = []): string;
}
```

## `Plumber\Routing\Error`

### `MethodNotAllowed`

The path matched, the method didn't.

```php
final readonly class MethodNotAllowed
{
    public protected(set) readonly Plumber\Http\Enum\Method $method;
    public protected(set) readonly string $path;
    public protected(set) readonly array $allowed;
    public function __construct(Plumber\Http\Enum\Method $method, string $path, array $allowed);
}
```

### `RouteNotFound`

```php
final readonly class RouteNotFound
{
    public protected(set) readonly Plumber\Http\Enum\Method $method;
    public protected(set) readonly string $path;
    public function __construct(Plumber\Http\Enum\Method $method, string $path);
}
```

## `Plumber\Routing\ValueObject`

### `RouteMatch`

```php
final readonly class RouteMatch
{
    public protected(set) readonly Plumber\Routing\RouteDefinition $route;
    public protected(set) readonly array $params;
    public function __construct(Plumber\Routing\RouteDefinition $route, array $params);
}
```

## `Plumber\Runtime`

### `LastResort`

The runtimes' outermost guard. The app answers failures itself (ErrorMiddleware); this only catches what escapes it: a pipeline that can't be built (a misconfigured container) or an emitter failure. Wrap each request in it when you write a runtime of your own, so one bad request logs and answers 500 instead of taking the process down.

```php
final class LastResort
{
    public static function serve(Closure $serve, ?Psr\Log\LoggerInterface $logger = null): void;
}
```

### `SapiEmitter`

Sends a response through PHP's header() and output.

```php
final readonly class SapiEmitter implements \Plumber\Runtime\Contract\EmitterInterface
{
    public function __construct(?int $chunkSize = null);
    public function emit(Psr\Http\Message\ResponseInterface $response): void;
}
```

### `SapiRuntime`

Classic one-request-per-process runtime (php-fpm, mod_php, the built-in server, FrankenPHP without a worker), the one App::run() uses by default. A failure outside the app goes to the logger run() is given, App::run() passes the app's, else through error_log().

```php
final readonly class SapiRuntime implements \Plumber\Runtime\Contract\RuntimeInterface
{
    public function __construct(
        Plumber\Http\ServerRequestCreator $requests = new \Plumber\Http\ServerRequestCreator(),
        Plumber\Runtime\Contract\EmitterInterface $emitter = new \Plumber\Runtime\SapiEmitter(),
    );
    public function run(Psr\Http\Server\RequestHandlerInterface $handler, ?Psr\Log\LoggerInterface $logger = null): void;
}
```

## `Plumber\Runtime\Contract`

### `EmitterInterface`

```php
interface EmitterInterface
{
    abstract public function emit(Psr\Http\Message\ResponseInterface $response): void;
}
```

### `RuntimeInterface`

Feeds requests from the host environment to a handler and emits its responses. A failure that escapes the handler goes to `$logger` (App::run() passes the app's), or to error_log() without one; wrap each request in LastResort.

```php
interface RuntimeInterface
{
    abstract public function run(
        Psr\Http\Server\RequestHandlerInterface $handler,
        ?Psr\Log\LoggerInterface $logger = null,
    ): void;
}
```

## `Plumber\ValueObject`

### `RetryPolicy`

How a queue retries a job that throws: at most $maxAttempts runs in all, waiting $backoffMs before the second run, twice as long before the third, and so on, never longer than $maxBackoffMs. The defaults: 3 runs, 1 s then 2 s apart. plumberphp/redis and plumberphp/rabbitmq take one: `new Redis($dsn, new RetryPolicy(maxAttempts: 5))`.

```php
final readonly class RetryPolicy
{
    public protected(set) readonly int $maxAttempts;
    public protected(set) readonly int $backoffMs;
    public protected(set) readonly int $maxBackoffMs;
    public function __construct(int $maxAttempts = 3, int $backoffMs = 1000, int $maxBackoffMs = 3600000);
    public function delayMs(int $attempts): int;
}
```
