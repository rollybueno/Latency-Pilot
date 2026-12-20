# Latency Pilot — Technical Architecture

Status: Phase 1 design, written before implementation. Sections marked
**(Phase N)** are designed but not yet implemented; see `06-roadmap.md`.

## 1. Purpose and non-goals

Latency Pilot is a self-hosted application performance monitor for WordPress. It
records a compact summary of real production requests continuously, keeps a
bounded set of detailed traces, and aggregates history so operators can answer
"what got slower, since when, and where is the time going?"

It is **not** a per-request debugging panel. Query Monitor already does that
well. Latency Pilot never renders output into the monitored page.

Non-goals:

* Full CPU profiling of every function by default (that needs an extension and
  is opt-in, Phase 4).
* Monitoring requests that never reach PHP (page caches and CDNs). These are
  reported as a coverage limitation, not estimated.
* Sending telemetry anywhere unless an administrator configures it.

## 2. Layering

```
 Instrumentation  ─►  Collection  ─►  Normalization/Redaction  ─►  Persistence  ─►  Aggregation  ─►  Query/REST  ─►  React UI
 (hooks, timers)      (Transaction,    (names, URLs, SQL,          (Writer           (cron/CLI        (read models)
                       Span buffer)     stack traces)               adapters)         rollups)
```

| Layer | Namespace | Responsibility | Runs in monitored request? |
|---|---|---|---|
| Bootstrap | `LatencyPilot\Plugin`, `LatencyPilot\Config` | Kill switch, settings, decides whether to instrument | yes |
| Instrumentation | `LatencyPilot\Instrumentation\*` | Attach to WordPress hooks, take timestamps, never throw | yes |
| Collection | `LatencyPilot\Collector\*` | In-memory `Transaction` + bounded `SpanBuffer` | yes |
| Normalization | `LatencyPilot\Normalizer\*`, `LatencyPilot\Privacy\Redactor` | Cardinality control, redaction | yes (at finalize) |
| Persistence | `LatencyPilot\Storage\*` | `Writer` interface, `DatabaseWriter` (default) | yes (shutdown) |
| Aggregation | `LatencyPilot\Aggregation\*` | Raw rows → minute/hour rollups with histograms | no (cron/CLI/admin) |
| Retention | `LatencyPilot\Storage\Retention` | Pruning, quota enforcement | no |
| Query | `LatencyPilot\Query\*` | Bounded read models for the API | no |
| Presentation | `LatencyPilot\Rest\*`, `assets/src` | REST controllers, React admin | no |

Each layer only depends on the layers to its left. The monitored request path
(bootstrap → instrumentation → collection → normalization → writer) has no
dependency on the query/aggregation/UI code, which is loaded lazily.

## 3. Request lifecycle

1. **Plugin file loads.** If `LATENCY_PILOT_DISABLED` is truthy, return immediately —
   no hooks, no autoloader. This is the emergency kill switch.
2. **Config** is read from one autoloaded option (`latency_pilot_settings`, < 2 KB, no
   telemetry). The circuit-breaker state lives in the same read.
3. **Exclusion check** (type disabled, path excluded, our own REST/admin page,
   our own WP-CLI commands, breaker open). Excluded requests attach no hooks.
4. **Start**: a `Transaction` is created. Its start time is
   `$_SERVER['REQUEST_TIME_FLOAT']` (set by the SAPI before any PHP runs), so the
   time spent before the plugin loaded is a *measured* phase span
   ("bootstrap before Latency Pilot loaded"), not a guess.
5. **Instrumentation** attaches hooks: lifecycle boundaries, HTTP API, REST
   dispatch, AJAX/admin-post action hooks, cron event boundaries, XML-RPC method.
6. **Shutdown**: a shutdown function registered at load runs *after*
   WordPress's own `shutdown` action. It finalizes: status code, fatal error
   detection, memory peak, query count, classification, normalization,
   redaction, sampling/retention decision, and hands a `TransactionRecord` to the
   `Writer`.
7. **Writer** persists in at most three multi-row `INSERT` statements
   (transaction summary, HTTP calls, spans). All of it is wrapped in
   `try/catch (\Throwable)` with `$wpdb` errors suppressed: **fail open**.

## 4. Sampling and retention (kept separate on purpose)

Two independent decisions:

* **Representative sampling** (`sample_rate`, default `1.0`). Decided at start
  with `mt_rand`. Sampled requests produce a summary row with
  `weight = 1 / sample_rate` and `in_sample = 1`. Only these rows feed
  aggregates, so historical statistics remain unbiased estimates.
* **Trace retention**. A detailed trace (spans) is kept when the request was
  slow (`>= slow_threshold_ms`), failed (5xx / fatal / uncaught exception), or
  won the `trace_sample_rate` lottery. It is subject to a global rate limit
  (`max_traces_per_minute`). A slow or failed request that was **not** in the
  representative sample is still stored, but with `in_sample = 0`, so it is
  visible as a trace yet excluded from every aggregate.

