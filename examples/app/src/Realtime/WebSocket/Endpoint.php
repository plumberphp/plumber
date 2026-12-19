<?php

declare(strict_types=1);

namespace App\Realtime\WebSocket;

use App\Realtime\Cbor;
use InvalidArgumentException;
use JsonException;

/**
 * The two wire formats the server speaks, one per path. Json: text frames, UTF-8 JSON. Cbor: binary frames only,
 * a text frame is refused.
 */
enum Endpoint: string
{
    case Json = '/json';
    case Cbor = '/cbor';

    /** json_decode()'s default depth: its arrays and objects nest one level less deep than this. */
    private const int JSON_DEPTH = 512;

    public function opcode(): Opcode
    {
        return $this === self::Json ? Opcode::Text : Opcode::Binary;
    }

    /**
     * @throws InvalidArgumentException|JsonException for a value this format can't carry (JSON: INF)
     */
    public function encode(mixed $value): string
    {
        return $this === self::Json ? json_encode($value, JSON_THROW_ON_ERROR) : Cbor::encode($value);
    }

    /**
     * Whether $payload is one value in this format. Checked, never decoded: decoded, a list of a list costs a PHP
     * array per byte or two on the wire, and a message of them more memory than the server has. wrap() nests it one
     * level deeper, so it must leave room for that level, or every client gets a message too deep to decode.
     */
    public function accepts(string $payload): bool
    {
        if ($this === self::Json) {
            return json_validate($payload, self::JSON_DEPTH - 1);
        }

        try {
            Cbor::validate($payload, Cbor::MAX_DEPTH - 1);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * `{"from": $from, "data": …}` in this format, with $payload, which accepts() took, as the data just as its sender
     * wrote it.
     */
    public function wrap(int $from, string $payload): string
    {
        return $this === self::Json
            ? "{\"from\":{$from},\"data\":{$payload}}"
            : "\xa2" . Cbor::encode('from') . Cbor::encode($from) . Cbor::encode('data') . $payload;
    }
}
