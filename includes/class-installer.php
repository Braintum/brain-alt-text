<?php
/**
 * Database schema and plugin lifecycle.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- The plugin's own tables have no WordPress API, and queue state must not be cached.

/**
 * Creates the per-site tables when they are first needed.
 *
 * @since 1.0.0
 */
class Installer {

	const VERSION_OPTION = 'brain_alt_text_db_version';
	const DB_VERSION     = 3;

	/**
	 * Name of the job table of the current site.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function jobs_table(): string {
		return $GLOBALS['wpdb']->prefix . 'brain_alt_text_jobs';
	}

	/**
	 * Name of the one-row table with request counters, the worker lock, the pause switch and the library run.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function state_table(): string {
		return $GLOBALS['wpdb']->prefix . 'brain_alt_text_state';
	}

	/**
	 * Name of the table with one row for each request to the provider.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function log_table(): string {
		return $GLOBALS['wpdb']->prefix . 'brain_alt_text_log';
	}

	/**
	 * Whether the tables of the current site exist in the current version.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function is_installed(): bool {
		return self::DB_VERSION === (int) get_option( self::VERSION_OPTION );
	}

	/**
	 * Creates or updates the tables of the current site if needed.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether the tables are ready.
	 */
	public static function maybe_install(): bool {
		return self::is_installed() || self::install();
	}

	/**
	 * Creates or updates the tables.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether the tables are ready.
	 */
	public static function install(): bool {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$jobs    = self::jobs_table();
		$state   = self::state_table();
		$log     = self::log_table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE $jobs (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  attachment_id bigint(20) unsigned NOT NULL,
  run_id varchar(36) DEFAULT NULL,
  source varchar(20) NOT NULL,
  apply_mode varchar(20) NOT NULL,
  status varchar(20) NOT NULL,
  attempts smallint(5) unsigned NOT NULL DEFAULT 0,
  available_at datetime NOT NULL,
  lease_token varchar(64) DEFAULT NULL,
  lease_until datetime DEFAULT NULL,
  settings_fingerprint varchar(64) DEFAULT NULL,
  source_fingerprint varchar(64) DEFAULT NULL,
  provider_id varchar(100) DEFAULT NULL,
  model_id varchar(200) DEFAULT NULL,
  candidate text DEFAULT NULL,
  reason varchar(191) DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  finished_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY attachment_id (attachment_id),
  KEY status_available (status,available_at,id),
  KEY run_status (run_id,status),
  KEY status_lease (status,lease_until)
) $charset;
CREATE TABLE $state (
  id tinyint(3) unsigned NOT NULL,
  usage_day int(10) unsigned NOT NULL DEFAULT 0,
  day_count int(10) unsigned NOT NULL DEFAULT 0,
  usage_minute int(10) unsigned NOT NULL DEFAULT 0,
  minute_count int(10) unsigned NOT NULL DEFAULT 0,
  lock_token varchar(64) NOT NULL DEFAULT '',
  lock_until int(10) unsigned NOT NULL DEFAULT 0,
  paused_at int(10) unsigned NOT NULL DEFAULT 0,
  run_version int(10) unsigned NOT NULL DEFAULT 0,
  run_data text DEFAULT NULL,
  PRIMARY KEY  (id)
) $charset;
CREATE TABLE $log (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  attachment_id bigint(20) unsigned NOT NULL,
  source varchar(20) NOT NULL,
  provider_id varchar(100) NOT NULL,
  model_id varchar(200) NOT NULL,
  status varchar(20) NOT NULL,
  reason varchar(191) DEFAULT NULL,
  input_tokens int(10) unsigned DEFAULT NULL,
  output_tokens int(10) unsigned DEFAULT NULL,
  cost bigint(20) unsigned DEFAULT NULL,
  duration int(10) unsigned DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY created_at (created_at)
) $charset;"
		);

		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (id) VALUES (1)', $state ) );

		// Without the state row no request can be counted, so report failure and stay stopped.
		if (
			'1' !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = 1', $state ) )
			|| $jobs !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $jobs ) ) )
			|| $log !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $log ) ) )
		) {
			return false;
		}

		update_option( self::VERSION_OPTION, self::DB_VERSION, true );
		Scheduler::schedule_maintenance();

		return true;
	}

	/**
	 * Prepares the current site. Other sites of a network are prepared when they first need it.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function activate(): void {
		self::install();
		( new Plugin() )->queue()->wake();
	}

	/**
	 * Stops scheduled work and takes the lock and running jobs away from a worker. Nothing is deleted.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		Scheduler::clear();
		if ( self::is_installed() ) {
			Worker_Lock::revoke();
			( new Job_Repository() )->release_running();
		}
	}

	/**
	 * Adds the plugin's tables to those removed when a site is deleted from a network.
	 *
	 * @since 1.0.0
	 *
	 * @param string[] $tables Table names.
	 * @return string[]
	 */
	public static function add_site_tables( $tables ) {
		$tables   = (array) $tables;
		$tables[] = self::jobs_table();
		$tables[] = self::state_table();
		$tables[] = self::log_table();

		return $tables;
	}
}
