<?php

declare(strict_types=1);

namespace App\Extension\Webhooks\Transport;

use App\{
    Extension\Webhooks\Contract\WebhookTransportInterface as WebhookTransport,
    Extension\Webhooks\Error\DeliveryFailed
};
use Plumber\Http\Enum\Method;
use Plumber\Result\Result;

use function Plumber\{Result\err, Result\ok};

/**
 * PHP's HTTP stream wrapper: no dependency, a short timeout, no redirects (a receiver that moves should say so in
 * its settings, not in a 30x a signed message follows blindly).
 */
final readonly class StreamTransport implements WebhookTransport
{
    public function __construct(
        private float $timeout = 2.0,
    ) {}

    #[\Override]
    #[\NoDiscard]
    public function post(string $url, array $headers, string $body): Result
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        $context = stream_context_create(['http' => [
            'method' => Method::Post->value,
            'header' => $lines,
            'content' => $body,
            'timeout' => $this->timeout,
            'follow_location' => 0,
            'ignore_errors' => true, // a 4xx/5xx is an answer to read, not a warning
        ]]);

        // The wrapper reports an unreachable host as a warning: caught here as the reason, not printed.
        $reason = "{$url} is unreachable.";
        set_error_handler(static function (int $_, string $message) use (&$reason): bool {
            $reason = $message;

            return true;
        });
        try {
            $sent = file_get_contents($url, use_include_path: false, context: $context);
        } finally {
            restore_error_handler();
        }
        if ($sent === false) {
            return err(new DeliveryFailed($reason));
        }

        $status = http_get_last_response_headers()[0] ?? '';

        return preg_match('#^HTTP/\S+ 2\d\d#', $status) === 1 ? ok(null) : err(new DeliveryFailed("{$url}: {$status}"));
    }
}
