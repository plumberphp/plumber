<?php

declare(strict_types=1);

namespace Plumber\Redis\Exception;

use InvalidArgumentException;
use Psr\SimpleCache\InvalidArgumentException as SimpleCacheInvalidArgument;

/** A cache key PSR-16 forbids (empty, or containing one of {}()/\@:), a bad TTL, or a value that is not JSON. */
final class InvalidKey extends InvalidArgumentException implements SimpleCacheInvalidArgument {}
