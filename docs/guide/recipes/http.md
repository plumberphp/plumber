---
description: "Recipes: a timing header, conditional GET with an ETag, and image upload."
---

# Headers, caching and uploads

Response headers, cheaper repeat requests and files in a request body. The snippets go in `bootstrap.php` after `$app = new App($container)`; the `use` lines and the classes the page leaves to you are listed on [Recipes](/guide/examples).

[[toc]]

## Timing header

A closure is middleware too; `Server-Timing` shows up in the browser's network panel.

```php
$app->middleware(static function (ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface {
    $start = hrtime(true);
    $response = $next->handle($request);

    return $response->withHeader('Server-Timing', sprintf('app;dur=%.2f', (hrtime(true) - $start) / 1e6));
});
```

A local variable such as `$start` is per call, so it is safe in a worker. For the same reason as the
CORS headers, an error response has no `Server-Timing`.

## Conditional GET with an ETag

The client sends back the ETag it has; an unchanged resource is a body-less 304.

```php
$app->get('/articles/{id:\d+}', static function (
    int $id,
    ServerRequestInterface $request,
    ArticleRepository $articles,
    Responder $respond,
): ResponseInterface {
    $article = $articles->find($id) ?? throw new HttpException(404);
    $etag = '"' . hash('xxh128', json_encode($article, JSON_THROW_ON_ERROR)) . '"';

    // Weak comparison: a proxy may hand our tag back as W/"…". `*` matches any resource that exists.
    $known = array_map(
        static fn(string $tag): string => str_starts_with($tag = trim($tag), 'W/') ? substr($tag, 2) : $tag,
        explode(',', $request->getHeaderLine('If-None-Match')),
    );
    if (in_array($etag, $known, strict: true) || in_array('*', $known, strict: true)) {
        return $respond->noContent()
            ->withStatus(304)
            ->withHeader('ETag', $etag)
            ->withHeader('Cache-Control', 'no-cache');
    }

    return $respond->json($article, headers: ['ETag' => $etag, 'Cache-Control' => 'no-cache']);
});
```

`{id:\d+}` limits the route to digits, and `int $id` receives the value already cast. A missing article
is `throw new HttpException(404)`, answered as `{"error":"Not Found"}`.

`Cache-Control: no-cache` makes clients revalidate every time, which costs one cheap 304 instead of the
whole body; a 304 repeats it, and the `ETag`, so a cache keeps both.

## Image upload

Trust nothing the client says about the file: not its name, not its type.

```php
$app->post('/avatars', static function (ServerRequestInterface $request, Responder $respond): ResponseInterface {
    $file = $request->getUploadedFiles()['avatar'] ?? null;
    if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
        throw new HttpException(400, 'Send one file as "avatar".');
    }

    $size = $file->getSize();
    if ($size === null || $size > 2 * 1_024 * 1_024) {
        throw new HttpException(413, 'The image must be at most 2 MiB.');
    }

    // The type from the file's first bytes, not from the client's Content-Type.
    $extension = match (new finfo(FILEINFO_MIME_TYPE)->buffer($file->getStream()->read(4_096))) {
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        default => throw new HttpException(422, 'Send a PNG, JPEG or WebP image.'),
    };

    $name = bin2hex(random_bytes(16)) . ".{$extension}"; // never the client's file name
    $file->moveTo("/srv/uploads/{$name}");

    return $respond->json(['file' => $name], 201);
});
```

A file that fails a check is answered with the matching 4xx and never written. A file from `$_FILES` is
moved with `move_uploaded_file()` and read only if `is_uploaded_file()` says PHP received it for this
request. Keep the upload directory outside the web root, or serve it without PHP. PHP's own
`upload_max_filesize` and `post_max_size` cap what arrives at all: a larger upload reaches the handler as
an error code or as no file, and the first check answers both with a 400.
