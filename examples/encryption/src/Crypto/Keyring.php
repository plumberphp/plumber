<?php

declare(strict_types=1);

namespace Marketplace\Crypto;

use InvalidArgumentException;
use Marketplace\Crypto\Exception\DecryptionFailed;
use Marketplace\Crypto\ValueObject\Sealed;
use SensitiveParameterValue;

/**
 * Seals values with XChaCha20-Poly1305 (libsodium): authenticated encryption, so a changed byte, a ciphertext moved
 * to another row or relabelled with another key id fails to open instead of decrypting to garbage. The 24-byte nonce
 * is random per value, which is safe at any volume with this cipher.
 *
 * Keys are versioned. The first key encrypts; the others only decrypt, until the rotation has moved every row off
 * them (MarketplaceOrders::rotate()). Immutable and built once: safe to share across a worker's requests.
 */
final readonly class Keyring
{
    private const int KEY_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES;
    private const int NONCE_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
    private const int TAG_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;

    /** The id of the key that encrypts. */
    public int $currentKeyId;

    /**
     * @param non-empty-array<int, SensitiveParameterValue> $keys key id => 32-byte key, the encrypting one first
     */
    private function __construct(
        private array $keys,
        private SensitiveParameterValue $indexKey,
    ) {
        $this->currentKeyId = (int) array_key_first($keys);
    }

    /**
     * ENCRYPTION_KEYS: comma-separated `id:base64` pairs, newest first, e.g. `2:…,1:…`. BLIND_INDEX_KEY: one base64 key
     * for lookups, never one of the encryption keys. Each key is 32 random bytes:
     * `php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'`.
     *
     * @param array<string, string>|null $env defaults to getenv()
     *
     * @throws InvalidArgumentException when a key is missing, malformed, not 32 bytes, an id repeats or BLIND_INDEX_KEY
     * is one of the encryption keys: the app must not start without its keys.
     */
    public static function fromEnvironment(#[\SensitiveParameter] ?array $env = null): self
    {
        $env ??= getenv();
        $keys = [];
        foreach (explode(',', $env['ENCRYPTION_KEYS'] ?? '') as $pair) {
            [$id, $key] = explode(':', trim($pair), limit: 2) + [1 => ''];
            if (preg_match('/^[1-9]\d{0,8}$/', $id) !== 1) {
                throw new InvalidArgumentException(
                    'ENCRYPTION_KEYS: each entry is `id:base64key`, id a positive integer.',
                );
            }

            if (array_key_exists((int) $id, $keys)) {
                throw new InvalidArgumentException("ENCRYPTION_KEYS: key id {$id} appears twice.");
            }

            $keys[(int) $id] = self::key("ENCRYPTION_KEYS (id {$id})", $key);
        }

        // Compared as bytes: two base64 strings can decode to the same key.
        $indexKey = self::key('BLIND_INDEX_KEY', $env['BLIND_INDEX_KEY'] ?? '');
        foreach ($keys as $id => $key) {
            if (hash_equals((string) $key->getValue(), (string) $indexKey->getValue())) {
                throw new InvalidArgumentException(
                    "BLIND_INDEX_KEY: must be a key of its own, not encryption key {$id}.",
                );
            }
        }

        return new self($keys, $indexKey);
    }

    // #region encrypt
    /**
     * @param string $context what the value belongs to (table, column, row): the ciphertext opens only with the same
     * context, so it can't be copied into another row.
     */
    public function encrypt(#[\SensitiveParameter] string $plaintext, string $context): Sealed
    {
        $nonce = random_bytes(self::NONCE_BYTES);
        $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            $plaintext,
            self::associatedData($context, $this->currentKeyId),
            $nonce,
            (string) $this->keys[$this->currentKeyId]->getValue(),
        );

        return new Sealed($this->currentKeyId, base64_encode($nonce . $ciphertext));
    }

    // #endregion encrypt

    /**
     * @throws DecryptionFailed when the key id isn't in the keyring (retired too early) or the ciphertext, its key id
     * or its context was changed: a defect or tampering, never an expected outcome.
     */
    public function decrypt(Sealed $sealed, string $context): string
    {
        $key = $this->keys[$sealed->keyId] ?? throw DecryptionFailed::unknownKey($sealed->keyId);
        $raw = base64_decode($sealed->ciphertext, strict: true);
        if ($raw === false || strlen($raw) < (self::NONCE_BYTES + self::TAG_BYTES)) {
            throw DecryptionFailed::tampered($sealed->keyId);
        }

        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($raw, self::NONCE_BYTES),
            self::associatedData($context, $sealed->keyId),
            substr($raw, offset: 0, length: self::NONCE_BYTES),
            (string) $key->getValue(),
        );

        return $plaintext === false ? throw DecryptionFailed::tampered($sealed->keyId) : $plaintext;
    }

    // #region blind-index
    /**
     * A keyed hash (HMAC-SHA256, hex) to find rows by an exact value without decrypting them: the same input always
     * gives the same index, and without BLIND_INDEX_KEY nobody can compute one to guess with.
     */
    public function blindIndex(#[\SensitiveParameter] string $value): string
    {
        return hash_hmac('sha256', $value, (string) $this->indexKey->getValue());
    }

    // #endregion blind-index

    private static function associatedData(string $context, int $keyId): string
    {
        return "{$context}|key:{$keyId}";
    }

    private static function key(string $name, #[\SensitiveParameter] string $base64): SensitiveParameterValue
    {
        $key = base64_decode($base64, strict: true);
        if ($key === false || strlen($key) !== self::KEY_BYTES) {
            throw new InvalidArgumentException(
                "{$name}: must be " . self::KEY_BYTES . ' random bytes, base64-encoded.',
            );
        }

        return new SensitiveParameterValue($key);
    }
}
