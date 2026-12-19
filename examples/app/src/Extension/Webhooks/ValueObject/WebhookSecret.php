<?php

declare(strict_types=1);

namespace App\Extension\Webhooks\ValueObject;

use App\Extension\Webhooks\Error\InvalidSignature;
use InvalidArgumentException;
use Plumber\Result\Result;

use function Plumber\{Result\err, Result\ok};

/**
 * A Standard Webhooks secret (https://www.standardwebhooks.com): "whsec_" and base64 key bytes. A message is
 * signed with HMAC-SHA256 over "{webhook-id}.{webhook-timestamp}.{body}", sent as webhook-signature: "v1,{base64}".
 */
final readonly class WebhookSecret
{
    private function __construct(
        #[\SensitiveParameter]
        private string $key,
    ) {}

    /**
     * @throws InvalidArgumentException when the secret is not "whsec_" and base64 of at least 24 bytes
     */
    public static function fromString(#[\SensitiveParameter] string $secret): self
    {
        $key = base64_decode(substr($secret, offset: 6), strict: true);
        if (!str_starts_with($secret, 'whsec_') || $key === false || strlen($key) < 24) {
            throw new InvalidArgumentException('A webhook secret is "whsec_" and base64 of 24 to 64 random bytes.');
        }

        return new self($key);
    }

    // #region signature
    public function sign(string $id, int $timestamp, string $body): string
    {
        return 'v1,' . base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", $this->key, binary: true));
    }

    /**
     * Checks the three webhook-* headers against the body. The timestamp must lie within $tolerance seconds of
     * $now, so a captured message can't be replayed later; the signature header may list several (a rotated
     * secret), separated by spaces.
     *
     * @return Result<null, InvalidSignature>
     */
    #[\NoDiscard]
    public function verify(
        string $id,
        string $timestamp,
        string $signatures,
        string $body,
        int $now,
        int $tolerance = 300,
    ): Result {
        if ($id === '' || preg_match('/^\d{1,12}$/', $timestamp) !== 1) {
            return err(new InvalidSignature('webhook-id and webhook-timestamp are required.'));
        }
        if (abs($now - (int) $timestamp) > $tolerance) {
            return err(new InvalidSignature('webhook-timestamp is too far from now.'));
        }

        $expected = $this->sign($id, (int) $timestamp, $body);
        foreach (explode(' ', $signatures) as $signature) {
            // Constant time: comparing byte by byte would tell an attacker how much of a guess is right.
            if (hash_equals($expected, $signature)) {
                return ok(null);
            }
        }

        return err(new InvalidSignature('No webhook-signature matches.'));
    }

    // #endregion signature
}
