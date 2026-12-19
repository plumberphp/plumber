<?php

declare(strict_types=1);

use App\Http\Middleware\ResetDatabase;
use Plumber\Database\Database;
use Plumber\Database\Driver\Sqlite;
use Plumber\Http\Factory\HttpFactory;
use Plumber\Tests\Support\{CallbackHandler, Requests};
use Psr\Http\Message\ResponseInterface;

/**
 * ResetDatabase on SQLite: a transaction the handler leaves open is rolled back once the request is done, whether the
 * handler returned or threw. The example tests boot with in-memory storage, which never registers the middleware.
 */
describe('ResetDatabase', function (): void {
    beforeEach(function (): void {
        $this->db = new Database(new Sqlite(':memory:'));
        $this->db->script('CREATE TABLE hits (id INTEGER PRIMARY KEY)');
        $this->hits = fn(): int => count($this->db->fetchAll('SELECT id FROM hits'));
    });

    it('rolls back a transaction the handler left open', function (): void {
        $handler = new CallbackHandler(function (): ResponseInterface {
            $this->db->script('BEGIN; INSERT INTO hits DEFAULT VALUES');

            return new HttpFactory()->createResponse(204);
        });

        $response = new ResetDatabase($this->db)->process(Requests::make('POST', '/hits'), $handler);

        expect($response->getStatusCode())->toBe(204);
        expect(($this->hits)())->toBe(0);
    });

    it('rolls back when the handler throws, and rethrows', function (): void {
        $handler = new CallbackHandler(function (): never {
            $this->db->script('BEGIN; INSERT INTO hits DEFAULT VALUES');

            throw new RuntimeException('boom');
        });

        expect(fn() => new ResetDatabase($this->db)->process(Requests::make('POST', '/hits'), $handler))
            ->toThrow(RuntimeException::class, 'boom');
        expect(($this->hits)())->toBe(0);
    });

    it('keeps what was committed', function (): void {
        $handler = new CallbackHandler(function (): ResponseInterface {
            $this->db->script('INSERT INTO hits DEFAULT VALUES');

            return new HttpFactory()->createResponse(201);
        });

        new ResetDatabase($this->db)->process(Requests::make('POST', '/hits'), $handler);

        expect(($this->hits)())->toBe(1);
    });
});
