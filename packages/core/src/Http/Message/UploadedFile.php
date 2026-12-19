<?php

declare(strict_types=1);

namespace Plumber\Http\Message;

use InvalidArgumentException;
use Plumber\Http\Enum\FileMode;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;

use function dirname;
use function in_array;
use function is_dir;
use function is_string;
use function is_uploaded_file;
use function is_writable;
use function move_uploaded_file;
use function rename;
use function sprintf;

use const UPLOAD_ERR_CANT_WRITE;
use const UPLOAD_ERR_EXTENSION;
use const UPLOAD_ERR_FORM_SIZE;
use const UPLOAD_ERR_INI_SIZE;
use const UPLOAD_ERR_NO_FILE;
use const UPLOAD_ERR_NO_TMP_DIR;
use const UPLOAD_ERR_OK;
use const UPLOAD_ERR_PARTIAL;

/**
 * A file received with the request: either a path (SAPI temp file, `$fromSapi`) or any readable stream.
 */
final class UploadedFile implements UploadedFileInterface
{
    private const array ERRORS = [
        UPLOAD_ERR_OK,
        UPLOAD_ERR_INI_SIZE,
        UPLOAD_ERR_FORM_SIZE,
        UPLOAD_ERR_PARTIAL,
        UPLOAD_ERR_NO_FILE,
        UPLOAD_ERR_NO_TMP_DIR,
        UPLOAD_ERR_CANT_WRITE,
        UPLOAD_ERR_EXTENSION,
    ];

    private bool $moved = false;

    /**
     * @throws InvalidArgumentException for an unknown upload error code
     */
    public function __construct(
        private readonly StreamInterface|string $source,
        private readonly ?int $size = null,
        private readonly int $error = UPLOAD_ERR_OK,
        private readonly ?string $clientFilename = null,
        private readonly ?string $clientMediaType = null,
        private readonly bool $fromSapi = false,
    ) {
        if (!in_array($error, self::ERRORS, strict: true)) {
            throw new InvalidArgumentException(sprintf('Invalid upload error code %d.', $error));
        }
    }

    #[\Override]
    public function getStream(): StreamInterface
    {
        $this->assertMovable();
        if (!is_string($this->source)) {
            return $this->source;
        }

        // Like moveTo(): a SAPI upload must be a file PHP received for this request, not any path.
        if ($this->fromSapi && !is_uploaded_file($this->source)) {
            throw new RuntimeException(sprintf('"%s" is not an uploaded file.', $this->source));
        }

        return Stream::fromFile($this->source);
    }

    #[\Override]
    public function moveTo(string $targetPath): void
    {
        $this->assertMovable();

        if ($targetPath === '') {
            throw new InvalidArgumentException('The target path cannot be empty.');
        }

        $directory = dirname($targetPath);

        if (!is_dir($directory) || !is_writable($directory)) {
            throw new RuntimeException(sprintf('Target directory "%s" is not writable.', $directory));
        }

        match (true) {
            is_string($this->source) => $this->moveFile($this->source, $targetPath),
            default => $this->copyStream($this->source, $targetPath),
        };

        $this->moved = true;
    }

    #[\Override]
    public function getSize(): ?int
    {
        return $this->size;
    }

    #[\Override]
    public function getError(): int
    {
        return $this->error;
    }

    #[\Override]
    public function getClientFilename(): ?string
    {
        return $this->clientFilename;
    }

    #[\Override]
    public function getClientMediaType(): ?string
    {
        return $this->clientMediaType;
    }

    private function assertMovable(): void
    {
        if ($this->error !== UPLOAD_ERR_OK) {
            throw new RuntimeException(sprintf('The upload failed with error code %d.', $this->error));
        }

        if ($this->moved) {
            throw new RuntimeException('The uploaded file was already moved.');
        }
    }

    /**
     * A SAPI upload must be one PHP received for this request and goes through move_uploaded_file(), so a forged
     * path can't move an arbitrary file; any other path is a plain rename.
     */
    private function moveFile(string $from, string $to): void
    {
        $moved = match (true) {
            is_uploaded_file($from) => move_uploaded_file($from, $to),
            $this->fromSapi => throw new RuntimeException(sprintf('"%s" is not an uploaded file.', $from)),
            default => rename($from, $to),
        };

        if (!$moved) {
            throw new RuntimeException(sprintf('Cannot move the uploaded file to "%s".', $to));
        }
    }

    private function copyStream(StreamInterface $source, string $to): void
    {
        if ($source->isSeekable()) {
            $source->rewind();
        }

        $target = Stream::fromFile($to, FileMode::WriteTruncate);

        try {
            while (!$source->eof() && ($chunk = $source->read(8_192)) !== '') {
                $target->write($chunk);
            }
        } finally {
            $target->close();
        }
    }
}
