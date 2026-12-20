# Performance Insights Engine

A deterministic, rule-based analysis layer over the existing telemetry. It
never runs on monitored front-end requests, never contacts external services
and never changes the site.

## Audit: what was reused

| Need | Existing piece reused |
|---|---|
| Latency, error rate, volume, memory, DB-query counts, HTTP time per transaction | Hourly rollups (`txn`, `all` dimensions) with mergeable histograms and sample weights |
| External service latency and failures | Rollups `http_host`, `http_endpoint`, `http_component` |
| Recent raw samples, handler owners, fatal error locations | `transactions` / `http_calls` tables (indexed, short retention) |
| Example traces and exclusive span time | `spans` table, retained traces |
| Background execution, locking, budgets | WP-Cron schedules, `Storage\Lock`, existing aggregator |
| Retention | `Storage\Retention` (now also prunes closed findings) |
| REST, permissions, UI | `RestController`, `DataTable`, `StatTile`, `Badge`, router, transaction/service/trace views |

## Telemetry gaps and the minimal extensions made

| Gap | Extension | Cost |
|---|---|---|
| Rollups only had a combined "failure" count; 429 vs 5xx vs timeouts were not distinguishable | New rollup dimension `http_outcome` (host + endpoint + outcome class) in the existing aggregator | Background only |
| Cron event timing existed only in retained (≈1 %) traces | Compact per-event summary (`hook`, `us`, `component`, `last`) in the existing `meta` column of each wp-cron.php summary row | Cron requests only, ≤ 20 events |
| No per-query data | Query fingerprint summary from `$wpdb->queries`, **only when the site already defines SAVEQUERIES**; nothing new is collected otherwise | 0.08 ms at 30 queries, 0.27 ms at 100, 1.3 ms at 500, 5.2 ms at the 2,000-query cap (measured); negligible next to SAVEQUERIES' own cost |

No new hooks run on requests when SAVEQUERIES is off.

## Components

| Class | Responsibility |
|---|---|
| `Insights\Rule` | Rule definition: id, category, thresholds, `evaluate()` and `present()` |
| `Insights\Rules\*Rules` | Rule sets: HTTP, transactions, database, components, scheduled tasks |
| `Insights\Dataset` / `TelemetryDataset` | Bounded read-only access to rollups and recent samples, memoized per run |
| `Insights\Scoring` | Severity, confidence, priority, regression comparison |
| `Insights\SpanMath` | Exclusive (self) time without double-counting nested/overlapping spans |
| `Insights\FindingStore` | Persistence, deduplication, lifecycle |
| `Insights\Engine` | Orchestration under a lock with time and memory budgets |
| `Insights\Presenter` | Renders stored evidence at read time in the viewer's locale |
| `Insights\InsightsConfig` | Settings (non-autoloaded option) |
| `Rest\InsightsController` | REST API |
| `Instrumentation\DatabaseInstrumentation` | SAVEQUERIES-gated query summary |

## Rules

| Id | Detects | Data | Requires |
|---|---|---|---|
| `txn.slow` | P95 above a per-type threshold (frontend, admin incl. form submissions, AJAX by action, REST by route+method, admin-post, login, XML-RPC) | rollups | — |
| `txn.failures` | Recurring 5xx/fatal; fatal file/component when recorded | rollups + traces | — |
| `txn.cumulative` | Frequent transaction dominating server time | rollups | — |
| `txn.memory` | Peak memory near `WP_MEMORY_LIMIT` | rollups | — |
| `txn.latency_regression`, `txn.error_regression`, `txn.memory_regression` | Increases vs the previous equal window | rollups | — |
| `http.slow_dependency` | Slow endpoint (P95) | rollups | — |
| `http.transport_failures` | Timeouts, DNS/connect/TLS failures | `http_outcome` | — |
| `http.error_responses` | Recurring 429 and 5xx | `http_outcome` | — |
| `http.repeated_in_transaction` | Same request repeated within one transaction | recent 2,000 calls | — |
| `http.excessive_calls` | Many outbound calls per request | rollups | — |
| `http.blocking_share` | Blocking calls dominate transaction time | rollups | — |
| `http.cumulative_wait` | Large cumulative waiting on a host | rollups | — |
| `http.latency_regression`, `http.failure_regression` | Host latency / failure-rate increase | rollups | — |
| `db.excessive_queries` | High query count per request | rollups | — |
| `db.high_time` | High DB time / share | rollups | SAVEQUERIES |
| `db.slow_query` | Slow query shapes with calling code | query summaries | SAVEQUERIES |
| `db.duplicate_queries` | Identical SQL repeated in a request | query summaries | SAVEQUERIES |
| `db.n_plus_one` | Same shape, many literal variants per request (suspected, ≤ medium confidence) | query summaries | SAVEQUERIES |
| `db.repeated_pattern` | Same read query across many transactions | query summaries | SAVEQUERIES |
| `db.autoload` | Large autoloaded options (names only) | options table | — |
| `db.query_regression`, `db.time_regression` | Query count / DB time increase | rollups | time needs SAVEQUERIES |
| `component.http_wait` | Component initiating most outbound waiting | `http_component` | — |
| `component.handler_time` | Component owning expensive AJAX/REST/admin-post handlers (indirect) + measured exclusive span time | samples + traces | — |
| `component.slow_queries` | Component calling much of the query time | query summaries | SAVEQUERIES |
| `cron.slow_event`, `cron.failures`, `cron.frequency`, `cron.cumulative` | Slow, failing, very frequent or expensive scheduled events | cron summaries | — |

