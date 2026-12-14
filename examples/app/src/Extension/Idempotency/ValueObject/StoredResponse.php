<?php

declare(strict_types=1);

namespace App\Extension\Idempotency\ValueObject;

use Psr\{
    Http\Message\ResponseFactoryInterface as ResponseFactory,
    Http\Message\ResponseInterface as Response,
    Http\Message\StreamFactoryInterface as StreamFactory
};

/**
 * A response as it was first sent, kept to send again to a retry.
 */
final readonly class StoredResponse
{
    /**
     * @param array<string, list<string>> $headers
     */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body,
    ) {}

    public static function of(Response $response): self
    {
        $stream = $response->getBody();
        $body = (string) $stream;
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        /** @var array<string, list<string>> $headers */
        $headers = $response->getHeaders();

        return new self($response->getStatusCode(), $headers, $body);
    }

    public function toResponse(ResponseFactory $responses, StreamFactory $streams): Response
    {
        $response = $responses->createResponse($this->status)->withBody($streams->createStream($this->body));
        foreach ($this->headers as $name => $values) {
            $response = $response->withHeader($name, $values);
        }

        return $response;
    }
}
