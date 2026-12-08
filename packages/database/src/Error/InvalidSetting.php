<?php

declare(strict_types=1);

namespace Plumber\Database\Error;

/**
 * A setting is present but unusable. $reason never quotes the value, which may be a secret, and neither does
 * $message ("The DB_PORT environment variable must be a port number, 1 to 65535."): it is ready for the exception of
 * a boot that can't go on.
 */
final readonly class InvalidSetting
{
    public string $message;

    public function __construct(
        public string $name,
        public string $reason,
    ) {
        $this->message = "The {$name} environment variable {$reason}.";
    }
}
