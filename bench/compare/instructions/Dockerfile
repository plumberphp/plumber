# The comparison's PHP (dunglas/frankenphp:1-php8.5, the same image the HTTP runs use) plus valgrind, for
# instruction counts (see run.php). Built once by `pnpm bench:instructions`; nothing else is installed.
FROM dunglas/frankenphp:1-php8.5@sha256:94e4b93b374810913d093166f516a04622bb93129808e6fa7ebbe1f20a2e6a7b

RUN apt-get update \
    && apt-get install -y --no-install-recommends valgrind \
    && rm -rf /var/lib/apt/lists/*
