# Plumber vs Slim vs Flight, Anton Putra style

Prepared, not run yet. Modelled on [antonputra/tutorials](https://github.com/antonputra/tutorials), lesson 275
(Go vs Bun) and its siblings, scaled down from EKS to Docker Compose on one machine.

The three test users, the table layout and the ramp numbers come from
[antonputra/tutorials](https://github.com/antonputra/tutorials/tree/main/lessons/275), MIT License, Copyright (c)
2026 Anton Putra.

What his method measures that `bench/compare` doesn't: **where each framework starts to fail as load rises**. Clients
are added step by step until latency and errors climb. Prometheus and Grafana watch:

- throughput;
- p90 and p99 latency;
- availability;
- CPU and memory of the app container.

`bench/compare` measures fixed loads, one at a time.

| | Anton Putra (lesson 275) | here |
|---|---|---|
| platform | EKS, app and clients on dedicated nodes | Docker Compose, one machine |
| app limits | Kubernetes requests/limits | `cpus: 2`, `mem_limit: 512m` on the app (and on Postgres) |
| runtime | the language's own server | FrankenPHP 1 / PHP 8.5, worker mode, 4 workers |
| load | `quay.io/aputra/load-tester`, 1 → 1,000 clients, a stage every 15 s (30 s for test 2), 40 ms between a client's requests, 1 s timeout | k6 `ramping-vus` with the same numbers (`k6/test.js`); his image is closed source, k6 is open and pushes to the same Prometheus |
| test 1 | `GET /api/users`: three users as JSON | the same list, the same JSON |
| test 2 | `POST /api/users`: decode, `INSERT … RETURNING id` into Postgres | the same, through PDO with a prepared statement (identical in all three apps, `app/users.php`) |
| metrics | Prometheus + Grafana | Prometheus (cAdvisor, FrankenPHP metrics, k6 remote write) + Grafana, dashboard provisioned |

The apps (`app/plumber.php`, `app/slim.php`, `app/flight.php`) differ only in the framework:

- routing;
- body parsing;
- the JSON response.

Each worker opens one database connection at boot and prepares the insert once. That matches his Go app's pool, at one
connection per worker. The worker can be recycled after `MAX_REQUESTS` (default 0, never), so a slow leak shows as a
sawtooth in the memory graph.

## Run

```sh
cd bench/compare && composer install && cd ../putra   # the apps load bench/compare's vendor
./run.sh get      # test 1, each framework in turn, 60 s apart
./run.sh post     # test 2
open http://localhost:3000   # Grafana, dashboard "Plumber vs Slim vs Flight (Anton Putra style)"
docker compose down -v       # removes the Postgres data too
```

Knobs, as environment variables:

- `MAX_CLIENTS` (1000);
- `STAGE_S` (15, use 30 for `post` as he does);
- `APP_THREADS` (4);
- `MAX_REQUESTS` (0);
- `PAUSE_S` (60).

## Before the first run

- Don't run it alongside `bench/compare`: both load the same CPU.
- The k6 container runs on the same machine as the app, unlike his dedicated client nodes. Its CPU is capped at 4
  cores, but at the top of the ramp the client competes with the server. Read the knee of the curves (where p99 and
  errors turn up), not the absolute peak.
- Every image (`compose.yaml`, `Dockerfile`) is pinned by digest, so a moved tag can't change the numbers. To move
  one, pull the new tag and write its digest next to it: `docker image inspect --format '{{index .RepoDigests 0}}'
  <image>:<tag>`. cAdvisor on Docker Desktop for macOS sees the Linux VM's containers, which is what we want.
