<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\Http\Message;

use InvalidArgumentException;
use NandorDudas\Plumber\Http\Internal\UriSyntax;
use Psr\Http\Message\UriInterface;

use function ltrim;
use function preg_match;
use function sprintf;
use function str_starts_with;
use function strtolower;

/**
 * Immutable RFC 3986 URI.
 *
 * Parsing and encoding rules live in {@see UriSyntax}: lenient for path/query/fragment, strict for the authority.
 */
final readonly class Uri implements UriInterface
{
    private const array DEFAULT_PORTS = ['http' => 80, 'https' => 443, 'ftp' => 21, 'ws' => 80, 'wss' => 443];

    private const array EMPTY = [
        'scheme' => '',
        'userInfo' => '',
        'host' => '',
        'port' => null,
        'path' => '',
        'query' => '',
        'fragment' => '',
    ];

    private string $scheme;

    private string $userInfo;

    private string $host;

    private ?int $port;

    private string $path;

    private string $query;

    private string $fragment;

    /**
     * @throws InvalidArgumentException when the string cannot be parsed as a URI
     */
    public function __construct(string $uri = '')
    {
        $parts = $uri === '' ? self::EMPTY : UriSyntax::components($uri);

        $this->scheme = $parts['scheme'];
        $this->userInfo = $parts['userInfo'];
        $this->host = $parts['host'];
        $this->port = $parts['port'];
        $this->path = $parts['path'];
        $this->query = $parts['query'];
        $this->fragment = $parts['fragment'];
    }

    /**
     * Builds a URI from parts already known to be valid: scheme and host lowercase, the host one
     * {@see UriSyntax::isHost()} accepts, the port in range. Path and query are encoded as withPath() and
     * withQuery() would.
     *
     * @internal for {@see \NandorDudas\Plumber\Http\Internal\ServerUri}, which validates the parts on the way in
     */
    public static function fromValidParts(string $scheme, string $host, ?int $port, string $path, string $query): self
    {
        return clone(new self(), [
            'scheme' => $scheme,
            'host' => $host,
            'port' => $port,
            'path' => UriSyntax::encode($path, UriSyntax::PATH),
            'query' => UriSyntax::encode(ltrim($query, characters: '?'), UriSyntax::QUERY),
        ]);
    }

    #[\Override]
    public function getScheme(): string
    {
        return $this->scheme;
    }

    #[\Override]
    public function getAuthority(): string
    {
        if ($this->host === '') {
            return '';
        }

        $port = $this->getPort();

        return (
            ($this->userInfo !== '' ? $this->userInfo . '@' : '') . $this->host . ($port !== null ? ':' . $port : '')
        );
    }

    #[\Override]
    public function getUserInfo(): string
    {
        return $this->userInfo;
    }

    #[\Override]
    public function getHost(): string
    {
        return $this->host;
    }

    #[\Override]
    public function getPort(): ?int
    {
        return $this->port !== null && $this->port === (self::DEFAULT_PORTS[$this->scheme] ?? null)
            ? null
            : $this->port;
    }

    #[\Override]
    public function getPath(): string
    {
        return $this->path;
    }

    #[\Override]
    public function getQuery(): string
    {
        return $this->query;
    }

    #[\Override]
    public function getFragment(): string
    {
        return $this->fragment;
    }

    #[\Override]
    #[\NoDiscard]
    public function withScheme(string $scheme): static
    {
        if ($scheme !== '' && preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*$/D', $scheme) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid scheme "%s".', $scheme));
        }

        return clone($this, ['scheme' => strtolower($scheme)]);
    }

    #[\Override]
    #[\NoDiscard]
    public function withUserInfo(string $user, #[\SensitiveParameter] ?string $password = null): static
    {
        $userInfo = UriSyntax::encode($user, UriSyntax::USER_INFO);

        if ($userInfo !== '' && $password !== null && $password !== '') {
            $userInfo .= ':' . UriSyntax::encode($password, UriSyntax::USER_INFO);
        }

        return clone($this, ['userInfo' => $userInfo]);
    }

    #[\Override]
    #[\NoDiscard]
    public function withHost(string $host): static
    {
        $host = strtolower($host);

        if ($host !== '' && !UriSyntax::isHost($host)) {
            throw new InvalidArgumentException(sprintf('Invalid host "%s".', $host));
        }

        return clone($this, ['host' => $host]);
    }

    #[\Override]
    #[\NoDiscard]
    public function withPort(?int $port): static
    {
        if ($port !== null && ($port < 0 || $port > UriSyntax::MAX_PORT)) {
            throw new InvalidArgumentException(sprintf('Invalid port %d.', $port));
        }

        return clone($this, ['port' => $port]);
    }

    #[\Override]
    #[\NoDiscard]
    public function withPath(string $path): static
    {
        return clone($this, ['path' => UriSyntax::encode($path, UriSyntax::PATH)]);
    }

    #[\Override]
    #[\NoDiscard]
    public function withQuery(string $query): static
    {
        return clone($this, ['query' => UriSyntax::encode(ltrim($query, characters: '?'), UriSyntax::QUERY)]);
    }

    #[\Override]
    #[\NoDiscard]
    public function withFragment(string $fragment): static
    {
        return clone($this, ['fragment' => UriSyntax::encode(ltrim($fragment, characters: '#'), UriSyntax::QUERY)]);
    }

    #[\Override]
    public function __toString(): string
    {
        $authority = $this->getAuthority();
        $path = $this->path;

        $path = match (true) {
            $authority !== '' && $path !== '' && $path[0] !== '/' => '/' . $path,
            $authority === '' && str_starts_with($path, '//') => '/' . ltrim($path, characters: '/'),
            default => $path,
        };

        return (
            ($this->scheme !== '' ? $this->scheme . ':' : '')
            . ($authority !== '' || $this->scheme === 'file' ? '//' . $authority : '')
            . $path
            . ($this->query !== '' ? '?' . $this->query : '')
            . ($this->fragment !== '' ? '#' . $this->fragment : '')
        );
    }
}
