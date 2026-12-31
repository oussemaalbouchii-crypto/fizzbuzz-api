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

Errors are `application/problem+json` (RFC 9457); unknown paths answer `404`, methods other than `GET` and `HEAD` answer `405`. A `Host` header that is not a valid host name is answered `400` on every path, in plain text when the web server rejects it; a PHP fatal error also escapes this format. A `400` on the parameters lists every invalid one:

```bash
curl -g 'http://localhost:8080/fizzbuzz?int1=03&limit=10001&str1=fizz&str2[]=x'
```

```json
{"type":"about:blank","title":"Bad Request","status":400,"detail":"The query parameters are invalid.","errors":[{"field":"int1","message":"must be a positive integer, in digits only and without leading zero"},{"field":"int2","message":"is required"},{"field":"limit","message":"must be at most 10000"},{"field":"str2","message":"must be a string"}]}
```

Every response of the application carries `X-Request-Id` (yours if it is 1 to 128 characters of `A-Za-z0-9._-`, generated otherwise), which also appears in the log records of the request. `/fizzbuzz` and `/stats` send `RateLimit-Limit` and `RateLimit-Remaining`, and `429`, like the `503` of `/stats`, adds `Retry-After`.

Full contract: [openapi.yaml](openapi.yaml).

## Code structure

- `src/Domain`: the fizz-buzz generator and its input, without framework code.
- `src/Http`: controllers, query parser, error format, request id and rate limit.
- `src/Stats`: recording and reading the statistics, circuit breaker.
- `tests`: the same three folders, plus `Smoke` and `Support`.

## Configuration

Set these as environment variables of the host shell when you use Compose, for example `RATE_LIMIT_PER_MINUTE=600 make up`. Defaults are in `.env`, or in `compose.yaml` for `HTTP_PORT` and `POSTGRES_*`; the other variables of `.env` need no change. Inside the containers, `.env.local` does not override the variables that Compose forwards.

