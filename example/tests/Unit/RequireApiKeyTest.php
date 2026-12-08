<?php

declare(strict_types=1);

use App\Http\Middleware\RequireApiKey;
use Plumber\Http\Exception\HttpException;
use Plumber\Tests\Support\CallbackHandler;
use Plumber\Tests\Support\Requests;

/**
 * @param array<string, string> $headers
 */
function exampleThroughApiKey(string $key, array $headers): int
{
    $handler = new CallbackHandler();
    $response = new RequireApiKey($key)->process(Requests::make('DELETE', '/admin/users/1', $headers), $handler);

    return $response->getStatusCode();
}

describe('RequireApiKey', function (): void {
    it('lets a request with the right key through', function (string $header): void {
        expect(exampleThroughApiKey('s3cret', ['Authorization' => $header]))->toBe(200);
    })->with([
        'Bearer' => 'Bearer s3cret',
        'any case of the scheme' => 'bearer s3cret',
        'extra spaces after the scheme' => 'Bearer   s3cret',
    ]);

    it('answers 401 with a challenge otherwise', function (string $key, array $headers): void {
        try {
            exampleThroughApiKey($key, $headers);
            $thrown = null;
        } catch (HttpException $e) {
            $thrown = $e;
        }

        expect($thrown?->status)->toBe(401);
        expect($thrown?->headers)->toBe(['www-authenticate' => 'Bearer']);
    })->with([
        'no header' => ['s3cret', []],
        'wrong key' => ['s3cret', ['Authorization' => 'Bearer nope']],
        'another scheme' => ['s3cret', ['Authorization' => 'Basic czNjcmV0']],
        'a key with a trailing part' => ['s3cret', ['Authorization' => 'Bearer s3cret extra']],
        'no key configured, none sent' => ['', []],
        'no key configured, an empty one sent' => ['', ['Authorization' => 'Bearer ']],
        'no key configured, any sent' => ['', ['Authorization' => 'Bearer anything']],
    ]);
});
