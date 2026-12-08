<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\FrankenPhp\Tests\Support;

use NandorDudas\Plumber\Runtime\Contract\EmitterInterface;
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
