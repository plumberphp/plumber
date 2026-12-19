<?php

declare(strict_types=1);

use Plumber\Mcp\Internal\Credentials;

/**
 * Runs $check with PCRE allowed a single step, so every pattern gives up, then puts the limit back.
 *
 * @template T
 *
 * @param Closure(): T $check
 *
 * @return T
 */
function mcpWithPcreGivingUp(Closure $check): mixed
{
    $limit = (string) ini_get('pcre.backtrack_limit');
    ini_set('pcre.backtrack_limit', '1');

    try {
        return $check();
    } finally {
        ini_set('pcre.backtrack_limit', $limit);
    }
}

describe('Credentials', function (): void {
    it('hides a text it cannot check instead of returning it unmasked', function (): void {
        $text = mcpWithPcreGivingUp(static fn(): string => Credentials::mask('No database at mysql://app:hunter2@db/shop'));

        expect($text)->toBe(Credentials::UNCHECKED);
    });
});
