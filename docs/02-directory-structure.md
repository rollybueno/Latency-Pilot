# Directory structure

```
latency-pilot/
├── latency-pilot.php                 Plugin header, kill switch, autoloader, bootstrap
├── uninstall.php              Optional data removal (respects setting)
├── readme.txt                 WordPress.org readme
├── composer.json              PSR-4 autoload (LatencyPilot\ → src/), dev tools only
├── package.json               @wordpress/scripts build, lint, test
├── tsconfig.json
├── phpcs.xml.dist             WordPress Coding Standards ruleset
├── phpstan.neon.dist
├── phpunit.xml.dist           Two suites: unit (no WP), integration (WP test lib)
├── docs/                      Design documents (this folder)
├── src/
│   ├── Meta.php               Centralized name/slug/prefix/capabilities/namespace
│   ├── Plugin.php             Composition root; wires services; no logic
│   ├── Config.php             Typed settings with defaults + validation
│   ├── Api.php                Public developer API (custom spans, transactions)
│   ├── functions.php          Procedural wrappers for the public API
│   ├── Classification/        RequestContext, TransactionClassifier, TransactionType
│   ├── Collector/             Collector, Transaction, Span, SpanBuffer, TransactionRecord
│   ├── Instrumentation/       Lifecycle, Http, Rest, ActionHook (AJAX/admin-post),
│   │                          Cron, XmlRpc, Database (SAVEQUERIES reader)
│   ├── Attribution/           ComponentResolver, StackTrace, CallbackInspector
│   ├── Normalizer/            UrlNormalizer, RouteNormalizer, SqlNormalizer
│   ├── Privacy/               Redactor
│   ├── Sampling/              Sampler, RetentionPolicy
│   ├── Storage/               Schema, Migrator, Writer (interface), DatabaseWriter,
│   │                          CircuitBreaker, Retention, Tables
│   ├── Aggregation/           Histogram, MetricAccumulator, Aggregator
│   ├── Query/                 TimeRange, MetricsQuery, TraceQuery, HttpQuery
│   ├── Deployment/            DeploymentRecorder
│   ├── Diagnostics/           Environment (drop-ins, extensions, coverage)
│   ├── Rest/                  One controller per resource
│   ├── Admin/                 AdminPage (menu, asset enqueue)
│   ├── Cli/                   `wp latency-pilot` commands
│   └── Lifecycle/             Activator, Deactivator
├── assets/src/                React + TypeScript admin app
│   ├── index.tsx
│   ├── api/                   Typed REST client (apiFetch)
│   ├── components/            Charts (SVG), DataTable, Waterfall, StatTile…
│   ├── sections/              Overview, Transactions, ExternalServices, …
│   └── utils/                 Formatters, time ranges
├── build/                     Compiled assets (committed for releases)
├── tests/
│   ├── unit/                  Pure PHP tests, no WordPress
│   ├── integration/           WordPress test suite (separate test database)
│   └── bootstrap-*.php
└── benchmarks/                Load scripts and recorded results
```

Rules:

* `src/` classes in the monitored request path (Collector, Instrumentation,
  Normalizer, Privacy, Sampling, Storage\DatabaseWriter) must not depend on
  Query, Rest, Admin or Aggregation. Those are only constructed in admin, REST,
  cron or CLI contexts.
* No class performs work in its constructor besides assigning dependencies.
* Each instrumentation class has a single `register()` method and catches every
  `\Throwable` inside its callbacks.
