<?php

declare(strict_types=1);

namespace App\Realtime\WebSocket;

use Plumber\Http\Enum\Method;

/**
 * A valid client upgrade request (RFC 6455 §4.2.1) for one of the Endpoint paths, from a client that sent the token.
 */
final readonly class Handshake
{
    private function __construct(
        public Endpoint $endpoint,
        public string $key,
    ) {}

    /**
     * @param string $head the request line and headers, without the final blank line
     * @param string $token what the request must send as `Authorization: Bearer <token>`; empty refuses every request
     * @param list<string> $allowedOrigins the Origin values a request may carry; one with any other is refused
     *
     * @return self|string the handshake, or the status line (and any header it needs) to refuse the request with
     */
    public static function parse(
        string $head,
        #[\SensitiveParameter]
        string $token,
        array $allowedOrigins = [],
    ): self|string {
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

        // A browser always sends Origin: a page on another site can't open a socket in its visitor's name.
        if (array_key_exists('origin', $headers) && !in_array($headers['origin'], $allowedOrigins, strict: true)) {
            return '403 Forbidden';
        }

        $m = [];
        $presented = preg_match('/^Bearer +(\S+)$/iD', $headers['authorization'] ?? '', $m) === 1 ? $m[1] : null;
        if ($token === '' || $presented === null || !hash_equals($token, $presented)) {
            return "401 Unauthorized\r\nWWW-Authenticate: Bearer";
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
