<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Routing\Attribute;

use Attribute;
use NandorDudas\Plumber\Http\Enum\Method;
use Psr\Http\Server\MiddlewareInterface;

/**
 * Maps a controller method to a route; register the class with App::controllers().
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class Route
{
    /** @var non-empty-list<Method> */
    public array $methods;

    /**
     * @param Method|non-empty-list<Method> $methods
     * @param list<class-string<MiddlewareInterface>> $middleware
     */
    public function __construct(
        Method|array $methods,
        public string $path,
        public ?string $name = null,
        public array $middleware = [],
    ) {
        $this->methods = is_array($methods) ? $methods : [$methods];
    }
}
