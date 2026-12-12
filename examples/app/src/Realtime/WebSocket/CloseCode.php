<?php

declare(strict_types=1);

namespace App\Realtime\WebSocket;

/** Status codes of a close frame (RFC 6455, section 7.4.1). */
enum CloseCode: int
{
    case Normal = 1000;
    case ProtocolError = 1002;
    case UnsupportedData = 1003;
    case InvalidPayload = 1007;
    case MessageTooBig = 1009;
}