This is why the dashboard can show "P95 = 420 ms" from the sample *and* list
hundreds of 3-second traces without the latter inflating the former.

## 5. Bounded collection

| Limit | Default | Behaviour when hit |
|---|---|---|
| `max_spans` per transaction | 300 | Further spans are counted in `dropped_spans`, not stored |
| `max_stack_depth` | 12 frames | Trace truncated, flagged |
| `max_payload_bytes` | 256 KB | Span metadata dropped first, then spans; flagged |
| `max_traces_per_minute` | 30 | Trace not retained; summary row still written |
| `max_names_per_type` | 1,000 | Aggregator folds overflow names into `(other)` |
| Storage quota | 512 MB | Trace retention stops at 90 %, collection pauses at 100 % |

## 6. Failure handling (fail open)

* Every hook callback body is wrapped in `try/catch (\Throwable)`. A failure
  disables Latency Pilot for the remainder of that request (`Collector::abort()`).
* Writer failures increment a breaker counter. After `breaker_threshold`
  consecutive failures the breaker opens for `breaker_cooldown` seconds and the
  plugin stops instrumenting new requests (one autoloaded-option write, rare).
* `$wpdb->suppress_errors()` is restored to its prior value after writes.
* Our shutdown function never echoes, never changes headers, never calls
  `exit`, `fastcgi_finish_request()` or `set_error_handler()`.
* Phase 2 error monitoring will *chain* to the previous error handler and
  return its result, never replace it, and will not touch
  `WP_Fatal_Error_Handler` / recovery mode.

## 7. Storage

* Network-wide tables using `$wpdb->base_prefix` with a `blog_id` column.
  Rationale: one migration per network instead of per site, and network admins
  can compare sites. Site-level dashboards filter by `blog_id`.
* Raw summaries and detailed traces have short retention (defaults: 7 days and
  3 days). Rollups (`latency_pilot_metrics`) keep minute buckets for 2 days and hour
  buckets for 90 days.
* Percentiles come from mergeable log-scale histograms (base 1.1; the
  estimate is the bin's upper bound capped at the observed max, so it never
  understates and overstates by at most 10 %), so P95 over any time range is computed by merging buckets, not
  by averaging percentiles (which is mathematically wrong).
* The `Writer` interface (`write(TransactionRecord): void`) is the seam for a
  future spool-file or remote self-hosted collector adapter (Phase 5).

### Trade-off: synchronous DB write vs spool file

Default is a synchronous write at shutdown. Under PHP-FPM, shutdown work still
occupies the worker and, unless something called `fastcgi_finish_request()`,
delays connection close. A spool file would be faster per request but adds
filesystem permission, NFS, disk-full and web-exposure risks on managed hosts.
We measure the synchronous cost (see `07-benchmarking.md`) and keep the adapter
seam for a spool writer if measurements justify it.

## 8. Aggregation

`Aggregator::run()` is executed by WP-Cron (every minute), `wp latency-pilot aggregate`
(recommended with a real system cron) or opportunistically when an admin opens
the dashboard and data is stale. It:

1. Acquires `GET_LOCK('latency_pilot_aggregate', 0)` (skips if another run holds it).
2. Reads raw summary rows with `id > watermark` and inserted more than 10 s ago,
   ordered by id, in chunks of 2,000.
3. Builds per-bucket accumulators for dimensions `all`, `type`, `txn`,
   `http_host`, `http_endpoint`, `http_component`, for both 60 s and 3600 s
   buckets.
4. Merges with existing rollup rows (additive, so late rows are safe) and
   upserts.
5. Advances the watermark.

## 9. Security model

* Capabilities: `latency_pilot_view` (read dashboards) and `latency_pilot_manage` (settings,
  deployments, purge). Granted to `administrator` on activation; super admins
  pass implicitly.
* REST: every route has a `permission_callback`; cookie auth uses the
  `wp_rest` nonce supplied by `apiFetch`. All input goes through registered
  argument schemas; SQL uses `$wpdb->prepare()` with allow-listed
  identifiers for ORDER BY.
* Privacy: see `03-data-model.md` §Privacy. Nothing leaves the site.

## 10. Multisite

* Tables are network-wide; rows carry `blog_id`.
* The dashboard is a network-admin page on multisite and a site-admin page on
  single site. Site admins on multisite see only their `blog_id` when
  `allow_site_dashboards` is enabled.
* Migrations run once per network; `switch_to_blog()` is never needed in the
  hot path.

## 11. Centralized branding

Name, slug, option keys, table prefix, capability names, REST namespace and
cron hooks are defined once in `LatencyPilot\Meta`. The text domain must be a string
literal in each `__()` call for translation tooling, so renaming it is a
documented search-and-replace (`latency-pilot`).
