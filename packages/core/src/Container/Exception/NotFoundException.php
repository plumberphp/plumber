<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Container\Exception;

use LogicException;
use Psr\Container\NotFoundExceptionInterface;

/**
 * The id is neither registered nor a class that can be autowired.
 */
final class NotFoundException extends LogicException implements NotFoundExceptionInterface
{
    public static function for(string $id): self
    {
        return new self(sprintf('No service registered for "%s", and it is not an instantiable class.', $id));
    }
}
