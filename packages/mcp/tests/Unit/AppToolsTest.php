<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use Mcp\Server\Exception\ToolCallException;
use Plumber\App;
use Plumber\Container\Container;
use Plumber\Container\Exception\ContainerException;
use Plumber\Container\Exception\NotFoundException;
use Plumber\Http\Message\Response;
use Plumber\Http\Responder;
use Plumber\Mcp\Internal\AppTools;
use Plumber\Mcp\Internal\Cli;
use Plumber\Mcp\Tests\Fixtures\AddHeader;
use Plumber\Mcp\Tests\Fixtures\Greeter;
use Plumber\Mcp\Tests\Fixtures\NeedsApiKey;
use Plumber\Mcp\Tests\Fixtures\UserController;
use Psr\Http\Message\ServerRequestInterface;

/**
 * @param ?Closure(App): void $configure adds what a test needs to the fixture app
 */
function mcpTools(?Closure $configure = null): AppTools
{
    $loaded = Cli::load(__DIR__ . '/../Fixtures/bootstrap.php') ?? throw new LogicException('The fixture app did not load.');
    if ($configure !== null) {
        $configure($loaded[0]);
    }

    return new AppTools(...$loaded);
}

/**
 * Runs $run with Composer reporting $versions as the only installed packages (the monorepo `replace`s its own, so
 * the real data cannot show an absent one), then puts Composer's state back exactly as it was.
 *
 * @param array<string, array<string, mixed>> $versions
 */
function mcpWithInstalled(array $versions, Closure $run): void
{
    $properties = [
        new ReflectionProperty(ClassLoader::class, 'registeredLoaders'),
        new ReflectionProperty(InstalledVersions::class, 'installed'),
        new ReflectionProperty(InstalledVersions::class, 'installedByVendor'),
        new ReflectionProperty(InstalledVersions::class, 'installedIsLocalDir'),
    ];
    $saved = array_map(static fn(ReflectionProperty $property): mixed => $property->getValue(), $properties);

    try {
        $properties[0]->setValue(null, []);
        InstalledVersions::reload(['root' => [], 'versions' => $versions]);
        $run();
    } finally {
        foreach ($properties as $i => $property) {
            $property->setValue(null, $saved[$i]);
        }
    }
}

describe('app_info', function (): void {
    it('reports the runtime, the app and the installed plumber packages', function (): void {
        $info = mcpTools()->appInfo();

        expect($info['php'])->toBe(PHP_VERSION)
            ->and($info['bootstrap'])->toEndWith('Fixtures/bootstrap.php')
            ->and($info['debug'])->toBeTrue()
            ->and($info['routes'])->toBe(4)
            ->and($info['packages'])->toHaveKeys(['plumberphp/core', 'plumberphp/result-php'])
            // The monorepo's own packages are `replace`d, so Composer has no version for them ('unknown'); result-php is a
            // tagged dependency, so a real version here shows the lookup works.
            ->and($info['packages']['plumberphp/result-php'])->toBe(InstalledVersions::getPrettyVersion('plumberphp/result-php'))
            ->not->toBe('unknown');
    });

    it('reports only the packages that are installed, and "unknown" for one Composer has no version for', function (): void {
        mcpWithInstalled(
            [
                'plumberphp/core' => ['pretty_version' => 'v1.2.3', 'dev_requirement' => false],
                'plumberphp/mcp' => ['dev_requirement' => false, 'replaced' => ['self.version']],
            ],
            static function (): void {
                expect(mcpTools()->appInfo()['packages'])->toBe(['plumberphp/core' => 'v1.2.3', 'plumberphp/mcp' => 'unknown']);
            },
        );

        expect(InstalledVersions::isInstalled('plumberphp/database'))->toBeTrue()
            ->and(InstalledVersions::getPrettyVersion('plumberphp/result-php'))->not->toBeNull();
    });

    it('reports an app without debug as such', function (): void {
        expect(new AppTools(new App(new Container()), 'bootstrap.php')->appInfo()['debug'])->toBeFalse();
    });
});

