<?php

declare(strict_types=1);

namespace Plumber\RabbitMq;

use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Connection\AMQPConnectionConfig;
use PhpAmqpLib\Connection\AMQPConnectionFactory;
use PhpAmqpLib\Exception\AMQPChannelClosedException;
use PhpAmqpLib\Exception\AMQPConnectionClosedException;
use PhpAmqpLib\Exception\AMQPIOException;
use Plumber\RabbitMq\Exception\PublishRefused;
use Plumber\RabbitMq\ValueObject\Config;

/**
 * One lazily opened AMQP connection and channel, shared by everything the extension binds. Nothing connects at
 * boot, so a FrankenPHP worker starts without a broker; a dropped connection is reopened by the next call.
 */
final class Connection
{
    private ?AbstractConnection $connection = null;

    private ?AMQPChannel $channel = null;

    public function __construct(
        private readonly Config $config,
    ) {}

    /**
     * @internal php-amqplib's channel: what Jobs, Worker, Subscriber and EventPublisher run on
     */
    public function channel(): AMQPChannel
    {
        if ($this->channel?->is_open() === true && $this->connection?->isConnected() === true) {
            return $this->channel;
        }

        $this->close();
        $config = new AMQPConnectionConfig();
        $config->setHost($this->config->host);
        $config->setPort($this->config->port);
        $config->setUser($this->config->user);
        $config->setPassword($this->config->password());
        $config->setVhost($this->config->vhost);
        $config->setIsSecure($this->config->tls);
        $config->setHeartbeat($this->config->heartbeat);
        // php-amqplib wants the socket timeouts to be at least twice the heartbeat.
        $config->setReadTimeout(max(3.0, $this->config->heartbeat * 2.0));
        $config->setWriteTimeout(max(3.0, $this->config->heartbeat * 2.0));
        $this->connection = AMQPConnectionFactory::create($config);

        try {
            $channel = $this->connection->channel();
            // Publisher confirms: a publish is only done when the broker has it, Jobs and EventPublisher wait for the ack.
            $channel->confirm_select();
            $channel->set_nack_handler(static function (): never {
                throw new PublishRefused('The broker refused a published message.');
            });
        } catch (\Throwable $error) {
            $this->close(); // no half-open connection left behind

            throw $error;
        }

        return $this->channel = $channel;
    }

    /**
     * Runs $work on the channel; if the connection turns out to be gone (a half-open socket a proxy dropped while
     * idle shows up only on first use), reconnects and runs it once more. A publish may so be sent twice: jobs and
     * events are delivered at least once.
     *
     * @internal
     *
     * @template T
     *
     * @param \Closure(AMQPChannel): T $work
     *
     * @return T
     */
    public function run(\Closure $work): mixed
    {
        try {
            return $work($this->channel());
        } catch (AMQPConnectionClosedException|AMQPChannelClosedException|AMQPIOException) {
            $this->close();

            return $work($this->channel());
        }
    }

    public function close(): void
    {
        try {
            $this->channel?->close();
            $this->connection?->close();
        } catch (\Throwable) {
            // already gone: the point of closing is to forget it.
        } finally {
            [$this->channel, $this->connection] = [null, null];
        }
    }
}
