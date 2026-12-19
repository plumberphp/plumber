<?php

declare(strict_types=1);

namespace App\Http\Controller;

use Plumber\{Http\Enum\Method, Http\Enum\Status, Http\Exception\HttpException, Http\Responder, Routing\Attribute\Route};
use Psr\Http\Message\ResponseInterface as Response;

/**
 * HTML pages. The assets (`/live/js`, `/live/css`) are static files the web server hands out itself; only the
 * document goes through the app, so its security headers are set here and not left to a `<meta>` tag.
 */
final readonly class PageController
{
    private const string CSP =
        "default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; "
            . "img-src data:; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function __construct(
        private Responder $respond,
        private string $publicDirectory = __DIR__ . '/../../../public',
    ) {}

    /**
     * The realtime task list: open it in two windows.
     */
    #[Route(Method::Get, '/live', name: 'live')]
    public function live(): Response
    {
        $html = file_get_contents("{$this->publicDirectory}/live/index.html");

        if ($html === false) {
            throw new HttpException(Status::InternalServerError, 'The page is missing.');
        }

        return $this->respond
            ->text($html)
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Content-Security-Policy', self::CSP)
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Cache-Control', 'no-cache');
    }
}
