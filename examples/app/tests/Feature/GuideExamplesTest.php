<?php

declare(strict_types=1);

namespace {
    // The classes docs/guide/examples.md and docs/guide/recipes/ leave to the reader.

    final class User
    {
        public function __construct(
            public int $id,
            public string $email,
        ) {}
    }

    interface MailerInterface
    {
        public function send(string $to, string $body): void;
    }

    final class UserRepository
    {
        /** @param array<array-key, mixed> $input */
        public function add(array $input): User
        {
            return new User(7, is_string($input['email'] ?? null) ? $input['email'] : '');
        }
    }

    final class ArticleRepository
    {
        /** @return array<string, mixed>|null */
        public function find(int $id): ?array
        {
            return $id === 1 ? ['id' => 1, 'title' => 'Hello'] : null;
        }
    }

    final class GuideMailer implements MailerInterface
    {
        /** @var list<string> */
        public array $sent = [];

        public function send(string $to, string $body): void
        {
            $this->sent[] = "{$to}: {$body}";
        }
    }
}

namespace App\Tests\Feature\GuideExamples {
    use GuideMailer;
    use MailerInterface;
    use Plumber\App;
    use Plumber\Container\Container;
    use Plumber\Database\Contract\DatabaseInterface;
    use Plumber\Database\Database;
    use Plumber\Database\Driver\Sqlite;
    use Plumber\Events\Events;
    use Plumber\Http\Factory\HttpFactory;
    use Plumber\Http\Message\Stream;
    use Plumber\Http\Message\UploadedFile;
    use Plumber\Middleware\JsonBodyParser;
    use Plumber\Tests\Support\Requests;
    use Plumber\Tests\Support\TestApp;
    use Psr\Http\Message\ServerRequestInterface;
    use RuntimeException;

