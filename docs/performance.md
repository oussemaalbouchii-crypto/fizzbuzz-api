# Performance and capacity

Measurements of the production image on one developer machine. They show where the limits are; they are not a benchmark.

## Method

- Production image, 8 PHP threads, rate limit raised.
- Container limits at the time: 256 MiB of memory and 200 processes and threads. They are now 384 MiB and 2048; the load test was not repeated with the new values.
- `oha` as load generator, in a container on the same 12-core machine, so it shares the CPU with the application and the database.
- 20 seconds per scenario (10 for `/stats` and `/health`), the same parameters in every request unless noted.

## Results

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

- In the runs reported in this table, no request was answered with an error and no connection was refused. The requests still in flight when the generator stopped were aborted by it.
- The `limit=100`, 1000 connections row comes from a rerun. In the full run the container restarted during that scenario: under the limit of 200 processes and threads, the web server could not create a thread. The row is one of the reruns of that scenario that went through, and the limit is now 2048 (see [Concurrent connections](#concurrent-connections)).
- The hit counters matched the responses: 18047 hits for 18045 `200` responses over the three `limit=10000` scenarios, and 7075 for 7074 with a varying `limit`. The extra hits are far fewer than the requests the generator aborted.
- The application container used about 5.6 CPU cores and peaked at 228 MiB, with 1000 connections at `limit=10000`.

## Throughput: one database connection per request

Throughput is about the same on every endpoint and size (`limit=10000` at 1000 connections is the exception) because it is bounded by opening and authenticating one PostgreSQL connection per request. A single `/fizzbuzz` answers in about 2.5 ms.

Persistent connections were measured and rejected. In a separate experiment, `/fizzbuzz` went from 335 to 672 requests per second at 8 connections, and `/health` from 289 to 3788, but a query on a reused connection to a frozen database never times out, and every thread ended up waiting.

If throughput matters, the next step is a connection pooler with a query timeout, such as PgBouncer. It should give both (not measured), provided that the application keeps its connections to the pooler or that authenticating to it is cheap.

## Concurrent connections

Requests beyond the 8 threads wait in a queue. Each one holds memory, and the web server creates more threads as the queue grows. Processes and threads of the container, sampled every 2 seconds (real peaks are higher):

| Connections | Processes and threads |
| --- | --- |
| 64 | 31 |
| 1000 | 219 |
| 3000 | 1161 |

- Under a limit of 200, the process could die (`pthread_create` failed) when 1000 or more connections arrived at once; at 1000 it did not every time. The limit is 2048.
- At 1000 connections requesting `/fizzbuzz` at `limit=100`, every connection is served, with a median of 2.9 s.
- At 3000 the container stayed at its memory limit of 256 MiB, with a median of 5 to 9 s: no restart and no out-of-memory kill in bursts of 10 and 30 seconds. Swap was not restricted, so this does not show that the load fits in 256 MiB of RAM. It was not measured with 384 MiB.

Nothing caps the waiting requests: a proxy in front must limit the connections per instance, or the queue wait must be bounded (FrankenPHP `max_wait_time`).

## Database outage

64 requests to `/fizzbuzz`, 32 at a time, on one instance:

| Database | Time for the 64 requests |
| --- | --- |
| Up | 0.3 s |
| Stopped | 1.0 s |
| Not answering | 2.0 s |

The slowest request takes about as long as the whole batch. Once the circuit is open, the 64 requests take 25 ms.

`DATABASE_CONNECT_TIMEOUT` bounds a connection attempt, nothing bounds a query on an open connection. A request caught mid-query when the database freezes holds its thread until the database resumes: in 8 freezes under load, 0 to 2 of the 8 threads were caught.

## Cost of one request

- At the default caps, the worst case (`limit=10000`, two strings of 32 emoji) takes about 25 ms of processing in Symfony, 8 MiB of PHP memory and a 2.5 MiB body.
- With `FIZZBUZZ_MAX_LIMIT=100000`, a request takes about 50 MiB and returns a 25 MiB body. The response is built in memory: much larger values would call for streaming it.
- Memory budget of the container: see `FRANKENPHP_NUM_THREADS` in [`.env`](../.env).

## Rate limit

- The limiter takes no lock: with a limit of 120 and 600 requests sent 8 at a time, up to 128 were accepted in the production stack.
- Its shared memory (32 MiB) holds about 80,000 clients. When it is full and nothing has expired, all counts restart from zero.
