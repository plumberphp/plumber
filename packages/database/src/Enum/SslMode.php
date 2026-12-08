<?php

declare(strict_types=1);

namespace Plumber\Database\Enum;

/**
 * libpq's sslmode, for the Postgres driver. Only VerifyFull checks that the certificate is the server's: use it
 * in production, with the CA bundle that signed it.
 */
enum SslMode: string
{
    case Disable = 'disable';
    case Allow = 'allow';
    case Prefer = 'prefer';
    case Require = 'require';
    case VerifyCa = 'verify-ca';
    case VerifyFull = 'verify-full';
}
