<?php

declare(strict_types=1);

namespace App\Realtime\WebSocket;

use Plumber\Http\Enum\Method;

/**
 * A valid client upgrade request (RFC 6455 §4.2.1) for one of the Endpoint paths.
 */
final readonly class Handshake
{
    private function __construct(
        public Endpoint $endpoint,
        public string $key,
    ) {}

    /**
     * @param string $head the request line and headers, without the final blank line
     *
     * @return self|string the handshake, or the status line to refuse the request with
     */
    public static function parse(string $head): self|string
    {
        $lines = explode("\r\n", $head);
        $request = explode(' ', array_shift($lines));
        $headers = [];

        foreach ($lines as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $headers[strtolower(trim($name))] = trim($value);
        }

        $path = parse_url($request[1] ?? '', PHP_URL_PATH);
        $endpoint = is_string($path) ? Endpoint::tryFrom($path) : null;

        if ($endpoint === null) {
            return '404 Not Found';
        }

        $key = $headers['sec-websocket-key'] ?? '';

        if (
            $request[0] !== Method::Get->value
            || strcasecmp($headers['upgrade'] ?? '', 'websocket') !== 0
            || !str_contains(strtolower($headers['connection'] ?? ''), 'upgrade')
            || ($headers['sec-websocket-version'] ?? '') !== '13'
            || strlen((string) base64_decode($key, strict: true)) !== 16
        ) {
            return '400 Bad Request';
        }

        return new self($endpoint, $key);
    }

    public function response(): string
    {
        return (
            "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . 'Sec-WebSocket-Accept: '
            . Frame::accept($this->key)
            . "\r\n\r\n"
        );
    }
}
