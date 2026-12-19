<?php

declare(strict_types=1);

namespace Plumber\Redis\Internal;

use Predis\ClientInterface;
use Predis\Command\RawCommand;
use Predis\Connection\NodeConnectionInterface;
use Predis\Response\ErrorInterface;
use Predis\Response\Status;
use Throwable;

/**
 * Ends what a request or a job left on the shared connection, so the next one starts where the DSN put it: no open
 * MULTI, no WATCHed key, the DSN's database. A connection it can't vouch for (subscribed, replies out of step with
 * commands, a failed reset, a cluster or replication connection) is dropped: Predis reconnects on the next command.
 * Not RESET, which would also log the connection out to the `default` user.
 *
 * @internal
 */
final class Session
{
    /** Echoed last: matching it proves every reply before it answered this reset, not a command before it. */
    private const string MARKER = 'plumber:reset';

    public static function reset(ClientInterface $redis): void
    {
        $connection = $redis->getConnection();
        if (!$connection->isConnected()) {
            return; // nothing used it this time: nothing to reset, and no reason to connect
        }

        try {
            $clean = $connection instanceof NodeConnectionInterface && self::clean($connection);
        } catch (Throwable) {
            $clean = false;
        }

        if (!$clean) {
            $redis->disconnect();
        }
    }

    /** One round trip: the four commands go out together, then every reply must be the expected one. */
    private static function clean(NodeConnectionInterface $connection): bool
    {
        // What Predis selects on connect: the DSN's database, or none (0). Unset, it reads as null, docblock or not.
        // @mago-expect analysis:redundant-condition-given-docblock-type
        $database = $connection->getParameters()->database ?? '';
        $commands = [
            new RawCommand('DISCARD'),
            new RawCommand('UNWATCH'),
            new RawCommand('SELECT', [$database === '' ? '0' : $database]),
            new RawCommand('ECHO', [self::MARKER]),
        ];
        $connection->write(implode('', array_map(
            static fn(RawCommand $command): string => $command->serializeCommand(),
            $commands,
        )));
        $replies = array_map($connection->readResponse(...), $commands);

        return (
            self::discarded($replies[0])
            && self::ok($replies[1])
            && self::ok($replies[2])
            && $replies[3] === self::MARKER
        );
    }

    /** DISCARD answers OK after a MULTI, and this error without one. */
    private static function discarded(mixed $reply): bool
    {
        return (
            self::ok($reply)
            || $reply instanceof ErrorInterface
            && $reply->getMessage() === 'ERR DISCARD without MULTI'
        );
    }

    private static function ok(mixed $reply): bool
    {
        return $reply instanceof Status && $reply->getPayload() === 'OK';
    }
}
