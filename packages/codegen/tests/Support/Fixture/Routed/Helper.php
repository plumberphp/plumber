<?php

declare(strict_types=1);

namespace Plumber\Codegen\Tests\Support\Fixture\Routed;

/** Inherits a #[Route] method without declaring one: not a controller of its own. */
final class Helper extends AbstractRouted
{
    public function other(): void {}
}
