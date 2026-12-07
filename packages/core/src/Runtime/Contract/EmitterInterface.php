<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Runtime\Contract;

use Psr\Http\Message\ResponseInterface;

interface EmitterInterface
{
    /**
     * @throws \RuntimeException when the response can no longer be sent
     */
    public function emit(ResponseInterface $response): void;
}
