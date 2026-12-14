# The comparison's PHP (dunglas/frankenphp:1-php8.5, the same image the HTTP runs use) plus valgrind, for
# instruction counts (see run.php). Built once by `pnpm bench:instructions`; nothing else is installed.
FROM dunglas/frankenphp:1-php8.5

RUN apt-get update \
    && apt-get install -y --no-install-recommends valgrind \
    && rm -rf /var/lib/apt/lists/*
