# Production

This guide runs a platform-kit service (see the README "Platform kit" section) as a container:
one process per container, the `amphp/cluster` watcher in front, one worker per CPU core.

## Runtime model

- `vendor/bin/cluster -w N public/index.php` starts a watcher and `N` workers. Workers share the
  listening socket; the kernel distributes connections between them.
- Each worker builds its own container, Slim application, database pools, HTTP client and caches.
  Workers share no memory. Within a worker, one service instance handles many requests at once,
  so per-request values belong in function scope or PSR-7 attributes, not on the object or in
  static fields.
- Logs from workers reach the watcher over IPC; the watcher writes them to STDOUT/STDERR or a file
  (`--format json|line`, `--file`). Let the container runtime collect STDERR.
- Graceful shutdown: `SIGTERM` (what `docker stop` and Kubernetes send) makes the watcher stop
  every worker; each stops accepting connections, finishes the requests in flight, closes its
  database pools and exits. Give the orchestrator a stop timeout longer than
  `APP_REQUEST_TIMEOUT`.
- Size `APP_WORKERS` to the CPU cores the container is allowed to use, and size database pools
  (`<PREFIX>_POOL_MAX`) per worker: total connections = workers × pool size.

## Dockerfile template

```dockerfile
# syntax=docker/dockerfile:1

# --- dependencies -------------------------------------------------------------
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
# The composer image lacks the runtime extensions; the runtime stage installs them.
RUN composer install --no-dev --no-interaction --no-progress --no-scripts \
    --prefer-dist --optimize-autoloader --classmap-authoritative --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --no-dev --classmap-authoritative

# --- runtime ------------------------------------------------------------------
FROM php:8.4-cli AS runtime

RUN docker-php-ext-install -j"$(nproc)" pcntl sockets opcache \
    && apt-get update \
    && apt-get install -y --no-install-recommends curl \
    && rm -rf /var/lib/apt/lists/*

# OPcache and JIT for a long-running CLI process. Exception arguments are not
# collected, so traces never carry request data or secrets.
RUN { \
      echo 'opcache.enable=1'; \
      echo 'opcache.enable_cli=1'; \
      echo 'opcache.validate_timestamps=0'; \
      echo 'opcache.memory_consumption=128'; \
      echo 'opcache.interned_strings_buffer=16'; \
      echo 'opcache.max_accelerated_files=20000'; \
      echo 'opcache.jit=tracing'; \
      echo 'opcache.jit_buffer_size=64M'; \
      echo 'zend.exception_ignore_args=1'; \
      echo 'memory_limit=256M'; \
    } > /usr/local/etc/php/conf.d/zz-runtime.ini

WORKDIR /app
COPY --from=vendor /app /app

# Compile the PHP-DI container into the image. Configuration given here is a
# placeholder: settings are runtime values, so the running container uses its
# own environment. Use a build-only entry point that builds the container and
# exits, for example bin/warm-container.php.
ENV APP_ENV=production APP_COMPILE_CONTAINER=true APP_CACHE_DIR=/app/var/cache
RUN php bin/warm-container.php \
    && chown -R www-data:www-data /app/var

USER www-data

ENV APP_PORT=8080 APP_WORKERS=2
EXPOSE 8080

HEALTHCHECK --interval=10s --timeout=3s --start-period=10s --retries=3 \
    CMD curl -fsS "http://127.0.0.1:${APP_PORT}/healthz" || exit 1

STOPSIGNAL SIGTERM
CMD ["sh", "-c", "exec vendor/bin/cluster -w \"${APP_WORKERS}\" public/index.php"]
```

A minimal `bin/warm-container.php` builds the container once with the same definitions as the
entry point and exits:

```php
<?php

declare(strict_types=1);

use Rogervila\SlimAmphpBridge\Config\Env;
use Rogervila\SlimAmphpBridge\Config\EnvSettings;
use Rogervila\SlimAmphpBridge\Container\ContainerFactory;
use Rogervila\SlimAmphpBridge\Container\PlatformDefinitions;

require __DIR__ . '/../vendor/autoload.php';

$root = dirname(__DIR__);
$platform = EnvSettings::platform(Env::fromGlobals());

ContainerFactory::create($platform, [
    PlatformDefinitions::definitions($root . '/config/routes.php'),
    $root . '/config/container.php',
]);
```

The platform settings (database map included) are set on the container as runtime values and
are never compiled, so this script may build them without the `databases` argument.
Database variables are not needed at build time unless the settings code requires them; give
placeholders (for example `DB_MAIN_HOST=build.invalid`) when it does. Pools connect lazily, so
nothing connects during the build.

Without `curl` in the image, use PHP for the health check:

```dockerfile
HEALTHCHECK CMD php -r 'exit(@file_get_contents("http://127.0.0.1:" . getenv("APP_PORT") . "/healthz") === false ? 1 : 0);'
```

## Checklist

- `APP_ENV=production`: debug details off, container compiled.
- Secrets (`<PREFIX>_PASSWORD`) come from the orchestrator's secret store, never from the image.
- `TRUSTED_PROXIES` lists the load balancer ranges only, so `X-Forwarded-For` cannot be spoofed.
- `APP_CONCURRENCY_LIMIT` below what the worker can serve within `APP_REQUEST_TIMEOUT`; the
  limiter answers `503` immediately instead of queueing.
- Readiness probe on `/readyz`, liveness probe on `/healthz`, Prometheus scrape on `/metrics`.
- Check the runtime image with `php -m`. The official PHP 8.6 images no longer bundle
  `mbstring`; build it with `docker-php-ext-install mbstring` (needs the oniguruma development
  package) if the application uses it. Composer may not report it missing:
  `symfony/polyfill-mbstring`, a common transitive dependency, declares `provide: ext-mbstring`.
- Measure with `vendor/bin/slim-amphp-load` ([load testing](load-testing.md)) against a copy of
  the service, never against a production host.
