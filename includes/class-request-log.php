<?php
/**
 * Log of requests to the AI provider.
 *
 * @package BrainAltText
 */

namespace BrainAltText;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- The plugin's own table has no WordPress API, and the log must show the latest entries.

/**
 * One row for every request that was sent, with its result and use.
 *
 * The row is written before the request leaves, so a request also shows up when PHP is stopped before the answer
 * arrives. The log never holds image data, prompts, answers, credentials or messages of the provider. A problem with
 * the log never stops a request.
 *
 * @since 1.0.0
 */
class Request_Log {

	const SENT     = 'sent';
	const ANSWERED = 'answered';
	const FAILED   = 'failed';

	/**
	 * No filter: everything from the first to the last possible date.
	 */
	const ALL = array(
		'from'   => '1970-01-01 00:00:00',
		'to'     => '9999-12-31 00:00:00',
		'status' => '',
		'source' => '',
	);

	/**
	 * Notes a request that is about to be sent.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $source        What started it: manual, bulk or upload.
	 * @param string $provider_id   Provider.
	 * @param string $model_id      Chosen model, or an empty string for the first one of the provider.
	 * @return int ID of the entry, or 0.
	 */
	public function start( int $attachment_id, string $source, string $provider_id, string $model_id ): int {
		global $wpdb;

		$added = $wpdb->insert(
			Installer::log_table(),
			array(
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
				'attachment_id' => $attachment_id,
				'source'        => $source,
				'provider_id'   => $provider_id,
				'model_id'      => $model_id,
				'status'        => self::SENT,
			)
		);

		return $added ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Completes an entry.
	 *
	 * @since 1.0.0
	 *
	 * @param int                  $id   ID from start().
	 * @param array<string, mixed> $data Columns: status, reason, model_id, input_tokens, output_tokens, cost, duration.
	 * @return void
	 */
	public function finish( int $id, array $data ): void {
		if ( $id > 0 ) {
			$GLOBALS['wpdb']->update( Installer::log_table(), $data, array( 'id' => $id ) );
		}
	}

	/**
	 * Removes an entry when it turned out that nothing was sent.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id ID from start().
	 * @return void
	 */
	public function discard( int $id ): void {
		if ( $id > 0 ) {
			$GLOBALS['wpdb']->delete( Installer::log_table(), array( 'id' => $id ) );
		}
	}

	/**
	 * One page of entries, latest first.
	 *
	 * @since 1.0.0
	 *
	 * @param array{from: string, to: string, status: string, source: string} $filter   Filter, with UTC dates. The end is not included.
	 * @param int                                                             $page     Page, starting at 1.
	 * @param int                                                             $per_page Entries per page.
	 * @return object[]
	 */
	public function page( array $filter, int $page, int $per_page ): array {
		global $wpdb;

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE created_at >= %s AND created_at < %s AND ( %s = '' OR status = %s ) AND ( %s = '' OR source = %s ) ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d",
				Installer::log_table(),
				$filter['from'],
				$filter['to'],
				$filter['status'],
				$filter['status'],
				$filter['source'],
				$filter['source'],
				$per_page,
				( max( 1, $page ) - 1 ) * $per_page
			)
		);
	}

	/**
	 * Sums for all entries that match a filter.
	 *
	 * @since 1.0.0
	 *
	 * @param array{from: string, to: string, status: string, source: string} $filter Filter as in page().
	 * @return array{requests: int, failed: int, counted: int, input: int, output: int, priced: int, cost: int} Cost in millionths of a dollar. "counted" and "priced" are the numbers of entries with tokens and with a cost.
	 */
	public function totals( array $filter ): array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS requests, SUM( status = %s ) AS failed, COUNT( input_tokens ) AS counted, SUM( input_tokens ) AS input, SUM( output_tokens ) AS output, COUNT( cost ) AS priced, SUM( cost ) AS cost
				FROM %i WHERE created_at >= %s AND created_at < %s AND ( %s = '' OR status = %s ) AND ( %s = '' OR source = %s )",
				self::FAILED,
				Installer::log_table(),
				$filter['from'],
				$filter['to'],
				$filter['status'],
				$filter['status'],
				$filter['source'],
				$filter['source']
			),
			ARRAY_A
		);

		return array_map( 'intval', $row ? $row : array_fill_keys( array( 'requests', 'failed', 'counted', 'input', 'output', 'priced', 'cost' ), 0 ) );
	}

	/**
	 * Deletes all entries. The request limits have their own counters and stay as they are.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function clear(): bool {
		global $wpdb;

		return false !== $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Installer::log_table() ) );
	}

	/**
	 * Deletes old entries.
	 *
	 * @since 1.0.0
	 *
	 * @param int $days Days to keep entries, or 0 to keep them all.
	 * @return int Number of deleted entries.
	 */
	public function purge( int $days ): int {
		global $wpdb;

		$deleted = 0;
		if ( $days > 0 ) {
			$before = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
			// In parts, so a large log does not lock the table for long. The rest follows the next time.
			for ( $i = 0; $i < 20; $i++ ) {
				$part     = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s LIMIT 5000', Installer::log_table(), $before ) );
				$deleted += $part;
				if ( $part < 5000 ) {
					break;
				}
			}
		}

		return $deleted;
	}

	/**
	 * Estimated cost in millionths of a dollar. Prices per million tokens make this a simple product.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $settings Settings with the prices the administrator entered.
	 * @param int|null             $input    Input tokens.
	 * @param int|null             $output   Output tokens.
	 * @return int|null Null when tokens or prices are not known.
	 */
	public static function cost( array $settings, ?int $input, ?int $output ): ?int {
		if ( null === $input || null === $output || '' === $settings['price_input'] || '' === $settings['price_output'] ) {
			return null;
		}

		return (int) round( $input * (float) $settings['price_input'] + $output * (float) $settings['price_output'] );
	}
}