Recurring bottlenecks across periods are tracked by the store (`days_seen`,
`detections`, `reopened`) rather than a separate rule.

### Attribution

* **Direct**: the component is the call site of an outbound request, the
  calling code of a query, the owner of a cron hook's callbacks, or the file of
  a recorded fatal error.
* **Indirect**: the component owns the request handler, but the measured time
  includes everything else WordPress loads; or only core frames were found.
* **Unknown**: callers that cannot be resolved (e.g. closures on PHP < 8.4) are
  never blamed on a component.

### Scoring

* Severity starts from measured value / threshold (≥ 1× low, ≥ 2× medium,
  ≥ 4× high), then moves one level up for ≥ 1 h/day cumulative impact or down
  for < 1 min/day — but a measured threshold breach is never below *low*.
  *Critical* is reserved for failure rates ≥ 50 % with ≥ 20 failures.
* Confidence: samples ≥ 10× minimum high, ≥ 3× medium, otherwise low; unknown
  attribution caps at medium; pattern rules (N+1) cap at medium.
* Priority: `severity × 100 + up to 99` from log-scaled daily impact ×
  confidence, so severity always dominates.
* Regressions compare equal adjacent windows, require the minimum samples in
  both and a request-volume ratio between ¼× and 4×; otherwise nothing is
  reported. Wording states correlation, not cause.
* Values from sampled data are flagged as estimates (`≈`).

## Finding lifecycle

`new` → `active` (detected again) → `resolved` (by an administrator, or
automatically after `resolve_after_hours` undetected) → `active` again when it
recurs (after a 10-minute grace period). `dismissed` findings keep updating
their evidence and stay dismissed until reopened. Status changes are
conditional `UPDATE`s, so a concurrent analysis run cannot overwrite an
administrator's decision.

## Storage

One new table, `{base_prefix}latency_pilot_findings` (schema migration 2), one
row per (blog, rule, subject). A table rather than an option because findings
are mutable records changed by two writers (the job and administrators),
filtered and paginated by status/severity/category, and must not be rewritten
as a whole blob. Evidence is bounded JSON (≤ 32 KB). Closed findings older
than the hourly-rollup retention are pruned by the existing retention job.
Settings use a separate non-autoloaded option `latency_pilot_insights`.

## Background processing

* WP-Cron every 15 minutes (`latency_pilot_insights`), `wp latency-pilot
  insights run`, or "Run analysis now" (managers).
* Named lock: one run at a time. The job first runs a bounded aggregation
  pass, then evaluates enabled rules per blog until a 20 s budget or 80 % of
  the memory limit is reached; remaining rules are reported as skipped.
* Reads: hourly rollups aggregated in SQL per key; histograms merged only for
  the top 200 keys by total time, slowest request and errors, in batches of
  50; fixed-size recent samples via indexed ranges; retained traces loaded
  once per run.

## Measured cost (sandbox, PHP 8.5, MySQL 8.4)

| Data in the 24 h window | Duration | Queries | Memory added |
|---|---|---|---|
| 41.7k transactions, ~60 names | ~250 ms | ~62 | +12 MB |
| 342k transactions, 1,539 names, 354k HTTP calls, 60 hosts | 0.9–1.1 s | 245 | +23 MB |

Front-end requests: no measurable change (page +2.4 %, REST −4.1 % req/s,
P50 ±1 ms vs plugin inactive; the run-to-run noise floor of this setup is
about ±9 %).

## Not supported (reported, not guessed)

* Per-query database diagnostics without SAVEQUERIES. Index recommendations
  are never made; EXPLAIN on a copy is suggested instead.
* Timing of arbitrary hook callbacks (only request handlers and cron events
  are measured); function-level profiling.
* HTTP clients that bypass the WordPress HTTP API.
* Requests served by page caches or CDNs.
* Autoloaded option ownership (names suggest it; it is not verified).