| Variable | Default | Meaning |
| --- | --- | --- |
| `APP_SECRET` | none | Symfony secret. Required by the production stack; development uses the value in `.env.dev`. |
| `FIZZBUZZ_MAX_LIMIT` | `10000` | Largest `limit`. Memory per request grows with it (see [Known limits](#known-limits-and-next-steps)). |
| `FIZZBUZZ_MAX_STRING_LENGTH` | `32` | Largest length of `str1` and `str2`, in characters. |
| `RATE_LIMIT_PER_MINUTE` | `120` | Requests per minute and client on `/fizzbuzz` and `/stats`, per instance. A positive integer; it cannot be turned off. `0`, a negative number or text makes `/fizzbuzz` and `/stats` answer `500`, with the variable named in the log, while `/health` stays `200`. |
| `TRUSTED_PROXIES` | `127.0.0.1` | Addresses or CIDR ranges whose `X-Forwarded-*` headers are trusted. |
| `FRANKENPHP_NUM_THREADS` | `8` | Requests served at the same time. |
| `DATABASE_CONNECT_TIMEOUT` | `2` | Seconds to wait for a database connection (libpq applies at least 2). `0` waits forever. |
| `DATABASE_RETRY_AFTER` | `5` | Seconds during which the database is left alone after it could not be reached (see [Design decisions](#design-decisions)). A positive integer. |
| `DATABASE_URL` | built by Compose | To set only when running without this Compose file. |
| `POSTGRES_PASSWORD` | `!ChangeMe!` | Required, with no default, by the production stack. Inserted as is into `DATABASE_URL`, so it must be URL-safe. |
| `POSTGRES_USER`, `POSTGRES_DB` | `app`, `app` | Database user and name. |
| `HTTP_PORT` | `8080` | Host port of the application. |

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
| `make up`, `down`, `reset` | Start the stack (rebuilding if needed), stop it, stop it and delete the database |
| `make logs`, `sh`, `migrate` | Follow the logs, open a shell in the app container, apply the migrations |
| `make composer c="require foo/bar"` | Run Composer |
| `make test`, `qa`, `fix` | Run the tests (separate database), the quality checks, the coding standard fixer |
| `make hooks`, `ci-setup` | Install the git hooks, or build and install dependencies without starting the stack |
| `make prod-build`, `prod-migrate` | Build the production image (`fizzbuzz-api:local`), build it and migrate |
| `make prod-smoke` | Start a throwaway production stack, check it, delete it |
| `make lint-docker`, `audit` | Lint the Dockerfile; audit the dependencies, the image and the Dockerfile (Composer, Trivy) |

**Quality gate.** [grumphp.yml](grumphp.yml) defines it once, for the pre-commit hook, `make qa` and CI: Composer validation, PHP CS Fixer, PHPStan at level `max` with strict rules, YAML lint, forbidden calls (`dump`, `die` and the like) and, on commit, Conventional Commits.

**Tests.** `make test` covers the generator, the parser, each endpoint and error format, the rate limiter, the circuit breaker, and the statistics repository against PostgreSQL, including processes recording the same new request at once.

**CI.** [ci.yml](.github/workflows/ci.yml) runs make targets only, on pull requests, pushes to `main`, manual dispatch and weekly (pinned versions also pin their vulnerabilities), in three parallel jobs: `make qa`; `make test`; `make lint-docker`, `make prod-smoke` and `make audit`.

`make prod-smoke` checks the UID, the read-only filesystem, that the code is not writable, the database connection, migrations, the answers of `/health`, `/fizzbuzz` and `/stats`, and that the rate limit returns `429`.

**Stack.** Symfony 7.4 LTS (security fixes until November 2029), PHP 8.5 (until December 2029), FrankenPHP 1.14.3 (web server and PHP in one process), PostgreSQL 18 (supported until November 2030), Doctrine DBAL 4 without ORM (the statistics need two SQL statements), APCu with Symfony RateLimiter (rate limit and circuit breaker state without another service). Images are pinned by tag and digest, PHP packages by `composer.lock`.

## Performance

A load test of the production image on one developer machine, not a benchmark:

- 317 to 354 requests per second per instance on every endpoint (227 at `limit=10000` with 1000 connections), bounded by opening one PostgreSQL connection per request;
- median latency 22 ms with 8 connections, 2.9 s with 1000;
- peak memory 228 MiB with up to 1000 connections, measured with a limit of 256 MiB that was then raised to 384 MiB.

Full table, method and capacity findings: [docs/performance.md](docs/performance.md).

## Design decisions

- **Strict validation, capped `limit`.** A value is accepted as written or rejected: `03` or `3.0` never become `3`, nor `1e3` `1000`. The cap bounds what one request can cost (at 10000, at worst about 25 ms, 8 MiB of memory and a 2.5 MiB body). Clients must send clean values and cannot ask for longer sequences.
- **One atomic upsert, no ORM.** A hit is one `INSERT … ON CONFLICT DO UPDATE`, so concurrent requests cannot lose counts and no explicit transaction or lock is needed. A test records one new request from 8 processes at once, and the SQL is specific to PostgreSQL.
- **Hash as primary key.** The key is the SHA-256 of the five typed parameters, stored beside them. A row is identified by 32 bytes whatever the string length, at the price of a key that means nothing to a human.
- **Statistics written after the response.** In production mode the client has the whole response before the database is touched, and a failed write cannot change it (in debug mode it waits). The thread stays busy until the write ends, and a failed write is logged or dropped, never retried.
- **Circuit breaker on the database.** A failed connection opens a circuit for `DATABASE_RETRY_AFTER` seconds, shared by the threads of the instance: `/stats` answers `503` with `Retry-After` and `/health` reports `down` without waiting. Without it, every request that needs the database would hold its thread for as long as the connection attempt lasts. Hits are dropped meanwhile, and statistics can stay unavailable for up to that delay after the database is back.
- **Only successful `GET /fizzbuzz` requests count.** Rejected queries were not served. `HEAD`, used by probes and link checkers, would distort the ranking.
- **No shared HTTP cache.** A sequence would cache well, but a cached response never reaches the application, so the statistics would be wrong. Every response is `no-store` and repeated requests are recomputed.
- **Health check stays `200` when the database is down.** `/fizzbuzz` does not need the database, so its outage must not take instances out of service. Monitoring has to read the body, or alert on the logged errors and warnings.
- **Per-instance, approximate rate limit.** A sliding window per IPv4 address or IPv6 /64, held in APCu shared memory, needs no extra service. It takes no lock, so slightly more than the limit can pass, and a restart resets the counts.
- **FrankenPHP, one container, classic mode.** There is no separate web server and process manager to configure and keep in step. Classic mode boots the application for each request, so no state leaks between requests, at the price of the speed of worker mode.
- **Explicit migrations.** Instances starting together would race to apply them. A deployment has one more step, and `/stats` answers `500` if it is skipped on an empty database.

## Known limits and next steps

- **The statistics table grows without bound.** Each distinct set of parameters adds a row. Next: a retention rule, or a periodic purge of rare entries.
- **Hits are lost during an outage.** While the database cannot be reached, hits are neither written nor replayed, and each retry makes the first requests wait until the connection is given up. A process that dies between response and write loses its hit too.
- **No statement timeout.** A request caught mid-query when the database freezes holds its thread until the database resumes.
- **A connection per request.** It bounds throughput, and persistent connections were rejected because a query on a frozen one never times out. Next, if throughput matters: a pooler with a query timeout, such as PgBouncer (not measured).
- **The connection queue is unbounded.** Requests beyond the 8 threads wait, each holding memory: 1000 concurrent connections are served in seconds, and at 3000 the load test stayed at the memory limit then in force (256 MiB). Next: limit connections per instance in a proxy, or set FrankenPHP `max_wait_time`.
- **The rate limit is local**, and `/health` is not rate limited. A global limit belongs to the gateway.
- **No authentication.** It was not requested.
- **Memory.** At the default settings, PHP, its shared memory and the web server add up to about 270 MiB at most, not counting queued connections (details in `.env`); the container is limited to 384 MiB. Raising `FIZZBUZZ_MAX_LIMIT` to 100000 takes a request to 50 MiB and a 25 MiB body.
