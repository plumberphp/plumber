<?php

declare(strict_types=1);

namespace Plumber\Events\Tests\Support\Fixture\Event;

final class UserRegistered extends UserEvent implements AuditableEvent {}
