<?php

declare(strict_types=1);

namespace Plumber\Mcp\Internal;

use InvalidArgumentException;
use Mcp\Server\Exception\ToolCallException;
use Plumber\Http\Enum\Method;
use Plumber\Http\Factory\HttpFactory;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The request send_request runs: a path with an optional query string, string headers, a raw body, and what the
 * SAPI would have parsed from them (query, cookies, a form body). Anything else is a tool error, not a request.
 *
 * @internal used by AppTools
 */
final class ToolRequest
{
    /**
     * @param array<array-key, mixed> $headers a JSON object's numeric keys are ints; a client may ignore the schema
     */
    public static function build(string $method, string $uri, array $headers, string $body): ServerRequestInterface
    {
        $factory = new HttpFactory();
        try {
            $request = $factory->createServerRequest($method, $uri);
            // @mago-expect analysis:mixed-assignment
            foreach ($headers as $name => $value) {
                if (!is_string($value)) {
                    throw new ToolCallException(sprintf(
                        'Header "%s" must be a string, got %s; join several values with ", ".',
                        $name,
                        get_debug_type($value),
                    ));
                }

                $request = $request->withHeader((string) $name, $value);
            }
        } catch (InvalidArgumentException $e) {
            throw new ToolCallException($e->getMessage(), previous: $e);
        }

        // "http://evil/x" and "//evil/x" name a host: the app would see it in the request, so a handler that builds
        // links or redirects from it would be talked into another one.
        if ($request->getUri()->getScheme() !== '' || $request->getUri()->getHost() !== '') {
            throw new ToolCallException(sprintf(
                'send_request takes a path, not a URL (e.g. "/users?after=50"), got "%s": the request never leaves this'
                . ' process.',
                $uri,
            ));
        }

        // An empty path is "/", as the app reads it; "up" would be a false 404 for "/up".
        $path = $request->getUri()->getPath();
        if ($path !== '' && !str_starts_with($path, '/')) {
            throw new ToolCallException(sprintf(
                'send_request takes the path with an optional query string, starting with "/" (e.g. "/users?after=50"), got "%s".',
                $uri,
            ));
        }

        $query = [];
        parse_str($request->getUri()->getQuery(), $query);
        $request = $request
            ->withQueryParams($query)
            ->withCookieParams(self::cookies($request->getHeaderLine('Cookie')))
            ->withBody($factory->createStream($body));

        $isForm = preg_match('#^application/x-www-form-urlencoded\b#i', $request->getHeaderLine('Content-Type')) === 1;
        if ($method === Method::Post->value && $isForm) {
            $form = [];
            parse_str($body, $form);
            $request = $request->withParsedBody($form);
        }

        return $request;
    }

    /**
     * What PHP puts in $_COOKIE for the common cases: the first value of a name wins, values are percent-decoded.
     *
     * @return array<string, string>
     */
    private static function cookies(string $header): array
    {
        $cookies = [];
        foreach (explode(';', $header) as $pair) {
            [$name, $value] = [...explode('=', $pair, limit: 2), ''];
            $name = trim($name);
            if ($name !== '') {
                $cookies[$name] ??= rawurldecode(trim($value));
            }
        }

        return $cookies;
    }
}
