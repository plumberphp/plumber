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
     * @throws InvalidArgumentException|JsonException for a payload that is not valid in this format
     */
    public function decode(string $payload): mixed
    {
        return $this === self::Json ? json_decode($payload, true, 512, JSON_THROW_ON_ERROR) : Cbor::decode($payload);
    }
}
