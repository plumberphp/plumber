<?php

declare(strict_types=1);

namespace Plumber\FrankenPhp\Tests\Support;

use Plumber\Runtime\Contract\EmitterInterface;
use Override;
use Psr\Http\Message\ResponseInterface;

final class FakeEmitter implements EmitterInterface
{
    /** @var list<ResponseInterface> */
    public array $emitted = [];

    #[Override]
    public function emit(ResponseInterface $response): void
    {
        $this->emitted[] = $response;
    }
}
