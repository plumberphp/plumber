<?php

declare(strict_types=1);

namespace Bench;

/**
 * What "tuned" means, once, for report.php (it lands in compare.json and on the docs page): the PHP settings all three
 * share (frankenphp/opcache-tuned.ini, frankenphp/preload.php) and what each framework's own documentation recommends
 * for production (apps/<fw>.php, built with $tuned = true). Every knob leaves the response identical to the scenario's
 * spec: tuned samples are checked against the same one as the default ones.
 */
final class Tuning
{
    /** @return array<string, list<array{knob: string, why: string, source: string}>> */
    public static function all(): array
    {
        $php = static fn(string $anchor): string => 'https://www.php.net/manual/en/' . $anchor;

        return [
            'php' => [
                ['knob' => 'zend.assertions=-1', 'why' => 'assert() is compiled out, as PHP recommends for production.', 'source' => $php('ini.core.php#ini.zend.assertions')],
                ['knob' => 'opcache.jit=tracing, opcache.jit_buffer_size=128M', 'why' => 'The tracing JIT with the largest buffer arm64 allows (a larger one switches the JIT off there).', 'source' => $php('opcache.configuration.php#ini.opcache.jit')],
                ['knob' => 'opcache.memory_consumption=512, opcache.interned_strings_buffer=64, opcache.max_accelerated_files=100000', 'why' => 'Opcache far larger than any of the three apps needs, so nothing is ever evicted.', 'source' => $php('opcache.configuration.php')],
                ['knob' => 'opcache.save_comments=0', 'why' => 'Drops doc comments from the cache; every tuned answer was checked with it (attributes are not comments, PHP-DI is compiled).', 'source' => $php('opcache.configuration.php#ini.opcache.save-comments')],
                ['knob' => 'opcache.enable_file_override=1', 'why' => 'file_exists(), is_file() and is_readable() answer from opcache for cached files.', 'source' => $php('opcache.configuration.php#ini.opcache.enable-file-override')],
                ['knob' => 'realpath_cache_size=16M, realpath_cache_ttl=600', 'why' => 'Resolved paths stay cached for ten minutes; the files never change during a run.', 'source' => $php('ini.core.php#ini.realpath-cache-size')],
                ['knob' => 'opcache.preload (and preload_user=root)', 'why' => 'At server start, the framework\'s own packages and its Bench\\ classes are compiled and linked once, shared by every thread. Chosen per framework by frankenphp/preload.php.', 'source' => $php('opcache.preloading.php')],
            ],
            'plumber' => [
                ['knob' => 'FrankenPhpWorkerRuntime (plumberphp/frankenphp) in the worker', 'why' => 'The documented production runtime of a worker: the app boots once and the runtime owns the request loop, with the last-resort 500 around every request. It calls gc_collect_cycles() after every request (measured at 24-100 ns, negligible), kept as documented. The default worker here loops around SapiRuntime instead. Classic mode keeps SapiRuntime, the documented one there. Its maxRequests stays 0: it restarts the worker to release memory, it buys no speed, and a restart in the middle of a measurement would only add noise.', 'source' => 'https://plumberphp.dev/guide/worker-mode#choosing-a-runtime'],
                ['knob' => 'Container::share(Controller::class), share(Greeter::class)', 'why' => 'The controller and its dependency are built once per worker instead of autowired on every request. Both are stateless, which the guide names as the condition. Only the cases that use the controller have one.', 'source' => 'https://plumberphp.dev/guide/container'],
            ],
            'slim' => [
                ['knob' => 'Nyholm PSR-7 and its server request creator', 'why' => 'A faster PSR-7 implementation than slim/psr7; Slim lists it as an alternative and uses it for its responses and for run().', 'source' => 'https://www.slimframework.com/docs/v4/start/installation.html'],
                ['knob' => 'RouteCollector::setCacheFile()', 'why' => 'FastRoute\'s compiled route data is written to a file by the first request and read by every later one.', 'source' => 'https://www.slimframework.com/docs/v4/objects/routing.html'],
                ['knob' => 'PHP-DI ContainerBuilder::enableCompilation(), writeProxiesToFile(), autowire() definitions', 'why' => 'The container is compiled to PHP, and the autowired classes are declared so they are compiled too (an undeclared one is still resolved by reflection on every request).', 'source' => 'https://php-di.org/doc/performances.html'],
            ],
            'flight' => [
                ['knob' => 'flight.debug=false, flight.allow_method_override=false, flight.log_errors=true, flight.views.restrict_to_path=true', 'why' => 'The "recommended production configuration" of Flight\'s security page: no error details to clients, no forged methods. They cost nothing and speed nothing; they are the production setup.', 'source' => 'https://docs.flightphp.com/en/v3/learn/security'],
                ['knob' => 'flight.case_sensitive=true', 'why' => 'The router skips the case-insensitive matching; the other two frameworks match case-sensitively too.', 'source' => 'https://docs.flightphp.com/en/v3/learn/configuration'],
                ['knob' => 'PHP-DI compiled container', 'why' => 'The same as for Slim: Flight resolves the controller through PHP-DI here.', 'source' => 'https://php-di.org/doc/performances.html'],
            ],
        ];
    }

    /** @return array<string, string> framework => what is left to say when its list is short */
    public static function notes(): array
    {
        return [
            'plumber' => 'Plumber\'s guides list two production settings that change speed, and both are used. Nothing else in them does: routes already compile once per worker, new App() is already non-debug, and the middleware here are closures and an instance. A lazy proxy for the controller\'s dependency was considered and is not applicable: nothing expensive to build, a proxy would only add cost.',
            'flight' => 'Flight documents no speed option beyond these, and no faster message implementation: it brings its own request and response.',
        ];
    }

