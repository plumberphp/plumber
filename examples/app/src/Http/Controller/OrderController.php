<?php

declare(strict_types=1);

namespace App\Http\Controller;

use App\Extension\RateLimit\Middleware\Throttle;
use App\Order\Contract\OrderIntakeInterface;
use App\Order\Contract\OrderRepositoryInterface;
use App\Order\Enum\Marketplace;
use InvalidArgumentException;
use Plumber\Http\Enum\Method;
use Plumber\Http\Exception\HttpException;
use Plumber\Http\Responder;
use Plumber\Routing\Attribute\Route;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Orders from marketplaces. The webhook only takes the payload off the request path and answers 202; intake and
 * acceptance run as queued jobs (RabbitMQ) or inline, depending on the binding in bootstrap.php.
 */
final readonly class OrderController
{
    public function __construct(
        private Responder $respond,
    ) {}

    /**
     * Try: `curl -d '{"id":301,"total":"12.00"}' -H 'Content-Type: application/json' localhost:8080/webhooks/orders/woocommerce`
     *
     * A real endpoint verifies the marketplace's signature over the raw body first (each signs differently).
     */
    #[Route(Method::Post, '/webhooks/orders/{marketplace}', name: 'orders.webhook', middleware: [Throttle::class])]
    public function webhook(Request $request, Marketplace $marketplace, OrderIntakeInterface $intake): Response
    {
        $raw = $request->getParsedBody();
        if (!is_array($raw)) {
            throw new HttpException(400, 'Send the order as a JSON object.');
        }

        /** @var array<string, mixed> $raw */
        try {
            $intake->accept($marketplace, $raw);
        } catch (InvalidArgumentException $e) {
            // Inline intake reads the payload here; queued intake reads it in the worker, where it is retried and parked.
            return $this->respond->json(['error' => $e->getMessage()], 422);
        }

        return $this->respond->json(['status' => 'accepted for processing'], 202);
    }

    #[Route(Method::Get, '/orders/{marketplace}/{id}', name: 'orders.show')]
    public function show(Marketplace $marketplace, string $id, OrderRepositoryInterface $orders): Response
    {
        $order = $orders->find($marketplace, $id) ?? throw new HttpException(404, 'No such order.');

        return $this->respond->json([
            'marketplace' => $order->marketplace->value,
            'id' => $order->externalId,
            'total' => $order->total,
            'status' => $order->status->value,
        ]);
    }
}
