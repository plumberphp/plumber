<?php

declare(strict_types=1);

namespace App\Http\Controller;

use App\Extension\ApiAuth\Middleware\Authenticate;
use App\Extension\RateLimit\Middleware\Throttle;
use finfo;
use Plumber\{Http\Enum\Method, Http\Enum\Status, Http\Exception\HttpException, Http\Responder, Routing\Attribute\Route};
use Psr\Http\Message\{
    ResponseInterface as Response,
    ServerRequestInterface as Request,
    UploadedFileInterface as UploadedFile
};

/**
 * Image uploads: a PNG, JPEG or WebP image of at most 2 MiB, stored in $directory under a name of its own. Nothing the
 * client says about the file is trusted: not its name, not its Content-Type. Only API key holders upload: a stored
 * file stays until something deletes it. bootstrap.php binds $directory to UPLOAD_DIR, which must lie outside the web
 * root, on a disk that keeps files (a volume, not tmpfs: that is memory).
 */
final readonly class ImageController
{
    private const int MAX_BYTES = 2 * 1_024 * 1_024;

    public function __construct(
        private string $directory,
        private Responder $respond,
    ) {}

    // #region store
    /**
     * Try: `curl -H 'Authorization: Bearer change-me' -F image=@photo.png localhost:8080/images`. Throttled by
     * address, then by API key: each request may write 2 MiB to disk.
     */
    #[Route(
        Method::Post,
        '/images',
        name: 'images.store',
        middleware: [Throttle::class, Authenticate::class, Throttle::class],
    )]
    public function store(Request $request): Response
    {
        $files = $request->getUploadedFiles();
        if (!($files['image'] ?? null) instanceof UploadedFile || $files['image']->getError() !== UPLOAD_ERR_OK) {
            throw new HttpException(Status::BadRequest, 'Send one file as "image".');
        }

        $file = $files['image'];

        $size = $file->getSize();
        if ($size === null || $size > self::MAX_BYTES) {
            throw new HttpException(Status::ContentTooLarge, 'The image must be at most 2 MiB.');
        }

        // The type from the file's first bytes, never from its Content-Type or its name.
        $extension = match (new finfo(FILEINFO_MIME_TYPE)->buffer($file->getStream()->read(length: 4_096))) {
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            default => throw new HttpException(Status::UnprocessableContent, 'Send a PNG, JPEG or WebP image.'),
        };

        $name = bin2hex(random_bytes(length: 16)) . ".{$extension}"; // never the client's file name
        $file->moveTo("{$this->directory}/{$name}");

        return $this->respond->json(['file' => $name], Status::Created);
    }

    // #endregion store
}
