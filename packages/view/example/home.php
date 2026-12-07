<?php
/**
 * @var Closure(mixed): string $e
 * @var string $requestId
 * @var string $runtime
 */
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Plumber</title>
</head>
<body>
    <h1>Plumber is running</h1>
    <p>PHP <?= $e(PHP_VERSION) ?> · <?= $e($runtime) ?> · request <code><?= $e($requestId) ?></code></p>
    <ul>
        <li><a href="/hello/plumber">/hello/plumber</a></li>
        <li><a href="/users">/users</a></li>
        <li><a href="/up">/up</a></li>
    </ul>
</body>
</html>
