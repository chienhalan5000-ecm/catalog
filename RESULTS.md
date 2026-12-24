# Results

Measured 2026-12-24 on the PC (16 vCPU, 15 GB RAM, Docker 29.8). Other agents used the machine at the same time, so times
and throughput are rough. Versions are the newest stable ones on that day, from Packagist, PECL, php.net and GitHub;
documentation was read in Context7 and in the installed source.

| PHP | Laravel | FrankenPHP | PostgreSQL | OpenTelemetry SDK / OTLP exporter | ext-protobuf | PHPUnit | Larastan | Pint | dbmate |
|---|---|---|---|---|---|---|---|---|---|
| 8.5.14 | 13.49.0 | 1.14.2 | 18.7 | 1.21.0 / 1.8.0 | 5.37.1 | 13.5.5 | 3.16.0 | 1.33.0 | 2.39.0 |

**PHP 8.5 and not 8.6.** Laravel 13 supports 8.6 (8.6.1 is of 2026-12-17), and ext-redis and ext-opentelemetry build on it.
The stable ext-rdkafka 6.0.5, of 2024-11-04, does not: `implicit declaration of function 'XtOffsetOf'`. The fix is merged there
but not released (issue 644). catalog will need this extension for `seller.events`.

## Tests

First run against a Laravel without this code: 24 tests, 23 failed (`Expected 202 but received 404`, no problem+json, the app
role may delete from `schema_migrations`, ...). The tests of the server process were written afterwards. Now:

    $ composer check
    PASS  34 files            (Pint)
    [OK] No errors            (PHPStan, level 8, also on the tests)
    OK (47 tests, 349 assertions)   Time: 00:21

The 47th test and its fix came after the review: a request without a database answers 503, before it was 500.

`composer audit`: no advisories. `actionlint` accepts `ci.yml`, and its commands ran on the PC in a clean copy. The outbox
migration contains `infra/relay/schema/outbox.sql` byte for byte.

**Do the tests notice a defect?** Eighteen were made on purpose, one at a time. Seventeen turned a test red: aggregate id from
the request, no row lock, event outside the transaction, unknown fields or query parameters accepted, broken JSON read as empty,
exception text sent to the client, query values in the log, sample route in production, `schema_migrations` writable, no down
migration, user agent in a span, no pause after a failed export, default export timeout, no connect timeout, secret in the
configuration, health check through PHP. Not noticed: a `grace_period` of 1 ms, because FrankenPHP waits for running PHP
threads anyway.

Real defects found by the tests: a missing `APP_ENV` stopped the process without any message; the first requests after a
collector failure waited a full second; FrankenPHP answered 503 and 400 in plain text.

## On the shared stack

    $ POST http://catalog:8080/dev/ping {"id":"54ff3a1d-..."}
    202 {"id":"54ff3a1d-bfd2-429f-a255-9dcb9985b644","version":2}

    outbox 2 | catalog.dev.pinged | 54ff3a1d-... | 2 | {"id": "54ff3a1d-...", "version": 2}
             | 00-6b074e1960b849d759cf3abe0882f9b6-551f89062eab1372-03

    $ GET http://jaeger:16686/api/traces/6b074e1960b849d759cf3abe0882f9b6
    551f89062eab1372 parent -                POST /dev/ping   8.6ms  http.request.method=POST http.route=/dev/ping
    ba89037cf32353c2 parent 551f89062eab1372 INSERT dev_ping  0.5ms  db.system.name=postgresql db.collection.name=dev_ping
    20977b5033a906c5 parent 551f89062eab1372 SELECT dev_ping  0.4ms
    d92a8176331fd346 parent 551f89062eab1372 UPDATE dev_ping  0.2ms
    f992e3a097e5b134 parent 551f89062eab1372 INSERT outbox    0.5ms

The last byte of the `traceparent` is 03: sampled, and a random trace id (W3C Trace Context level 2). The collector removed no
attribute. This Jaeger address shows the status code as `http.status_code`; the service sends `http.response.status_code`.

200 parallel pings of one new id: 200 answers 202, slowest 0.7 s. In the outbox, ordered by `id`:

     events | distinct_versions | min | max | out_of_order | row_version
        200 |               200 |   1 | 200 |            0 |         200

| Measured | Value |
|---|---|
| Image | 291 MB on disk: 87 MB FrankenPHP and PHP, 72 MB libraries, 29 MB `vendor`; migration image 136 MB |
| Start until healthy | 1.2 s, with one health check per second |
| `up --build --wait` after the PHP extensions are built | 8 to 16 s |
| Memory (`docker stats`), limit 256 MiB | 25 MiB before the first request, 65 MiB after 200 pings |
| CPU, idle, with the health check that starts a PHP process every 10 s | 255 ms in 60 s, 0.4 % of one core |
| `docker stop` | 0.25 s, exit code 0; a running request is finished first |
| Ping, 2 CPUs, tracing on | 220 to 285 requests per second with 5 clients; median 8 ms with one client |
| First request after a start | 0.2 s, while PHP compiles the code |

