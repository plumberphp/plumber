<?php

declare(strict_types=1);

use Marketplace\Crypto\Keyring;
use Marketplace\DriverFromEnvironment;
use Marketplace\Order\Error\AlreadyStored;
use Marketplace\Order\Error\InvalidOrder;
use Marketplace\Order\Error\OrderNotFound;
use Marketplace\Order\MarketplaceOrders;
use Marketplace\Order\ValueObject\NewOrder;
use Marketplace\Order\ValueObject\Order;
use Plumber\App;
use Plumber\Container\Container;
use Plumber\Database\Contract\DatabaseInterface;
use Plumber\Database\Database;
use Plumber\Http\Enum\Status;
use Plumber\Http\Exception\HttpException;
use Plumber\Http\Responder;
use Plumber\Middleware\JsonBodyParser;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as Handler;

require __DIR__ . '/vendor/autoload.php';

// Built once per worker: nothing in here may hold per-request state. The keys and the driver settings are read
// now, so a missing or malformed one stops the app at boot instead of failing its first request.
$keyring = Keyring::fromEnvironment();
$driver = DriverFromEnvironment::make();
$apiKey = (string) getenv('API_KEY');

$container = new Container();
$container->instance(Keyring::class, $keyring);
$container->set(DatabaseInterface::class, static fn(): DatabaseInterface => new Database($driver));

$app = new App($container, debug: filter_var(getenv('APP_DEBUG'), FILTER_VALIDATE_BOOL));
$app->middleware(JsonBodyParser::class);

// Everything but the health check reads or writes personal data: `Authorization: Bearer <API_KEY>`.
$app->middleware(static function (Request $request, Handler $next) use ($apiKey): Response {
    $allowed = $apiKey !== '' && hash_equals("Bearer {$apiKey}", $request->getHeaderLine('authorization'));
    if (!$allowed && $request->getUri()->getPath() !== '/up') {
        throw new HttpException(Status::Unauthorized, headers: ['www-authenticate' => 'Bearer']);
    }

    return $next->handle($request);
});

$app->get(
    '/up',
    /** @return array{status: string} */ static function (DatabaseInterface $db): array {
        $db->fetchOne('SELECT 1')->expect('the database answers SELECT 1');

        return ['status' => 'ok'];
    },
);

// Order intake: 201 for a new order, 200 with the stored id when the marketplace sends one again.
$app->post('/temu/orders', static fn(
    Request $request,
    MarketplaceOrders $orders,
    Responder $respond,
): Response => NewOrder::fromTemu($request->getParsedBody())
    ->andThen($orders->store(...))
    ->match(
        ok: static fn(int $id): Response => $respond->json(['id' => $id], Status::Created),
        err: static fn(InvalidOrder|AlreadyStored $e): Response => (
            $e instanceof InvalidOrder
                ? $respond->json(['errors' => $e->errors], Status::UnprocessableContent)
                : $respond->json(['id' => $e->id])
        ),
    ));

$app->get('/orders/{id:\d+}', static fn(int $id, MarketplaceOrders $orders, Responder $respond): Response => $orders
    ->find($id)
    ->match(ok: $respond->json(...), err: static fn(OrderNotFound $e): Response => $respond->json([
        'error' => "Order {$e->id} not found.",
    ], Status::NotFound)));

// Every order of one buyer, e.g. for a data subject access request: POST /orders/search {"email": "ada@example.com"}.
// The email goes in the body, never in the URL, which access logs, proxies and browser history keep.
$app->post(
    '/orders/search',
    /** @return list<Order> */ static function (Request $request, MarketplaceOrders $orders): array {
        $body = $request->getParsedBody();
        // @mago-expect analysis:mixed-assignment
        $email = is_array($body) ? $body['email'] ?? null : null;
        if (!is_string($email) || trim($email) === '') {
            throw new HttpException(Status::UnprocessableContent, 'The body must name the buyer: {"email": "…"}.');
        }

        return $orders->findByBuyerEmail($email);
    },
);

return $app;
