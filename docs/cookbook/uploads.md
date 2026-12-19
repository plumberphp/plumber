---
description: "Accept an uploaded image safely: check the upload, cap its size, read its type from its bytes and store it under a name of your own."
---

# Uploads

Trust nothing the client says about a file: not its name, not its type. Check the upload, cap its size, read the
type from its first bytes, and store it under a random name:

<<< @/examples/app/src/Http/Controller/ImageController.php#store{php}

- PHP's `upload_max_filesize` and `post_max_size` cap what arrives at all: a larger file reaches the handler as an
  error code or as no file, and the first check answers both with a 400.
- `moveTo()` moves a file PHP received with `move_uploaded_file()`, and refuses a path that PHP didn't receive for
  this request.
- `UPLOAD_DIR` lies outside the web root, so a stored file is never run as PHP. It has no default: a temporary
  directory is often tmpfs, which is memory. Point it at a volume.
- A stored file stays until something deletes it, so only API key holders upload (`Authenticate`), each throttled.
  Delete what no record points to any more, on a schedule, and watch the disk.

Full code: [`ImageController.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/Http/Controller/ImageController.php),
[its test](https://github.com/plumberphp/plumber/blob/main/examples/app/tests/Feature/ImageUploadTest.php).