    /**
     * Runs the php blocks of docs/guide/examples.md and docs/guide/recipes/*.md, so the page can't drift from the packages. A recipe is a "## "
     * section: its blocks run as bootstrap.php code on $app, after the page's `use` lines. Only /srv/uploads is
     * replaced.
     *
     * @param list<int>|null $blocks the blocks to run, for a recipe whose blocks are alternatives
     */
    function recipe(string $heading, App $app, ?array $blocks = null, string $uploads = '/srv/uploads'): void
    {
        $sections = [];
        $inCode = false;
        $pages = [__DIR__ . '/../../../../docs/guide/examples.md', ...glob(__DIR__ . '/../../../../docs/guide/recipes/*.md') ?: []];
        foreach ($pages as $page) {
            $current = '';
            foreach (explode("\n", (string) file_get_contents($page)) as $line) {
                if (!$inCode && str_starts_with($line, '## ')) {
                    $current = substr($line, 3);
                } elseif (!$inCode && $line === '```php') {
                    $inCode = true;
                    $sections[$current][] = '';
                } elseif ($inCode && $line === '```') {
                    $inCode = false;
                } elseif ($inCode) {
                    $sections[$current][array_key_last($sections[$current])] .= $line . "\n";
                }
            }
        }
        if (!isset($sections[$heading])) {
            throw new RuntimeException("The guide has no recipe \"{$heading}\".");
        }

        $php = array_filter(
            $sections[$heading],
            static fn(int $i): bool => $blocks === null || in_array($i, $blocks, true),
            ARRAY_FILTER_USE_KEY,
        );
        $code = "<?php\n\ndeclare(strict_types=1);\n\n" . $sections[''][0] . implode("\n", $php);
        $script = tempnam(sys_get_temp_dir(), 'guide-recipe-');
        file_put_contents($script, str_replace('/srv/uploads', $uploads, $code));

        try {
            (static function () use ($script, $app): void {
                require $script;
            })();
        } finally {
            unlink($script);
        }
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array{int, string}
     */
    function answer(App $app, string $method, string $uri, array $headers = [], ?string $body = null): array
    {
        $response = $app->handle(Requests::make($method, $uri, $headers, $body));

        return [$response->getStatusCode(), (string) $response->getBody()];
    }

    const JSON = ['Content-Type' => 'application/json'];

    describe('guide examples: send a request without a server', function (): void {
        it('answers a request built by hand', function (): void {
            $app = TestApp::make();
            ob_start();

            try {
                recipe('Send a request without a server', $app);
            } finally {
                $printed = ob_get_clean();
            }

            expect($printed)->toBe('200pong');
        });

        it('sends a string as text, an array as JSON and null as 204', function (): void {
            $app = TestApp::make();
            $app->get('/s', static fn(): string => 'x');
            $app->get('/a', static fn(): array => ['a' => 1]);
            $app->get('/n', static fn(): null => null);

            expect($app->handle(Requests::make('GET', '/s'))->getHeaderLine('Content-Type'))
                ->toBe('text/plain; charset=utf-8')
                ->and(answer($app, 'GET', '/a'))->toBe([200, '{"a":1}'])
                ->and(answer($app, 'GET', '/n'))->toBe([204, '']);
        });
    });

    describe('guide examples: health check', function (): void {
        it('answers 200 while the database answers and 503 when it does not', function (): void {
            foreach ([':memory:' => [200, '{"status":"ok"}'], '/no/such/dir/db' => [503, '{"status":"down","database":"unreachable"}']] as $path => $expected) {
                $app = TestApp::make();
                $app->container->instance(DatabaseInterface::class, new Database(new Sqlite($path)));
                recipe('Health check', $app);

                expect(answer($app, 'GET', '/health'))->toBe($expected);
            }
        });
    });

    describe('guide examples: validating input', function (): void {
        it('answers 202 for valid input, 422 with the errors otherwise', function (): void {
            $invalid = [422, '{"errors":{"email":"A valid email is required.","message":"A message is required."}}'];
            $app = TestApp::make();
            recipe('Validating input', $app, [0]);

            expect(answer($app, 'POST', '/contact', JSON, '{"email":"ada@example.com","message":"Hello"}'))
                ->toBe([202, '{"received":true}'])
                ->and(answer($app, 'POST', '/contact', JSON, '{"email":["x"],"message":"  "}'))->toBe($invalid)
                ->and(answer($app, 'POST', '/contact', ['Content-Type' => 'text/plain'], '{"email":"ada@example.com"}'))
                ->toBe($invalid)
                ->and(answer($app, 'POST', '/contact', JSON, '{nope')[0])->toBe(400)
                ->and(answer($app, 'POST', '/contact', JSON, '{"message":"' . str_repeat('x', 1_048_577) . '"}')[0])
                ->toBe(413);
        });

        it('gives the same answers through a Result', function (): void {
            $invalid = [422, '{"errors":{"email":"A valid email is required.","message":"A message is required."}}'];
            $app = TestApp::make();
            $app->middleware(JsonBodyParser::class);
            recipe('Validating input', $app, [1]);

            expect(answer($app, 'POST', '/contact', JSON, '{"email":"ada@example.com","message":"Hello"}'))
                ->toBe([202, '{"received":true}'])
                ->and(answer($app, 'POST', '/contact', JSON, '{"email":["x"],"message":"  "}'))->toBe($invalid)
                ->and(answer($app, 'POST', '/contact', JSON, '{"email":"ada@example.com","message":3}'))
                ->toBe([422, '{"errors":{"message":"A message is required."}}']);
        });
    });

    describe('guide examples: a duplicate is a 409', function (): void {
        it('answers 201, then 409 for the same email, and 422 for a bad one', function (): void {
            $db = new Database(new Sqlite());
            $db->execute('CREATE TABLE subscribers (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE)')
                ->unwrap();
            $app = TestApp::make();
            $app->container->instance(DatabaseInterface::class, $db);
            $app->middleware(JsonBodyParser::class);
            recipe('A duplicate is a 409', $app);

            expect(answer($app, 'POST', '/subscribers', JSON, '{"email":"ada@example.com"}'))
                ->toBe([201, '{"id":1}'])
                ->and(answer($app, 'POST', '/subscribers', JSON, '{"email":"ada@example.com"}'))
                ->toBe([409, '{"error":"Already subscribed."}'])
                ->and(answer($app, 'POST', '/subscribers', JSON, '{"email":"nope"}')[0])->toBe(422)
                ->and(answer($app, 'POST', '/subscribers', JSON, '{}')[0])->toBe(422);
        });
    });

    describe('guide examples: bearer tokens', function (): void {
        it('refuses a missing, wrong or empty token and lets the right one through', function (): void {
            putenv('API_TOKEN=s3cret');
            $app = TestApp::make();
            recipe('Bearer token on a group of routes', $app);

            $stats = static fn(?string $authorization): array => answer(
                $app,
                'GET',
                '/admin/stats',
                $authorization === null ? [] : ['Authorization' => $authorization],
            );

            expect($stats(null)[0])->toBe(401)
                ->and($stats('Bearer wrong')[0])->toBe(401)
                ->and($stats('Bearer s3cret'))->toBe([200, '{"users":42}'])
                ->and($stats('bearer s3cret')[0])->toBe(200);

            expect($app->handle(Requests::make('GET', '/admin/stats'))->getHeaderLine('WWW-Authenticate'))
                ->toBe('Bearer');

            putenv('API_TOKEN=');
            $unconfigured = TestApp::make();
            $unconfigured->container->set(
                \RequireBearerToken::class,
                static fn(): \RequireBearerToken => new \RequireBearerToken((string) getenv('API_TOKEN')),
            );
            $unconfigured->group('/admin', static function (\Plumber\Routing\Router $routes): void {
                $routes->get('/stats', static fn(): array => ['users' => 42]);
            }, middleware: [\RequireBearerToken::class]);

            expect(answer($unconfigured, 'GET', '/admin/stats', ['Authorization' => 'Bearer '])[0])->toBe(401)
                ->and(answer($unconfigured, 'GET', '/admin/stats')[0])->toBe(401);
        });

        it('names the calling client for one request only', function (): void {
            putenv('BILLING_TOKEN=bbb');
            putenv('REPORTS_TOKEN=rrr');
            $app = TestApp::make();
            recipe('Know who is calling', $app);

            expect(answer($app, 'GET', '/v1/whoami', ['Authorization' => 'Bearer rrr']))
                ->toBe([200, '{"client":"reports"}'])
                ->and(answer($app, 'GET', '/v1/whoami', ['Authorization' => 'Bearer bbb']))
                ->toBe([200, '{"client":"billing"}'])
                ->and(answer($app, 'GET', '/v1/whoami', ['Authorization' => 'Bearer zzz'])[0])->toBe(401)
                ->and(answer($app, 'GET', '/v1/whoami')[0])->toBe(401);
        });
    });

    describe('guide examples: CORS and timing', function (): void {
        it('answers the preflight before routing and marks the allowed origin', function (): void {
            $app = TestApp::make();
            $app->get('/things', static fn(): array => ['a' => 1]);
            recipe('CORS', $app);

            $call = static function (string $method, string $uri, array $headers) use ($app): array {
                $response = $app->handle(Requests::make($method, $uri, $headers));

                return [
                    $response->getStatusCode(),
                    $response->getHeaderLine('Access-Control-Allow-Origin'),
                    $response->getHeaderLine('Vary'),
                ];
            };
            $origin = 'https://app.example.com';

            expect($call('OPTIONS', '/nowhere', ['Origin' => $origin, 'Access-Control-Request-Method' => 'POST']))
                ->toBe([204, $origin, 'Origin'])
                ->and($call('OPTIONS', '/nowhere', ['Origin' => 'https://evil.example', 'Access-Control-Request-Method' => 'POST']))
                ->toBe([204, '', 'Origin'])
                ->and($call('GET', '/things', ['Origin' => $origin]))->toBe([200, $origin, 'Origin'])
                ->and($call('GET', '/things', ['Origin' => 'https://evil.example']))->toBe([200, '', 'Origin'])
                ->and($call('GET', '/missing', ['Origin' => $origin]))->toBe([404, $origin, 'Origin']);
        });

        it('adds Server-Timing to a response, not to an error', function (): void {
            $app = TestApp::make();
            $app->get('/t', static fn(): array => ['a' => 1]);
            recipe('Timing header', $app);

            expect($app->handle(Requests::make('GET', '/t'))->getHeaderLine('Server-Timing'))
                ->toMatch('/^app;dur=\d+\.\d{2}$/')
                ->and($app->handle(Requests::make('GET', '/missing'))->hasHeader('Server-Timing'))->toBeFalse();
        });
    });

    describe('guide examples: conditional GET', function (): void {
        it('answers 304 to a matching ETag, weak, listed or *, and 200 otherwise', function (): void {
            $app = TestApp::make();
            $container = $app->container;
            $container->set(ArticleRepository::class, static fn(): ArticleRepository => new ArticleRepository());
            recipe('Conditional GET with an ETag', $app);

            $first = $app->handle(Requests::make('GET', '/articles/1'));
            $etag = $first->getHeaderLine('ETag');
            $with = static fn(string $header): array => answer($app, 'GET', '/articles/1', ['If-None-Match' => $header]);

            expect([$first->getStatusCode(), $first->getHeaderLine('Cache-Control')])->toBe([200, 'no-cache'])
                ->and($etag)->toMatch('/^"[0-9a-f]{32}"$/')
                ->and($with($etag))->toBe([304, ''])
                ->and($with("W/{$etag}"))->toBe([304, ''])
                ->and($with("\"other\", {$etag}"))->toBe([304, ''])
                ->and($with('*'))->toBe([304, ''])
                ->and($with('"stale"')[0])->toBe(200)
                ->and(answer($app, 'GET', '/articles/2', ['If-None-Match' => '*']))
                ->toBe([404, '{"error":"Not Found"}'])
                ->and(answer($app, 'GET', '/articles/abc')[0])->toBe(404);

            $notModified = $app->handle(Requests::make('GET', '/articles/1', ['If-None-Match' => $etag]));
            expect([$notModified->getHeaderLine('ETag'), $notModified->getHeaderLine('Cache-Control')])
                ->toBe([$etag, 'no-cache']);
        });
    });

    describe('guide examples: image upload', function (): void {
        it('stores an image under a random name and refuses what is not one', function (): void {
            $directory = sys_get_temp_dir() . '/guide-uploads-' . bin2hex(random_bytes(4));
            mkdir($directory);
            $app = TestApp::make();
            recipe('Image upload', $app, uploads: $directory);

            $png = (string) base64_decode(
                'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==',
            );
            $upload = static function (string $content, int $error = UPLOAD_ERR_OK, ?int $size = null) use ($app): array {
                $file = new UploadedFile(
                    Stream::fromString($content),
                    $size ?? strlen($content),
                    $error,
                    'evil.php',
                    'image/png',
                );
                $response = $app->handle(
                    new HttpFactory()->createServerRequest('POST', '/avatars')->withUploadedFiles(['avatar' => $file]),
                );

                return [$response->getStatusCode(), (string) $response->getBody()];
            };

            [$status, $body] = $upload($png);
            $stored = json_decode($body, true, flags: JSON_THROW_ON_ERROR);

            expect($status)->toBe(201)
                ->and($stored['file'])->toMatch('/^[0-9a-f]{32}\.png$/')
                ->and(file_get_contents("{$directory}/{$stored['file']}"))->toBe($png)
                ->and($upload('<?php echo 1;'))->toBe([422, '{"error":"Send a PNG, JPEG or WebP image."}'])
                ->and($upload($png, size: 3 * 1_024 * 1_024)[0])->toBe(413)
                ->and($upload('', UPLOAD_ERR_INI_SIZE))->toBe([400, '{"error":"Send one file as \"avatar\"."}'])
                ->and(answer($app, 'POST', '/avatars')[0])->toBe(400)
                ->and(scandir($directory))->toHaveCount(3); // ".", ".." and the one image

            array_map(unlink(...), glob("{$directory}/*") ?: []);
            rmdir($directory);
        });
    });

    describe('guide examples: side effects as events', function (): void {
        it('runs the listener on dispatch, and a throwing one stops the rest and fails the request', function (): void {
            $mailer = new GuideMailer();
            $app = TestApp::make();
            $app->container->instance(MailerInterface::class, $mailer);
            $app->middleware(JsonBodyParser::class);
            recipe('Side effects as events', $app);

            expect(answer($app, 'POST', '/users', JSON, '{"email":"ada@example.com"}'))->toBe([200, '{"id":7}'])
                ->and($mailer->sent)->toBe(['ada@example.com: Welcome!']);

            $failing = TestApp::make();
            $failing->container->instance(MailerInterface::class, $mailer);
            $failing->middleware(JsonBodyParser::class);
            $failing->extend($events = new Events());
            $events->listen(\UserRegistered::class, static function (): never {
                throw new RuntimeException('smtp down');
            });
            $events->listen(\UserRegistered::class, \SendWelcomeEmail::class);
            $failing->post('/users', static function (
                ServerRequestInterface $request,
                UserRepository $users,
                \Psr\EventDispatcher\EventDispatcherInterface $dispatcher,
            ): array {
                $user = $users->add((array) $request->getParsedBody());
                $dispatcher->dispatch(new \UserRegistered($user));

                return ['id' => $user->id];
            });

            expect(answer($failing, 'POST', '/users', JSON, '{"email":"bob@example.com"}'))
                ->toBe([500, '{"error":"Internal Server Error"}'])
                ->and($mailer->sent)->toBe(['ada@example.com: Welcome!']);
        });
    });
}
