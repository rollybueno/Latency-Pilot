# Instrumentation capability matrix

Legend: **Native** = works on any WordPress site with no configuration.
**Conditional** = needs a constant, drop-in or extension; detected at runtime
and reported on the Diagnostics screen. **Not covered** = Latency Pilot cannot see it.

| Signal | Mechanism | Coverage | Precision | Phase |
|---|---|---|---|---|
| Request duration | `REQUEST_TIME_FLOAT` → shutdown | Native | µs, wall clock; excludes web server queueing | 1 |
| Time before Latency Pilot loads | `REQUEST_TIME_FLOAT` → plugin file load | Native | Measured; includes earlier plugins | 1 |
| Lifecycle phases | Core action timestamps | Native | Boundary timing only | 1 |
| Transaction type/name | Constants, request vars, registered hooks, main query | Native | — | 1 |
| Status code | `http_response_code()` | Native (web SAPIs) | Final code set by PHP | 1 |
| Fatal errors | `error_get_last()` at shutdown | Native | Detects, does not replace handlers | 1 |
| Peak memory | `memory_get_peak_usage(true)` | Native | Allocated by PHP | 1 |
| DB query count | `$wpdb->num_queries` | Native | Exact | 1 |
| DB query time + SQL | `$wpdb->queries` | Conditional: `SAVEQUERIES` | Per-query; adds overhead | 1 (read), 2 (spans, fingerprints) |
| Query fingerprints, duplicates, N+1 patterns, calling code | `$wpdb->queries` summarized at shutdown | Conditional: `SAVEQUERIES` | Per fingerprint; no literal values stored | Insights |
| HTTP outcome classes (429, 5xx, timeouts) | Aggregator `http_outcome` dimension | Native | Per endpoint | Insights |
| Cron per-event timing on every run | Event summary in the cron row's meta | Native | Boundary timing | Insights |
| DB query time (low overhead) | Optional Latency Pilot `db.php` drop-in | Conditional: no other `db.php` | Per-query | 2 |
| Outbound HTTP (WP HTTP API) | `http_request_args`, `pre_http_request`, `http_api_debug` | Native | From args filter to debug action | 1 |
| Short-circuited HTTP | `pre_http_request` returning non-false | Native | Flagged, duration ≈ filter time | 1 |
| Non-blocking HTTP | `blocking => false` arg | Native | Dispatch time only (response not awaited) | 1 |
| Direct cURL / Guzzle / SDK clients | — | **Not covered** (Phase 4: OpenTelemetry provider if installed) | — | 4 |
| REST handler | `rest_dispatch_request`, `rest_request_{before,after}_callbacks` | Native | Measured, executed | 1 |
| AJAX / admin-post handler | Marker callbacks on the action hook | Native | Start confirmed; end confirmed only if hook completes | 1 |
| Cron events | `pre_unschedule_event` boundary before each event | Native | Boundary timing; includes rescheduling of next event | 1 |
| XML-RPC method | `xmlrpc_call` action | Native | Name only | 1 |
| WP-CLI commands | Runner command path | Native | — | 1 |
| Component attribution | File path → component via `WP_PLUGIN_DIR`, `WPMU_PLUGIN_DIR`, theme roots | Native | For operations we measure; not CPU profiling | 1 (HTTP, callbacks), 3 (DB) |
| PHP warnings / deprecations | Chained `set_error_handler` | Native | Grouped by fingerprint | 2 |
| Uncaught exceptions | Chained `set_exception_handler` | Native | | 2 |
| Function-level profiling | XHProf / Tideways | Conditional extension, on demand | Sampled | 4 |
| OpenTelemetry export | `open-telemetry/opentelemetry` auto-instrumentation | Conditional | | 4 |
| Xdebug profiler | Xdebug trigger | Conditional, development only | | 4 |
| Requests served by page cache / CDN | — | **Not covered** | — | — |
| Time in web server/FPM queue | — | **Not covered** | — | — |
| `advanced-cache.php` hits that exit before plugins load | — | **Not covered** (Phase 3 optional MU loader narrows this for non-cached requests only) | — | 3 |

## Interaction with existing tools

| Tool | Interaction |
|---|---|
| Query Monitor | Independent. Latency Pilot never outputs into pages and does not require QM's `db.php`. When QM's drop-in is active and defines `SAVEQUERIES`, Latency Pilot reads the same `$wpdb->queries`. |
| Existing `db.php` / `object-cache.php` | Detected and reported; never overwritten. Latency Pilot's optional drop-in is only installed via explicit `wp latency-pilot dropin install` when no `db.php` exists. |
| Redis object cache | Unaffected; Latency Pilot does not use the object cache in the hot path. |
| Full-page caching | Cached responses are invisible (see above). Diagnostics shows when `advanced-cache.php` is present. |
| WooCommerce / WPML / ACF | Ordinary plugins; their AJAX/REST/HTTP traffic is attributed via callbacks and stack frames. |
| Error handlers | Phase 2 handlers chain to previous handlers and return their value. |
