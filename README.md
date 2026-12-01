# Slim AmPHP Bridge

Run a Slim 4 application on AmPHP's persistent HTTP server. The application factory
builds Slim and its middleware once per server instance.

```mermaid
flowchart LR
    Factory["Application factory"] -->|Boots once| Slim["Slim routes and PSR-15 middleware"]
    AmphpRequest["AmPHP HTTP request"] --> PsrRequest["PSR-7 server request"]
    PsrRequest --> Slim
    Slim --> PsrResponse["PSR-7 response"]
    PsrResponse --> AmphpResponse["AmPHP HTTP response"]
```

## Install

```sh
composer require rogervila/slim-amphp-bridge
```

Requires PHP 8.2 or later. The server runs on Windows and Linux using TCP sockets.
Linux supports additional event-loop drivers for high-concurrency deployments.

## Run the example

From a repository checkout, install the development dependencies and run the entry point.
The example app lives in the repository for local use and CI.

```sh
composer install
php examples/public/index.php
```

The [todo collection](http://127.0.0.1:1337/todos) starts empty. Each todo has
a server-assigned string ID, a title, and a `completed` flag that defaults to
`false`. The store lives in memory and resets when the server restarts.

The routes use `[TodoController::class, 'method']`. PHP-DI shares one controller
per app and injects route arguments by name. [PHP-DI Slim integration](https://php-di.org/doc/frameworks/slim.html)
[Route definitions](examples/routes.php) · [Todo controller](examples/src/TodoController.php)

| Request | Success |
| --- | --- |
| `GET /todos` | `200` with the collection |
| `POST /todos` | `201` with the created todo and a `Location` header |
| `GET /todos/{id}` | `200` with one todo |
| `PATCH /todos/{id}` | `200` with the updated todo |
| `DELETE /todos/{id}` | `204` with an empty body |

The API uses `application/json`. The collection returns a JSON array. Create,
read, and update return an object with `id`, `title`, and `completed` from the
[Todo DTO](examples/src/Todo.php). Errors return an `error` message.

Send `title` and an optional `completed` flag to create a todo. For updates,
put the ID in the URL and send the fields you want to change.

```sh
curl -i http://127.0.0.1:1337/todos \
  -H 'Content-Type: application/json' \
  --data '{"title":"Buy milk"}'
```

Use the ID or `Location` header from the response for subsequent requests.
On a fresh server, the first ID is `"1"`.

```sh
curl http://127.0.0.1:1337/todos/1

curl -i -X PATCH http://127.0.0.1:1337/todos/1 \
  -H 'Content-Type: application/json' \
  --data '{"completed":true}'

curl -i -X DELETE http://127.0.0.1:1337/todos/1
```

`composer test` exercises todo CRUD over loopback TCP and launches
`examples/public/index.php` on an OS-assigned port. Pass a port to the entry
point to override `1337`, or pass `0` to let the OS choose a free port.

## Use your Slim app

Create `routes.php` in your application root.

```php
<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Rogervila\SlimAmphpBridge\Http\ResponseAs;
use Slim\App;

/** @param App<null> $app */
return static function (App $app): void {
    $app->get('/', static function (
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        return ResponseAs::text($response, 'OK');
    });
};
```

Create `public/index.php` to boot Slim and load the routes.

```php
<?php

declare(strict_types=1);

use Nyholm\Psr7\Factory\Psr17Factory;
use Rogervila\SlimAmphpBridge\Bridge\AmphpServerFactory;
use Rogervila\SlimAmphpBridge\Contract\ApplicationFactoryInterface;
use Slim\App;

require __DIR__ . '/../vendor/autoload.php';

$factory = new class implements ApplicationFactoryInterface {
    /** @return App<null> */
    public function create(): App
    {
        $app = new App(new Psr17Factory());
        $registerRoutes = require __DIR__ . '/../routes.php';
        $registerRoutes($app);

        $app->addRoutingMiddleware();
        $app->addErrorMiddleware(false, true, true);

        return $app;
    }
};

AmphpServerFactory::create($factory)->run();
```

The factory accepts named arguments for `host` (IPv4 or IPv6), `port`, a PSR-3
`logger`, and optional PSR-17 `requestFactory` and `streamFactory` implementations.
The defaults are `127.0.0.1`, `1337`, `NullLogger`, and Nyholm's PSR-17 factory.

For optional graceful shutdown, pass an AmPHP cancellation to `run($shutdown)`.
An event-loop callback or supervisor integration can trigger that cancellation
when the host requests shutdown. Use `start()` and `stop()` to manage the server
from an existing event loop. Call `stop()` from outside active request handlers
so AmPHP can drain them. To let the OS choose a free port, pass `port: 0` and
read `getAddress()` after startup. The bridge requires no Unix signals.

The adapter passes headers, query parameters, cookies, attributes, and socket metadata
into PSR-7. It buffers request and response bodies. AmPHP enforces its incoming body
size limit, and applications can parse the raw request body with Slim middleware.
Configure Slim error middleware for application HTTP errors such as 404 and 405.
The bridge logs unhandled errors through the supplied logger and serves a generic
JSON 500 response.

## Response helpers

Import `Rogervila\SlimAmphpBridge\Http\ResponseAs` and pass the PSR-7 response
supplied by Slim.

| Call | Result |
| --- | --- |
| `ResponseAs::json($response, ['id' => 42], status: 201)` | JSON with `application/json` |
| `ResponseAs::text($response, 'OK')` | UTF-8 plain text |
| `ResponseAs::html($response, '<h1>Hello</h1>')` | UTF-8 rendered HTML |
| `ResponseAs::redirect($response, '/todos/1', status: 303)` | Empty redirect with a `Location` header |
| `ResponseAs::noContent($response)` | Empty HTTP 204 response |

Each helper returns a response with a fresh body stream. The JSON, text, and
HTML helpers use the input response's status by default and reject statuses
that prohibit content. JSON encoding errors throw `JsonException`.

Redirects default to 302 and accept 301, 302, 303, 307, and 308. The location
can be a string or a PSR-7 `UriInterface`. Empty locations and locations
containing spaces or control characters are rejected.

The helpers clear `Content-Length`, `Content-Encoding`, `Content-Range`,
`Transfer-Encoding`, and `Trailer` when replacing a body. Headers such as
`Set-Cookie` remain available on the returned response.

## Concurrent requests

Use non-blocking clients for I/O on the event loop. Start independent operations
with `Amp\async()` and join their futures with `Amp\Future\await()`. The bridge
integration tests exercise overlapping operations within one request. Apply
timeouts and cancellation at I/O boundaries. Blocking clients stall the event
loop. Offload blocking calls or CPU-bound work with `amphp/parallel` when
appropriate.

Keep user data and request state in local variables or PSR-7 attributes. The
application and its services can handle overlapping requests in the same process.

## Server options

`AmphpServerFactory::create()` builds a direct-access server: 1000 connections,
10 connections per client IP (loopback excluded), 1000 concurrent requests,
compression on. Use `createWithOptions()` with `ServerOptions` to change this.

```php
use Amp\Http\Server\Response;
use Rogervila\SlimAmphpBridge\Bridge\AmphpServerFactory;
use Rogervila\SlimAmphpBridge\Bridge\ServerOptions;

$server = AmphpServerFactory::createWithOptions(
    $applicationFactory,
    '0.0.0.0',
    8080,
    new ServerOptions(
        connectionLimitPerIp: null,   // behind a load balancer
        concurrencyLimit: null,
        compression: false,
        bodySizeLimit: 4 * 1024 * 1024,
        // serverSocketFactory: Amp\Cluster\Cluster::getServerSocketFactory(),
        // errorHandler: new MyErrorHandler(),
        // middleware: [new MyMiddleware()],
        fallbackResponse: static fn (Throwable $e): Response => new Response(
            500,
            ['Content-Type' => 'text/xml'],
            '<error/>',
        ),
    ),
    $logger,
);
```

Behind a load balancer every connection comes from the balancer address, so the
default per-IP limit caps the whole service. Set `connectionLimitPerIp: null`.

To build the `SocketHttpServer` yourself, expose it and pass it to
`AmphpServerFactory::fromSocketHttpServer($server, $applicationFactory, $logger)`.
`SlimAmphpBridge` also accepts an optional fallback response closure, and
`AmphpServer` an optional `Amp\Http\Server\ErrorHandler`.

## Platform kit (optional)

The bridge alone is enough to serve a Slim app. The `Rogervila\SlimAmphpBridge\*`
platform namespaces add what a long-running production service usually needs:
typed environment configuration, a multi-worker runtime with graceful shutdown,
request middleware, health and metrics endpoints, MySQL pools, an outbound HTTP
client, caches, structured logging, (compiled) PHP-DI wiring and test helpers.
Everything is opt-in: no platform class is loaded unless you use it, and each
feature needs only its own suggested package.

| Feature | Namespace / class | Install |
| --- | --- | --- |
| Configuration from the environment | `Config\Env`, `Config\EnvSettings`, `Config\PlatformSettings` | nothing extra |
| `.env` file for local development | `Runtime\Runtime::loadDotenv()` | `vlucas/phpdotenv` |
| Multi-worker server, graceful shutdown | `Server\ClusterServerFactory`, `Runtime\Runtime` | `amphp/cluster` |
| Request middleware | `Middleware\*` | nothing extra |
| Health and metrics endpoints | `Health\*` | nothing extra (`amphp/mysql` for the database probes) |
| MySQL pools | `Database\*` | `amphp/mysql` |
| Outbound HTTP client | `HttpClient\HttpClientFactory` | `amphp/http-client` |
| Caches | `Cache\CacheFactory` | `amphp/cache` |
| Logging | `Logging\LoggerFactory` | `monolog/monolog`, `amphp/log` (`amphp/cluster` in workers) |
| Container wiring | `Container\*`, `App\SlimApplicationFactory` | `php-di/php-di` |
| Test helpers | `Testing\*` | `phpunit/phpunit` (dev) |
| Load generator | `vendor/bin/slim-amphp-load` | `amphp/http-client` (dev) |

A typical service installs all of them:

```sh
composer require rogervila/slim-amphp-bridge amphp/cluster amphp/mysql amphp/http-client \
  amphp/cache amphp/log monolog/monolog php-di/php-di vlucas/phpdotenv
```

### Entry point

One script runs standalone (`php public/index.php [port]`) and as a cluster
worker. The [platform example](examples/platform/public/index.php) is a complete
service:

```php
use Rogervila\SlimAmphpBridge\Config\Env;
use Rogervila\SlimAmphpBridge\Config\EnvSettings;
use Rogervila\SlimAmphpBridge\Container\ContainerFactory;
use Rogervila\SlimAmphpBridge\Container\PlatformDefinitions;
use Rogervila\SlimAmphpBridge\Runtime\Runtime;

require __DIR__ . '/../vendor/autoload.php';

$root = dirname(__DIR__);
Runtime::loadDotenv($root); // optional; real environment variables win

$env = Env::fromGlobals()->withDefaults(['APP_TIMEZONE' => 'Europe/Berlin']);
$platform = EnvSettings::platform($env, databases: [
    'main' => EnvSettings::database($env, 'DB_MAIN', 'app'),
]);

$container = ContainerFactory::create($platform, [
    PlatformDefinitions::definitions($root . '/config/routes.php'),
    $root . '/config/container.php', // your own definitions; may override any platform entry
]);

Runtime::serve($container, Runtime::portFromArgv());
```

The routes file returns a callable. Register the operational endpoints there:

```php
use Rogervila\SlimAmphpBridge\Health\HealthRoutes;
use Slim\App;

return static function (App $app): void {
    HealthRoutes::register($app); // /healthz, /readyz and /metrics
    $app->get('/hello/{name}', HelloHandler::class);
};
```

Run it from a checkout with `php examples/platform/public/index.php 8080`, then
open `http://127.0.0.1:8080/hello/demo`.

`Runtime::serve()` sets the PHP default time zone from `PlatformSettings`
(`APP_TIMEZONE`) when the container has it, resolves the optional warm-up
entries, builds the server through `ClusterServerFactory` and serves until
shutdown. It then closes the database pools and runs the optional shutdown
callbacks:

```php
Runtime::serve($container, $port, warmup: [TemplateCache::class], onShutdown: [$flushMetrics]);
```

### Configuration

`EnvSettings` reads these variables. `Env::withDefaults()` changes any default
without changing the code that reads it. Invalid values fail at boot with a
`Config\ConfigException` naming the variable; passwords become redacting
`Config\Secret` objects.

| Variable | Default | Meaning |
| --- | --- | --- |
| `APP_ENV` | `production` | `production`, `development` or `test` |
| `APP_DEBUG` | `true` unless production | error details in error responses |
| `APP_CACHE_DIR` | `var/cache` | compiled container and other build artefacts |
| `APP_COMPILE_CONTAINER` | `true` in production | compile the PHP-DI container into `APP_CACHE_DIR/container` |
| `APP_TIMEZONE` | `UTC` | PHP default time zone of every worker |
| `APP_HOST` | `0.0.0.0` | listen address |
| `APP_PORT` | `1337` | listen port (a numeric first script argument overrides it) |
| `APP_WORKERS` | CPU cores (`1` without `amphp/cluster`) | workers for the cluster entry point (pass them with `-w`) |
| `APP_CONNECTION_LIMIT` | `10000` | client connections per worker, `0` = unlimited |
| `APP_CONCURRENCY_LIMIT` | `1000` | in-flight requests per worker; over it: immediate `503`; `0` = off |
| `APP_BODY_SIZE_LIMIT` | `2097152` | max request body bytes |
| `APP_HEADER_SIZE_LIMIT` | `32768` | max request header bytes |
| `APP_COMPRESSION` | `false` | response compression (needs ext-zlib) |
| `APP_REQUEST_TIMEOUT` | `30` | per-request deadline in seconds |
| `TRUSTED_PROXIES` | none | comma-separated CIDRs whose `X-Forwarded-For` is trusted |
| `HTTP_MAX_CONNECTIONS` | `100` | outbound open connections per worker, idle keep-alive ones included |
| `HTTP_MAX_CONNECTIONS_PER_HOST` | `20` | outbound pooled connections per host |
| `HTTP_CONNECT_TIMEOUT` | `5` | outbound connect timeout in seconds |
| `HTTP_TRANSFER_TIMEOUT` | `30` | outbound whole-request timeout in seconds |
| `HTTP_INACTIVITY_TIMEOUT` | `30` | outbound inactivity timeout in seconds |
| `HTTP_IDLE_TIMEOUT` | `10` | seconds an idle keep-alive connection stays open (frees its `HTTP_MAX_CONNECTIONS` slot when closed) |
| `CACHE_TTL` | `3600` | seconds a cache entry stays fresh |
| `CACHE_SIZE_LIMIT` | `10000` | max entries per cache |
| `LOG_LEVEL` | `info` | PSR-3 level |
| `LOG_FORMAT` | `json` | `json` or `line` |
| `LOG_FILE` | none | daily-rotated log file base path (standalone only) |
| `LOG_RETENTION_DAYS` | `7` | rotated log files kept |
| `LOG_CHANNEL` | `app` | log channel name |
| `HEALTHZ_DB_CHECK` | `false` | `/healthz` pings `HEALTHZ_DB` |
| `HEALTHZ_DB` | none | logical database `/healthz` pings (required when the check is on) |
| `HEALTH_PROBE_TIMEOUT` | `2` | seconds each health or readiness ping may take |
| `HEALTH_CACHE_TTL` | `1` | seconds a `/healthz` or `/readyz` probe result is reused; `0` only shares a running probe |
| `METRICS_ENABLED` | `true` | expose `/metrics` (pass it to `HealthRoutes::register()`) |
| `METRICS_PREFIX` | `app` | Prometheus metric name prefix |
| `DB_SESSION_TIME_ZONE` | none | MySQL session `time_zone` for every database without its own |

Each database you pass to `EnvSettings::database($env, '<PREFIX>', $defaultSchema)`
reads its own variables:

| Variable | Default | Meaning |
| --- | --- | --- |
| `<PREFIX>_HOST` | required | server host |
| `<PREFIX>_USER` | required | user |
| `<PREFIX>_PASSWORD` | required | password (redacted in dumps and logs) |
| `<PREFIX>_PORT` | `3306` | server port |
| `<PREFIX>_SCHEMA` | `$defaultSchema` | schema the `{name}.` placeholder resolves to |
| `<PREFIX>_POOL_MAX` | `8` | pool size per worker |
| `<PREFIX>_POOL_IDLE` | `60` | seconds an idle connection is kept |
| `<PREFIX>_POOL_QUEUE` | `_POOL_MAX` x 4 | statements allowed to wait for a pooled connection per worker; more are rejected at once (`0` = reject when every connection is busy) |
| `<PREFIX>_MAX_EXECUTION_TIME` | none | session `max_execution_time` in milliseconds (MySQL aborts longer read-only `SELECT`s); unset keeps the server value |
| `<PREFIX>_CONNECT_TIMEOUT` | `3` | connect timeout in seconds |
| `<PREFIX>_CHARSET` | `utf8mb4` | connection charset |
| `<PREFIX>_COLLATION` | `utf8mb4_unicode_ci` | connection collation |
| `<PREFIX>_SQL_MODE` | `$defaultSqlMode` (null) | session `sql_mode`; unset keeps the server mode. An empty value counts as unset, so pass `$defaultSqlMode = ''` to clear the mode |
| `<PREFIX>_TIME_ZONE` | `DB_SESSION_TIME_ZONE` | session `time_zone`; unset keeps the server zone |

Applications with more settings compose `PlatformSettings` into their own
settings object and pass it to `ContainerFactory::create()` as a runtime value.

### Production runtime

Run one worker per CPU core under the `amphp/cluster` watcher:

```sh
vendor/bin/cluster -w 4 public/index.php
```

Workers share the listening socket; each builds its own container,
application, pools, HTTP client and caches, so nothing is shared between
workers. On `SIGTERM` or `SIGINT` the watcher stops the workers; each one stops
accepting connections, finishes the requests in flight, closes its database
pools and exits. Standalone, the same signals stop the process the same way.
Where signals are unsupported (Windows) the standalone server runs until the
process is stopped. See [docs/production.md](docs/production.md) for a
Dockerfile template and runtime tuning.

`ClusterServerFactory` adds these server middleware, outermost first:
forwarded-for (only with `TRUSTED_PROXIES`), the immediate-`503` concurrency
limit (`APP_CONCURRENCY_LIMIT`) and compression (`APP_COMPRESSION`). There is no
per-IP connection limit: behind a load balancer every client shares a few
addresses, so per-client limits belong in the balancer.

### Middleware

`App\SlimApplicationFactory` adds the PSR-15 middleware below around your
routes. The effective sequence, outermost first, is:

1. `Middleware\RequestIdMiddleware`: keeps a valid inbound `X-Request-Id` or
   generates one, stores it as the `request_id` attribute and echoes it.
2. `Middleware\AccessLogMiddleware`: one `request` log record per request with
   request id, method, path, final status, `client` and duration. `client` is
   the address from `X-Forwarded-For` when the peer is in `TRUSTED_PROXIES`,
   otherwise the peer address.
3. Slim's error middleware (details only when `APP_DEBUG` is on).
4. `Middleware\ErrorLoggingMiddleware`: logs 5xx and non-HTTP errors once
   through the PSR-3 logger, with the request id, and rethrows the original
   error.

Both logging middleware emit their records off the request fiber (queued on
the event loop), so a slow logger (for example cluster IPC under load) never
delays the response, and a logger that throws never fails the request.
5. `Middleware\DeadlineMiddleware`: a `Cancellation` attribute
   (`cancellation`) that expires after `APP_REQUEST_TIMEOUT`. Pass it to every
   outbound call.
6. Routing and your handler.

Without PHP-DI, add the same classes to any Slim app in that sequence.

### Health and metrics

`Health\HealthRoutes::register($app, $metrics)` adds:

- `GET /healthz`: liveness. `200 {"status":"ok"}`; with `HEALTHZ_DB_CHECK` it
  also pings `HEALTHZ_DB` and answers `500` with a sanitized message when the
  database is down (the cause is logged, never returned).
- `GET /readyz`: pings every distinct database pool concurrently, each bounded
  by `HEALTH_PROBE_TIMEOUT`. Logical databases that share a pool are pinged
  once and each reports its pool's result. `200` when all answer (and when
  there are none), otherwise `503` with the per-database result.
- `GET /metrics`: Prometheus text per worker, labelled with the worker id:
  `<prefix>_up`, `<prefix>_requests_in_flight`,
  `<prefix>_requests_rejected_total` and worker memory gauges.

The concurrency limiter never rejects these paths, so probes keep working under
load. Both probes are single flight per worker: concurrent requests share one
running probe and its result is reused for `HEALTH_CACHE_TTL` seconds, so a
flood of `/healthz` or `/readyz` requests sends at most one round of pings at a
time. A probe also stops waiting when the request deadline
(`APP_REQUEST_TIMEOUT`) expires.

Do not expose `/readyz` (or `/metrics`) publicly: its body names every logical
database you configured. Serve it only to the load balancer or orchestrator,
for example on an internal listener or behind a network policy.

### Database

`Database\ConnectionRegistry` lazily creates one bounded `amphp/mysql` pool per
server credential, not per schema: logical databases on the same server with
the same credential share a pool. Queries are schema-qualified with
`Database\SchemaMap` placeholders, so the schema name comes from configuration:

```php
$sql = $schemas->qualify('SELECT id, name FROM {main}.users WHERE id = ?');
// SELECT id, name FROM `app`.users WHERE id = ?
```

Only validated identifiers are interpolated. `Database\Db::execute()` and
`Db::query()` bound every statement by a `Cancellation` (for example the request
deadline), because the pool itself waits without a timeout. Pass the pool's
gate as well, so waiting for a connection is cancellable and bounded:

```php
$result = Db::execute(
    $registry->pool('main'),
    $sql,
    [$id],
    $request->getAttribute('cancellation'),
    $registry->gate('main'),
);
```

With the gate (`Database\PoolGate`, one per pool and worker):

- at most `<PREFIX>_POOL_MAX` statements run at once; callers wait at the gate,
  first come, first served, never inside the pool;
- a caller whose `Cancellation` fires leaves the queue at once, and its SQL is
  never sent; the `Cancellation` is checked again right before sending;
- when `<PREFIX>_POOL_QUEUE` callers already wait, the call fails at once with
  `Database\PoolQueueFullException` (map it to `503`);
- the slot is held until the result's rows are read or the result is dropped
  (a pooled result keeps its connection until then), so read or drop results
  promptly.

Without the gate a cancelled caller still returns at once, but its statement
waits in the pool and runs later. Once sent, a statement cannot be stopped from
the client; bound long `SELECT`s on the server with
`<PREFIX>_MAX_EXECUTION_TIME`.

Every new connection gets the configured charset and collation, plus `sql_mode`
when one is set; `Database\SessionConnector` also sets the session `time_zone`
and `max_execution_time` when configured, in one statement bounded by the
connect timeout.

### HTTP client

`HttpClient\HttpClientFactory` builds one shared `amphp/http-client` client per
worker (no automatic retries or redirects) with a per-host and a global
connection limit (`HttpClient\GlobalLimitConnectionFactory`). Its `request()`
method creates requests carrying the `HTTP_*` timeouts.

The global limit counts open connections, idle keep-alive ones included:
amphp gives no hook when a pooled connection turns idle or is reused, so a slot
is held until the connection closes. Idle connections close after
`HTTP_IDLE_TIMEOUT` seconds (between 1x and 1.5x that value), which frees their
slots. Size `HTTP_MAX_CONNECTIONS` at least `HTTP_MAX_CONNECTIONS_PER_HOST` x
the number of hosts you expect to call at the same time, or requests to one host
can wait for idle connections to another host to close. Pass the request
deadline to every call; independent calls can run concurrently with
`Amp\async()`.

### Cache

`Cache\CacheFactory::createLocal()` returns a bounded LRU `LocalCache`;
`createAtomic()` wraps one in an `AtomicCache`, so concurrent misses for one key
compute the value once. Caches are per worker; entries expire after
`CACHE_TTL`.

### Logging

`Logging\LoggerFactory::create()` builds a Monolog logger. Inside a cluster
worker records go to the watcher over IPC and the watcher writes them
(`vendor/bin/cluster --format json|line --file ...`), so workers never block on
a file write. Standalone they go to STDERR through a non-blocking stream, plus
the optional rotating `LOG_FILE`. Context values are made serializable for IPC
and `{placeholders}` in messages are interpolated.

### Container

`Container\ContainerFactory::create($platform, $definitions, $runtimeValues)`
builds a PHP-DI container with autowiring on and attributes off. Definitions are
file paths or arrays, added one after another. With `APP_COMPILE_CONTAINER` the container
is compiled into `APP_CACHE_DIR/container`. `PlatformSettings` and every
runtime value are set after the build and never compiled, so a container
compiled while building an image still uses the runtime environment. Keep
definitions compile-safe: `DI\autowire()`, `DI\get()` and
`DI\factory([Class::class, 'method'])`, no closures. Delete the compiled
container whenever the definitions change.

`Container\PlatformDefinitions::definitions($routesFile)` binds the logger,
application factory, clock, id generator, connection registry, schema map,
cache factory, HTTP client, concurrency limiter, deadline middleware, health
probes and handlers, metrics handler and `ClusterServerFactory`, plus the
settings sections. `Container\PlatformFactories` is the only code that reads
`PlatformSettings`; every other class takes just the values it needs and can be
built by hand.

### Testing kit

`Testing\*` helps application test suites:

- `FakeClock`, `FakeIdGenerator` and `FakeHttpClient` replace the clock, id
  generator and outbound client.
- `CallableRequestHandler` is a PSR-15 handler for middleware tests.
- `JsonAssert` and `XmlAssert` compare JSON and XML documents (canonical XML
  through `XmlCanonicalizer`).
- `EventLoopGuard` fails a test that leaves event-loop watchers behind.
- `DockerMysql` reads `TEST_DB_*` connection values for a disposable MySQL and
  refuses hosts other than local ones. It also refuses port 3306 on a loopback
  host (usually a real server or an SSH tunnel; pass `allowDefaultPort: true`
  to accept it) and the `mysql` service name unless it resolves to private or
  loopback addresses.

Run the database tests against the bundled disposable MySQL:

```sh
docker compose up -d --wait mysql
composer test:database
docker compose down
```

### Load testing

`vendor/bin/slim-amphp-load` is a load generator (closed model, or open model with `--rate`). See
[docs/load-testing.md](docs/load-testing.md).

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## Checks

```sh
composer validate --strict
composer test
composer analyse
composer style
```

GitHub Actions runs these checks on Ubuntu and Windows with PHP 8.2, 8.3, 8.4, 8.5 and 8.6,
and the database tests against a MySQL 8.0 service on Ubuntu.
`composer analyse` and `composer style` keep result caches in `var/cache/phpstan` and
`.php-cs-fixer.cache`; delete them to force a full run. CI caches them too, together with the
Composer downloads and the compiled PHP extensions.
