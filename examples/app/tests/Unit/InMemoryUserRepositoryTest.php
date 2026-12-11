<?php

declare(strict_types=1);

use App\User\Dto\NewUser;
use App\User\Error\EmailTaken;
use App\User\Repository\InMemoryUserRepository;

function exampleNewUser(string $name, string $email): NewUser
{
    return NewUser::fromInput(['name' => $name, 'email' => $email])->expect('A valid user.');
}

describe('InMemoryUserRepository', function (): void {
    it('stores users with growing ids', function (): void {
        $repository = new InMemoryUserRepository();
        $now = new DateTimeImmutable('2026-01-01');

        $first = $repository->add(exampleNewUser('Ada', 'ada@example.com'), $now)->expect('Free email.');
        $second = $repository->add(exampleNewUser('Bob', 'bob@example.com'), $now)->expect('Free email.');

        expect([$first->id, $second->id])->toBe([1, 2]);
    });

    // The SQL repository's UNIQUE email column is case-insensitive (utf8mb4_unicode_ci): the same POST /users
    // answers 409 with either storage.
    it('refuses an email that differs only in case, like the database', function (string $again): void {
        $repository = new InMemoryUserRepository();
        $now = new DateTimeImmutable('2026-01-01');
        $repository->add(exampleNewUser('Ada', 'Ada@Example.com'), $now)->expect('Free email.');

        $result = $repository->add(exampleNewUser('Other Ada', $again), $now);

        expect($result->isErr())->toBeTrue();
        expect($result->unwrapErr())->toEqual(new EmailTaken($again));
        expect($repository->page(0, 10))->toHaveCount(1);
    })->with(['Ada@Example.com', 'ada@example.com', 'ADA@EXAMPLE.COM']);
});
