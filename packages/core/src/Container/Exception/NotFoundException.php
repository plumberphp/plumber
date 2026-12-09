<?php

declare(strict_types=1);

namespace Plumber\Container\Exception;

use LogicException;
use Psr\Container\NotFoundExceptionInterface;

/**
 * The id is neither registered nor a class that can be autowired.
 */
final class NotFoundException extends LogicException implements NotFoundExceptionInterface
{
    public static function for(string $id): self
    {
        return new self(sprintf(
            'No service registered for "%s". If it is an interface, bind it with $container->set(Foo::class, fn() => …);'
            . ' if it is a class, check its spelling and the autoloader.',
            $id,
        ));
    }
}
