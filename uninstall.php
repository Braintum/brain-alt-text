<?php
/**
 * Uninstall routine.
 *
 * Everything is kept unless a site chose to delete plugin data. Alt text in the Media Library is never deleted.
 *
 * @package BrainAltText
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Deletes plugin-only records of the current site, when that site asked for it.
 *
 * @since 1.0.0
 *
 * @return void
 */
function brain_alt_text_uninstall_site() {
	$settings = get_option( 'brain_alt_text_settings' );
	if ( ! is_array( $settings ) || false !== ( $settings['preserve_data_on_uninstall'] ?? true ) ) {
		return;
	}

	delete_post_meta_by_key( '_brain_alt_text_decorative' );
	delete_post_meta_by_key( '_brain_alt_text_excluded' );
	delete_option( 'brain_alt_text_settings' );
	delete_option( 'brain_alt_text_revoked' );
	delete_option( 'brain_alt_text_models' );
	delete_option( 'brain_alt_text_worker' );
	delete_option( 'brain_alt_text_server_job' );
	delete_option( 'brain_alt_text_db_version' );
	delete_transient( 'brain_alt_text_coverage' );

	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Removes the plugin's own tables.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i, %i, %i', $wpdb->prefix . 'brain_alt_text_jobs', $wpdb->prefix . 'brain_alt_text_state', $wpdb->prefix . 'brain_alt_text_log' ) );
}

if ( is_multisite() ) {
	$brain_alt_text_offset = 0;
	do {
		$brain_alt_text_sites = get_sites(
			array(
				'fields'  => 'ids',
				'number'  => 100,
				'offset'  => $brain_alt_text_offset,
				'orderby' => 'id',
			)
		);
		foreach ( $brain_alt_text_sites as $brain_alt_text_site ) {
			switch_to_blog( $brain_alt_text_site );
			brain_alt_text_uninstall_site();
			restore_current_blog();
		}
		$brain_alt_text_offset += 100;
	} while ( $brain_alt_text_sites );
} else {
	brain_alt_text_uninstall_site();
}//end if
