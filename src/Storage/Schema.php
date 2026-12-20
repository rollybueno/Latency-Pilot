<?php
/**
 * Versioned schema definitions.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Storage;

/**
 * Each migration is idempotent so a crashed migration can be re-run.
 */
final class Schema {

	/**
	 * Ordered migrations.
	 *
	 * @return array<int, callable(): void>
	 */
	public static function migrations(): array {
		return array(
			1 => array( self::class, 'migration_1' ),
			2 => array( self::class, 'migration_2' ),
		);
	}

	/**
	 * Latest schema version.
	 */
	public static function latest(): int {
		return (int) max( array_keys( self::migrations() ) );
	}

	/**
	 * Tables a migration must leave in place.
	 *
	 * @param int $version Migration version.
	 * @return string[]
	 */
	public static function tables( int $version ): array {
		return 1 === $version
			? array( Tables::TRANSACTIONS, Tables::SPANS, Tables::HTTP_CALLS, Tables::METRICS, Tables::SERVICES, Tables::DEPLOYMENTS )
			: array( Tables::FINDINGS );
	}

	/**
	 * Performance Insights findings: mutable lifecycle records (status changes
	 * from administrators and the analysis job must not overwrite each other,
	 * which rules out a serialized option).
	 */
	public static function migration_2(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		$t = Tables::name( Tables::FINDINGS );
		dbDelta(
			"CREATE TABLE {$t} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  blog_id int(10) unsigned NOT NULL DEFAULT 0,
  fingerprint char(32) NOT NULL,
  rule varchar(64) NOT NULL,
  category varchar(32) NOT NULL,
  severity tinyint(3) unsigned NOT NULL DEFAULT 1,
  confidence varchar(8) NOT NULL DEFAULT 'low',
  priority double NOT NULL DEFAULT 0,
  status varchar(16) NOT NULL DEFAULT 'new',
  subject_type varchar(32) NOT NULL DEFAULT '',
  subject varchar(191) NOT NULL DEFAULT '',
  group_key varchar(191) NOT NULL DEFAULT '',
  component varchar(100) NOT NULL DEFAULT '',
  txn_type varchar(16) NOT NULL DEFAULT '',
  occurrences double NOT NULL DEFAULT 0,
  samples int(10) unsigned NOT NULL DEFAULT 0,
  impact_ms double NOT NULL DEFAULT 0,
  evidence mediumtext NULL,
  first_seen_ms bigint(20) unsigned NOT NULL,
  last_seen_ms bigint(20) unsigned NOT NULL,
  detections int(10) unsigned NOT NULL DEFAULT 1,
  days_seen int(10) unsigned NOT NULL DEFAULT 1,
  last_day int(10) unsigned NOT NULL DEFAULT 0,
  reopened int(10) unsigned NOT NULL DEFAULT 0,
  status_changed_ms bigint(20) unsigned NOT NULL DEFAULT 0,
  status_by varchar(16) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY blog_fingerprint (blog_id,fingerprint),
  KEY blog_status_priority (blog_id,status,priority),
  KEY last_seen (last_seen_ms)
) {$c};"
		);
	}

	/**
	 * Phase 1 tables.
	 */
	public static function migration_1(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();

		$t = Tables::name( Tables::TRANSACTIONS );
		dbDelta(
			"CREATE TABLE {$t} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  blog_id int(10) unsigned NOT NULL DEFAULT 0,
  trace_id char(32) NOT NULL,
  started_ms bigint(20) unsigned NOT NULL,
  recorded_ms bigint(20) unsigned NOT NULL,
  type varchar(16) NOT NULL,
  name varchar(191) NOT NULL,
  method varchar(10) NOT NULL DEFAULT '',
  status smallint(5) unsigned NOT NULL DEFAULT 0,
  duration_us int(10) unsigned NOT NULL DEFAULT 0,
  memory_peak bigint(20) unsigned NOT NULL DEFAULT 0,
  db_queries int(10) unsigned NOT NULL DEFAULT 0,
  db_time_us int(10) unsigned DEFAULT NULL,
  http_count smallint(5) unsigned NOT NULL DEFAULT 0,
  http_time_us int(10) unsigned NOT NULL DEFAULT 0,
  is_error tinyint(1) NOT NULL DEFAULT 0,
  error_class varchar(32) NOT NULL DEFAULT '',
  logged_in tinyint(1) NOT NULL DEFAULT 0,
  component varchar(100) NOT NULL DEFAULT '',
  in_sample tinyint(1) NOT NULL DEFAULT 1,
  weight float NOT NULL DEFAULT 1,
  has_trace tinyint(1) NOT NULL DEFAULT 0,
  trace_reason varchar(16) NOT NULL DEFAULT '',
  meta text NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY trace_id (trace_id),
  KEY started_ms (started_ms),
  KEY blog_started (blog_id,started_ms),
  KEY type_name (type,name(64),started_ms),
  KEY has_trace (has_trace,started_ms)
) {$c};"
		);

		$t = Tables::name( Tables::SPANS );
		dbDelta(
			"CREATE TABLE {$t} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  trace_id char(32) NOT NULL,
  started_ms bigint(20) unsigned NOT NULL,
  span_id smallint(5) unsigned NOT NULL,
  parent_id smallint(5) unsigned NOT NULL DEFAULT 0,
  kind varchar(16) NOT NULL,
  name varchar(191) NOT NULL,
  start_us int(10) unsigned NOT NULL DEFAULT 0,
  duration_us int(10) unsigned NOT NULL DEFAULT 0,
  component varchar(100) NOT NULL DEFAULT '',
  meta text NULL,
  PRIMARY KEY  (id),
  KEY trace_span (trace_id,span_id),
  KEY started_ms (started_ms)
) {$c};"
		);

		$t = Tables::name( Tables::HTTP_CALLS );
		dbDelta(
			"CREATE TABLE {$t} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  blog_id int(10) unsigned NOT NULL DEFAULT 0,
  trace_id char(32) NOT NULL,
  started_ms bigint(20) unsigned NOT NULL,
  recorded_ms bigint(20) unsigned NOT NULL,
  host varchar(191) NOT NULL,
  endpoint varchar(191) NOT NULL,
  method varchar(10) NOT NULL DEFAULT '',
  status smallint(5) unsigned NOT NULL DEFAULT 0,
  duration_us int(10) unsigned NOT NULL DEFAULT 0,
  error_class varchar(32) NOT NULL DEFAULT '',
  blocking tinyint(1) NOT NULL DEFAULT 1,
  short_circuited tinyint(1) NOT NULL DEFAULT 0,
  component varchar(100) NOT NULL DEFAULT '',
  caller varchar(191) NOT NULL DEFAULT '',
  txn_type varchar(16) NOT NULL DEFAULT '',
  txn_name varchar(191) NOT NULL DEFAULT '',
  in_sample tinyint(1) NOT NULL DEFAULT 1,
  weight float NOT NULL DEFAULT 1,
  PRIMARY KEY  (id),
  KEY started_ms (started_ms),
  KEY host_started (host,started_ms),
  KEY trace_id (trace_id)
) {$c};"
		);

		$t = Tables::name( Tables::METRICS );
		dbDelta(
			"CREATE TABLE {$t} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  blog_id int(10) unsigned NOT NULL DEFAULT 0,
  bucket_size int(10) unsigned NOT NULL,
  bucket_start bigint(20) unsigned NOT NULL,
  dim varchar(16) NOT NULL,
  dim_key varchar(191) NOT NULL,
  key_hash char(32) NOT NULL,
  count double NOT NULL DEFAULT 0,
  samples int(10) unsigned NOT NULL DEFAULT 0,
  errors double NOT NULL DEFAULT 0,
  slow double NOT NULL DEFAULT 0,
  sum_us double NOT NULL DEFAULT 0,
  max_us int(10) unsigned NOT NULL DEFAULT 0,
  sum_mem double NOT NULL DEFAULT 0,
  max_mem bigint(20) unsigned NOT NULL DEFAULT 0,
  db_queries double NOT NULL DEFAULT 0,
  db_us double NOT NULL DEFAULT 0,
  db_us_n double NOT NULL DEFAULT 0,
  http_n double NOT NULL DEFAULT 0,
  http_us double NOT NULL DEFAULT 0,
  hist text NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY bucket_key (blog_id,bucket_size,dim,key_hash,bucket_start),
  KEY dim_time (bucket_size,dim,bucket_start)
) {$c};"
		);

		$t = Tables::name( Tables::SERVICES );
		dbDelta(
			"CREATE TABLE {$t} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  host varchar(191) NOT NULL,
  first_seen_ms bigint(20) unsigned NOT NULL,
  last_seen_ms bigint(20) unsigned NOT NULL,
  label varchar(191) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY host (host)
) {$c};"
		);

		$t = Tables::name( Tables::DEPLOYMENTS );
		dbDelta(
			"CREATE TABLE {$t} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  blog_id int(10) unsigned NOT NULL DEFAULT 0,
  created_ms bigint(20) unsigned NOT NULL,
  source varchar(32) NOT NULL,
  label varchar(191) NOT NULL DEFAULT '',
  component varchar(100) NOT NULL DEFAULT '',
  version_from varchar(64) NOT NULL DEFAULT '',
  version_to varchar(64) NOT NULL DEFAULT '',
  commit_hash varchar(64) NOT NULL DEFAULT '',
  meta text NULL,
  PRIMARY KEY  (id),
  KEY blog_created (blog_id,created_ms)
) {$c};"
		);
	}
}
