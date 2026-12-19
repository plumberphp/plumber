# The app server: FrankenPHP as bench/compare runs it, plus pdo_pgsql for test 2 (the base image has no PostgreSQL driver).
FROM dunglas/frankenphp:1-php8.5@sha256:94e4b93b374810913d093166f516a04622bb93129808e6fa7ebbe1f20a2e6a7b
RUN install-php-extensions pdo_pgsql
