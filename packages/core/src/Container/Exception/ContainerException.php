<?php

declare(strict_types=1);

namespace Plumber\Container\Exception;

use LogicException;
use Psr\Container\ContainerExceptionInterface;

/**
 * A wiring defect: an unresolvable constructor parameter, a non-instantiable class or a dependency cycle.
 */
final class ContainerException extends LogicException implements ContainerExceptionInterface {}
