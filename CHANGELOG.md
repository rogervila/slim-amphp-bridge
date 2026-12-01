# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.1.0] - Unreleased

An optional platform kit for long-running production services. Every new namespace is opt-in and
needs only its own suggested package (see the README "Platform kit" section). PHP >= 8.2 is
unchanged.

### Added

- `Bridge`: `ServerOptions`, `AmphpServerFactory::createWithOptions()` and
  `AmphpServerFactory::fromSocketHttpServer()`, an injectable error handler on `AmphpServer` and an
  optional fallback response on `SlimAmphpBridge`.
- `Http`: `ResponseAs::xml()` with an exact `Content-Type`.
- `Config`: `Env` (typed environment reader with overridable defaults), `EnvSettings` (documented
  variables and defaults), `PlatformSettings` and the `Server`, `HttpClient`, `Cache`, `Logging`,
  `Health` and `Database` settings sections, `Secret` (redacting password holder; also redacted
  in `var_export()`, `serialize()` and `(array)` casts, and never unserialized) and
  `ConfigException`.
- `Server`: `ClusterServerFactory` (one entry point standalone and under `amphp/cluster`),
  `RejectingConcurrencyLimitMiddleware` (immediate 503 over the per-worker limit) and
  `ConcurrencyLimiterFactory`.
- `Middleware`: `RequestIdMiddleware`, `AccessLogMiddleware` (with the `client` address, honouring
  trusted proxies), `ErrorLoggingMiddleware` and `DeadlineMiddleware` (per-request
  `Cancellation`). Log records are emitted off the request fiber; a failing logger never fails a
  request or replaces the original error.
- `Health`: `/healthz`, `/readyz` and `/metrics` handlers, `HealthRoutes`, database health and
  readiness probes. Probes are single flight with a short result cache
  (`HealthSettings::$cacheTtl`, `HEALTH_CACHE_TTL`, default 1 s; `SingleFlight`), ping each
  distinct pool once, and take the request `Cancellation` (`DeadlineMiddleware::cancellationOf()`).
  `ReadinessProbe::check()` and `DatabaseHealthProbe::check()` accept an optional
  `Cancellation`. `/metrics` memory gauges report memory allocated by the PHP worker (not RSS).
- `Database`: `ConnectionRegistry` (lazy `amphp/mysql` pools per credential), `SchemaMap`
  (`{name}.table` placeholders), `Db` (cancellable statements) and `SessionConnector` (session
  `time_zone` and `max_execution_time` on connect, bounded by the connect timeout).
- Bounded, cancellable waiting for pooled database connections: `ConnectionRegistry::gate()`
  returns the pool's `PoolGate`, which `Db::execute()`/`Db::query()` take as an optional last
  argument. A caller cancelled while queued never sends its SQL; a full queue fails at once with
  `PoolQueueFullException`; results come back as `GatedResult`, which keeps the slot until the
  rows are read or the result is dropped. Queue size: `DatabaseSettings::$queueLimit`,
  `<PREFIX>_POOL_QUEUE` (default `_POOL_MAX` x 4).
- Optional server-side statement bound: `DatabaseSettings::$maxExecutionTime`,
  `<PREFIX>_MAX_EXECUTION_TIME` (milliseconds, unset keeps the server value).
- `ConnectionRegistry::poolKey()`: an opaque identifier of the pool behind a logical name.
- Optional per-database `sql_mode` (`DatabaseSettings::$sqlMode`, `<PREFIX>_SQL_MODE`, the
  `$defaultSqlMode` argument of `EnvSettings::database()`). The default (null) keeps the server's
  mode; an empty string clears it.
- `HttpClient`: `HttpClientFactory` and `GlobalLimitConnectionFactory`. The global limit counts
  open connections including idle keep-alive ones; idle connections close after
  `HttpClientSettings::$idleTimeout` / `HTTP_IDLE_TIMEOUT` (default 10 s), which frees their
  slots.
- `Cache`: `CacheFactory` (bounded LRU and stampede-safe caches).
- `Clock` and `Id`: `Clock`/`SystemClock` and `IdGenerator`/`RandomIdGenerator`.
- `Logging`: `LoggerFactory` (Monolog, cluster IPC in workers, non-blocking STDERR standalone) and
  `SerializableContextProcessor`.
- `Container`: `ContainerFactory` (PHP-DI, optional compilation, runtime values honoured by a
  compiled container), `PlatformDefinitions` and `PlatformFactories`.
- `App`: `SlimApplicationFactory` (routes file plus the platform middleware stack).
- `Runtime`: `Runtime::loadDotenv()`, `Runtime::portFromArgv()` and `Runtime::serve()` (warm-up,
  graceful shutdown, pool close, shutdown callbacks).
- `Testing`: `FakeClock`, `FakeIdGenerator`, `FakeHttpClient`, `CallableRequestHandler`,
  `JsonAssert`, `XmlAssert`, `XmlCanonicalizer`, `EventLoopGuard` and `DockerMysql` (refuses port
  3306 on loopback hosts unless `allowDefaultPort` is set, and the `mysql` service name unless it
  resolves to private or loopback addresses).
- `bin/slim-amphp-load` load generator ([docs](docs/load-testing.md)): closed model, or open
  model with `--rate` (latency from the scheduled send time), warm-up in every mode, one timeout
  per request covering connect, transfer and inactivity, errors counted by class, and a clock
  that stops at the stop signal.
- Platform example (`examples/platform`), [production guide](docs/production.md), `docker-compose.yml`
  with a disposable MySQL and a `composer test:database` script.

### Changed

- No breaking changes. The bridge API of 1.0.0 is unchanged and the platform kit's dependencies
  are suggestions, not requirements.
- New direct requirements: `amphp/sync ^2.0` (already installed with 1.0.0 through the amphp
  packages) and `psr/http-server-middleware ^1.0` (already required by `slim/slim`).
- PHP 8.6 support: `slim/slim` is now required at `^4.16`, the first release that allows PHP 8.6
  (every PHP version supported by 4.15 is still supported).
- CI runs PHP 8.2 to 8.6 on Ubuntu and Windows, plus the database tests against MySQL 8.0.
- CI caches compiled PHP extensions, Composer downloads and the PHPStan and php-cs-fixer
  results. `composer analyse` now keeps its result cache in `var/cache/phpstan`, and
  `composer style` uses the php-cs-fixer cache file `.php-cs-fixer.cache` (both git-ignored).

## [1.0.0]

- Initial release: run a Slim 4 application on the AmPHP HTTP server.
