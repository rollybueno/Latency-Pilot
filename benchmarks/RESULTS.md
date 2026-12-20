# Benchmark results — 2026-12-20

Plan: `docs/07-benchmarking.md`. Raw data: `results-2026-12-20.csv`. Script: `run.sh`.

## Environment

* Latency Pilot 0.1.0 (packaged build), WordPress 7.2, PHP 8.5.4 (opcache on,
  `xdebug.mode=off`), MySQL 8.4, 24 cores, disposable sandbox database with
  ~23k existing transactions.
* PHP built-in server, `PHP_CLI_SERVER_WORKERS=8`; `ab -c 8`, 1,000 requests
  per run (500 for the HTTP page) after 200 warm-up requests, 3 rounds.
* Pages: a single page; `/wp-json/wp/v2/posts`; a page making 6 outbound calls
  (4 short-circuited with a 20 ms sleep, 1 refused connection, 1 non-blocking).

## Results (median of 3 runs; Δ vs plugin inactive)

| Page | Scenario | Req/s | Δ req/s | P50 ms | Δ P50 | P95 ms |
|---|---|---|---|---|---|---|
| page | inactive | 223.4 | — | 33 | — | 42 |
| page | defaults | 222.2 | −0.5 % | 35 | +1 | 40 |
| page | every request traced | 186.4 | −16.6 % | 37 | +4 | 46 |
| page | kill switch | 209.9 | −6.1 % | 36 | +3 | 45 |
| rest | inactive | 418.9 | — | 17 | — | 24 |
| rest | defaults | 383.6 | −8.4 % | 19 | +2 | 25 |
| rest | every request traced | 342.1 | −18.3 % | 22 | +5 | 28 |
| rest | kill switch | 382.3 | −8.7 % | 20 | +2 | 24 |
| http | inactive | 55.2 | — | 137 | — | 146 |
| http | defaults | 53.7 | −2.7 % | 142 | +4 | 148 |
| http | every request traced | 51.1 | −7.5 % | 144 | +7 | 152 |
| http | kill switch | 53.4 | −3.3 % | 138 | +1 | 272 |

0 failed requests across all 36 runs.

## Interpretation

* **Noise floor is large.** The kill switch returns before any code is loaded,
  so it should match "inactive", yet it differs by up to −8.7 % req/s and
  +3 ms P50. Differences of that size are not attributable to the plugin in
  this setup. Scenarios also ran in a fixed order each round, which can bias
  later scenarios.
* **Defaults** (100 % summaries, 1 % traces): within the noise floor on every
  page (+1 to +4 ms P50). The latency target (≤ 2 ms or ≤ 3 %, whichever is
  larger) is met or within noise; the ≤ 5 % throughput target is **not
  demonstrated** for the REST page (−8.4 %, indistinguishable from the kill
  switch's −8.7 %).
* **Every request traced** (worst case, not a recommended setting): a clear
  cost of +4–7 ms P50 and −7 to −18 % throughput, from span serialization and
  the extra multi-row INSERT per request.
* Memory overhead was not measured in this run.

## Next steps

* Randomize scenario order, increase rounds, and measure under PHP-FPM + nginx
  on staging hardware to bring the noise floor below the targets.
* Measure per-request peak memory with and without the plugin.

## Performance Insights (2026-12-20)

Engine runs (WP-CLI, sandbox; see `docs/08-insights.md`):

| Data in 24 h window | Duration | Queries | Memory added |
|---|---|---|---|
| 41.7k transactions | ~250 ms (3 runs: 254/247/246) | 62–71 | +12.0 MB |
| 342k transactions, 1,539 names, 354k HTTP calls | 0.9–1.1 s (3 runs: 1140/1039/905) | 245 | +22.9 MB |

Front end after adding Insights (3 interleaved rounds, ab -n 1000 -c 8,
median): page 211.3 → 216.4 req/s (+2.4 %), REST 392.0 → 376.1 req/s
(−4.1 %), P50 within ±1 ms of plugin-inactive. Both within this setup's
noise floor (±9 %, see above).

`SAVEQUERIES`-only query summary (per request, 30 runs each): 30 queries
0.08 ms, 100 queries 0.27 ms, 500 queries 1.32 ms, 2,000 queries (cap) 5.24 ms
median.

The existing aggregator processed a 600k-row backlog at ~2,400 rows/s
(4 min 9 s); sites sustaining more sampled requests than that should lower the
sample rate.
