<?php

declare(strict_types=1);

namespace App\Shared\Enum;

use DateTimeImmutable;
use DateTimeInterface as DateTime;
use DateTimeZone;

/**
 * A route parameter type: `/time/{format}` only matches these values (anything else is a 404).
 */
enum TimeFormat: string
{
    case Iso = 'iso';
    case Unix = 'unix';
    case Http = 'http';

    public function format(DateTimeImmutable $time): string|int
    {
        return match ($this) {
            self::Iso => $time->format(DateTime::ATOM),
            self::Unix => $time->getTimestamp(),
            self::Http => $time->setTimezone(new DateTimeZone('UTC'))->format('D, d M Y H:i:s \G\M\T'),
        };
    }
}
