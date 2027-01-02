<?php
/**
 * Scan run repository.
 *
 * @package Citeoryx\Domain\Scan
 */

namespace Citeoryx\Domain\Scan;

use Citeoryx\Infrastructure\Cache\RestResponseCache;

/**
 * Repository for scan runs.
 */
class ScanRunRepository {

	public const STALE_RUN_TIMEOUT = 1800;

	/**
	 * Table name.
	 *
	 * @return string
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . CITEORYX_TABLE_SCAN_RUNS;
	}

	/**
	 * Create scan run.
	 *
	 * @param ScanRun $run Scan run.
	 * @return int
	 */
	public function create( ScanRun $run ): int {
		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->table(),
			array(
				'scan_type'       => $run->scan_type,
				'status'          => $run->status,
				'total_items'     => $run->total_items,
				'processed_items' => $run->processed_items,
				'failed_items'    => $run->failed_items,
				'trigger_type'    => $run->trigger_type,
				'config_json'     => $run->config ? wp_json_encode( $run->config ) : null,
				'started_at'      => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s' )
		);
		RestResponseCache::invalidate();

		return (int) $wpdb->insert_id;
	}

	/**
	 * Find by ID.
	 *
	 * @param int $id Scan run ID.
	 * @return ScanRun|null
	 */
	public function find( int $id ): ?ScanRun {
		global $wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				$this->table(),
				$id
			)
		);

		if ( ! $row ) {
			return null;
		}

		return ScanRun::from_row( $row );
	}

	/**
	 * Find an existing queued or running scan, auto-failing stale zombie runs.
	 *
	 * @param int $stale_seconds Seconds without batch progress before marking failed.
	 * @return ScanRun|null
	 */
	public function find_running( int $stale_seconds = self::STALE_RUN_TIMEOUT ): ?ScanRun {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status IN ('queued', 'running') ORDER BY id DESC", $this->table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( empty( $rows ) ) {
			return null;
		}

		$active = null;
		foreach ( $rows as $row ) {
			$run = ScanRun::from_row( $row );
			if ( $stale_seconds > 0 && $this->is_stale_run( $run, $stale_seconds ) ) {
				$this->mark_failed(
					(int) $run->id,
					__( '扫描任务长时间无进展，已自动标记为失败以便重新发起扫描。', 'citeoryx' )
				);
				continue;
			}
			if ( null === $active ) {
				$active = $run;
			}
		}

		return $active;
	}

	/**
	 * Check whether an active scan run has gone without progress past the stale threshold.
	 *
	 * @param ScanRun $run           Active scan run.
	 * @param int     $stale_seconds Stale threshold in seconds.
	 * @return bool
	 */
	private function is_stale_run( ScanRun $run, int $stale_seconds ): bool {
		$last_activity = ! empty( $run->config['last_activity_at'] ) && is_string( $run->config['last_activity_at'] )
			? $run->config['last_activity_at']
			: (string) ( $run->started_at ?? '' );

		if ( '' === $last_activity ) {
			return false;
		}

		$activity_time = date_create_immutable( $last_activity, wp_timezone() );
		if ( ! $activity_time ) {
			return false;
		}

		return ( current_datetime()->getTimestamp() - $activity_time->getTimestamp() ) >= $stale_seconds;
	}

	/**
	 * Mark a queued or running scan as cancelled.
	 *
	 * @param int $id Run ID.
	 * @return bool True when the run transitioned to cancelled.
	 */
	public function mark_cancelled( int $id ): bool {
		global $wpdb;

		$updated = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"UPDATE %i SET status = 'cancelled', finished_at = %s WHERE id = %d AND status IN ('queued', 'running')",
				$this->table(),
				current_time( 'mysql' ),
				$id
			)
		);

		if ( is_int( $updated ) && $updated > 0 ) {
			RestResponseCache::invalidate();
			return true;
		}

		return false;
	}

	/**
	 * Mark a queued run as running.
	 *
	 * @param int $id Run ID.
	 * @return bool True when this call acquired the queued run.
	 */
	public function mark_running( int $id ): bool {
		global $wpdb;

		$result = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->table(),
			array(
				'status'     => 'running',
				'started_at' => current_time( 'mysql' ),
			),
			array(
				'id'     => $id,
				'status' => 'queued',
			),
			array( '%s', '%s' ),
			array( '%d', '%s' )
		);
		if ( 1 === $result ) {
			RestResponseCache::invalidate();
		}
		return 1 === $result;
	}

	/**
	 * Update progress only while the scan run is still actively running.
	 *
	 * @param int      $id Scan run ID.
	 * @param int      $processed Processed count.
	 * @param int      $failed Failed count.
	 * @param string   $status Status.
	 * @param int|null $total Total count when known.
	 * @return bool True when the active run row was updated.
	 */
	public function update_progress( int $id, int $processed, int $failed, string $status, ?int $total = null ): bool {
		global $wpdb;

		$data    = array(
			'processed_items' => $processed,
			'failed_items'    => $failed,
			'status'          => $status,
		);
		$formats = array( '%d', '%d', '%s' );
		if ( null !== $total ) {
			$data['total_items'] = $total;
			$formats[]           = '%d';
		}

		if ( in_array( $status, array( 'completed', 'failed', 'cancelled' ), true ) ) {
			$data['finished_at'] = current_time( 'mysql' );
			$formats[]           = '%s';
		}

		$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->table(),
			$data,
			array(
				'id'     => $id,
				'status' => 'running',
			),
			$formats,
			array( '%d', '%s' )
		);
		if ( false !== $updated && $updated > 0 ) {
			RestResponseCache::invalidate();
			return true;
		}

		$current = $this->find( $id );
		return null !== $current && $current->status === $status && 'running' === $status;
	}

	/**
	 * Persist the batch cursor and config for a running task.
	 *
	 * @param int                  $id Run ID.
	 * @param array<string, mixed> $config Scan config including the batch cursor.
	 * @return void
	 */
	public function update_config( int $id, array $config ): void {
		global $wpdb;

		$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->table(),
			array( 'config_json' => wp_json_encode( $config ) ),
			array( 'id' => $id ),
			array( '%s' ),
			array( '%d' )
		);
		if ( false !== $updated && $updated > 0 ) {
			RestResponseCache::invalidate();
		}
	}

	/**
	 * Persist a failed task with a bounded error message.
	 *
	 * @param int    $id Run ID.
	 * @param string $message Error message.
	 * @return void
	 */
	public function mark_failed( int $id, string $message ): void {
		global $wpdb;

		$clean_message = sanitize_text_field( $message );
		$truncated     = function_exists( 'mb_substr' )
			? mb_substr( $clean_message, 0, 2000 )
			: substr( $clean_message, 0, 2000 );

		$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->table(),
			array(
				'status'      => 'failed',
				'finished_at' => current_time( 'mysql' ),
				'error_log'   => $truncated,
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
		if ( false !== $updated && $updated > 0 ) {
			RestResponseCache::invalidate();
		}
	}

	/**
	 * List scan runs.
	 *
	 * @param int $page Page.
	 * @param int $per_page Per page.
	 * @return array{items: array<ScanRun>, total: int}
	 */
	public function list( int $page = 1, int $per_page = 20 ): array {
		global $wpdb;

		$page     = max( 1, $page );
		$per_page = max( 1, min( 100, $per_page ) );
		$offset   = ( $page - 1 ) * $per_page;
		$total    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $this->table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT * FROM %i ORDER BY started_at DESC LIMIT %d OFFSET %d',
				$this->table(),
				$per_page,
				$offset
			)
		);

		$items = array();
		foreach ( $rows as $row ) {
			$items[] = ScanRun::from_row( $row );
		}

		return array(
			'items' => $items,
			'total' => $total,
		);
	}
}
