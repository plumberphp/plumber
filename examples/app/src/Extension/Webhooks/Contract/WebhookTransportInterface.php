<?php

declare(strict_types=1);

namespace App\Extension\Webhooks\Contract;

use App\Extension\Webhooks\Error\DeliveryFailed;
use Plumber\Result\Result;

/**
 * POSTs a signed message: StreamTransport in the app, a recording fake in tests, a PSR-18 client if you have one.
 */
interface WebhookTransportInterface
{
    /**
     * @param array<string, string> $headers
     *
     * @return Result<null, DeliveryFailed> Ok for a 2xx answer
     */
    #[\NoDiscard]
    public function post(string $url, array $headers, string $body): Result;
}
