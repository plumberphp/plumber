<?php

declare(strict_types=1);

namespace Plumber\Runtime\Internal;

use Plumber\Http\Enum\Status;

/**
 * Headers set the PHP way, outside any ResponseInterface: header(), setcookie(), a header_register_callback() and
 * PHP's own (a session cookie). An error response is not the response of the request that failed, so whatever
 * answers a failure drops them first: a half-done login must not set its cookie.
 *
 * Call it once the failed request's objects are released: a destructor can still set a cookie. Once output has
 * started the headers are out and it does nothing, since header_remove() would only warn.
 *
 * @internal
 */
final class RawHeaders
{
    public static function drop(): void
    {
        if (!headers_sent()) {
            header_remove();
            // PHP can't unregister the callback, which would add its headers as they go out: a no-op replaces it.
            header_register_callback(static function (): void {});
        }
    }

    /**
     * drop(), then a bare 500. Through the status line: http_response_code() can't replace one header() set.
     */
    public static function serverError(): void
    {
        self::drop();

        if (!headers_sent()) {
            header(
                'HTTP/1.1 500 Internal Server Error',
                replace: true,
                response_code: Status::InternalServerError->value,
            );
        }
    }
}
