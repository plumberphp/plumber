<?php

declare(strict_types=1);

namespace Plumber\Database\Error;

/**
 * A required setting is not set. $message says what to do, for the exception of a boot that can't go on.
 */
final readonly class MissingSetting
{
    public string $message;

    public function __construct(
        public string $name,
    ) {
        $this->message = "Set the {$name} environment variable.";
    }
}
