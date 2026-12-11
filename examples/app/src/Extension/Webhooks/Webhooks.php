<?php

declare(strict_types=1);

namespace App\Extension\Webhooks;

use App\Extension\Webhooks\Contract\WebhookTransportInterface;
use App\Extension\Webhooks\Middleware\VerifyWebhook;
use App\Extension\Webhooks\Transport\StreamTransport;
use App\Extension\Webhooks\ValueObject\WebhookSecret;
use Plumber\App;
use Plumber\Container\Container;
use Plumber\Contract\ExtensionInterface;
use Plumber\Routing\Router;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

/**
 * Signed webhooks both ways, with one shared secret:
 *
 * - out: WebhookSender, bound for $url, POSTs signed events (a listener calls it, see SendUserWebhook);
 * - in: POST {$prefix}/inbound accepts only messages the secret signed (VerifyWebhook), and answers 204.
 *
 *     $app->extend(new Webhooks(WebhookSecret::fromString(getenv('WEBHOOK_SECRET')), url: 'https://…'));
 *
 * The transport is StreamTransport unless WebhookTransportInterface is bound already.
 */
final readonly class Webhooks implements ExtensionInterface
{
    public function __construct(
        #[\SensitiveParameter]
        private WebhookSecret $secret,
        private string $url = '',
        private string $prefix = '/webhooks',
    ) {}

    #[\Override]
    public function register(App $app): void
    {
        [$secret, $url] = [$this->secret, $this->url];
        $container = $app->container;

        $container->instance(WebhookSecret::class, $secret);
        if (!$container->has(WebhookTransportInterface::class)) {
            $container->set(
                WebhookTransportInterface::class,
                static fn(): WebhookTransportInterface => new StreamTransport(),
            );
        }
        $container->set(
            WebhookSender::class,
            static fn(Container $c): WebhookSender => new WebhookSender(
                $secret,
                $c->make(WebhookTransportInterface::class),
                $url,
            ),
        );

        $app->group(
            $this->prefix,
            static function (Router $routes): void {
                $routes
                    ->post('/inbound', static function (
                        ServerRequestInterface $request,
                        LoggerInterface $logger,
                        ResponseFactoryInterface $responses,
                    ): ResponseInterface {
                        // Verified by now. The webhook-id is the key to skip a message delivered twice.
                        $logger->info('Webhook {id} received.', ['id' => $request->getHeaderLine('webhook-id')]);

                        return $responses->createResponse(204);
                    })
                    ->name('webhooks.inbound');
            },
            middleware: [VerifyWebhook::class],
        );
    }
}
