# Load testing

`vendor/bin/slim-amphp-load` (from `bin/slim-amphp-load` in this repository) is an HTTP load
generator built on AmpPHP and `amphp/http-client`, with two models:

- **Closed model** (default): each virtual user sends its next request as soon as the previous
  answer arrives. Concurrency is bounded (1..1024 virtual users, one keep-alive connection each).
  Simple, but a slow server also slows the arrival rate, so latency percentiles look better than
  what users would see (coordinated omission).
- **Open model** (`--rate=N`): request i is scheduled at `start + i / N` whatever the server does,
  and its latency is measured from that scheduled time, not from the moment it was actually sent.
  Queueing (in the server or in the generator) therefore shows up in the latency. `--concurrency`
  is then a cap on requests in flight (default 1024); when it is reached the next send waits, and
  the wait counts in its latency.

It prints the mode, the warm-up, requests per second, mean/p50/p95/p99/max latency, a status
histogram, the error count, errors by exception class and the answers that arrived after the stop
signal.

`amphp/http-client` is an optional dependency of this package: install it
(`composer require --dev amphp/http-client`) before using the tool.

Run the generator on the same host as the server only for relative numbers; for absolute numbers
use a separate machine. Always target a server you started yourself, never a production host.

## Options

```
--url=URL  --method=VERB  --body-file=PATH  --header="Name: value" (repeatable)
--concurrency=N (default 16; with --rate the in-flight cap, default 1024)
--duration=SECONDS (default 10)  --requests=N  --rate=N
--warmup=N[s|r]  --timeout=SECONDS (default 10)
```

- `--requests=N` sends exactly N measured requests instead of running for a duration.
- `--warmup` runs an unmeasured warm-up in the same mode first. A bare number means seconds for
  timed runs (default `2`) and requests for `--requests` runs (default `min(100, concurrency)`);
  a `s` or `r` suffix forces the unit; `0` disables it.
- `--timeout` bounds each request as a whole (one cancellation covers sending, the response and
  the body) and also sets the TCP connect, TLS handshake, transfer and inactivity timeouts.
- Timed runs stop the clock at the stop signal: requests still in flight then are drained but not
  measured, and are reported as `drained`. Request-budget runs stop the clock at the last answer.
- Errors are counted by exception class (at most 20 classes; the rest are grouped as `other`).
  The first error message is printed too.

The method defaults to `GET`, or `POST` when `--body-file` is given.

Exit codes: `0` the run completed (inspect the status histogram and error count), `1` no request
completed, `2` usage error.

## Against one worker (standalone)

```bash
php examples/public/index.php 18091 &
vendor/bin/slim-amphp-load --url=http://127.0.0.1:18091/ --concurrency=32 --duration=10
```

A fixed-rate (open model) run at 2000 requests per second:

```bash
vendor/bin/slim-amphp-load --url=http://127.0.0.1:18091/ --rate=2000 --duration=30
```

A POST with a body and headers:

```bash
vendor/bin/slim-amphp-load \
  --url=http://127.0.0.1:18091/items \
  --body-file=request.json \
  --header="Content-Type: application/json" --concurrency=32 --duration=10
```

## Against a cluster (N workers)

```bash
vendor/bin/cluster -w 4 public/index.php &
```

Then use the same commands with the cluster port.

## With oha or k6 (if installed)

```bash
oha -z 10s -c 32 http://127.0.0.1:18091/
oha -z 10s -c 32 -m POST -T 'application/json' -D request.json http://127.0.0.1:18091/items
```

k6 (`k6 run script.js`):

```js
import http from 'k6/http';
import { open } from 'k6';
const body = open('./request.json');
export const options = { vus: 32, duration: '10s' };
export default function () {
  http.post('http://127.0.0.1:18091/items', body,
    { headers: { 'Content-Type': 'application/json' } });
}
```
