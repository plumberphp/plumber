<?php

declare(strict_types=1);

use App\{Realtime\Cbor, Realtime\WebSocket\Frame, Realtime\WebSocket\Opcode, Realtime\WebSocket\Server};

const EXAMPLE_WS_TOKEN = 'ws-test-token';

/**
 * A client on a real socket against the Server in the same process: the test pumps server->tick() between its
 * own reads and writes.
 */
final class WsClient
{
    /** @var resource */
    public $socket;

    public string $buffer = '';

    public function __construct(
        private Server $server,
        string $path,
        string $extra = 'Authorization: Bearer ' . EXAMPLE_WS_TOKEN . "\r\n",
        ?string $request = null,
    ) {
        $this->socket = stream_socket_client('tcp://' . $server->address());
        stream_set_blocking($this->socket, false);
        $key = base64_encode(str_repeat('k', 16));
        fwrite($this->socket, $request ?? "GET {$path} HTTP/1.1\r\nHost: x\r\nUpgrade: websocket\r\n"
            . "Connection: keep-alive, Upgrade\r\nSec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\n{$extra}\r\n");
    }

    public function send(string $bytes): void
    {
        fwrite($this->socket, $bytes);
    }

    public function pump(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->server->tick(0.01);
            $this->buffer .= (string) fread($this->socket, 65_536);
        }
    }

    /** The HTTP head, removed from the buffer. */
    public function head(): string
    {
        for ($i = 0; $i < 20 && !str_contains($this->buffer, "\r\n\r\n") && !$this->closed(); $i++) {
            $this->pump();
        }

        $end = strpos($this->buffer, "\r\n\r\n");
        $head = substr($this->buffer, 0, (int) $end);
        $this->buffer = substr($this->buffer, (int) $end + 4);

        return $head;
    }

    /** @return array{Opcode, string} next unmasked server frame */
    public function frame(): array
    {
        for ($i = 0; $i < 20 && strlen($this->buffer) < 2; $i++) {
            $this->pump();
        }

        $length = ord($this->buffer[1]);
        $head = 2;

        if ($length === 126) {
            $length = unpack('n', substr($this->buffer, 2, 2))[1];
            $head = 4;
        }

        $opcode = Opcode::from(ord($this->buffer[0]) & 0x0F);
        $payload = substr($this->buffer, $head, $length);
        $this->buffer = substr($this->buffer, $head + $length);

        return [$opcode, $payload];
    }

    public function closed(): bool
    {
        $this->pump();

        return feof($this->socket);
    }
}

/** @param list<string> $origins */
function wsServer(int $max = 1_048_576, array $origins = []): Server
{
    return new Server('tcp://127.0.0.1:0', EXAMPLE_WS_TOKEN, $max, $origins);
}