## Which server

The same application, 5 processes or threads, 2 CPUs, 256 MB, uid 10001, read-only, no capabilities. Pings per second with 5
clients, before the exporter was tuned:

| | php-fpm + nginx | FrankenPHP classic | FrankenPHP + Octane |
|---|---|---|---|
| Pings per second | 173 | 160 | 353 |
| Median with 1 client | 9.2 ms | 10.0 ms | 3.0 ms |
| `/healthz` through Laravel, per second | 570 | 489 | 2490 |
| Memory idle / after load | 45 / 49 MiB | 54 / 62 MiB | 87 / 107 MiB |
| Images | 217 + 103 MB, with shell | 290 MB, no shell | 291 MB, no shell |
| Containers | 2 | 1 | 1 |
| Bob sees after 12 requests of Alice | nothing | nothing | Alice in static variables, in `ini_set` and in the settings of the database session |
| Database frozen while idle (`docker pause`) | 500 after 2 s | 500 after 2 s | a thread with an open connection hangs until the database is back |
| Database frozen during a query | killed after 10 s, HTML 502 | 500 when the database is back | same |
| One step allocates more than the hard memory limit | that request gets 502, others go on | **the process ends, all running requests are lost** | same |
| SIGTERM during a request | finished, exit 0 | finished, exit 0 | finished |
| Database host gone during a query (packets dropped) | not tried | 500 after 11.3 s, by TCP keepalive | not tried |
| Extra needs | second image and its error pages in HTML | none | the package, and an `APP_KEY` secret for encryption nobody uses |

**FrankenPHP in classic mode.** Every request starts from zero, which matters most in `seller`, where a value left from another
shop would be a security hole. One container and one process are simpler than two, and all answers can be JSON. It costs two to
three times the CPU of Octane. If the CPU or the 6 ms ever matter, Octane is a package, a `worker` line in the Caddyfile, an
`APP_KEY` and a review of all static state. RoadRunner and Swoole were not tried: they are Octane too, with the same state.

What was done about the weak points:

- The hard memory limit is six times `memory_limit` instead of twice. A request takes 4 MB of the 32 MB. The case remains.
- A request that finds no free thread within 3 s gets 503. Without a limit it would wait in line.
- **A client that sends its body slowly holds a thread**; five of them blocked the service until `read_body` ended it, now
  after 3 s. nginx would collect the body first. The service must stay behind the BFF.
- The Docker image of FrankenPHP does not start with `no-new-privileges`, because the binary has a file capability.
  `setcap -r` in the Dockerfile removes it.
- The Debian image of PHP contains a compiler, so the final image starts from distroless, as FrankenPHP documents.

**No config or route cache.** It gave 2 and 14 % in two runs, would freeze `APP_ENV` in the image, and `config:cache` writes
every setting to a file. The database URL is read when connecting and is not in the configuration at all.

## Tracing

Pings per second, FrankenPHP classic, 5 clients, 2 CPUs:

| | per second | |
|---|---|---|
| no spans | 314 | |
| spans, not sent | 263 | |
| **manual spans, ext-protobuf** | 261 | chosen: 5 spans |
| manual spans, own exporter with `json_encode`, 40 lines | 298 | more code to own |
| manual spans, protobuf in PHP | 174 | |
| ext-opentelemetry with the Laravel and PDO packages | 70 | 22 spans |

The automatic packages also record `url.full`, `client.address`, `user_agent.original`, `db.query.text`, and `exception.message`,
which the platform forbids. Manual spans are about 100 lines. They do not show connecting, `COMMIT` or a failed query; the
request span is then an error and the log has the SQLSTATE.

Spans are sent after the client has its answer, but the thread is busy until they are sent. With the collector dropping
packets (`iptables -j DROP` in its network namespace):

| | |
|---|---|
| SDK defaults (10 s, 3 retries), 12 requests, 5 at a time | 5 answers, then 503 for the other 7: every thread waits |
| 0.5 s, no retry, 30 s pause after a failure: the same 12 requests | 12 answers, slowest 0.6 s |
| own settings, under load, first 5 s | 285 per second, slowest 0.54 s |
| next 5 s | 260 per second, slowest 58 ms |
| collector back, 32 s later, 50 pings | 48 traces arrive |

So one collector failure costs up to 5 requests half a second, and later one thread half a second every 30 s. Traces of the
pause are lost.

## PHPUnit, not Pest

Laravel's own skeleton uses PHPUnit. With Larastan it installs 29 packages against 45 with Pest. Tests run on PostgreSQL with
the real rights: they log in as superuser and switch with `SET SESSION AUTHORIZATION catalog_app`, so the transaction of a test
can be rolled back and the test can still look into `outbox`.

