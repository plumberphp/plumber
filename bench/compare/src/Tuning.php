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
            'plumber' => [],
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
            'plumber' => 'Plumber documents no production option beyond PHP\'s own (its routes compile once per process and the container needs no cache), so only the shared PHP settings apply.',
            'flight' => 'Flight documents no speed option beyond these, and no faster message implementation: it brings its own request and response.',
        ];
    }
}
