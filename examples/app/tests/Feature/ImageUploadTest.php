<?php

declare(strict_types=1);

use Plumber\Http\Factory\HttpFactory;
use Plumber\Http\Message\{Stream, UploadedFile};
use Plumber\Tests\Support\Requests;

/**
 * POST /images through the whole example app (docs/cookbook/uploads.md): an image is stored in UPLOAD_DIR under a name
 * of its own, anything else is refused before a byte is written.
 */
describe('POST /images', function (): void {
    beforeEach(function (): void {
        $this->directory = sys_get_temp_dir() . '/example-images-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
        putenv("UPLOAD_DIR={$this->directory}");
        $this->app = exampleApp();
        $this->upload = function (string $content, int $error = UPLOAD_ERR_OK, ?int $size = null, string $key = 'ci-key'): array {
            $file = new UploadedFile(Stream::fromString($content), $size ?? strlen($content), $error, 'evil.php', 'image/png');
            $request = new HttpFactory()->createServerRequest('POST', '/images')->withUploadedFiles(['image' => $file]);
            $response = exampleSend($this->app, $key === '' ? $request : $request->withHeader('Authorization', "Bearer {$key}"));

            return [$response->getStatusCode(), (string) $response->getBody()];
        };
        $this->png = (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==',
            strict: true,
        );
    });

    afterEach(function (): void {
        putenv('UPLOAD_DIR');
        array_map(unlink(...), glob("{$this->directory}/*") ?: []);
        rmdir($this->directory);
    });

    it('stores a PNG under a random name, whatever the client called it', function (): void {
        $png = $this->png;

        [$status, $body] = ($this->upload)($png);
        $stored = json_decode($body, associative: true, flags: JSON_THROW_ON_ERROR);

        expect($status)->toBe(201)
            ->and($stored['file'])->toMatch('/^[0-9a-f]{32}\.png$/')
            ->and(file_get_contents("{$this->directory}/{$stored['file']}"))->toBe($png)
            ->and(glob("{$this->directory}/*"))->toHaveCount(1);
    });

    it('refuses a file that is not an image, one too large, a failed upload or none, and writes nothing', function (): void {
        expect(($this->upload)('<?php echo 1;'))->toBe([422, '{"error":"Send a PNG, JPEG or WebP image."}'])
            ->and(($this->upload)('x', size: 3 * 1_024 * 1_024))->toBe([413, '{"error":"The image must be at most 2 MiB."}'])
            ->and(($this->upload)('', UPLOAD_ERR_INI_SIZE))->toBe([400, '{"error":"Send one file as \"image\"."}'])
            ->and(exampleSend($this->app, Requests::make('POST', '/images', ['Authorization' => 'Bearer ci-key']))->getStatusCode())->toBe(400)
            ->and(glob("{$this->directory}/*"))->toBe([]);
    });

    it('takes uploads only with an API key, and writes nothing for anyone else', function (): void {
        [$anonymous] = ($this->upload)($this->png, key: '');
        [$wrong] = ($this->upload)($this->png, key: 'not-a-key');

        expect([$anonymous, $wrong])->toBe([401, 401])
            ->and(glob("{$this->directory}/*"))->toBe([]);
    });

    it('stores nothing until UPLOAD_DIR is set: no temporary directory by default', function (): void {
        putenv('UPLOAD_DIR');
        $this->app = exampleApp();
        $before = glob(sys_get_temp_dir() . '/*.png') ?: [];

        $file = new UploadedFile(Stream::fromString($this->png), strlen($this->png), UPLOAD_ERR_OK, 'a.png', 'image/png');
        $response = exampleSend($this->app, new HttpFactory()
            ->createServerRequest('POST', '/images')
            ->withHeader('Authorization', 'Bearer ci-key')
            ->withUploadedFiles(['image' => $file]), $log);

        expect($response->getStatusCode())->toBe(500)
            ->and($log)->toContain('UPLOAD_DIR')
            ->and(glob(sys_get_temp_dir() . '/*.png') ?: [])->toBe($before);
    });
});
