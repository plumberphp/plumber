<?php

declare(strict_types=1);

namespace App\Extension\Health\Contract;

use App\Extension\Health\Error\CheckFailed;
use Plumber\Result\Result;

/**
 * One dependency the app needs to serve: a database, a cache, a queue. Built by the container on the first
 * /health/ready request, then kept: a check holds no request state.
 */
interface HealthCheckInterface
{
    /**
     * @return Result<null, CheckFailed>
     */
    #[\NoDiscard]
    public function check(): Result;
}
