<?php

declare(strict_types=1);

namespace App\Extension\Webhooks\Transport;

use App\{
    Extension\Webhooks\Contract\WebhookTransportInterface as WebhookTransport,
    Extension\Webhooks\Error\DeliveryFailed
};
use CurlHandle;
use Plumber\Result\Result;
use RuntimeException;

use function Plumber\{Result\err, Result\ok};

/**
 * curl, with one deadline for the whole exchange (DNS, connect, TLS, the request, the answer) rather than one per
 * read, and nothing read past the answer's status line: a receiver that answers one byte at a time, or without end,
 * holds the request that sends the webhook no longer than $timeout. No redirects either: a receiver that moves should
 * say so in its settings, not in a 30x a signed message follows blindly.
 */
final readonly class CurlTransport implements WebhookTransport
{
    /**
     * @param float $timeout seconds for the whole exchange; 0 or less is the shortest curl takes (1 ms), not no limit
     */
    public function __construct(
        private float $timeout = 2.0,
    ) {}

    #[\Override]
    #[\NoDiscard]
    public function post(string $url, array $headers, string $body): Result
    {
        $lines = ['Expect:']; // no 100-continue round trip before a large body
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        $status = '';
        $curl = curl_init() ?: throw new RuntimeException('curl_init() failed.');
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_PROTOCOLS_STR => 'http,https',
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_TIMEOUT_MS => max(1, (int) ceil($this->timeout * 1_000)), // 0 is no limit to curl
            // The first status line that isn't 1xx (100 Continue) is the answer: returning 0 ends the transfer there.
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $_, string $line) use (&$status): int {
                if (preg_match('#^HTTP/\S+ [2-9]\d\d#', $line) !== 1) {
                    return strlen($line);
                }
                $status = rtrim($line);

                return 0;
            },
        ]);
        curl_exec($curl);

        return match (true) {
            $status === '' => err(new DeliveryFailed("{$url}: " . curl_error($curl))),
            preg_match('#^\S+ 2\d\d#', $status) === 1 => ok(null),
            default => err(new DeliveryFailed("{$url}: {$status}")),
        };
    }
}