describe('list_routes', function (): void {
    it('lists every route in registration order with its handler and middleware', function (): void {
        $routes = mcpTools()->listRoutes();

        expect(array_column($routes, 'path'))->toBe(['/up', '/users/{id:\d+}', '/users', '/admin/users/{id:\d+}'])
            ->and($routes[0]['handler'])->toStartWith('Closure at ')->toContain('bootstrap.php:')
            ->and($routes[1])->toBe([
                'methods' => ['GET'],
                'path' => '/users/{id:\d+}',
                'name' => 'users.show',
                'handler' => UserController::class . '::show',
                'middleware' => [],
            ])
            ->and($routes[2])->toBe([
                'methods' => ['POST'],
                'path' => '/users',
                'name' => null,
                'handler' => UserController::class . '::store',
                'middleware' => [],
            ])
            ->and($routes[3]['middleware'])->toBe([AddHeader::class]);
    });

    it('filters by method, case-insensitively, and by text in the path', function (): void {
        expect(array_column(mcpTools()->listRoutes(method: 'post'), 'path'))->toBe(['/users'])
            ->and(array_column(mcpTools()->listRoutes(path: '/admin'), 'name'))->toBe(['admin.users.destroy'])
            ->and(mcpTools()->listRoutes(method: 'GET', path: '/nothing'))->toBe([]);
    });

    it('lists a GET route under HEAD too, as the router answers it', function (): void {
        expect(array_column(mcpTools()->listRoutes(method: 'GET'), 'path'))->toBe(['/up', '/users/{id:\d+}'])
            ->and(array_column(mcpTools()->listRoutes(method: 'HEAD'), 'path'))->toBe(['/up', '/users/{id:\d+}']);
    });

    it('rejects an unknown method with the valid ones', function (): void {
        expect(static fn() => mcpTools()->listRoutes(method: 'FETCH'))
            ->toThrow(ToolCallException::class, 'Unknown method "FETCH"; use one of GET, HEAD, POST');
    });
});

describe('match_route', function (): void {
    it('gives the route and its parameters', function (): void {
        $match = mcpTools()->matchRoute('get', '/users/42');

        expect($match['status'])->toBe(200)
            ->and($match['route']['name'] ?? null)->toBe('users.show')
            ->and($match['params'] ?? null)->toBe(['id' => '42']);
    });

    it('gives 405 with the allowed methods, and 404 for an unknown path', function (): void {
        expect(mcpTools()->matchRoute('PUT', '/users'))->toBe(['status' => 405, 'allowed' => ['POST']])
            ->and(mcpTools()->matchRoute('GET', '/users/abc'))->toBe(['status' => 404]);
    });

    it('treats an empty path as the app does, as /', function (): void {
        $tools = mcpTools(static function (App $app): void {
            $app->get('/', static fn(): array => ['home' => true]);
        });

        expect($tools->matchRoute('GET', '')['status'])->toBe(200)->and($tools->matchRoute('GET', '/')['status'])->toBe(200);
    });

    it('rejects a path with a query string, a fragment or no leading slash instead of answering a false 404', function (string $path): void {
        expect(static fn() => mcpTools()->matchRoute('GET', $path))
            ->toThrow(ToolCallException::class, 'match_route takes the path only, starting with "/"');
    })->with(['a query string' => '/users/42?x=1', 'a fragment' => '/users/42#top', 'no leading slash' => 'users/42']);
});

describe('route_url', function (): void {
    it('builds a named route with extra values as the query string', function (): void {
        expect(mcpTools()->routeUrl('users.show', ['id' => 7, 'tab' => 'posts']))->toBe('/users/7?tab=posts');
    });

    it('reports an unknown name to the agent', function (): void {
        expect(static fn() => mcpTools()->routeUrl('users.missing'))
            ->toThrow(ToolCallException::class, 'No route is named users.missing.');
    });
});

describe('resolve_service', function (): void {
    it('gives the type a binding resolves to', function (): void {
        expect(mcpTools()->resolveService(Greeter::class))->toBe([
            'id' => Greeter::class,
            'has' => true,
            'type' => 'Plumber\Mcp\Tests\Fixtures\PoliteGreeter',
        ]);
    });

    it('explains why a class cannot be autowired', function (): void {
        $result = mcpTools()->resolveService(NeedsApiKey::class);

        expect($result['has'])->toBeTrue()
            ->and($result['error'] ?? null)->toBe(ContainerException::class)
            ->and($result['message'] ?? '')->toContain('parameter $apiKey (string) is not a class and has no default value');
    });

    it('reports an unknown id', function (): void {
        $result = mcpTools()->resolveService('Missing\Thing');

        expect($result['has'])->toBeFalse()->and($result['error'] ?? null)->toBe(NotFoundException::class);
    });

    it('drops what a factory prints, whether it returns or throws, so STDOUT stays JSON-RPC', function (): void {
        $tools = mcpTools(static function (App $app): void {
            $app->container->set('noisy', static function (): string {
                echo 'FACTORY NOISE';

                return 'built';
            });
            $app->container->set('noisy.broken', static function (): never {
                echo 'FACTORY NOISE BEFORE THROW';

                throw new RuntimeException('no');
            });
        });
        $level = ob_get_level();

        ob_start();
        $built = $tools->resolveService('noisy');
        $broken = $tools->resolveService('noisy.broken');
        $leaked = ob_get_clean();

        expect($leaked)->toBe('')
            ->and($built['type'] ?? null)->toBe('string')
            ->and($broken['error'] ?? null)->toBe(RuntimeException::class)
            ->and(ob_get_level())->toBe($level);
    });
});

