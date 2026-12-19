<?php

declare(strict_types=1);

use Plumber\Http\Enum\FileMode;
use Plumber\Http\Enum\PhpStream;
use Plumber\Redis\Cache;
use Plumber\Redis\Exception\InvalidKey;

require_once __DIR__ . '/../Support/redis.php';

beforeEach(function (): void {
    $this->redis = redisTestClient() ?? $this->markTestSkipped(
        'No Redis: docker compose -f compose.services.yaml up -d --wait',
    );
    $this->cache = new Cache($this->redis, 'test:' . bin2hex(random_bytes(4)) . ':');
    $this->other = new Cache($this->redis, 'other:' . bin2hex(random_bytes(4)) . ':');
});

afterEach(function (): void {
    if (!isset($this->cache)) {
        return;
    }

    $this->cache->clear();
    $this->other->clear();
});

it('stores scalars, arrays and null, and tells null from a miss', function (): void {
    $this->cache->set('a', ['x' => [1, 2.5, true, null]]);
    $this->cache->set('n', null);

    expect($this->cache->get('a'))
        ->toBe(['x' => [1, 2.5, true, null]])
        ->and($this->cache->get('n', 'default'))
        ->toBeNull()
        ->and($this->cache->has('n'))
        ->toBeTrue()
        ->and($this->cache->get('missing', 'default'))
        ->toBe('default')
        ->and($this->cache->has('missing'))
        ->toBeFalse();
});

it('expires entries after the TTL, given as seconds or an interval', function (): void {
    $this->cache->set('s', 1, 1);
    $this->cache->set('i', 1, new DateInterval('PT1S'));
    $this->cache->set('forever', 1);

    usleep(1_200_000);

    expect($this->cache->has('s'))
        ->toBeFalse()
        ->and($this->cache->has('i'))
        ->toBeFalse()
        ->and($this->cache->has('forever'))
        ->toBeTrue();
});

it('deletes an entry that is set with a TTL in the past', function (): void {
    $this->cache->set('gone', 1);
    $this->cache->set('gone', 2, -5);

    expect($this->cache->has('gone'))->toBeFalse();
});

it('deletes, and does nothing for an unknown key', function (): void {
    $this->cache->set('k', 1);

    expect($this->cache->delete('k'))
        ->toBeTrue()
        ->and($this->cache->delete('k'))
        ->toBeTrue()
        ->and($this->cache->has('k'))
        ->toBeFalse();
});

it('reads, writes and deletes many at once', function (): void {
    $this->cache->setMultiple(['a' => 1, 'b' => 2], 60);

    expect($this->cache->getMultiple(['a', 'b', 'c'], 'none'))
        ->toBe(['a' => 1, 'b' => 2, 'c' => 'none'])
        ->and($this->cache->getMultiple([]))
        ->toBe([])
        ->and($this->cache->deleteMultiple(['a', 'c']))
        ->toBeTrue()
        ->and($this->cache->deleteMultiple([]))
        ->toBeTrue()
        ->and($this->cache->has('a'))
        ->toBeFalse()
        ->and($this->cache->has('b'))
        ->toBeTrue();
});

it('clears only its own prefix', function (): void {
    $this->cache->setMultiple(['a' => 1, 'b' => 2]);
    $this->other->set('keep', 1);

    $this->cache->clear();

    expect($this->cache->has('a'))->toBeFalse()->and($this->other->has('keep'))->toBeTrue();
});

it('rejects keys PSR-16 forbids', function (string $key): void {
    $this->cache->get($key);
})->with(['', 'a:b', 'a/b', 'a{b', 'a@b'])->throws(InvalidKey::class);

it('rejects a value that is not JSON', function (): void {
    $this->cache->set('r', fopen(PhpStream::Memory->value, FileMode::Read->value));
})->throws(InvalidKey::class);

it('does not treat glob characters in its prefix as wildcards when clearing', function (): void {
    $glob = new Cache($this->redis, 'test:g*:');
    $victim = new Cache($this->redis, 'test:gx:');
    $victim->set('k', 1);
    $glob->set('k', 1);

    $glob->clear();

    expect($victim->get('k'))->toBe(1)->and($glob->has('k'))->toBeFalse();
    $victim->clear();
});

it('treats a value that is not JSON as a miss', function (): void {
    $prefix = 'corrupt:' . bin2hex(random_bytes(4)) . ':';
    $cache = new Cache($this->redis, $prefix);
    $this->redis->set("{$prefix}k", '{not json');

    expect($cache->get('k', 'dflt'))->toBe('dflt')
        ->and($cache->getMultiple(['k'], 'dflt'))->toBe(['k' => 'dflt']);
    $cache->clear();
});
