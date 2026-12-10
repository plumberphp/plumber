<?php

declare(strict_types=1);

namespace Plumber\Codegen\Tests\Support\Fixture\Http;

enum Marker
{
    case One;

    public function label(): string
    {
        return 'one';
    }
}
