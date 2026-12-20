# Transaction and span model

## Transaction

A transaction is one PHP request (or one WP-CLI command). It has:

* `trace_id` — 32 hex chars from `random_bytes(16)`.
* `type` — see the classification table below.
* `name` — normalized, bounded-cardinality operation name.
* `method`, `status`, `duration_us`, `memory_peak`, `db_queries`, `db_time_us`,
  `http_count`, `http_time_us`, `is_error`, `error_class`, `logged_in`,
  `component`.
* A root span covering the full request, and child spans.

### Classification and naming

Detection order matters (e.g. `admin-ajax.php` lives under `wp-admin`):

| Order | Type | Signal | Name format | Cardinality control |
|---|---|---|---|---|
| 1 | `cli` | `WP_CLI` constant | `wp post list` | Resolved command path from WP-CLI's runner, never positional values |
| 2 | `cron` | `DOING_CRON` / `wp-cron.php` | `wp-cron.php` | Fixed; events become spans |
| 3 | `xmlrpc` | `XMLRPC_REQUEST` | `xmlrpc.php → wp.getPosts` | Method only if dispatched by the server (`xmlrpc_call`) |
| 4 | `ajax` | `wp_doing_ajax()` | `POST admin-ajax.php → heartbeat` | Action kept only if `wp_ajax_{a}` or `wp_ajax_nopriv_{a}` has callbacks, else `(unregistered)` |
| 5 | `admin_post` | `admin-post.php` | `POST admin-post.php → export_csv` | Same rule with `admin_post_{a}` / `admin_post_nopriv_{a}` |
| 6 | `rest` | `REST_REQUEST` | `GET /wp-json/wp/v2/posts/{id}` | Matched route *pattern* from `rest_dispatch_request`; unmatched → `GET /wp-json (unmatched)` |
| 7 | `login` | `wp-login.php` | `POST wp-login.php → lostpassword` | Allow-list of core actions, else `(other)` |
| 8 | `admin` | `is_admin()` | `POST post.php → editpost`, `GET edit.php (product)`, `GET admin.php → wc-settings` | `action` only if core-known or `admin_action_{a}` registered; `post_type` only if registered; `page` only if a registered admin page |
| 9 | `frontend` | otherwise | `GET singular/product`, `GET archive/product`, `GET taxonomy/product_cat`, `GET front-page`, `GET 404` | Derived from the main query's conditional tags at `template_redirect`, not from the URL |

Unregistered or unknown values never become part of a name, so attacker
controlled URLs or parameters cannot create unbounded groups. As a second line
of defence the aggregator folds names beyond `max_names_per_type` into
`(other)`.

### Status and errors

* Status: `http_response_code()` at shutdown (0 for CLI).
* Fatal: `error_get_last()` with type in `E_ERROR | E_PARSE | E_CORE_ERROR |
  E_COMPILE_ERROR | E_USER_ERROR` → `is_error = 1`, `error_class = fatal`,
  status coerced to 500 when the SAPI still reports 200.
* `status >= 500` → `is_error = 1`, `error_class = http_5xx`.
* 4xx are not errors (they are tracked as status distribution).

## Spans

```
Span {
  id: int            // 1-based, sequence within transaction (root = 1)
  parent_id: int     // 0 for root
  kind: phase|http|db|rest|ajax|admin_post|cron|xmlrpc|custom
  name: string       // normalized
  start_us: int      // offset from transaction start
  duration_us: int|null   // null while open; closed at shutdown if still open
  component: string  // "core", "plugin:woocommerce", "theme:astra", "mu-plugin:x", "dropin:db.php", "unknown"
  meta: array        // redacted scalars
}
```

### Parent relationships

* A stack of open spans per transaction. `start()` parents the new span to the
  top of the stack; `end()` pops it. Ending a span that is not on top closes the
  spans above it first (marked `meta.auto_closed`), so the tree is always
  well-formed even when a callback calls `exit`.
* HTTP calls attach to whichever span is open when `http_request_args` fires,
  e.g. a REST callback span or a cron event span.

### Lifecycle phase spans (measured boundaries)

Contiguous spans between hook timestamps, children of the root:

| Span | From | To |
|---|---|---|
| `bootstrap (before Latency Pilot)` | `REQUEST_TIME_FLOAT` | Latency Pilot file loaded |
| `plugins loading` | Latency Pilot loaded | `plugins_loaded` |
| `setup theme` | `plugins_loaded` | `after_setup_theme` |
| `init` | `after_setup_theme` | `wp_loaded` |
| `request handling` | `wp_loaded` | `template_redirect` (frontend) / `shutdown` |
| `template rendering` | `template_redirect` | `shutdown` (frontend only) |
| `shutdown` | `shutdown` action (priority PHP_INT_MIN) | Latency Pilot finalize |

These measure *where in the lifecycle* time was spent. They do **not**
attribute time to individual functions or plugins. Plugin load order means
"plugins loading" includes every plugin loaded after Latency Pilot; the
`bootstrap` span includes plugins loaded before it.

### Uninstrumented time

For every span with children the UI computes **self time** =
duration − Σ(child durations), labelled "uninstrumented / self". It is shown
explicitly instead of being distributed among children.

### Executed vs registered callbacks (AJAX / admin-post)

For the resolved action, Latency Pilot attaches marker callbacks at priority
`PHP_INT_MIN` and `PHP_INT_MAX` on the action hook:

* `hook_started = true` when the first marker fires — the hook was
  dispatched, which **confirms execution began**.
* `hook_completed = true` when the last marker fires — every callback
  registered on the hook returned.
* When `hook_completed` is false (typical: `wp_send_json()` exits), the span is
  closed at shutdown and flagged `terminated_early`. Registered callbacks are
  listed with their components but marked "registered", because we cannot
  prove which of them ran before the exit.

REST callbacks are bracketed by `rest_request_before_callbacks` /
`rest_request_after_callbacks`, which run around the single matched handler,
so the REST handler is reported as **executed** with a measured duration.

## Public developer API

```php
$span = latency_pilot_start_span( 'Import batch', array( 'rows' => 500 ) ); // kind = custom
// ... work ...
latency_pilot_end_span( $span );

latency_pilot_measure( 'Recalculate totals', fn () => $cart->calculate_totals() );

latency_pilot_set_transaction_name( 'checkout/confirm' ); // business transaction, type kept
latency_pilot_add_transaction_meta( 'gateway', 'stripe' ); // redacted, bounded
latency_pilot_ignore_transaction();                           // do not record this request
```

All functions are no-ops (and never throw) when Latency Pilot is disabled, excluded or
aborted, so callers need no `function_exists()` beyond the first.
