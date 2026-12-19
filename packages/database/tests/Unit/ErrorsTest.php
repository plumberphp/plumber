<?php

declare(strict_types=1);

use Plumber\Database\Error\ConstraintViolation;
use Plumber\Database\Error\RowNotFound;
use Plumber\Database\Exception\InvalidConfiguration;

describe('database errors', function (): void {
    it('carries the details', function (): void {
        $notFound = new RowNotFound('SELECT 1', ['a', 1, null]);
        $violation = new ConstraintViolation('23000', 'dup');

        expect($notFound->sql)->toBe('SELECT 1')
            ->and($notFound->params)->toBe(['a', 1, null])
            ->and($violation->sqlState)->toBe('23000')
            ->and($violation->message)->toBe('dup');
    });

    it('keeps the parameters and the driver\'s message out of JSON', function (): void {
        $notFound = new RowNotFound('SELECT id FROM users WHERE token = ?', ['secret-token']);
        $violation = new ConstraintViolation('23000', "Duplicate entry 'secret@x.io' for key 'users.email'", 1_062);

        expect(json_encode($notFound))->toBe('{"sql":"SELECT id FROM users WHERE token = ?"}')
            ->and(json_encode($violation))->toBe('{"sqlState":"23000","driverCode":1062}');
    });

    it('carries the driver\'s code, which tells MySQL violations apart', function (int $code): void {
        $e = new PDOException('violation', 23_000);
        $e->errorInfo = ['23000', $code, 'violation'];

        expect(ConstraintViolation::from($e)?->driverCode)->toBe($code);
    })->with(['duplicate key' => [1_062], 'missing parent row' => [1_452], 'NOT NULL' => [1_048]]);

    it('has no driver code when the driver gave none', function (): void {
        expect(ConstraintViolation::from(new PDOException('violation', 23_000))?->driverCode)->toBeNull();
    });

    it('says what to do about a setting, and names it', function (): void {
        $missing = InvalidConfiguration::missingVariable('DB_USERNAME');
        $invalid = InvalidConfiguration::invalidVariable('DB_PORT', 'must be a port number, 1 to 65535');
        $argument = InvalidConfiguration::invalidArgument('host', 'must not contain ";" or NUL bytes');

        expect($missing->getMessage())->toBe('Set the DB_USERNAME environment variable.')
            ->and($missing->setting)->toBe('DB_USERNAME')
            ->and($invalid->getMessage())->toBe('The DB_PORT environment variable must be a port number, 1 to 65535.')
            ->and($invalid->setting)->toBe('DB_PORT')
            ->and($argument->getMessage())->toBe('host must not contain ";" or NUL bytes.')
            ->and($argument->setting)->toBe('host')
            ->and($argument)->toBeInstanceOf(InvalidArgumentException::class);
    });

    it('maps only SQLSTATE class 23 to a ConstraintViolation', function (string|int $code, bool $isViolation): void {
        $e = new PDOException('msg');
        new ReflectionProperty(Exception::class, 'code')->setValue($e, $code);

        $violation = ConstraintViolation::from($e);

        expect($violation !== null)->toBe($isViolation);
        if ($isViolation) {
            expect($violation->sqlState)->toBe((string) $code)->and($violation->message)->toBe('msg');
        }
    })->with([
        'unique' => ['23000', true],
        'foreign key (pg)' => ['23503', true],
        'syntax' => ['42000', false],
        'connection' => ['08006', false],
        'data too long (class 22)' => ['22001', false],
        'invalid cursor state (class 24)' => ['24000', false],
        'aborted transaction (class 25)' => ['25P02', false],
        'invalid transaction termination (class 2D)' => ['2D000', false],
        'int zero' => [0, false],
    ]);

    // MySQL 8.0.16+ has no SQLSTATE of its own for a failed CHECK: HY000 with error 3819 (MariaDB and PostgreSQL use
    // class 23).
    it('maps the failed CHECK that MySQL reports as HY000 to SQLSTATE 23000', function (
        string $sqlState,
        ?int $driverCode,
        bool $isViolation,
    ): void {
        $e = new PDOException("SQLSTATE[{$sqlState}]: General error: {$driverCode} Check constraint 'a_chk_1' is violated.");
        $e->errorInfo = [$sqlState, $driverCode, "Check constraint 'a_chk_1' is violated."];
        new ReflectionProperty(Exception::class, 'code')->setValue($e, $sqlState);

        $violation = ConstraintViolation::from($e);

        expect($violation !== null)->toBe($isViolation);
        if ($isViolation) {
            expect($violation->sqlState)->toBe('23000')->and($violation->message)->toBe($e->getMessage());
        }
    })->with([
        'ER_CHECK_CONSTRAINT_VIOLATED' => ['HY000', 3_819, true],
        'lock wait timeout' => ['HY000', 1_205, false],
        'no driver code' => ['HY000', null, false],
        'code 3819 under another SQLSTATE' => ['42000', 3_819, false],
    ]);
});
