<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Tests\Support\Fixture\Event;

/** An invokable listener resolved from the container, with a dependency of its own. */
final class SendWelcomeEmail
{
    public static int $instances = 0;

    public function __construct(
        public readonly Mailbox $mailbox,
    ) {
        self::$instances++;
    }

    public function __invoke(UserRegistered $event): void
    {
        $this->mailbox->sent[] = "welcome {$event->email}";
        $event->heardBy[] = self::class;
    }
}
