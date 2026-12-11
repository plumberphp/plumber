<?php

declare(strict_types=1);

namespace App\Realtime\WebSocket;

use UnexpectedValueException;

/**
 * One WebSocket frame (RFC 6455 §5). decode() is the server side (client frames are masked), encode() builds
 * the server's unmasked frames, or a client's with $mask.
 */
final readonly class Frame
{
    public const string GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    public function __construct(
        public Opcode $opcode,
        public string $payload,
        public bool $final = true,
    ) {}

    public static function accept(string $key): string
    {
        return base64_encode(sha1($key . self::GUID, binary: true));
    }

    public static function encode(Opcode $opcode, string $payload, bool $mask = false): string
    {
        $length = strlen($payload);
        $out = chr(0x80 | $opcode->value);
        $flag = $mask ? 0x80 : 0;

        $out .= match (true) {
            $length < 126 => chr($flag | $length),
            $length < 0x10000 => chr($flag | 126) . pack('n', $length),
            default => chr($flag | 127) . pack('J', $length),
        };

        if (!$mask) {
            return $out . $payload;
        }

        $key = random_bytes(4);

        return $out . $key . ($payload ^ str_repeat($key, max(1, intdiv($length, 4) + 1)));
    }

    /**
     * Takes one frame off the front of $buffer, or returns null when the buffer holds only part of one.
     *
     * @throws UnexpectedValueException for a frame a server must refuse (the connection is then closed)
     */
    public static function decode(string &$buffer, int $maxPayload): ?self
    {
        if (strlen($buffer) < 2) {
            return null;
        }

        $first = ord($buffer[0]);
        $second = ord($buffer[1]);

        if (($first & 0x70) !== 0) {
            throw new UnexpectedValueException('Reserved bits set.');
        }

        $opcode = Opcode::tryFrom($first & 0x0F) ?? throw new UnexpectedValueException('Unknown opcode.');
        $final = ($first & 0x80) !== 0;

        if (($second & 0x80) === 0) {
            throw new UnexpectedValueException('Client frames must be masked.');
        }

        $length = $second & 0x7F;
        $offset = 2;

        if ($length === 126 || $length === 127) {
            $size = $length === 126 ? 2 : 8;

            if (strlen($buffer) < ($offset + $size)) {
                return null;
            }

            $length = unpack($size === 2 ? 'n' : 'J', substr($buffer, $offset, $size))[1];
            $offset += $size;
        }

        if ($length < 0 || $length > $maxPayload) {
            throw new UnexpectedValueException('Frame too large.');
        }

        if ($opcode->isControl() && (!$final || $length > 125)) {
            throw new UnexpectedValueException('Invalid control frame.');
        }

        if (strlen($buffer) < ($offset + 4 + $length)) {
            return null;
        }

        $key = substr($buffer, $offset, 4);
        $payload = substr($buffer, $offset + 4, $length);
        $buffer = substr($buffer, $offset + 4 + $length);

        return new self($opcode, $payload ^ str_repeat($key, max(1, intdiv($length, 4) + 1)), $final);
    }
}