describe('WebSocket Server', function (): void {
    it('upgrades and says hello in the format of the path', function (): void {
        $server = wsServer();
        $json = new WsClient($server, '/json?x=1');
        $cbor = new WsClient($server, '/cbor');

        expect($json->head())->toContain('101 Switching Protocols')
            ->toContain('Sec-WebSocket-Accept: ' . Frame::accept(base64_encode(str_repeat('k', 16))));
        expect($json->frame())->toBe([Opcode::Text, '{"welcome":1}']);
        $cbor->head();
        [$opcode, $payload] = $cbor->frame();
        expect($opcode)->toBe(Opcode::Binary)->and(Cbor::decode($payload))->toBe(['welcome' => 2]);
        $server->close();
    });

    it('broadcasts to the clients of the same path only, binary CBOR on /cbor', function (): void {
        $server = wsServer();
        $a = new WsClient($server, '/cbor');
        $b = new WsClient($server, '/cbor');
        $json = new WsClient($server, '/json');
        foreach ([$a, $b, $json] as $client) {
            $client->head();
            $client->frame();
        }

        $a->send(Frame::encode(Opcode::Binary, Cbor::encode(['n' => 1, 'ok' => true]), mask: true));

        foreach ([$a, $b] as $client) {
            [$opcode, $payload] = $client->frame();
            expect($opcode)->toBe(Opcode::Binary)
                ->and(Cbor::decode($payload))->toBe(['from' => 1, 'data' => ['n' => 1, 'ok' => true]]);
        }

        $json->pump();
        expect($json->buffer)->toBe('');
        $server->close();
    });

    it('answers ping with pong, reassembles fragments and handles 16-bit lengths', function (): void {
        $server = wsServer();
        $c = new WsClient($server, '/json');
        $c->head();
        $c->frame();

        $c->send(Frame::encode(Opcode::Ping, 'hi', mask: true));
        expect($c->frame())->toBe([Opcode::Pong, 'hi']);

        $c->send(Frame::encode(Opcode::Pong, '', mask: true));

        // `{"a":"` + 200 x + `"}` in three frames: Text (not final), Continuation (not final), Continuation (final)
        $text = '{"a":"' . str_repeat('x', 200) . '"}';
        $parts = [substr($text, 0, 10), substr($text, 10, 100), substr($text, 110)];
        $frames = '';
        foreach ($parts as $i => $part) {
            $raw = Frame::encode($i === 0 ? Opcode::Text : Opcode::Continuation, $part, mask: true);
            $frames .= $i < 2 ? chr(ord($raw[0]) & 0x7F) . substr($raw, 1) : $raw;
        }
        $c->send($frames);

        [, $payload] = $c->frame();
        expect(json_decode($payload, true))->toBe(['from' => 1, 'data' => ['a' => str_repeat('x', 200)]]);
        $server->close();
    });

    it('drops a client that pings without ever reading its pongs', function (): void {
        $server = wsServer();
        $c = new WsClient($server, '/json');
        $c->head();
        $connections = new ReflectionProperty(Server::class, 'connections');
        $max = new ReflectionClassConstant(Server::class, 'MAX_OUT')->getValue();

        // A client that never reads: the kernel's socket buffers fill first (Linux grows them to several MB),
        // then the server's own queue. Hold the queue one pong short of its cap until the ping arrives: a tick
        // reads (and answers) before it writes, so the pong crosses the cap.
        $c->send(Frame::encode(Opcode::Ping, str_repeat('p', 125), mask: true));

        for ($i = 0; $i < 100 && $connections->getValue($server) !== []; $i++) {
            foreach ($connections->getValue($server) as $connection) {
                $connection->out = str_repeat('x', $max - 64);
            }

            $server->tick(0.01);
        }

        expect($connections->getValue($server))->toBe([]);
        $server->close();
    });

    it('closes with the right code', function (string $path, string $frame, int $code): void {
        $server = wsServer(1_000);
        $c = new WsClient($server, $path);
        $c->head();
        $c->frame();
        $c->send($frame);

        [$opcode, $payload] = $c->frame();
        expect($opcode)->toBe(Opcode::Close)->and(unpack('n', $payload)[1])->toBe($code)->and($c->closed())->toBeTrue();
        $server->close();
    })->with(function (): array {
        $m = static fn(Opcode $o, string $p): string => Frame::encode($o, $p, mask: true);

        return [
            'text on /cbor' => ['/cbor', $m(Opcode::Text, '{}'), 1_003],
            'binary on /json' => ['/json', $m(Opcode::Binary, '{}'), 1_003],
            'bad CBOR' => ['/cbor', $m(Opcode::Binary, "\x19\x03"), 1_007],
            'bad JSON' => ['/json', $m(Opcode::Text, '{'), 1_007],
            'unmasked frame' => ['/json', Frame::encode(Opcode::Text, '{}'), 1_002],
            'frame over the limit' => ['/json', $m(Opcode::Text, str_repeat('x', 2_000)), 1_002],
            'unknown opcode' => ['/json', "\x83\x80xxxx", 1_002],
            'reserved bits' => ['/json', "\xc1\x80xxxx", 1_002],
            'continuation without a message' => ['/json', $m(Opcode::Continuation, 'x'), 1_002],
            'fragmented ping' => ['/json', chr(0x09) . "\x80xxxx", 1_002],
            'client close' => ['/json', $m(Opcode::Close, pack('n', 1_000)), 1_000],
        ];
    });

    it('passes a message on as its sender wrote it, a number past the float range too', function (string $json): void {
        $server = wsServer();
        $sender = new WsClient($server, '/json');
        $reader = new WsClient($server, '/json');
        foreach ([$sender, $reader] as $client) {
            $client->head();
            $client->frame();
        }

        // Decoded, these would be INF, which json_encode() refuses: the server never decodes them.
        $sender->send(Frame::encode(Opcode::Text, $json, mask: true));

        expect($reader->frame())->toBe([Opcode::Text, "{\"from\":1,\"data\":{$json}}"])
            ->and($sender->frame())->toBe([Opcode::Text, "{\"from\":1,\"data\":{$json}}"]);
        $server->close();
    })->with([
        'a number past the float range' => ['1e999'],
        'a negative one' => ['-1e999'],
        'one nested in the message' => ['{"a":[1,{"b":1E400}]}'],
        'spaces around it' => [' [1, 2] '],
    ]);

    it('closes a message that is not one value of its format with 1007, and serves the other clients', function (string $path, string $payload): void {
        $server = wsServer();
        $bad = new WsClient($server, $path);
        $good = new WsClient($server, $path);
        foreach ([$bad, $good] as $client) {
            $client->head();
            $client->frame();
        }
        $opcode = $path === '/json' ? Opcode::Text : Opcode::Binary;

        $bad->send(Frame::encode($opcode, $payload, mask: true));
        [$close, $code] = $bad->frame();
        $good->send(Frame::encode($opcode, $path === '/json' ? '{"n":1}' : Cbor::encode(['n' => 1]), mask: true));

        expect($close)->toBe(Opcode::Close)
            ->and(unpack('n', $code)[1])->toBe(1_007)
            ->and($bad->closed())->toBeTrue()
            ->and($good->frame())->toBe([$opcode, $path === '/json' ? '{"from":2,"data":{"n":1}}' : Cbor::encode(['from' => 2, 'data' => ['n' => 1]])])
            ->and(fn() => $server->tick(0.01))->not->toThrow(Throwable::class);
        $server->close();
    })->with([
        'JSON cut short' => ['/json', '{"a":'],
        'two JSON values' => ['/json', '1 2'],
        'a second value spliced in' => ['/json', '1,"from":2'],
        'empty JSON' => ['/json', ''],
        'CBOR cut short' => ['/cbor', "\x82\x01"],
        'CBOR with bytes after the item' => ['/cbor', "\x01\x02"],
        'a CBOR map keyed by a list' => ['/cbor', "\xa1\x80\x01"],
        'CBOR of indefinite length' => ['/cbor', "\x9f\xff"],
        // {from, data} nests a message one level deeper: these would reach every client too deep to decode.
        'JSON 511 deep' => ['/json', str_repeat('[', 511) . str_repeat(']', 511)],
        'CBOR 32 deep' => ['/cbor', str_repeat("\x81", 32) . "\x00"],
    ]);

    it('passes on a message as deep as its clients can still decode it, wrapped', function (string $path, string $payload): void {
        $server = wsServer();
        $client = new WsClient($server, $path);
        $client->head();
        $client->frame();

        $client->send(Frame::encode($path === '/json' ? Opcode::Text : Opcode::Binary, $payload, mask: true));
        [, $wrapped] = $client->frame();

        expect($path === '/json' ? json_decode($wrapped, associative: true) : Cbor::decode($wrapped))
            ->toHaveKey('data');
        $server->close();
    })->with([
        'JSON 510 deep' => ['/json', str_repeat('[', 510) . str_repeat(']', 510)],
        'CBOR 31 deep' => ['/cbor', str_repeat("\x81", 31) . "\x00"],
    ]);

    it('stays near a quarter of memory_limit when clients flood it, and still lets a new one in', function (string $flood): void {
        $script = __DIR__ . '/../Support/ws-flood.php';
        exec(PHP_BINARY . ' -d memory_limit=64M ' . escapeshellarg($script) . " {$flood} 2>&1", $output, $exit);
        $result = json_decode((string) end($output), associative: true);

        expect($exit)->toBe(0, implode("\n", $output))
            ->and($result['welcome'] ?? null)->toBeTrue()
            ->and($result['delivered'] ?? true)->toBeTrue()
            // The budget is 16 MiB: at no point is it passed by more than a message in flight and the flooding
            // clients' own buffers, and memory_limit, counted in 2 MiB chunks the buffers fill unevenly, stays far.
            ->and($result['memory'] ?? null)->toBeLessThanOrEqual(20 * 1_048_576)
            ->and($result['peak'] ?? null)->toBeLessThanOrEqual(20 * 1_048_576)
            ->and($result['real'] ?? null)->toBeLessThanOrEqual(40 * 1_048_576);
    })->with([
        'clients that never read what is broadcast' => ['out'],
        'clients that never finish their message' => ['in'],
        'a JSON message of lists inside lists' => ['json-lists'],
        'a CBOR one' => ['cbor-lists'],
    ]);

    it('closes a message that grows past the limit over fragments, and a data frame inside one', function (): void {
        $server = wsServer(150);
        $c = new WsClient($server, '/json');
        $c->head();
        $c->frame();
        $part = static fn(Opcode $o): string => chr($o->value) . "\x80xxxx" . ''; // non-final, empty payload
        $big = chr(0x01) . chr(0x80 | 100) . 'kkkk' . str_repeat('x', 100);
        $c->send($big . chr(0x00) . chr(0x80 | 100) . 'kkkk' . str_repeat('x', 100));

        [$opcode, $payload] = $c->frame();
        expect($opcode)->toBe(Opcode::Close)->and(unpack('n', $payload)[1])->toBe(1_009);

        $d = new WsClient($server, '/json');
        $d->head();
        $d->frame();
        $d->send($big . Frame::encode(Opcode::Text, '{}', mask: true));
        [, $payload] = $d->frame();
        expect(unpack('n', $payload)[1])->toBe(1_002);
        $server->close();
    });

    it('refuses what is not a WebSocket upgrade to a known path', function (string $request, string $status): void {
        $server = wsServer();
        $c = new WsClient($server, '', request: $request);

        expect($c->head())->toContain($status)->and($c->closed())->toBeTrue();
        $server->close();
    })->with([
        'unknown path' => ["GET /nope HTTP/1.1\r\n\r\n", '404'],
        'plain GET' => ["GET /json HTTP/1.1\r\nHost: x\r\nAuthorization: Bearer " . EXAMPLE_WS_TOKEN . "\r\n\r\n", '400'],
        'bad key' => ["GET /json HTTP/1.1\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: x\r\nSec-WebSocket-Version: 13\r\nAuthorization: Bearer " . EXAMPLE_WS_TOKEN . "\r\n\r\n", '400'],
        'POST' => ["POST /json HTTP/1.1\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: " . 'a2tra2tra2tra2tra2tra2s=' . "\r\nSec-WebSocket-Version: 13\r\nAuthorization: Bearer " . EXAMPLE_WS_TOKEN . "\r\n\r\n", '400'],
        'endless headers' => ["GET /json HTTP/1.1\r\nX: " . str_repeat('a', 9_000), '431'],
    ]);

    it('lets in only a client that sends its token', function (?string $authorization, string $status): void {
        $server = wsServer();
        $c = new WsClient($server, '/json', extra: $authorization === null ? '' : "Authorization: {$authorization}\r\n");
        $head = $c->head();

        expect($head)->toStartWith("HTTP/1.1 {$status}");
        if ($status === '401') {
            expect($head)->toContain("\r\nWWW-Authenticate: Bearer")->and($c->closed())->toBeTrue();
        }
        $server->close();
    })->with([
        'the token' => ['Bearer ' . EXAMPLE_WS_TOKEN, '101'],
        'the token, scheme in lower case' => ['bearer ' . EXAMPLE_WS_TOKEN, '101'],
        'none' => [null, '401'],
        'another token' => ['Bearer not-the-token', '401'],
        'the token and more' => ['Bearer ' . EXAMPLE_WS_TOKEN . 'x', '401'],
        'the token, cut short' => ['Bearer ' . substr(EXAMPLE_WS_TOKEN, 0, -1), '401'],
        'the token as Basic' => ['Basic ' . EXAMPLE_WS_TOKEN, '401'],
        'an empty Bearer' => ['Bearer ', '401'],
    ]);

    it('refuses an Origin it does not list, so every browser by default', function (array $origins, string $origin, string $status): void {
        $server = wsServer(origins: $origins);
        $c = new WsClient($server, '/json', extra: 'Authorization: Bearer ' . EXAMPLE_WS_TOKEN . "\r\nOrigin: {$origin}\r\n");

        expect($c->head())->toStartWith("HTTP/1.1 {$status}");
        $server->close();
    })->with([
        'none listed' => [[], 'https://app.example', '403'],
        'listed' => [['https://app.example'], 'https://app.example', '101'],
        'another' => [['https://app.example'], 'https://evil.example', '403'],
        'an opaque origin' => [['https://app.example'], 'null', '403'],
    ]);

    it('lets nobody in when its token is empty', function (): void {
        $server = new Server('tcp://127.0.0.1:0', token: '');
        $c = new WsClient($server, '/json', extra: "Authorization: Bearer \r\n");

        expect($c->head())->toStartWith('HTTP/1.1 401');
        $server->close();
    });

    it('lets one address have at most 16 connections waiting on their handshake', function (): void {
        $server = wsServer();
        $waiting = array_map(static fn(): WsClient => new WsClient($server, '', request: ''), range(1, 17));
        for ($i = 0; $i < 40; $i++) {
            $server->tick(0); // one accept a tick
        }
        $key = base64_encode(str_repeat('k', 16));

        // The first finishes its handshake: its address has room for another.
        $waiting[0]->send("GET /json HTTP/1.1\r\nHost: x\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\nAuthorization: Bearer " . EXAMPLE_WS_TOKEN . "\r\n\r\n");
        $first = $waiting[0]->head();
        $late = new WsClient($server, '/json');

        expect($waiting[16]->closed())->toBeTrue()
            ->and($waiting[15]->closed())->toBeFalse()
            ->and($first)->toContain('101 Switching Protocols')
            ->and($late->head())->toContain('101 Switching Protocols');
        $server->close();
    });

    it('drops a client that has not finished its handshake in time, however it trickles bytes', function (): void {
        $server = new Server('tcp://127.0.0.1:0', EXAMPLE_WS_TOKEN, handshakeTimeout: 0.2);
        $slow = new WsClient($server, '', request: "GET /json HTTP/1.1\r\nHost: x\r\n");
        $done = new WsClient($server, '/json');
        $done->head();
        $done->frame();

        // A header byte every 100 ms keeps it from being idle, never from being late.
        for ($i = 0; $i < 6 && !$slow->closed(); $i++) {
            usleep(100_000);
            @fwrite($slow->socket, 'X');
        }

        expect($slow->closed())->toBeTrue()->and($done->closed())->toBeFalse();
        $server->close();
    });

    it('drops a client that hangs up and refuses to bind a taken address', function (): void {
        $server = wsServer();
        $c = new WsClient($server, '/json');
        $c->head();
        fclose($c->socket);
        $server->tick(0.01);
        $server->tick(0.01);

        expect(fn() => new Server('tcp://' . $server->address(), EXAMPLE_WS_TOKEN))->toThrow(RuntimeException::class);
        $server->close();
    });
});
