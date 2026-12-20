=== Latency Pilot ===
Contributors: latencypilot
Tags: performance, monitoring, apm, http, profiling
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Application Performance Monitoring and Request Tracing, self-hosted. No data leaves your site.

== Description ==

Latency Pilot continuously records a compact summary of real requests and keeps a bounded set of detailed traces, so you can answer "what got slower, since when, and where is the time going?" across your real traffic. It is not a per-request debugging panel and never adds output to your pages.

**What it shows**

* Overview: requests, requests per minute, average, median, P95 and P99 response time, error rate, slow requests, peak memory, database queries, external HTTP time, with comparison to the previous period and deployment markers.
* Transactions: requests grouped into meaningful operations, e.g. `POST admin-ajax.php → heartbeat`, `GET /wp-json/wp/v2/posts/{id}`, `GET singular/product`, `wp cron event run`. Frontend, admin, AJAX, REST, WP-Cron, admin-post, WP-CLI, login and XML-RPC requests are detected.
* Traces: a request waterfall with WordPress lifecycle phases, REST/AJAX/admin-post handlers, cron events, external calls and your own custom spans. Time not covered by any instrumented span is shown explicitly as uninstrumented.
* External Services: every call made through the WordPress HTTP API, grouped by host, endpoint and initiating plugin/theme, with latency distribution, failure rates, timeouts, short-circuited and non-blocking calls, repeated calls within a request, and the transactions that make them.
* Deployments: markers recorded automatically for plugin, theme and core updates, or manually, via WP-CLI or from a deployment pipeline.
* Insights: a local, rule-based engine that finds recurring bottlenecks (slow transactions, AJAX actions and REST routes, failing or slow external services, timeouts and 429/5xx responses, repeated requests, excessive or duplicate queries and N+1 patterns when SAVEQUERIES is enabled, large autoloaded options, slow or failing scheduled events, regressions) and explains each with evidence, impact, confidence and recommended next steps. Findings can be resolved or dismissed. Nothing is changed on your site.
* System Diagnostics: what Latency Pilot can and cannot see on this site, drop-ins, extensions, storage usage and health.

**Production safety**

* Representative sampling for statistics, kept separate from selective retention of slow and failed traces.
* Limits on spans, stack depth, payload size, HTTP calls per request and traces per minute; storage quota; retention periods.
* Fails open: a monitoring or storage error never changes your site's response. A circuit breaker pauses collection after repeated storage failures.
* Emergency kill switch: add `define( 'LATENCY_PILOT_DISABLED', true );` to wp-config.php.
* Never installs or overwrites drop-ins and does not enable SAVEQUERIES.

**Coverage limitations**

* Requests served entirely by a page cache or CDN never reach WordPress and are not counted.
* Only HTTP calls made through the WordPress HTTP API are captured. Direct cURL, Guzzle or SDK clients are not.
* Database query time is reported only when SAVEQUERIES is already enabled on the site; query counts are always reported.
* Lifecycle phases measure time between WordPress hooks, not individual functions.

== Privacy ==

Latency Pilot stores telemetry only in its own database tables on your site. Nothing is sent to any external service, and there is no optional integration in this version.

Stored: request type, normalized operation name, HTTP method, status code, durations, memory, query counts, outbound host and templated path, error classes, whether the visitor was logged in (yes/no), and sanitized stack frames (file path relative to WordPress, line, function name).

Insights findings are stored in the same local database and contain only the aggregated measurements, normalized names (no query values) and trace references described above.

Never stored: cookies, headers, request or response bodies, POST data, query-string values, user IDs, usernames, e-mail or IP addresses, nonces, tokens, passwords or raw SQL. Free-form text such as error messages is redacted before storage.

== Installation ==

1. Upload the plugin and activate it (network-activate on multisite).
2. Open **Latency Pilot** in the admin menu.
3. Recommended on production: disable WP-Cron's page-load trigger and run from system cron:
   `* * * * * wp --path=/path/to/site latency-pilot aggregate`
   `17 * * * * wp --path=/path/to/site latency-pilot prune`

== Frequently Asked Questions ==

= Does it slow my site down? =

Every monitored request runs extra code and writes one to three rows at shutdown. Measured overhead from the project's benchmark is published in `benchmarks/RESULTS.md`. Measure on your own staging environment, and lower the sample rate on high-traffic sites.

= Can I add my own spans? =

Yes: `latency_pilot_start_span()`, `latency_pilot_end_span()`, `latency_pilot_measure()`, `latency_pilot_set_transaction_name()`, `latency_pilot_add_transaction_meta()`, `latency_pilot_ignore_transaction()` and `latency_pilot_force_trace()`.

= How do I record a deployment from CI? =

`wp latency-pilot deploy --label="Release 2.3.0" --commit=$(git rev-parse HEAD) --source=pipeline`, or POST to `/wp-json/latency-pilot/v1/deployments` with an application password belonging to a user who can manage Latency Pilot.

= What happens on uninstall? =

Data is kept unless "Delete all Latency Pilot data when the plugin is uninstalled" is enabled in Settings.

== Changelog ==

= 0.1.0 =
* Initial development release: transaction collector, external HTTP monitoring, historical aggregation, traces, deployments, dashboard.

== Development ==

Source and build: `composer install && npm install && npm run build`. The compiled admin app in `build/` is generated from `assets/src` (TypeScript, React, @wordpress/scripts). See `README.md`.
