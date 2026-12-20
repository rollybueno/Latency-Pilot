# Production performance benchmarking plan

## Questions to answer

1. What latency does Latency Pilot add to a typical request (median and P95)?
2. What does it cost in throughput under concurrency?
3. What is the cost of the expensive paths (trace retention, HTTP-heavy
   requests) separately from the common path?
4. Does the kill switch restore baseline?

## Targets (Phase 1)

| Metric | Target |
|---|---|
| Added median latency, default settings, page with ~30 queries | ≤ 2 ms or ≤ 3 %, whichever is larger |
| Added P95 latency | ≤ 5 % |
| Throughput reduction at concurrency 8 | ≤ 5 % |
| Added peak memory | ≤ 512 KB per request |
| Kill switch | Within measurement noise of plugin inactive |

Targets are hypotheses. Results that miss them are reported as misses.

## Method

* Dedicated sandbox install (separate database), opcache enabled, Xdebug off
  (`xdebug.mode=off`), `WP_DEBUG` off.
* Server: PHP built-in server with `PHP_CLI_SERVER_WORKERS` for concurrency
  (documented limitation: not PHP-FPM + nginx; numbers indicate relative
  overhead, not absolute production latency).
* Load: `ab -n 2000 -c 8` (after 200 warm-up requests) against:
  * a single post page,
  * a REST collection (`/wp-json/wp/v2/posts`),
  * a page that performs 3 outbound HTTP calls short-circuited locally
    (isolates our instrumentation from network variance).
* Scenarios, each run 3 times, interleaved to spread thermal/noise effects:
  1. Plugin inactive (baseline).
  2. Active, defaults (sample 100 %, trace sampling 1 %).
  3. Active, `trace_sample_rate = 1.0` (worst case: every request stores
     spans).
  4. Active with `LATENCY_PILOT_DISABLED` true.
* Report median of runs for mean, P50, P95 latency and requests/second, and
  the delta vs baseline with run-to-run spread.

## Production validation (after release candidate)

On a staging copy with production-like traffic replay (e.g. `goreplay` or
access-log replay with `siege`), compare PHP-FPM slow log counts, CPU per
request and DB QPS with the plugin on and off for one hour each.

Results are recorded in `benchmarks/RESULTS.md` with the exact commit,
environment and commands.
