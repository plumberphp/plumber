<?php

declare(strict_types=1);

namespace App\Realtime\WebSocket;

/** Status codes of a close frame (RFC 6455, section 7.4.1). */
enum CloseCode: int
{
    case Normal = 1_000;
    case ProtocolError = 1_002;
    case UnsupportedData = 1_003;
    case InvalidPayload = 1_007;
    case MessageTooBig = 1_009;
}