## Trial: queues and Horizon on redis-state

Not in the skeleton. Horizon 5.52.0 with phpredis 6.4.0 and predis 3.8.2, as Redis user `catalog`, prefix `catalog:`; the user
may not use `SCAN`, `KEYS`, `RANDOMKEY` and the dangerous commands.

Works: dispatch, delay, retry with backoff, `queue:work`, `queue:monitor`, `queue:clear`, `queue:restart`, locks, throttling, the
Horizon process with its four workers (133 MiB), `horizon:status`, `snapshot`, `pause`, `clear`, `forget`, and the data of the
dashboard. The pages of the dashboard were not opened. SIGTERM during a job: the job ended, exit 0, 2.4 s.

| Does not work | phpredis | predis |
|---|---|---|
| `horizon:clear-metrics` (`SCAN`) | **says "cleared" and leaves the keys** | `NOPERM` |
| sizes and jobs over all queues, `allPendingJobs()` and similar (`KEYS`) | `TypeError` | `NOPERM` |
| `Cache::flush()` (`FLUSHDB`) | `NOPERM` | `NOPERM` |
| `Redis::keys()`, `Redis::scan()` | **return `false`, no exception** | `NOPERM` |

Nothing of this is needed to run jobs, so the rights can stay. Three settings are required: `HORIZON_PREFIX=catalog:horizon:`,
the prefix `catalog:` for Redis, and a cache store on Redis, because the worker reads its restart signal from the cache and the
framework default is a database table. Failed jobs need `failed.driver = null`, or a table through dbmate.

## Trial: a Kafka consumer in PHP (ADR 0009)

Not in the skeleton. Throwaway Kafka 4.4.0, SCRAM-SHA-512, ACLs as on the platform, group `catalog.worker`.

| | Version | Released |
|---|---|---|
| ext-rdkafka | 6.0.5 | 2024-11-04; the project is active, 7.0.0alpha1 exists |
| librdkafka, from Debian 13 | 2.8.0 | the newest is 2.16.0, of 2026-10-06 |
| mateusjunges/laravel-kafka | 3.0.0 | 2026-12-11, needs ext-rdkafka 6 |

    $builder = Kafka::consumer(['seller.events'], 'catalog.worker')
        ->withBrokers('kafka:9092')
        ->withSasl(username: 'catalog', password: $password, mechanism: 'SCRAM-SHA-512', securityProtocol: 'SASL_PLAINTEXT')
        ->withAutoCommit(false)
        ->withOptions(['auto.offset.reset' => 'earliest'])
        ->withHandler(function (ConsumerMessage $message, $consumer) { /* store */ $consumer->commit($message); });

    start partition=0 offset=0 key=shop-1 body={"shop_id":"9"} headers={"event_id":"0197a0e4-...","type":"seller.shop.approved",
      "version":"3","traceparent":"00-4bf9...-01","raw":"bytes:00ff01"}
    done offset=0

| Tried | Result |
|---|---|
| Header with the bytes 00 ff 01 | arrives unchanged, as a PHP string |
| `docker kill` during a handler | not committed; read again by a new consumer after 43 s, the default session timeout |
| SIGTERM during a 3 s handler | handler ends, offset committed, group left, exit 0 after 1.9 s; idle 0.3 s |
| Handler throws | the process ends with exit 1, nothing committed, the next start reads the same message |
| Body that is not JSON | the same |
| 4 retries with backoff, then `withDlq` and `skipFailedMessages` | 5 tries, copy in `catalog.dlq` with the original headers, goes on |
| Wrong password | logs the error and tries again for ever; the process does not end |
| Cost | 4 MB of image, 32 MiB of memory |

**It works and can be used.** What the first consumer has to add:

- The dead letter of the package names its headers `laravel-kafka::...` and copies the text of the exception. Our contract wants
  `dlq_reason` and never a quote, so publish the dead letter ourselves.
- With `skipFailedMessages` a database outage also ends in the dead letter topic after the retries. Use its closure to tell the two
  apart.
- librdkafka writes its own log lines, not JSON, unless a log callback is set.
- The package reads a restart signal from the cache, so it needs a cache store that exists.
- Its documentation in Context7 still shows the arguments of version 2 (`mechanisms`).

## Not proven

- The way through the relay and Kafka to a consumer: catalog is not in `relay-sources.json` yet. The rows wait in `outbox`.
- `ci.yml` has not run on GitHub.
- There is no limit for a database process that is frozen, not gone, while a query runs: that thread waits until it is back,
  and `docker stop` would then need SIGKILL.
- Long load, and memory over days. TLS to PostgreSQL. Uploads.
- Memory of many threads that all take their 32 MB.
