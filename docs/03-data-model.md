# Database schema, migrations and privacy

All tables use `{$wpdb->base_prefix}latency_pilot_` and carry `blog_id`. Times are
integer milliseconds (UTC epoch) for timestamps and integer microseconds for
durations: no fractional DATETIME (not available on every supported MySQL),
cheap arithmetic, unambiguous time zone.

## Tables

### `latency_pilot_transactions` — raw request summaries (short retention, default 7 days)

One row per monitored request that was sampled, or that produced a retained
trace.

| Column | Type | Notes |
|---|---|---|
| id | BIGINT UNSIGNED AI PK | Aggregation watermark |
| blog_id | INT UNSIGNED | |
| trace_id | CHAR(32) | Random 128-bit hex; unique |
| started_ms | BIGINT UNSIGNED | From `REQUEST_TIME_FLOAT` |
| recorded_ms | BIGINT UNSIGNED | Insert time; aggregation lag guard |
| type | VARCHAR(16) | `frontend`, `admin`, `ajax`, `rest`, `cron`, `admin_post`, `cli`, `login`, `xmlrpc` |
| name | VARCHAR(191) | Normalized transaction name |
| method | VARCHAR(10) | |
| status | SMALLINT UNSIGNED | 0 when unknown (CLI) |
| duration_us | INT UNSIGNED | |
| memory_peak | BIGINT UNSIGNED | `memory_get_peak_usage(true)` |
| db_queries | INT UNSIGNED | `$wpdb->num_queries` (always available) |
| db_time_us | INT UNSIGNED NULL | NULL = not measured (no SAVEQUERIES/drop-in) |
| http_count | SMALLINT UNSIGNED | |
| http_time_us | INT UNSIGNED | Sum of blocking call durations |
| is_error | TINYINT | 5xx, fatal or uncaught exception |
| error_class | VARCHAR(32) | `http_5xx`, `fatal`, … |
| logged_in | TINYINT | Boolean only — never the user ID |
| component | VARCHAR(100) | Owning component of the handler, if known |
| in_sample | TINYINT | 1 = counts toward aggregates |
| weight | FLOAT | `1 / sample_rate` |
| trace_reason | VARCHAR(16) | `''`, `slow`, `error`, `sampled`, `forced` |
| meta | TEXT | Small JSON: dropped spans, coverage flags, callbacks |

Indexes: `trace_id` (unique), `started_ms`, `(blog_id, started_ms)`,
`(type, name(64), started_ms)`, `(trace_reason, started_ms)`.

### `latency_pilot_spans` — detailed trace spans (short retention, default 3 days)

Only for transactions with `trace_reason <> ''`.

| Column | Type | Notes |
|---|---|---|
| id | BIGINT UNSIGNED AI PK | |
| trace_id | CHAR(32) | |
| span_id | SMALLINT UNSIGNED | Sequence within trace, 1-based |
| parent_id | SMALLINT UNSIGNED | 0 = root |
| kind | VARCHAR(16) | `phase`, `http`, `db`, `rest`, `ajax`, `admin_post`, `cron`, `xmlrpc`, `custom` |
| name | VARCHAR(191) | Normalized |
| start_us | INT UNSIGNED | Offset from transaction start |
| duration_us | INT UNSIGNED | |
| component | VARCHAR(100) | |
| meta | TEXT | Redacted JSON |

Index: `(trace_id, span_id)`.

### `latency_pilot_http_calls` — raw outbound HTTP calls (retention = raw retention)

| Column | Notes |
|---|---|
| id, blog_id, trace_id, started_ms, recorded_ms | |
| host VARCHAR(191) | Lower-cased, userinfo removed, non-default port kept |
| endpoint VARCHAR(191) | Normalized path: IDs → `{id}`, UUIDs → `{uuid}`, hashes → `{hash}`, query string removed |
| method VARCHAR(10), status SMALLINT | status 0 = transport error / non-blocking |
| duration_us INT UNSIGNED | |
| error_class VARCHAR(32) | `timeout`, `dns`, `connect`, `tls`, `transport`, `http_4xx`, `http_5xx`, `blocked`, `invalid_url` |
| blocking, short_circuited TINYINT | |
| component VARCHAR(100), caller VARCHAR(191) | First non-core frame |
| txn_type VARCHAR(16), txn_name VARCHAR(191) | Parent transaction |
| in_sample TINYINT, weight FLOAT | Same semantics as transactions |

Indexes: `started_ms`, `(host, started_ms)`, `trace_id`.

### `latency_pilot_metrics` — rollups (minute: 2 days, hour: 90 days)

| Column | Notes |
|---|---|
| id | |
| blog_id | |
| bucket_size | 60 or 3600 |
| bucket_start | Unix seconds |
| dim | `all`, `type`, `txn`, `http_all`, `http_host`, `http_endpoint`, `http_component` |
| dim_key VARCHAR(191) | e.g. `ajax\|POST admin-ajax.php → heartbeat` |
| key_hash CHAR(32) | md5(dim_key) for a compact unique index |
| count, errors, slow DOUBLE | Weighted estimates |
| samples INT | Raw row count (for minimum-sample rules) |
| sum_us DOUBLE, max_us INT | |
| sum_mem DOUBLE, max_mem BIGINT | |
| db_queries DOUBLE, db_us DOUBLE, db_us_n DOUBLE | db_us_n = weight of rows where DB time was measured |
| http_n DOUBLE, http_us DOUBLE | |
| hist TEXT | Sparse JSON `{bin: weight}` (log base 1.1) |

