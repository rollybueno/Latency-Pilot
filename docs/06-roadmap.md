# Phased implementation roadmap

Each phase ends with a working, tested plugin. A feature is "done" only when
instrumentation, persistence, REST response and UI have been verified end to
end against a real WordPress install.

## Phase 1 — Core collection, external HTTP, history, dashboard

* Bootstrap, kill switch (`LATENCY_PILOT_DISABLED`), settings, capabilities.
* Versioned migrations; activation/deactivation/uninstall.
* Transaction collector, classifier, name normalization (all nine types).
* Lifecycle phase spans; REST, AJAX, admin-post, cron and XML-RPC spans.
* External HTTP instrumentation with component attribution and sanitized
  stack traces.
* Sampling vs trace retention, span/payload/stack limits, rate limiting,
  circuit breaker, storage quota.
* `DatabaseWriter`; aggregator with mergeable histograms; retention.
* Deployment markers captured from plugin/theme/core upgrades, manual entry and
  `wp latency-pilot deploy`.
* REST API and React admin: Overview, Transactions (+ trace waterfall),
  External Services, Deployments (list/add), Settings, System Diagnostics.
* WP-CLI: `status`, `aggregate`, `prune`, `migrate`, `deploy`, `purge`.
* Tests: unit + WordPress integration + JS; PHPCS, PHPStan, ESLint, tsc.
* Benchmark run with recorded results.

### Phase 1 status (2026-12-19)

Implemented and verified end to end in a sandbox install (instrumentation →
tables → aggregation → REST → React UI), with unit, WordPress integration
(single site and multisite) and JS tests.

Deliberately not yet built (no placeholder UI exists for them):

* Database, Components, Errors and Alerts screens (Phases 2–4). Overview
  shows query counts always and DB time only when `SAVEQUERIES` is already on.
* Overview filtering by component (needs a component dimension in rollups,
  Phase 3). Filters available: date range, request type, HTTP method;
  Transactions also supports search.
* Before/after deployment comparison (markers are captured and drawn on
  charts; comparison is Phase 4).
* Sorting by percentile in ranked lists (percentiles come from merged
  histograms after SQL paging; sorting by them would need all histograms).

Known trade-offs to revisit with production data:

* Settings and state are two site options; on multisite without a persistent
  object cache each is one extra query per request.
* Persistence is synchronous at shutdown (see architecture §7).

### Performance Insights (added 2026-12-20)

Implemented ahead of the original phase order as an analysis layer over
existing telemetry; per-query database insights are available where
SAVEQUERIES is enabled. See `08-insights.md`.

## Phase 2 — Database and errors

* SQL fingerprinting persisted to `latency_pilot_query_fingerprints`; slow, duplicate and
  N+1 detection (same fingerprint ≥ N times in one transaction from the same
  call site).
* Optional `db.php` drop-in (explicit install only) for low-overhead query
  timing; detection of existing drop-ins.
* Error monitoring with chained handlers, fingerprinting, groups/occurrences.
* Database and Errors screens.

## Phase 3 — Components and deeper tracing

* Components screen: DB time, HTTP time, errors, measured callback time per
  plugin/theme/mu-plugin.
* Optional MU-plugin loader for earlier start (installed by CLI, never
  automatically).
* Hook timing sampling for selected hooks (opt-in, bounded).

## Phase 4 — Deployments, alerting, profiling providers

* Before/after deployment comparison using matched time windows and the same
  transaction groups, with minimum sample sizes and explicit
  "correlation, not causation" wording.
* Alert rules with thresholds, minimum samples, deduplication, cooldowns;
  dashboard notices, optional e-mail and webhook (explicit configuration).
* `ProfilerProvider` interface; XHProf/Tideways, OpenTelemetry and Xdebug
  providers detected independently and used on demand.

## Phase 5 — Centralized monitoring

* Spool-file writer and a remote self-hosted collector adapter (opt-in,
  administrator consent, documented payload).
