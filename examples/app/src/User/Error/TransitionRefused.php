<?php

declare(strict_types=1);

namespace App\User\Error;

use App\User\Enum\UserAction;
use App\User\Enum\UserStatus;
use Dudas\StateMachine\Blocker;

/**
 * The lifecycle doesn't allow the action: never from this status (no blockers), or not with this payload (the
 * guards' reasons, as blockers).
 */
final readonly class TransitionRefused
{
    /**
     * @param list<Blocker> $blockers
     */
    public function __construct(
        public UserAction $action,
        public UserStatus $from,
        public array $blockers = [],
    ) {}
}
