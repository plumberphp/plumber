<?php

declare(strict_types=1);

namespace App\Extension\Webhooks;

use App\Extension\Webhooks\Contract\{SeenSetInterface as SeenSet, WebhookTransportInterface as WebhookTransport};
use App\Extension\Webhooks\Middleware\VerifyWebhook;
use App\Extension\Webhooks\Store\PdoSeenSet;
use App\Extension\Webhooks\Transport\StreamTransport;
use App\Extension\Webhooks\ValueObject\WebhookSecret;
use Plumber\{App, Container\Container, Contract\ExtensionInterface as Extension, Http\Enum\Status, Routing\Router};
use Psr\Http\Message\{
    ResponseFactoryInterface as ResponseFactory,
    ResponseInterface as Response,
    ServerRequestInterface as Request
};
use Psr\Log\LoggerInterface as Logger;

/**
 * Signed webhooks both ways, with one shared secret:
 *
 * - out: WebhookSender, bound for $url, POSTs signed events (a listener calls it, see SendUserWebhook);
 * - in: POST {$prefix}/inbound accepts only messages the secret signed (VerifyWebhook), once each, and answers 204.
 *
 *     $app->extend(new Webhooks(WebhookSecret::fromString(getenv('WEBHOOK_SECRET')), url: 'https://…'));
 *
 * The transport is StreamTransport unless WebhookTransport is bound already; $seen, the store of the ids handled
 * lately, is built by the container.
 */
final readonly class Webhooks implements Extension
{
    /**
     * @param class-string<SeenSet> $seen
     */
    public function __construct(
        #[\SensitiveParameter]
        private WebhookSecret $secret,
        private string $url = '',
        private string $prefix = '/webhooks',
        private string $seen = PdoSeenSet::class,
    ) {}

    #[\Override]
    public function register(App $app): void
    {
        [$secret, $url, $seen] = [$this->secret, $this->url, $this->seen];
        $container = $app->container;

        $container->instance(WebhookSecret::class, $secret);
        $container->set(SeenSet::class, static fn(Container $c): SeenSet => $c->make($seen));
        if (!$container->has(WebhookTransport::class)) {
            $container->set(WebhookTransport::class, static fn(): WebhookTransport => new StreamTransport());
        }
        $container->set(
            WebhookSender::class,
            static fn(Container $c): WebhookSender => new WebhookSender(
                $secret,
                $c->make(WebhookTransport::class),
                $url,
            ),
        );

        $app->group(
            $this->prefix,
            static function (Router $routes): void {
                $routes
                    ->post('/inbound', static function (
                        Request $request,
                        Logger $logger,
                        ResponseFactory $responses,
                    ): Response {
                        // Verified by now. The webhook-id is the key to skip a message delivered twice.
                        $logger->info('Webhook {id} received.', ['id' => $request->getHeaderLine('webhook-id')]);

                        return $responses->createResponse(Status::NoContent->value);
                    })
                    ->name('webhooks.inbound');
            },
            middleware: [VerifyWebhook::class],
        );
    }
}
