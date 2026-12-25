<?php
/**
 * Counts and filters images by alt text.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

/**
 * One definition of "missing alt text" for the dashboard and the Media Library filter.
 *
 * An image marked as decorative or excluded is not missing alt text.
 *
 * @since 1.0.0
 */
class Coverage {

	/**
	 * Filters of the Media Library.
	 */
	const FILTERS = array( 'missing', 'present', 'review', 'marked' );

	/**
	 * Transient with the counts, used only when counting is slow.
	 */
	const CACHE = 'brain_alt_text_coverage';

	/**
	 * Counts all images. A large library may get numbers that are up to 30 seconds old.
	 *
	 * @since 1.0.0
	 *
	 * @return array{total: int, present: int, marked: int, missing: int, unsupported: int, percent: int}
	 */
	public function counts(): array {
		global $wpdb;

		$known = get_transient( self::CACHE );
		if ( is_array( $known ) ) {
			return $known;
		}
		$start = microtime( true );

		$present   = self::condition( 'present' );
		$missing   = self::condition( 'missing' );
		$supported = "'" . implode( "', '", array_map( 'esc_sql', array( ...Image_Preparer::MIME_TYPES, ...Image_Preparer::MIME_ALIASES ) ) ) . "'";
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Core has no function for this count, and it has to be current. Conditions are prepared in condition(), the list is constant.
		$row = $wpdb->get_row(
			"SELECT COUNT(*) AS total, SUM( $present ) AS present, SUM( $missing ) AS missing, SUM( $missing AND {$wpdb->posts}.post_mime_type NOT IN ( $supported ) ) AS unsupported
			FROM {$wpdb->posts} WHERE {$wpdb->posts}.post_type = 'attachment' AND {$wpdb->posts}.post_mime_type LIKE 'image/%' AND {$wpdb->posts}.post_status <> 'trash'"
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$total   = (int) ( $row->total ?? 0 );
		$missing = (int) ( $row->missing ?? 0 );

		$counts = array(
			'total'       => $total,
			'present'     => (int) ( $row->present ?? 0 ),
			'marked'      => $total - $missing - (int) ( $row->present ?? 0 ),
			'missing'     => $missing,
			'unsupported' => (int) ( $row->unsupported ?? 0 ),
			// Rounded down, so 100 % really means all.
			'percent'     => $total > 0 ? (int) floor( 100 * ( $total - $missing ) / $total ) : 100,
		);
		// Only very large libraries need this. All others always see current numbers.
		if ( microtime( true ) - $start > 0.2 ) {
			set_transient( self::CACHE, $counts, 30 );
		}

		return $counts;
	}

	/**
	 * SQL condition on the posts table for a filter.
	 *
	 * @since 1.0.0
	 *
	 * @param string $filter One of FILTERS.
	 * @return string Prepared SQL without a leading AND.
	 */
	public static function condition( string $filter ): string {
		global $wpdb;

		$present = $wpdb->prepare( "EXISTS ( SELECT 1 FROM {$wpdb->postmeta} bat_alt WHERE bat_alt.post_id = {$wpdb->posts}.ID AND bat_alt.meta_key = %s AND TRIM( bat_alt.meta_value ) <> '' )", Attachment_Repository::META_ALT );
		$marked  = $wpdb->prepare( "EXISTS ( SELECT 1 FROM {$wpdb->postmeta} bat_mark WHERE bat_mark.post_id = {$wpdb->posts}.ID AND bat_mark.meta_key IN ( %s, %s ) AND bat_mark.meta_value = '1' )", Attachment_Repository::META_DECORATIVE, Attachment_Repository::META_EXCLUDED );

		switch ( $filter ) {
			case 'present':
				return $present;
			case 'marked':
				return $marked;
			case 'review':
				return $wpdb->prepare( "EXISTS ( SELECT 1 FROM %i bat_job WHERE bat_job.attachment_id = {$wpdb->posts}.ID AND bat_job.status = %s )", Installer::jobs_table(), Job_Repository::REVIEW );
			default:
				return "( NOT $present AND NOT $marked )";
		}
	}
}
