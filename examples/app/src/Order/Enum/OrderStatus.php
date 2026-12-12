<?php

declare(strict_types=1);

namespace App\Order\Enum;

enum OrderStatus: string
{
    case Received = 'received';
    case Accepted = 'accepted';
}
