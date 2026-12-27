# Results

Since ECM-57 the technical code and its tests are in [nest-platform](https://github.com/chienhalan5000-ecm/nest-platform). Files named
below that are no longer here, such as `database.module.ts` and `test/outage.test.ts`, are there.

Measured 2026-12-24 on the PC (16 vCPU, 15 GB RAM, Docker 29.8), which other containers used at the same time, so times are
rough. The code is a copy of `pricing` at commit `a6dcb3a`, renamed, with one change (below). Versions, the choice of every
tool and the review of this shape are in `pricing/RESULTS.md` and were not repeated. `db/` is the one of the Laravel version,
byte for byte, because its migrations already ran on `catalog_db`; the types generated from it equal those of `pricing`.

## Tests

The tests came with the copy, so there was no red run against an empty application.

    $ npm run check
    Found 0 warnings and 0 errors.
    ℹ tests 39   ℹ pass 39   ℹ fail 0   ℹ duration_ms 28590

37 are from `pricing`, 2 are new. `npm audit`: 0 vulnerabilities.

**One change to the copy.** Nest accepts a form as well as JSON, and ignores a body of any other type. Compared with the Laravel
version, a ping sent as a form was stored and answered 202, a text body got 422, and `null` and `"x"`, which are JSON, got 400.
Both new tests were red (`202 !== 400`, `400 !== 422`). Now `main.ts` reads every body as JSON: not JSON is 400, JSON that is no
ping is 422. `pricing` has the same change since 2026-12-26 (ECM-53).

**Do the tests notice a defect?** Made on purpose, one at a time:

| Defect                                             | Result                                                         |
| -------------------------------------------------- | -------------------------------------------------------------- |
| event type `pricing.dev.pinged` in the service     | does not compile: `not assignable to type 'catalog.${string}'` |
| the same, with the type in `outbox.ts` changed too | red: stores the row and its event                              |
| aggregate id from the request instead of the row   | red: uses one aggregate id however the client writes the uuid  |
| event inserted outside the transaction             | red: gives parallel pings of one id versions without gaps      |
| only `application/json` is read, strictly          | red: both new tests                                            |
| unknown fields accepted                            | red: refuses unknown and wrong fields                          |
| `traceparent` missing in the generated types       | red: `database.types.ts` matches the migrations                |

The event outside the transaction is noticed only by the parallel test. "Stores nothing when the event
cannot be stored" stays green, because the failed insert still rolls the row back.

## On the shared stack

    $ POST http://catalog:8080/dev/ping {"id":"4b63c747-..."}
    202 {"id":"4b63c747-9a0d-4712-9163-e3fc8c319c53","version":2}

    outbox 408 | catalog.dev.pinged | 4b63c747-... | 2 | {"id": "4b63c747-...", "version": 2}
               | 00-c6e2032372c33a9d69c5e346a4019d57-f489ce4a4657b74a-01
               | created 09:14:05.413 | published 09:14:05.476

    $ GET http://jaeger:16686/api/traces/c6e2032372c33a9d69c5e346a4019d57
    f489ce4a4657b74a parent -                POST /dev/ping             2.9ms  http.request.method=POST http.route=/dev/ping
    ac2bde9ad1453f5c parent f489ce4a4657b74a pg-pool.connect            0.2ms
    2946ac6489cd162b parent f489ce4a4657b74a pg.query:BEGIN catalog_db  0.2ms
    0df648dedfb71f83 parent f489ce4a4657b74a pg.query:INSERT catalog_db 0.4ms
    d66e5e3b26c560a5 parent f489ce4a4657b74a pg.query:INSERT catalog_db 0.3ms
    fdca71ee30b318d1 parent f489ce4a4657b74a pg.query:COMMIT catalog_db 0.7ms

The relay was running and marked every event as published.

200 parallel pings of one new id: 200 answers 202 with 200 different versions, slowest 0.41 s. In the outbox, ordered by `id`:

     events | distinct_versions | min | max | out_of_order | row_version | published
        200 |               200 |   1 | 200 |            0 |         200 |       200

The Laravel numbers come from the RESULTS.md of commit `3bd3aac`: same machine, same day, same stack, same limits, but **not
measured side by side**.

| Measured                                            | NestJS                                                    | Laravel                         |
| --------------------------------------------------- | --------------------------------------------------------- | ------------------------------- |
| Image                                               | 319 MB                                                    | 291 MB                          |
| Migration image                                     | 136 MB                                                    | 136 MB                          |
| Process start until it listens                      | 0.5 s                                                     | not measured                    |
| Start until healthy, one check per second           | 1.2 s                                                     | 1.2 s                           |
| `up --build --wait`                                 | 11 s first, 6 s after a code change, 2.4 s unchanged      | 8 to 16 s                       |
| Memory after 5 minutes without pings, limit 256 MiB | 51 MiB                                                    | 25 MiB before the first request |
| Memory after the 200 pings                          | 63 MiB at once, 59 MiB after 3 minutes                    | 65 MiB                          |
| CPU, idle, with the health check every 10 s         | 0.29 s in 60 s (includes one start of Node.js to read it) | 0.26 s in 60 s                  |
| 200 parallel pings of one id, slowest               | 0.41 s                                                    | 0.7 s                           |
| `docker stop`                                       | 0.28 s, exit code 0                                       | 0.25 s, exit code 0             |

The limit stays 256 MiB: `pricing` was seen at 116 MiB, and a health check adds a second small process. No `/tmp` is needed.

## Outages, on a throwaway database

Eight pings of different ids at once, the built image, limits as in production:

| State                   | Pings                                         | `/readyz`     | `/healthz` |
| ----------------------- | --------------------------------------------- | ------------- | ---------- |
| normal                  | 202 in 36 to 62 ms                            | 200           | 200        |
| frozen (`docker pause`) | 503: three after 2 s, five after 6 s          | 503 after 1 s | 200        |
| running again           | 202 in 20 to 40 ms, no restart of the service | 200           | 200        |
| stopped                 | 503 in 21 to 49 ms                            | 503           | 200        |
| restarted               | 202 (three pings), no restart of the service  | not asked     | not asked  |

| State                                                   | Result                                                                                                                                          |
| ------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------- |
| row locked for 12 s, six pings of it                    | five get 500 after 5 s (PostgreSQL ends the statement), one 503 after 2 s (no free connection); `/healthz` 200 in 8 ms, `/readyz` 503 after 1 s |
| the same with one ping, and `docker stop`               | the ping gets its 500, stop after 5.1 s, exit code 0                                                                                            |
| collector drops packets, 300 pings one after another    | median 3.2 ms, slowest 39 ms                                                                                                                    |
| **the same, then `docker stop`**                        | **8.3 s, exit code 1**, log line `A request did not end in time`                                                                                |
| collector refuses connections, 300 pings, `docker stop` | 1.5 s, exit code 0                                                                                                                              |

The bold line was a fault that `pricing` shared. Fixed since, see the next section.

## A stop while the trace collector is away (2026-12-26, ECM-53)

300 pings (1,800 spans), then SIGTERM. Time of each step of `stop()` in `main.ts`:

| Collector               | Closing the application | Last traces, before | Exit code | Last traces, now | Exit code |
| ----------------------- | ----------------------- | ------------------- | --------- | ---------------- | --------- |
| works                   | 2 ms                    | 3 ms                | 0         | 4 ms             | 0         |
| refuses the connection  | 2 ms                    | 1.1 s               | 0         | 1.1 s            | 0         |
| takes it, never answers | 2 ms                    | 2.0 s               | 0         | 2.0 s            | 0         |
| packets dropped         | 4 ms                    | **cut at 8 s**      | **1**     | 2.0 s            | 0         |

The first explanation, groups of 512 spans that wait for each other, was wrong: on a stop the SDK sends all groups at once.
The time limit of the exporter (`timeoutMillis: 2000`) goes to `request.setTimeout()` of Node.js, and that clock starts when the
connection is open. Tried alone with the same kind of agent and a limit of 500 ms: 504 ms when the connection was taken. When the
connection never opened it did not fire at all; the attempt ended after 21 s on the network of the PC, and after 129 s against a
process with a full queue. So only a collector that cannot be reached held up the stop, also with 60 pings. `main.ts` now gives
the whole step 2 s, and ends with code 0 and a warning when something was not sent.

Tests in `test/shutdown.test.ts`, with a collector whose process hangs. Once its queue is full the kernel ignores new
connections, the same as a network that drops packets. Before the fix that test was red (`1 !== 0`). The one with a taken
connection already stopped in time. Defects made on purpose: a limit of 0 turns "sends every waiting trace" red, 4 s turns
"does not even take the connection" red.

Still open: a request that needs more than 6 s of the stop and a collector that is away, both at once, reach the limit of 8 s. Then
the exit code is 1 and the log line blames the request.

## Compared with the Laravel version

28 requests were sent to the Laravel container before it was replaced and to the new one afterwards. Same status for all inputs
that the contract names, apart from what follows.

**A Laravel test covered it, and the answer is different now:**

| Behaviour                                | Laravel                                                  | NestJS                                                                                  |
| ---------------------------------------- | -------------------------------------------------------- | --------------------------------------------------------------------------------------- |
| `GET /dev/ping` (wrong method)           | 405 with `Allow: POST`                                   | 404                                                                                     |
| `GET /..%2f..%2fetc/passwd`              | 400                                                      | 404                                                                                     |
| Text for an unknown field                | `version: The version field is prohibited.`              | `Unrecognized key: "version"`, without the prefix `version: `                           |
| `id` sent as query parameter, empty body | names the missing field and the parameter                | names only the parameter                                                                |
| All five workers or connections busy     | the next request, also `/readyz`, gets 503 after 3 s     | `/readyz` 503 after 1 s, a ping 503 after 2 s; what needs no database goes on           |
| Database spans                           | `INSERT dev_ping`, `SELECT dev_ping`, ... with the table | `pg.query:INSERT catalog_db`, without the table, but with connect, `BEGIN` and `COMMIT` |
| Attributes of the request span           | exactly three                                            | also `server.address`, `server.port` and names of attributes the collector removed      |
| Last byte of `traceparent`               | 01 or 03                                                 | 01                                                                                      |

**A Laravel test covered it, and no NestJS test does:**

- A failed request marks its span as an error. Not checked. An unknown path is not used as a span name: seen in Jaeger (`GET`).
- A collector that drops packets does not slow requests down. Measured once, see above.
- `/healthz` answers while all workers are busy, and a query that hangs during SIGTERM ends with 500 and exit code 0. Measured
  once. The NestJS test for a hanging request sends half a body and gets exit code 1 after 8 s.
- `APP_ENV` missing and `OTEL_EXPORTER_OTLP_ENDPOINT` missing stop the service. Checked by hand: exit code 1, one JSON line that
  names the setting.
- `/readyz` answers 200 with `APP_ENV=production` (checked by hand), and a 503 does not contain the address of the database (seen
  in the outage run).
- The text of a missing model stays inside, and `config:cache` holds no secret: both are about Laravel, nothing to compare.

**No Laravel test covered it, but the comparison showed it:**

| Request                                             | Laravel                                      | NestJS                                                                |
| --------------------------------------------------- | -------------------------------------------- | --------------------------------------------------------------------- |
| Body between 100 kB and 1 MB                        | read                                         | 413                                                                   |
| JSON with content type `text/plain`                 | 400                                          | read as JSON                                                          |
| Unknown query parameter on `/healthz` and `/readyz` | 200                                          | 422, as the contract says                                             |
| `POST /healthz`                                     | 200                                          | 404, **without `trace_id`**                                           |
| `GET /%zz`                                          | 400 in plain text                            | 400 as problem+json                                                   |
| `detail` of a 400 for the body                      | `The body is not JSON`                       | text of the parser, which quotes the first characters the client sent |
| Titles of 413 and 422                               | `Content Too Large`, `Unprocessable Content` | the older names `Payload Too Large`, `Unprocessable Entity`           |
| `Content-Type` of a 200                             | `application/json`                           | `application/json; charset=utf-8`                                     |

A 503 of `/readyz` has no `trace_id` in NestJS, because health checks are not traced. The Laravel code does not trace `/readyz`
either.

## Secret scan

The scan reads every commit, so the exception for a line of the deleted PHP tests has to stay. Betterleaks 2.0.3 with the flags of
`infra/ci/scan/scan.py`, in a throwaway clone with the new files committed: 1 finding without that entry
(`tests/TestDatabase.php:49`, commit `5b32073`), 0 with it.

## Not proven

- That a consumer reads `catalog.events`: the relay marked the events as published, but nobody read the topic.
- `ci.yml` and `security.yml` have not run on GitHub with this code. `ci.yml` is the file of `pricing`.
- Load, memory under load and over days, TLS to PostgreSQL, uploads.
- Whether NestJS or Laravel is faster: no side by side run, and throughput was not measured here.