describe('send_request', function (): void {
    it('runs a request through routing, the controller and the container', function (): void {
        expect(mcpTools()->sendRequest('GET', '/users/7'))->toMatchArray([
            'status' => 200,
            'body' => '{"id":7,"greeting":"Hello, user 7."}',
            'encoding' => 'utf-8',
            'truncated' => false,
        ]);
    });

    it('sends headers and a body through the global middleware', function (): void {
        $response = mcpTools()->sendRequest('POST', '/users', ['content-type' => 'application/json'], '{"name":"Ada"}');

        expect($response['status'])->toBe(200)
            ->and($response['headers']['Content-Type'] ?? null)->toBe(['application/json'])
            ->and($response['body'])->toBe('{"name":"Ada"}');
    });

    it('applies group middleware and answers errors as the app does', function (): void {
        expect(mcpTools()->sendRequest('DELETE', '/admin/users/3')['headers']['x-admin'] ?? null)->toBe(['yes'])
            ->and(mcpTools()->sendRequest('GET', '/nowhere')['status'])->toBe(404)
            ->and(mcpTools()->sendRequest('PUT', '/users')['headers']['Allow'] ?? null)->toBe(['POST'])
            ->and(mcpTools()->sendRequest('FETCH', '/up')['status'])->toBe(501);
    });

    describe('the request the handler sees', function (): void {
        $echo = static fn(): AppTools => mcpTools(static function (App $app): void {
            $app->any('/echo', static fn(ServerRequestInterface $request): array => [
                'query' => $request->getQueryParams(),
                'cookies' => $request->getCookieParams(),
                'form' => $request->getParsedBody(),
            ]);
        });

        /** @return array{query: array<string, mixed>, cookies: array<string, string>, form: mixed} */
        $seen = static function (array $response): array {
            /** @var array{query: array<string, mixed>, cookies: array<string, string>, form: mixed} */
            return json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
        };

        it('carries the query string as query parameters, as PHP parses it', function () use ($echo, $seen): void {
            $response = $echo()->sendRequest('GET', '/echo?after=50&tag[]=a&tag[]=b&a.b=c');

            expect($seen($response)['query'])->toBe(['after' => '50', 'tag' => ['a', 'b'], 'a_b' => 'c']);
        });

        it('carries the Cookie header as cookies', function () use ($echo, $seen): void {
            $response = $echo()->sendRequest('GET', '/echo', ['Cookie' => 'a=b; c=d%20e; a=ignored; =x; flag; sid=abc==; t=a=b']);

            expect($seen($response)['cookies'])->toBe([
                'a' => 'b',
                'c' => 'd e',
                'flag' => '',
                'sid' => 'abc==',
                't' => 'a=b',
            ]);
        });

        it('parses an urlencoded POST body, and only a POST', function () use ($echo, $seen): void {
            $form = ['content-type' => 'application/x-www-form-urlencoded; charset=UTF-8'];

            expect($seen($echo()->sendRequest('POST', '/echo', $form, 'a=1&b[]=2'))['form'])->toBe(['a' => '1', 'b' => ['2']])
                ->and($seen($echo()->sendRequest('GET', '/echo', $form, 'a=1'))['form'])->toBeNull()
                ->and($seen($echo()->sendRequest('POST', '/echo', [], 'a=1'))['form'])->toBeNull();
        });

        it('takes the media type case-insensitively, and only that type', function () use ($echo, $seen): void {
            $form = static fn(string $type): array => ['content-type' => $type];

            expect($seen($echo()->sendRequest('POST', '/echo', $form('Application/X-WWW-Form-Urlencoded'), 'a=1'))['form'])->toBe(['a' => '1'])
                ->and($seen($echo()->sendRequest('POST', '/echo', $form('application/x-www-form-urlencodedx'), 'a=1'))['form'])->toBeNull();
        });

        it('takes the method in any case, so "post" is a POST', function () use ($echo, $seen): void {
            $form = ['content-type' => 'application/x-www-form-urlencoded'];

            expect($echo()->sendRequest('post', '/echo', $form, 'a=1')['status'])->toBe(200)
                ->and($seen($echo()->sendRequest('post', '/echo', $form, 'a=1'))['form'])->toBe(['a' => '1'])
                ->and(mcpTools()->sendRequest('post', '/users', ['content-type' => 'application/json'], '{"name":"Ada"}')['status'])->toBe(200);
        });
    });

    it('reports a request it cannot build as the agent\'s mistake, with the reason', function (): void {
        $tools = mcpTools();

        expect(static fn() => $tools->sendRequest('GE T', '/up'))->toThrow(ToolCallException::class, 'Invalid HTTP method')
            ->and(static fn() => $tools->sendRequest('GET', 'http://[bad'))->toThrow(ToolCallException::class, 'Unable to parse URI')
            ->and(static fn() => $tools->sendRequest('GET', '/up', ['bad name' => 'x']))->toThrow(ToolCallException::class, 'Invalid header name');
    });

    it('rejects a path without the leading slash instead of answering a false 404', function (string $uri): void {
        expect(static fn() => mcpTools()->sendRequest('GET', $uri))
            ->toThrow(ToolCallException::class, 'send_request takes the path with an optional query string, starting with "/"');
    })->with(['a bare path' => 'up', 'a nested path' => 'users/7', 'a relative path' => './up', 'an asterisk' => '*']);

    it('answers the empty path and a query string alone as the app does, at "/"', function (string $uri): void {
        $tools = mcpTools(static function (App $app): void {
            $app->get('/', static fn(): array => ['home' => true]);
        });

        expect($tools->sendRequest('GET', $uri)['status'])->toBe(200);
    })->with(['empty' => '', 'a query string only' => '?x=1']);

    // The app would see the host: a handler building links or redirects from the request would follow it.
    it('refuses a URL with a host, which the request would carry into the app', function (string $uri): void {
        expect(static fn() => mcpTools()->sendRequest('GET', $uri))
            ->toThrow(ToolCallException::class, 'send_request takes a path, not a URL');
    })->with([
        'absolute' => 'http://evil/x',
        'host only' => 'http://localhost',
        'protocol-relative' => '//evil/x',
    ]);

    it('refuses a header value that is not a string, which a client ignoring the schema may send', function (mixed $value): void {
        expect(static fn() => mcpTools()->sendRequest('GET', '/up', ['x-test' => $value]))
            ->toThrow(ToolCallException::class, 'Header "x-test" must be a string');
    })->with(['an int' => 1, 'a list' => [['a', 'b']], 'null' => null]);

    it('treats a numeric header name, which JSON turns into an int key, as the name it is', function (): void {
        $tools = mcpTools(static function (App $app): void {
            $app->get('/names', static fn(ServerRequestInterface $request): array => ['zero' => $request->getHeaderLine('0')]);
        });

        expect($tools->sendRequest('GET', '/names', [0 => 'x'])['body'])->toBe('{"zero":"x"}');
    });

    it('says why the app cannot answer when the pipeline itself cannot be built', function (): void {
        $tools = mcpTools(static function (App $app): void {
            $app->container->set(Responder::class, static fn(): never => throw new RuntimeException('boom responder'));
        });

        expect(static fn() => $tools->sendRequest('GET', '/up'))
            ->toThrow(ToolCallException::class, RuntimeException::class . ': boom responder');
    });

    it('reports repeated response headers one by one, so two cookies stay two', function (): void {
        $tools = mcpTools(static function (App $app): void {
            $app->get('/login', static fn(): Response => new Response(headers: [
                'Set-Cookie' => ['a=1; Path=/', 'b=2; Expires=Wed, 21 Oct 2026 07:28:00 GMT'],
                'Vary' => ['Accept', 'Origin'],
            ]));
        });

        $headers = $tools->sendRequest('GET', '/login')['headers'];

        expect($headers['Set-Cookie'] ?? null)->toBe(['a=1; Path=/', 'b=2; Expires=Wed, 21 Oct 2026 07:28:00 GMT'])
            ->and($headers['Vary'] ?? null)->toBe(['Accept', 'Origin']);
    });

    it('escapes a response header value that is not UTF-8, so the response still reaches the agent', function (): void {
        $tools = mcpTools(static function (App $app): void {
            $app->get('/latin1', static fn(): Response => new Response(headers: [
                'Content-Disposition' => "attachment; filename=\"caf\xe9.txt\"",
                'X-Plain' => 'caf\u{e9}',
            ]));
        });

        $response = $tools->sendRequest('GET', '/latin1');

        expect($response['headers']['Content-Disposition'] ?? null)->toBe(['attachment; filename="caf\351.txt"'])
            ->and($response['headers']['X-Plain'] ?? null)->toBe(['caf\u{e9}'])
            ->and(json_encode($response, JSON_THROW_ON_ERROR))->toBeString();
    });

    describe('the body', function (): void {
        $body = static fn(string $content): array => mcpTools(static function (App $app) use ($content): void {
            $app->get('/body', static fn(): string => $content);
        })->sendRequest('GET', '/body');

        it('is returned whole up to the limit', function () use ($body): void {
            $response = $body(str_repeat('x', AppTools::MAX_BODY));

            expect(strlen($response['body']))->toBe(AppTools::MAX_BODY)->and($response['truncated'])->toBeFalse();
        });

        it('is cut at the limit, and the response says so', function () use ($body): void {
            $response = $body(str_repeat('x', AppTools::MAX_BODY + 1));

            expect(strlen($response['body']))->toBe(AppTools::MAX_BODY)
                ->and($response['encoding'])->toBe('utf-8')
                ->and($response['truncated'])->toBeTrue();
        });

        it('is cut between characters, never inside one', function (string $character) use ($body): void {
            foreach (range(1, strlen($character) - 1) as $included) { // bytes of the character before the limit
                $filler = str_repeat('a', AppTools::MAX_BODY - $included);
                $response = $body($filler . $character);

                expect($response['body'])->toBe($filler)
                    ->and($response['encoding'])->toBe('utf-8')
                    ->and($response['truncated'])->toBeTrue()
                    ->and(json_encode($response, JSON_THROW_ON_ERROR))->toBeString();
            }
        })->with(['2 bytes' => ['é'], '3 bytes' => ['€'], '4 bytes' => ['😀']]);

        it('is base64 when it is not text, so the response still reaches the agent', function () use ($body): void {
            $png = "\x89PNG\r\n\x1a\n\xff\xfe\x00";
            $response = $body($png);

            expect($response['encoding'])->toBe('base64')
                ->and(base64_decode($response['body'], strict: true))->toBe($png)
                ->and($response['truncated'])->toBeFalse()
                ->and(json_encode($response, JSON_THROW_ON_ERROR))->toBeString();
        });

        // \x80 is a continuation byte: cutting the text back to a character start must not shorten the base64 too.
        it('is the first limit bytes, base64, when a long body is not text', function (string $byte) use ($body): void {
            $response = $body(str_repeat($byte, AppTools::MAX_BODY + 1));

            expect(base64_decode($response['body'], strict: true))->toBe(str_repeat($byte, AppTools::MAX_BODY))
                ->and($response['encoding'])->toBe('base64')
                ->and($response['truncated'])->toBeTrue();
        })->with(['an invalid byte' => ["\xff"], 'continuation bytes' => ["\x80"]]);
    });

    it('drops what a handler prints, so STDOUT stays JSON-RPC', function (): void {
        $tools = mcpTools(static function (App $app): void {
            $app->get('/noisy', static function (): array {
                echo 'ROUTE NOISE';

                return ['ok' => true];
            });
        });
        $level = ob_get_level();

        ob_start();
        $response = $tools->sendRequest('GET', '/noisy');
        $leaked = ob_get_clean();

        expect($leaked)->toBe('')
            ->and($response['body'])->toBe('{"ok":true}')
            ->and(ob_get_level())->toBe($level);
    });

    it('closes the buffers a handler leaves open, so they do not pile up in the long-lived server', function (): void {
        $tools = mcpTools(static function (App $app): void {
            $app->get('/leaky', static function (): array {
                ob_start();
                echo 'never flushed';

                return ['ok' => true];
            });
        });
        $level = ob_get_level();

        $tools->sendRequest('GET', '/leaky');
        $tools->sendRequest('GET', '/leaky');

        expect(ob_get_level())->toBe($level);
    });

    it('survives a handler that closes the tool\'s own buffer', function (): void {
        $tools = mcpTools(static function (App $app): void {
            $app->get('/over-closes', static function (): array {
                ob_end_clean();

                return ['ok' => true];
            });
        });
        $level = ob_get_level();

        expect($tools->sendRequest('GET', '/over-closes')['status'])->toBe(200)->and(ob_get_level())->toBe($level);
    });
});
