# Latency Pilot

Application Performance Monitoring and Request Tracing.

Self-hosted application performance monitoring for WordPress. See `docs/` for the design:

1. [Architecture](docs/01-architecture.md)
2. [Directory structure](docs/02-directory-structure.md)
3. [Database schema, migrations, privacy](docs/03-data-model.md)
4. [Transaction and span model](docs/04-transaction-span-model.md)
5. [Instrumentation capability matrix](docs/05-capability-matrix.md)
6. [Roadmap](docs/06-roadmap.md)
7. [Benchmarking plan](docs/07-benchmarking.md) and [results](benchmarks/RESULTS.md)
8. [Performance Insights Engine](docs/08-insights.md)

## Build

```bash
composer install          # dev tools only; the plugin itself has no runtime Composer dependencies
npm install
npm run build             # assets/src → build/
```

## Quality checks

```bash
composer lint             # PHPCS: WordPress Coding Standards + PHPCompatibilityWP
composer analyse          # PHPStan level 6 (WordPress extension)
composer test:unit        # pure PHP, no WordPress
npm run lint:js && npm run typecheck && npm run test:js
```

Integration tests need a **dedicated, disposable** database. Copy
`vendor/wp-phpunit/wp-phpunit/wp-tests-config.php`, point `DB_NAME` at an empty
database and `ABSPATH` at a WordPress install, then:

```bash
export WP_PHPUNIT__TESTS_CONFIG=/path/to/wp-tests-config.php
LATENCY_PILOT_INTEGRATION=1 vendor/bin/phpunit --testsuite integration
LATENCY_PILOT_INTEGRATION=1 WP_MULTISITE=1 vendor/bin/phpunit --testsuite integration
```

## Renaming

Name, slug, option keys, table prefix, capabilities, REST namespace and cron
hooks live in `src/Meta.php`. The text domain `latency-pilot` must stay a literal in
each translation call, so renaming it is a search-and-replace; the PHP
namespace `LatencyPilot\` likewise.

## WP-CLI

`wp latency-pilot status | aggregate | prune | migrate | deploy | purge | insights run|list`
