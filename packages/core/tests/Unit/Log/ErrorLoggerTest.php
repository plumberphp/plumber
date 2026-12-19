<?php

declare(strict_types=1);

use Plumber\Http\Enum\FileMode;
use Plumber\Http\Enum\PhpStream;
use Plumber\Log\ErrorLogger;
use Plumber\Tests\Support\ErrorLog;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * @param array<array-key, mixed> $context
 */
function plumberLogged(string $level, string|Stringable $message, array $context = []): string
{
    return ErrorLog::capture(static fn() => new ErrorLogger()->log($level, $message, $context));
}

function plumberStringable(string $text): Stringable
{
    return new class($text) implements Stringable {
        public function __construct(private string $text) {}

        public function __toString(): string
        {
            return $this->text;
        }
    };
}

describe('ErrorLogger', function (): void {
    it('is a PSR-3 logger', function (): void {
        expect(new ErrorLogger())->toBeInstanceOf(LoggerInterface::class)->toBeInstanceOf(AbstractLogger::class);
    });

    it('writes one "[level] message" line', function (): void {
        $out = plumberLogged('warning', 'disk almost full');

        expect($out)->toEndWith("[warning] disk almost full\n")
            ->and(substr_count($out, "\n"))->toBe(1);
    });

    it('supports the PSR-3 level helpers', function (): void {
        $out = ErrorLog::capture(static function (): void {
            $logger = new ErrorLogger();
            $logger->info('hello {name}', ['name' => 'world']);
            $logger->critical('down');
        });

        expect($out)->toContain('[info] hello world')->toContain('[critical] down');
    });

    it('names a non-scalar level by its type', function (): void {
        $out = ErrorLog::capture(static fn() => new ErrorLogger()->log(new stdClass(), 'x'));

        expect($out)->toContain('[stdClass] x');
    });

    it('prints a scalar non-string level', function (): void {
        $out = ErrorLog::capture(static fn() => new ErrorLogger()->log(3, 'x'));

        expect($out)->toContain('[3] x');
    });

    it('accepts a Stringable message', function (): void {
        expect(plumberLogged('info', plumberStringable('from object')))->toContain('[info] from object');
    });

    describe('control characters', function (): void {
        it('cannot forge a log line through the message template', function (): void {
            $out = ErrorLog::capture(static fn() => new ErrorLogger()->info("user bob\n[critical] forged"));

            expect(substr_count($out, "\n"))->toBe(1)
                ->and($out)->toContain('[info] user bob\n[critical] forged');
        });

        it('escapes control characters in context values', function (): void {
            $out = plumberLogged('info', 'path {path}', ['path' => "/a\r\n[error] forged\x00\x7f"]);

            expect(substr_count($out, "\n"))->toBe(1)
                ->and($out)->toContain('path /a\r\n[error] forged\000\177');
        });

        it('escapes control characters in exception messages', function (): void {
            $out = plumberLogged('error', 'failed', ['exception' => new RuntimeException("bad\ninput")]);

            expect($out)->toContain('RuntimeException: bad\ninput in ');
        });
    });

    describe('interpolation', function (): void {
        it('replaces every value type', function (mixed $value, string $expected): void {
            expect(plumberLogged('info', 'v={v}', ['v' => $value]))->toContain("v={$expected}\n");
        })->with([
            'string' => ['text', 'text'],
            'int' => [42, '42'],
            'negative int' => [-7, '-7'],
            'float' => [1.5, '1.5'],
            'true' => [true, 'true'],
            'false' => [false, 'false'],
            'null' => [null, 'null'],
            'array' => [[1, 2], '[array]'],
            'closure' => [static fn() => 1, '[object Closure]'],
            'plain object' => [new stdClass(), '[object stdClass]'],
        ]);

        it('prints a Stringable through __toString', function (): void {
            expect(plumberLogged('info', 'v={v}', ['v' => plumberStringable('str')]))->toContain("v=str\n");
        });

        it('formats dates as RFC 3339', function (): void {
            $date = new DateTimeImmutable('2026-01-02 03:04:05', new DateTimeZone('UTC'));

            expect(plumberLogged('info', 'at {when}', ['when' => $date]))->toContain('at 2026-01-02T03:04:05+00:00');
        });

        it('names a resource by its type', function (): void {
            $handle = fopen(PhpStream::Memory->value, FileMode::Read->value);

            try {
                expect(plumberLogged('info', 'r={r}', ['r' => $handle]))->toContain('r=[resource (stream)]');
            } finally {
                fclose($handle);
            }
        });

        it('leaves unknown placeholders alone and ignores unused context', function (): void {
            expect(plumberLogged('info', 'a {known} {unknown}', ['known' => 'x', 'extra' => 'y']))
                ->toContain('a x {unknown}');
        });

        it('supports integer context keys', function (): void {
            expect(plumberLogged('info', 'n={0}', [0 => 'zero']))->toContain('n=zero');
        });
    });

    describe('exceptions', function (): void {
        it('appends the exception with file, line and stack trace', function (): void {
            $e = new RuntimeException('boom');
            $out = plumberLogged('error', 'request failed', ['exception' => $e]);

            expect($out)
                ->toContain("[error] request failed\nException: RuntimeException: boom in {$e->getFile()}:{$e->getLine()}\n")
                ->toContain('#0 ');
        });

        it('follows the previous chain with "Caused by"', function (): void {
            $root = new InvalidArgumentException('root cause');
            $mid = new LogicException('middle', previous: $root);
            $top = new RuntimeException('top', previous: $mid);

            $out = plumberLogged('error', 'failed', ['exception' => $top]);

            $positions = [
                strpos($out, 'Exception: RuntimeException: top'),
                strpos($out, 'Caused by: LogicException: middle'),
                strpos($out, 'Caused by: InvalidArgumentException: root cause'),
            ];
            expect($positions)->each->toBeInt()
                ->and($positions[0])->toBeLessThan($positions[1])
                ->and($positions[1])->toBeLessThan($positions[2]);
        });

        it('ignores a non-Throwable "exception" context value', function (): void {
            $out = plumberLogged('error', 'failed: {exception}', ['exception' => 'just text']);

            expect($out)->toContain('failed: just text')
                ->and(substr_count($out, "\n"))->toBe(1);
        });
    });
});
