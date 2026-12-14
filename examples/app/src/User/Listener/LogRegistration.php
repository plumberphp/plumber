<?php

declare(strict_types=1);

namespace App\User\Listener;

use App\User\Event\UserRegistered;
use Psr\Log\LoggerInterface as Logger;

/**
 * Registered in bootstrap.php by class name: the container builds it, with its logger, only when a user registers.
 */
final readonly class LogRegistration
{
    public function __construct(
        private Logger $logger,
    ) {}

    public function __invoke(UserRegistered $event): void
    {
        $this->logger->info('User {id} registered.', ['id' => $event->user->id]);
    }
}
