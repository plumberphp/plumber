<?php

declare(strict_types=1);

namespace App\Task\Enum;

enum ChangeKind: string
{
    case Upsert = 'upsert';
    case Delete = 'delete';
}
