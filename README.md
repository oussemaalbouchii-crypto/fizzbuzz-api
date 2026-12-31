# FizzBuzz API

[![ci](https://github.com/oussemaalbouchii-crypto/fizzbuzz-api/actions/workflows/ci.yml/badge.svg)](https://github.com/oussemaalbouchii-crypto/fizzbuzz-api/actions/workflows/ci.yml)

A REST API that returns fizz-buzz sequences with your own divisors and words, and reports the request served most often.
Symfony 7.4, PHP 8.5, FrankenPHP and PostgreSQL 18.

## Quick start

You need Docker with Docker Compose 2.24.0 or later, and `make`. PHP and Composer run in containers. The first build needs network access.

```bash
make install
```

The API then listens on <http://localhost:8080>. For another port, pass `HTTP_PORT=8090` to `make install` and to every later command that starts the stack.

```bash
curl 'http://localhost:8080/fizzbuzz?int1=3&int2=5&limit=15&str1=fizz&str2=buzz'
```

```json
["1","2","fizz","4","buzz","fizz","7","8","fizz","buzz","11","fizz","13","14","fizzbuzz"]
```

```bash
curl 'http://localhost:8080/stats'
```

```json
{"request":{"int1":3,"int2":5,"limit":15,"str1":"fizz","str2":"buzz"},"hits":1}
```

## API

| Endpoint | Returns | Errors |
| --- | --- | --- |
| `GET /fizzbuzz` | The numbers from 1 to `limit`, multiples of `int1` replaced by `str1`, of `int2` by `str2`, of both by `str1str2` | `400`, `429`, `500` |
| `GET /stats` | The most served set of parameters and its hit count; `{"request":null,"hits":0}` before the first one | `400`, `429`, `500`, `503` |
| `GET /health` | `{"status":"ok","database":"up"}`, or `degraded` and `down` | `400` |

All five parameters of `/fizzbuzz` are required:

- `int1`, `int2`: positive integers, digits only, no leading zero;
- `limit`: the same, at most 10000;
- `str1`, `str2`: 1 to 32 characters of valid UTF-8, no control characters.

Integers above the 64-bit maximum are refused. Unknown parameters are ignored.

Errors are `application/problem+json` (RFC 9457); unknown paths answer `404`, other methods `405`. A `Host` header that is not a valid host name is answered `400` on every path, in plain text when the web server rejects it. A `400` on the parameters lists every invalid one:

```bash
curl -g 'http://localhost:8080/fizzbuzz?int1=03&limit=10001&str1=fizz&str2[]=x'
```

```json
{"type":"about:blank","title":"Bad Request","status":400,"detail":"The query parameters are invalid.","errors":[{"field":"int1","message":"must be a positive integer, in digits only and without leading zero"},{"field":"int2","message":"is required"},{"field":"limit","message":"must be at most 10000"},{"field":"str2","message":"must be a string"}]}
```

Every response carries `X-Request-Id` (yours if it is 1 to 128 characters of `A-Za-z0-9._-`, generated otherwise), which also appears in the log records of the request. `/fizzbuzz` and `/stats` send `RateLimit-Limit` and `RateLimit-Remaining`, and `429`, like the `503` of `/stats`, adds `Retry-After`.

Full contract: [openapi.yaml](openapi.yaml).

## Configuration

Set these as environment variables of the host shell when you use Compose, for example `RATE_LIMIT_PER_MINUTE=600 make up`. Defaults are in `.env`, or in `compose.yaml` for `HTTP_PORT` and `POSTGRES_*`. Inside the containers, `.env.local` does not override the variables that Compose forwards.

| Variable | Default | Meaning |
| --- | --- | --- |
| `APP_SECRET` | none | Symfony secret. Required by the production stack; development uses the value in `.env.dev`. |
| `FIZZBUZZ_MAX_LIMIT` | `10000` | Largest `limit`. Memory per request grows with it (see [Known limits](#known-limits-and-next-steps)). |
| `FIZZBUZZ_MAX_STRING_LENGTH` | `32` | Largest length of `str1` and `str2`, in characters. |
| `RATE_LIMIT_PER_MINUTE` | `120` | Requests per minute and client on `/fizzbuzz` and `/stats`, per instance. A positive integer; it cannot be turned off. |
| `TRUSTED_PROXIES` | `127.0.0.1` | Addresses or CIDR ranges whose `X-Forwarded-*` headers are trusted. |
| `FRANKENPHP_NUM_THREADS` | `8` | Requests served at the same time. |
| `DATABASE_CONNECT_TIMEOUT` | `2` | Seconds to wait for a database connection (libpq applies at least 2). `0` waits forever. |
| `DATABASE_RETRY_AFTER` | `5` | Seconds during which the database is left alone after it could not be reached (see [Design decisions](#design-decisions)). A positive integer. |
| `DATABASE_URL` | built by Compose | To set only when running without this Compose file. |
| `POSTGRES_PASSWORD` | `!ChangeMe!` | Required, with no default, by the production stack. Inserted as is into `DATABASE_URL`, so it must be URL-safe. |
| `POSTGRES_USER`, `POSTGRES_DB` | `app`, `app` | Database user and name. |
| `HTTP_PORT` | `8080` | Host port of the application. |

`.env` also holds `APP_ENV`, `APP_SHARE_DIR` and `DEFAULT_URI`, which need no change.

**Behind a reverse proxy, set `TRUSTED_PROXIES`** to the proxy's address as the application sees it, or all clients share one limit. Never list a range that clients connect from directly: they could forge their address.

## Running in production

`compose.prod.yaml` runs the production image as a separate Compose project (`fizzbuzz-api-prod`) with its own database volume. Stop the development stack first, or choose another `HTTP_PORT`.

```bash
export APP_SECRET="$(openssl rand -hex 32)"
export POSTGRES_PASSWORD="$(openssl rand -hex 32)"
make prod-migrate
docker compose -f compose.yaml -f compose.prod.yaml up -d --wait
curl 'http://localhost:8080/health'
docker compose -f compose.yaml -f compose.prod.yaml down
```

Generate both secrets once and store them; `openssl` is only an example, any random URL-safe value works. On later deployments export the stored values, since PostgreSQL applies the password only when the volume is first created.

`make prod-migrate` builds the image and applies the migrations. Run it on each deployment, before starting the new version: nothing migrates at start-up.

The application serves plain HTTP on port 8080, published on all host interfaces. Put it behind a TLS-terminating proxy or load balancer. Logs are JSON on stderr, access logs on stdout.

The image runs as UID 10001 on a root-owned, read-only application. Compose adds a read-only root filesystem, no Linux capabilities, `no-new-privileges` and memory and process limits.

## Development

| Command | Description |
| --- | --- |
| `make help` | List the targets (default) |
| `make install` | Build, install dependencies and git hooks, start the stack, migrate |
| `make up` / `make down` | Start the stack (rebuilding if needed) / stop it, keeping the database |
| `make reset` | Stop the stack and delete the database volume |
| `make logs` / `make sh` | Follow the logs / open a shell in the app container |
| `make composer c="require foo/bar"` | Run Composer |
| `make migrate` | Apply the database migrations |
| `make test` | Run the tests against a separate test database |
| `make qa` / `make fix` | Run the quality checks / fix the coding standard |
| `make hooks` | Install the git hooks |
| `make ci-setup` | Build and install dependencies without starting the stack |
| `make prod-build` | Build the production image (`fizzbuzz-api:local`) |
| `make prod-migrate` | Build it and migrate the production database |
| `make prod-smoke` | Start a throwaway production stack, check it, delete it |
| `make lint-docker` | Lint the Dockerfile with hadolint |
| `make audit` | `composer audit` (fails on any advisory), then Trivy on the production image (HIGH and CRITICAL with a fix) and on the Dockerfile (HIGH and CRITICAL) |

**Quality gate.** [grumphp.yml](grumphp.yml) defines it once, for the pre-commit hook, `make qa` and CI: Composer validation, PHP CS Fixer, PHPStan at level `max` with strict rules, YAML lint, forbidden calls (`dump`, `die` and the like) and, on commit, Conventional Commits.

**Tests.** `make test` covers the generator, the parser, each endpoint and error format, the rate limiter, the circuit breaker, and the statistics repository against PostgreSQL, including processes recording the same new request at once. Code is in `src/Domain` (no framework), `src/Http` and `src/Stats`.

**CI.** [ci.yml](.github/workflows/ci.yml) runs make targets only, on pull requests, pushes to `main`, manual dispatch and weekly (pinned versions also pin their vulnerabilities):

| Job | Targets |
| --- | --- |
| `quality` | `make ci-setup`, `make qa` |
| `tests` | `make ci-setup`, `make test` |
| `docker` | `make lint-docker`, `make prod-smoke`, `make audit` |

`make prod-smoke` checks the UID, the read-only filesystem, that the code is not writable, the database connection, migrations, the cache pool, the answers of `/health`, `/fizzbuzz` and `/stats`, and that the rate limit returns `429`.

**Stack.** Images are pinned by tag and digest, PHP packages by `composer.lock`.

| Component | Why |
| --- | --- |
| Symfony 7.4 LTS | Security fixes until November 2029 |
| PHP 8.5 | Newest version the pinned PHP CS Fixer supports |
| FrankenPHP 1.14.3 | Web server and PHP in one process |
| PostgreSQL 18 | Supported until November 2030 |
| Doctrine DBAL 4, no ORM | The statistics need two SQL statements |
| APCu, Symfony RateLimiter | Rate limit and circuit breaker state without another service |

## Performance

These numbers come from a load test of the production image with default settings on one developer machine; they are not a benchmark.

Method: production image, default settings (8 threads, 256 MiB), rate limit raised, `oha` as load generator in a container on the same 12-core machine (so it shares the CPU with the application), 20 seconds per scenario (10 for `/stats` and `/health`), the same parameters in every request unless noted.

| Scenario | Connections | Requests/s | Median | p99 |
| --- | --- | --- | --- | --- |
| `/fizzbuzz`, `limit=100` | 8 | 351 | 22 ms | 32 ms |
| `/fizzbuzz`, `limit=100` | 64 | 328 | 188 ms | 243 ms |
| `/fizzbuzz`, `limit=100` | 1000 | 336 | 2.9 s | 3.2 s |
| `/fizzbuzz`, `limit=10000` | 8 | 350 | 22 ms | 33 ms |
| `/fizzbuzz`, `limit=10000` | 64 | 325 | 197 ms | 243 ms |
| `/fizzbuzz`, `limit=10000` | 1000 | 227 | 2.9 s | 9.8 s |
| `/fizzbuzz`, `limit` varying (4920 distinct sets) | 64 | 354 | 177 ms | 222 ms |
| `/stats` | 64 | 317 | 193 ms | 257 ms |
| `/health` | 64 | 339 | 188 ms | 223 ms |

- No request failed and no error was logged in these scenarios, and the hit counters in the database matched the `200` responses received (18145 hits for 18136 responses, plus the requests still in flight when the generator stopped).
- The application container used about 5.6 CPU cores throughout and peaked at 228 MiB with 1000 connections at `limit=10000`.
- Throughput is about the same on every endpoint and size (`limit=10000` at 1000 connections is the exception) because it is bounded by opening and authenticating one PostgreSQL connection per request; a single `/fizzbuzz` answers in about 2.5 ms (see "A connection per request" under [Known limits](#known-limits-and-next-steps)).

## Design decisions

**Strict validation, capped `limit`.** A value is accepted as written or rejected: `03` or `3.0` never become `3`, nor `1e3` `1000`. The cap bounds what one request can cost: at 10000, the worst case (two 32-emoji strings) measured about 25 ms of processing in Symfony, 8 MiB of PHP memory and a 2.5 MiB body. The cost is that clients must send clean values and cannot ask for longer sequences.

**One atomic upsert, no ORM.** A hit is one `INSERT … ON CONFLICT DO UPDATE`, so concurrent requests cannot lose counts and no transaction or lock is needed. A test records one new request from 8 processes at once, and fails against a read-then-write version. The SQL is written for PostgreSQL.

**Hash as primary key.** The key is the SHA-256 of the five typed parameters, so a row is identified by 32 bytes whatever the string length. The parameters are stored beside it. The key means nothing to a human reading the table.

**Statistics written after the response.** In production mode the client gets the whole response before the database is touched, and a failed write cannot change it. The thread stays busy until the write ends, and a failed write is not retried. A write that cannot reach the database opens the circuit breaker; any other failed write is logged with its parameters. In debug mode the client waits for the write.

**Circuit breaker on the database.** A call that cannot reach the database opens a circuit for `DATABASE_RETRY_AFTER` seconds, shared by the threads of the instance: hits are not written, `/stats` answers `503` with `Retry-After`, `/health` reports `down`, none of them waiting for the database. The opening is logged at `error`; hits dropped afterwards are not logged, but each `503` of `/stats` is, at `error`, and a `/health` probe that finds the database unreachable logs a `warning`. Without it, every request that needs the database would hold its thread for as long as the connection attempt lasts. The cost is that hits are dropped, and that statistics can stay unavailable for up to that delay after the database is back.

**Only successful `GET /fizzbuzz` requests count.** Rejected queries are not requests that were served. `HEAD`, used by probes and link checkers, would distort the ranking.

**No shared HTTP cache.** A sequence depends only on its parameters and would cache well, but a cached response never reaches the application, so the statistics would be wrong. Every response is `no-store`, and repeated requests are recomputed.

**Health check stays `200` when the database is down.** `/fizzbuzz` does not need the database, so its outage must not take instances out of service. Monitoring has to read the body, or alert on the logged errors and warnings. While the circuit is open, `/health` answers `down` without querying.

**Per-instance, approximate rate limit.** A sliding window per IPv4 address or IPv6 /64, held in APCu shared memory, needs no extra service. It takes no lock: with a limit of 120 and 600 requests sent 8 at a time, up to 128 were accepted (measured in the production stack). Each instance counts on its own, and a restart resets the counts.

**FrankenPHP, one container, classic mode.** No separate web server and process manager to configure and keep in step. Classic mode boots the application for each request, so no state leaks between requests; worker mode would be faster and is not used.

**Explicit migrations.** Instances starting together would race to apply them. A deployment has one more step, and `/stats` answers `500` if it is skipped on an empty database.

## Known limits and next steps

- **The statistics table grows without bound.** Each distinct set of parameters adds a row. Next: a retention rule, or a periodic purge of rare entries.
- **One hot row.** All hits of a popular request update the same row, which serializes writes at very high rates. Next: batch or shard the counters.
- **A database outage costs a wait per retry.** `/fizzbuzz` responses stay correct. The first calls that fail wait for the connection to be given up, then database calls are skipped for `DATABASE_RETRY_AFTER` seconds, after which they are tried again. Measured with 64 requests to `/fizzbuzz`, 32 at a time, on one instance: 0.3 s with the database up, 1.0 s with it stopped, 2.0 s when it stops answering (the slowest request takes about the same); 25 ms once the circuit is open.
- **Hits are lost during an outage.** While the database cannot be reached, hits are dropped: they are neither replayed nor counted. A process that dies between response and write loses its hit too.
- **No statement timeout.** `DATABASE_CONNECT_TIMEOUT` bounds the connection, nothing bounds a query on an open one. A request caught mid-query when the database freezes holds its thread until the database resumes: in 8 freezes under load, 0 to 2 of the 8 threads were caught.
- **A connection per request.** Each request that touches the database opens and authenticates its own PostgreSQL connection, which bounds throughput on one instance to about 350 requests per second here (see [Performance](#performance)). Persistent connections were measured and rejected: in that experiment `/fizzbuzz` went from 335 to 672 requests per second at 8 connections, but a query on a reused connection to a frozen database never times out, and every thread ended up waiting. Next, if throughput matters: a connection pooler with a query timeout, such as PgBouncer, which should give both (not measured), provided that the application keeps its connections to the pooler or that authenticating to it is cheap.
- **Concurrent connections.** Requests beyond the 8 threads wait in a queue, each holding memory and a thread of the web server. Measured with `/fizzbuzz` at `limit=100`, on one instance with default limits: 1000 concurrent connections are served, with latency rising to seconds (median 2.9 s). At 3000 the container stays at its 256 MiB memory limit, with a median of 5 to 9 s: no restart and no out-of-memory kill in bursts of 10 and 30 seconds, but no headroom either. Nothing caps the waiting requests, so a proxy in front must limit the connections per instance, or the queue wait must be bounded (FrankenPHP `max_wait_time`).
- **The rate limit is local.** A global limit belongs to the gateway. The shared memory (32 MiB) holds about 80,000 clients (measured); when full and nothing has expired, all counts restart from zero.
- **`/health` is not rate limited**, and it queries the database unless the circuit is open.
- **No authentication.** It was not requested.
- **Image size.** 311 MB uncompressed on linux/amd64: FrankenPHP base 231 MB, a second copy of its binary (made by removing its file capability) 62 MB, extensions and Alpine upgrades 4 MB, application 14 MB.
- **Memory headroom.** In a load test of the production image with default settings and the rate limit raised (1000 concurrent connections requesting `limit=10000` for 20 seconds), the application container peaked at 228 MiB of its 256 MiB, with no restart and no out-of-memory kill. In the worst case the requests (64 MiB), opcache (128 MiB), APCu (32 MiB) and the server process (about 45 MiB) add up to about 270 MiB, more than the limit (details in `.env`). Raising `FIZZBUZZ_MAX_LIMIT` to 100000 takes a request to 50 MiB and a 25 MiB body.
- **Longer sequences.** The response is built in memory. If the cap had to reach millions, stream it.