Unique key: `(blog_id, bucket_size, dim, key_hash, bucket_start)`.
Index: `(bucket_size, dim, bucket_start)`.

### `latency_pilot_external_services` — known external hosts

`host` (unique), `first_seen_ms`, `last_seen_ms`, `label` (admin editable,
Phase 2). Maintained by the aggregator.

### `latency_pilot_deployments` — markers

`id, blog_id, created_ms, source, label, component, version_from, version_to,
commit_hash, meta`. Sources: `plugin_install`, `plugin_update`, `theme_update`,
`core_update`, `manual`, `cli`, `pipeline`. Index `(blog_id, created_ms)`.

Plugin/theme updates are recorded when the upgrader reports an outcome for
the item: successful ones with the installed version, failed ones with
`meta = {"status": "failed", "error_code", "error"}` (message redacted) and the
version that was attempted. Items with no reported outcome are not recorded.

### `latency_pilot_findings` — Performance Insights (migration 2)

One row per (blog, rule, subject): `fingerprint` (unique per blog), `rule`,
`category`, `severity` (1–5), `confidence`, `priority`, `status`
(new/active/resolved/dismissed), `subject_type`, `subject`, `group_key`,
`component`, `txn_type`, `occurrences`, `samples`, `impact_ms`, bounded JSON
`evidence`, `first_seen_ms`, `last_seen_ms`, `detections`, `days_seen`,
`reopened`, `status_changed_ms`, `status_by`. See `08-insights.md`.

The `metrics` table gained the `http_outcome` dimension
(`host|METHOD endpoint|outcome`, outcome = ok, 4xx, 429, 5xx or the transport
error class); no schema change was needed for it.

### Phase 2+ tables (schema reserved, not created until their migration ships)

* `latency_pilot_query_fingerprints` (fingerprint hash, normalized SQL, first/last seen)
* `latency_pilot_error_groups`, `latency_pilot_error_occurrences`
* `latency_pilot_alert_rules`, `latency_pilot_alert_events`

## Migrations

* `Schema::migrations()` returns an ordered map `version => callable`.
  Migration 1 creates Phase 1 tables via `dbDelta()`.
* The applied version is stored in the network option `latency_pilot_db_version`.
* `Migrator::maybe_migrate()` runs on activation, on `admin_init` and in
  `wp latency-pilot migrate`. It compares versions (cheap: autoloaded network option),
  takes `GET_LOCK('latency_pilot_migrate', 5)` and applies pending migrations in order.
* Migrations must be idempotent (`dbDelta`, `IF NOT EXISTS`) so a crash
  mid-migration can be re-run.
* Downgrades are not supported; a newer schema version than the code knows
  disables collection and shows an admin notice.
* Uninstall drops all `latency_pilot_` tables and options only when
  `delete_data_on_uninstall` is enabled (default: off).

## Privacy and redaction

Never collected:

* Request/response headers (including `Authorization`, `Cookie`, `Set-Cookie`).
* Request or response bodies, raw POST payloads.
* Query-string values (outbound URLs drop the query string entirely; inbound
  transaction names never include it).
* User IDs, user logins, e-mail addresses, IP addresses.
* Nonces, tokens, passwords, API keys.
* Raw SQL values: only fingerprints with literals replaced by `?`.

`Redactor` runs over every string that reaches storage:

* Path segments that look like identifiers, tokens, e-mails, UUIDs, long hex or
  base64 are replaced with placeholders.
* Key/value patterns (`password=`, `token=`, `key=`, `secret=`, `auth`,
  `nonce`, `bearer …`) are replaced with `[redacted]`.
* Absolute file paths are made relative to `ABSPATH`
  (`/var/www/site/wp-content/plugins/x/y.php` → `wp-content/plugins/x/y.php`).
* Error messages are truncated (500 chars) after redaction.
* Custom span metadata from the public API is limited to scalar values, 20
  keys, 200 characters per value, then redacted.

## Legacy migration (pre-release working name)

Development builds used the working name `wp-apm` (tables
`{base_prefix}apm_*`, options `wp_apm_*`, capabilities `wp_apm_*`, cron hooks
`wp_apm_*`, basename `wp-apm/wp-apm.php`). `Storage\LegacyMigration` runs on
activation and on `admin_init` until it completes:

1. Each legacy table is renamed in place with `RENAME TABLE`; the row count is
   verified afterwards. An empty new table is replaced; if both contain rows,
   nothing is merged or dropped and the conflict is shown in Diagnostics.
2. Options are copied, read back and compared before the legacy option is
   deleted. New options are autoloaded on single site.
3. Roles holding a legacy capability receive the new one before the legacy one
   is removed.
4. Legacy cron events are unscheduled and the missing legacy basename is
   removed from the active plugin lists.

Completion is recorded as `legacy_migrated` in the state option, so the check
costs nothing afterwards.