    /**
     * Every production or performance item the three frameworks' documentation offers that is not a knob above, and
     * the ones that are, with the verdict. The same depth of search for each.
     *
     * @return array<string, list<array{item: string, verdict: string, why: string, source: string}>>
     */
    public static function considered(): array
    {
        $plumber = static fn(string $page): string => 'https://plumberphp.dev/' . $page;
        $slim = static fn(string $page): string => 'https://www.slimframework.com/docs/v4/' . $page;
        $flight = static fn(string $page): string => 'https://docs.flightphp.com/en/v3/learn/' . $page;
        $used = 'used';
        $no = 'not used';

        return [
            'plumber' => [
                ['item' => 'FrankenPhpWorkerRuntime', 'verdict' => $used, 'why' => 'The documented worker runtime. It runs gc_collect_cycles() after every request, measured at 24-100 ns: kept as documented.', 'source' => $plumber('guide/worker-mode#choosing-a-runtime')],
                ['item' => 'share() for the controller and its dependency', 'verdict' => $used, 'why' => 'Built once per worker, not autowired per request.', 'source' => $plumber('guide/container')],
                ['item' => 'maxRequests (a finite number "in production")', 'verdict' => $no, 'why' => 'A safety net against leaks, not a speed option: each restart is a boot, and at these request rates a restart every 10,000 requests would land several times in every measurement. These apps keep no state to leak.', 'source' => $plumber('frankenphp/#maxrequests')],
                ['item' => 'Lazy proxy (newLazyProxy) for a hot-path service', 'verdict' => $no, 'why' => 'Not applicable: it pays off for a service that is expensive to build and used by few requests. Greeter is trivial, a proxy would only add cost.', 'source' => 'https://www.php.net/manual/en/language.oop5.lazy-objects.php'],
                ['item' => 'plumber-codegen routes (compiled attribute routes)', 'verdict' => $no, 'why' => 'Not applicable: it replaces the reflection over #[Route] attributes at boot. These apps register their routes by hand, so nothing is reflected, and it would only shorten the boot.', 'source' => $plumber('guide/routing#attribute-routes')],
                ['item' => 'Compiled route tables, pipeline and set() services built once', 'verdict' => 'in effect', 'why' => 'Automatic, nothing to configure; the same in the default setup.', 'source' => $plumber('guide/worker-mode')],
                ['item' => 'Middleware by class name (LazyMiddleware)', 'verdict' => 'not applicable', 'why' => 'The middleware here are closures and one JsonBodyParser instance: no class name is resolved per request.', 'source' => $plumber('guide/middleware')],
                ['item' => 'new App(debug: false)', 'verdict' => 'in effect', 'why' => 'The default, in both setups.', 'source' => $plumber('guide/error-handling')],
                ['item' => 'A production logger, PHP error handlers', 'verdict' => $no, 'why' => 'About where failures go, not speed; the measured answers raise none, and a Monolog dependency would be new.', 'source' => $plumber('guide/error-handling#the-logger')],
                ['item' => 'opcache without timestamp checks, authoritative classmap (the production image)', 'verdict' => 'in effect', 'why' => 'In both setups, for all three frameworks: opcache.validate_timestamps=0 and a classmap-authoritative autoloader.', 'source' => $plumber('guide/deployment#the-image')],
                ['item' => 'final readonly services', 'verdict' => 'in effect', 'why' => 'The controller here is already final readonly; it is about safety in a worker, not speed.', 'source' => $plumber('frankenphp/')],
            ],
            'slim' => [
                ['item' => 'Nyholm PSR-7', 'verdict' => $used, 'why' => 'Faster messages.', 'source' => $slim('start/installation.html')],
                ['item' => 'Route cache (setCacheFile)', 'verdict' => $used, 'why' => 'Compiled route data read from a file.', 'source' => $slim('objects/routing.html')],
                ['item' => 'Compiled PHP-DI container', 'verdict' => $used, 'why' => 'No reflection per request.', 'source' => 'https://php-di.org/doc/performances.html'],
                ['item' => 'addErrorMiddleware(false, ...), display_errors=0', 'verdict' => 'in effect', 'why' => 'The deployment page\'s production setting: error details are off in both setups. So is error logging (the page shows it on); it only writes when a request fails, and the measured ones do not.', 'source' => $slim('deployment/deployment.html')],
            ],
            'flight' => [
                ['item' => 'The recommended production configuration', 'verdict' => $used, 'why' => 'Debug off, no method override, errors logged, views restricted.', 'source' => $flight('security')],
                ['item' => 'flight.case_sensitive', 'verdict' => $used, 'why' => 'Skips case-insensitive matching.', 'source' => $flight('configuration')],
                ['item' => 'Compiled PHP-DI container', 'verdict' => $used, 'why' => 'No reflection per request.', 'source' => 'https://php-di.org/doc/performances.html'],
                ['item' => 'flight.content_length=false', 'verdict' => $no, 'why' => 'Drops the Content-Length header, so the answer differs from the others\'; the documentation names it only for Tracy.', 'source' => $flight('configuration')],
                ['item' => 'flight.handle_errors=false', 'verdict' => $no, 'why' => 'Hands errors to PHP; the documentation names it only for Tracy, it is no production recommendation.', 'source' => $flight('configuration')],
                ['item' => 'Response caching (cache(), lastModified())', 'verdict' => $no, 'why' => 'It adds client-cache headers: a different response, and this API\'s answers are not meant to be cached.', 'source' => 'https://docs.flightphp.com/en/v3/single-page'],
                ['item' => 'flight.v2.output_buffering', 'verdict' => 'in effect', 'why' => 'Off by default; the legacy mode is the slower one.', 'source' => $flight('configuration')],
            ],
        ];
    }
}
