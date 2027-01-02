<?php
/**
 * Background task scheduler.
 *
 * @package Citeoryx\Infrastructure\Queue
 */

namespace Citeoryx\Infrastructure\Queue;

use Citeoryx\Application\Analyze\IssueEngine;
use Citeoryx\Application\Scan\ContentScanner;
use Citeoryx\Application\Scan\LinkChecker;
use Citeoryx\Application\Search\SearchPerformanceImporter;
use Citeoryx\Domain\Content\ContentRepository;
use Citeoryx\Domain\Scan\ScanRun;
use Citeoryx\Domain\Scan\ScanRunRepository;
use Citeoryx\Infrastructure\Logging\Logger;

/**
 * Schedules and runs bounded background tasks.
 */
class Scheduler {

	private ContentScanner $scanner;
	private IssueEngine $issue_engine;
	private LinkChecker $link_checker;
	private ScanRunRepository $scan_repo;
	private SearchPerformanceImporter $search_importer;
	private ContentRepository $content_repo;

	public function __construct(
		ContentScanner $scanner,
		IssueEngine $issue_engine,
		LinkChecker $link_checker,
		ScanRunRepository $scan_repo,
		SearchPerformanceImporter $search_importer,
		ContentRepository $content_repo
	) {
		$this->scanner         = $scanner;
		$this->issue_engine    = $issue_engine;
		$this->link_checker    = $link_checker;
		$this->scan_repo       = $scan_repo;
		$this->search_importer = $search_importer;
		$this->content_repo    = $content_repo;
	}

	/**
	 * Detect content changes and queue single-item scans.
	 *
	 * @return void
	 */
	public function detect_changes(): void {
		$settings = get_option( 'citeoryx_settings', array() );
		if ( empty( $settings['auto_scan'] ) ) {
			return;
		}

		$window = get_option( 'citeoryx_change_detection_window', array() );
		if ( empty( $window ) ) {
			$window = array(
				'since'      => get_option( 'citeoryx_last_change_detection', current_datetime()->modify( '-1 hour' )->format( 'Y-m-d H:i:s' ) ),
				'until'      => current_time( 'mysql' ),
				'after_id'   => 0,
				'post_types' => $this->scanner->get_scan_post_types(),
			);
			update_option( 'citeoryx_change_detection_window', $window, false );
		}
		$posts = $this->content_repo->modified_post_ids(
			$window['post_types'],
			$window['since'],
			$window['until'],
			$window['after_id']
		);

		foreach ( $posts as $post_id ) {
			if ( ! $this->schedule_single_scan( (int) $post_id ) ) {
				return;
			}
		}

		if ( count( $posts ) === 100 ) {
			$window['after_id'] = (int) end( $posts );
			update_option( 'citeoryx_change_detection_window', $window, false );
			if ( function_exists( 'as_enqueue_async_action' ) ) {
				as_enqueue_async_action( 'citeoryx_change_detection_batch', array( 'after_id' => $window['after_id'] ), 'citeoryx', true );
			} else {
				wp_schedule_single_event( time() + 1, 'citeoryx_change_detection_batch', array( 'after_id' => $window['after_id'] ) );
			}
			return;
		}

		update_option( 'citeoryx_last_change_detection', $window['until'], false );
		delete_option( 'citeoryx_change_detection_window' );
	}

	/**
	 * Queue a persisted scan run.
	 *
	 * @param string               $scan_type Scan type.
	 * @param string               $trigger_type Trigger source.
	 * @param array<string, mixed> $config Additional config.
	 * @return ScanRun
	 */
	public function enqueue_scan( string $scan_type, string $trigger_type = 'manual', array $config = array() ): ScanRun {
		$running = $this->scan_repo->find_running();
		if ( $running ) {
			return $running;
		}

		$scan_started_at = current_time( 'mysql' );
		$modified_after  = 'incremental' === $scan_type
			? (string) get_option( 'citeoryx_last_incremental_scan', '' )
			: '';
		$post_types      = $this->scanner->get_scan_post_types( (array) ( $config['post_types'] ?? array() ) );

		$run               = new ScanRun();
		$run->scan_type    = $scan_type;
		$run->status       = 'queued';
		$run->trigger_type = $trigger_type;
		$run->total_items  = $this->scanner->count_items( $post_types, $modified_after ?: null );
		$run->config       = array_merge(
			$config,
			array(
				'post_types'       => $post_types,
				'after_id'         => 0,
				'offset'           => 0,
				'modified_after'   => $modified_after,
				'scan_started_at'  => $scan_started_at,
				'last_activity_at' => $scan_started_at,
			)
		);

		$run->id = $this->scan_repo->create( $run );
		if ( ! $run->id ) {
			$run->status    = 'failed';
			$run->error_log = __( '无法创建扫描任务。', 'citeoryx' );
			return $run;
		}

		if ( ! $this->schedule_run( $run->id ) ) {
			$this->scan_repo->mark_failed( $run->id, __( '无法调度扫描任务。', 'citeoryx' ) );
			$run = $this->scan_repo->find( $run->id ) ?: $run;
		}

		return $run;
	}

	/**
	 * Cancel an active scan run and clear its queued continuation.
	 *
	 * @param int $run_id Run ID.
	 * @return ScanRun|null
	 */
	public function cancel_scan( int $run_id ): ?ScanRun {
		$run = $this->scan_repo->find( $run_id );
		if ( ! $run ) {
			return null;
		}

		if ( in_array( $run->status, array( 'queued', 'running' ), true ) ) {
			$this->scan_repo->mark_cancelled( $run_id );
			wp_clear_scheduled_hook( 'citeoryx_run_scan', array( 'run_id' => $run_id ) );
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( 'citeoryx_run_scan', array( 'run_id' => $run_id ), 'citeoryx' );
			}
			$run = $this->scan_repo->find( $run_id ) ?: $run;
		}

		return $run;
	}

	/**
	 * Process one bounded scan batch and continue it when needed.
	 *
	 * @param int $run_id Run ID.
	 * @return void
	 */
	public function run_scan( int $run_id ): void {
		$lock_option = 'citeoryx_scan_batch_lock_' . $run_id;
		if ( ! $this->acquire_batch_lock( $lock_option ) ) {
			return;
		}

		try {
			$run = $this->scan_repo->find( $run_id );
			if ( ! $run || in_array( $run->status, array( 'completed', 'failed', 'cancelled' ), true ) ) {
				return;
			}

			if ( 'queued' === $run->status && ! $this->scan_repo->mark_running( $run_id ) ) {
				return;
			}
			$run = $this->scan_repo->find( $run_id ) ?: $run;

			$config = $run->config;
			$batch  = $this->scanner->scan_batch_after_id(
				(array) ( $config['post_types'] ?? array() ),
				(int) ( $config['after_id'] ?? 0 ),
				50,
				! empty( $config['modified_after'] ) ? (string) $config['modified_after'] : null
			);

			$failed = $run->failed_items + $batch['failed'];
			foreach ( $batch['items'] as $item ) {
				try {
					$this->issue_engine->analyze( $item );
				} catch ( \Throwable $exception ) {
					++$failed;
					Logger::error(
						'Content analysis failed during scan batch',
						array(
							'run_id'     => $run_id,
							'content_id' => $item->id,
							'exception'  => get_class( $exception ),
							'message'    => $exception->getMessage(),
						)
					);
				}
			}

			$processed                  = $run->processed_items + $batch['scanned'];
			$config['after_id']         = $batch['last_id'];
			$config['offset']           = $processed;
			$config['last_activity_at'] = current_time( 'mysql' );
			$run_status                 = $batch['complete'] ? 'completed' : 'running';

			// Guard against resurrecting a run that was cancelled while this batch executed.
			$updated = $this->scan_repo->update_progress( $run_id, $processed, $failed, $run_status, $run->total_items );
			if ( ! $updated ) {
				return;
			}

			$run->config = $config;
			$this->scan_repo->update_config( $run_id, $config );

			if ( $batch['complete'] ) {
				if ( 'incremental' === $run->scan_type ) {
					// Preserve edits made while this run was queued or processing.
					if ( ! empty( $config['scan_started_at'] ) && 0 === $failed ) {
						update_option( 'citeoryx_last_incremental_scan', $config['scan_started_at'], false );
					}
				}
				do_action( 'citeoryx_scan_completed', $run_id );
				return;
			}

			if ( ! $this->schedule_run( $run_id ) ) {
				$this->scan_repo->mark_failed( $run_id, __( '无法继续调度扫描任务。', 'citeoryx' ) );
			}
		} catch ( \Throwable $exception ) {
			Logger::error(
				'Scan batch failed',
				array(
					'run_id'    => $run_id,
					'exception' => get_class( $exception ),
					'message'   => $exception->getMessage(),
				)
			);
			$this->scan_repo->mark_failed( $run_id, $exception->getMessage() );
		} finally {
			delete_option( $lock_option );
		}
	}

	/**
	 * Acquire a short-lived non-autoload option lock to avoid duplicate concurrent batch workers.
	 *
	 * @param string $lock_option Option key.
	 * @param int    $ttl_seconds Stale lock expiry in seconds.
	 * @return bool
	 */
	private function acquire_batch_lock( string $lock_option, int $ttl_seconds = 300 ): bool {
		$now = time();
		if ( add_option( $lock_option, (string) $now, '', false ) ) {
			return true;
		}

		$existing = (int) get_option( $lock_option, 0 );
		if ( $existing > 0 && ( $now - $existing ) > $ttl_seconds ) {
			delete_option( $lock_option );
			return add_option( $lock_option, (string) $now, '', false );
		}

		return false;
	}

	/**
	 * Process a single post queued by change detection.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function scan_single_post( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}

		$item = $this->scanner->scan_post( $post_id, $post->post_type );
		if ( $item ) {
			$this->issue_engine->analyze( $item );
		}
	}

	/**
	 * Queue the scheduled incremental scan.
	 *
	 * @return void
	 */
	public function run_incremental_scan(): void {
		$settings = get_option( 'citeoryx_settings', array() );
		if ( ! empty( $settings['auto_scan'] ) ) {
			$this->enqueue_scan( 'incremental', 'scheduled' );
		}
	}

	/**
	 * Recalculate health for existing content.
	 *
	 * @return void
	 */
	public function recalc_health(): void {
		$this->schedule_health_batch( 0 );
	}

	/**
	 * Process one health batch and continue from an immutable ID cursor.
	 *
	 * @param int $after_id Last processed content ID.
	 * @return void
	 */
	public function recalc_health_batch( int $after_id = 0 ): void {
		$items = $this->content_repo->list_after_id( $after_id, 50 );
		if ( empty( $items ) ) {
			return;
		}

		$last_id = $after_id;
		foreach ( $items as $item ) {
			$this->issue_engine->analyze( $item );
			$last_id = (int) $item->id;
		}

		if ( count( $items ) >= 50 ) {
			$this->schedule_health_batch( $last_id );
		}
	}

	/**
	 * Check a bounded set of external links.
	 *
	 * @return void
	 */
	public function check_links(): void {
		$this->schedule_link_batch( 0 );
	}

	/**
	 * Process a small link batch and continue when more links remain.
	 *
	 * @param int $after_id Exclusive link ID cursor.
	 * @return void
	 */
	public function check_links_batch( int $after_id = 0 ): void {
		$result = $this->link_checker->check_batch( 5, $after_id );
		if ( $result['checked'] >= 5 ) {
			$this->schedule_link_batch( $result['last_id'] );
		}
	}

	public function ensure_search_performance_schedule(): void {
		if ( ! wp_next_scheduled( 'citeoryx_daily_search_performance_import' ) ) {
			wp_schedule_event( time(), 'daily', 'citeoryx_daily_search_performance_import' );
		}
	}

	public function import_search_performance(): void {
		$this->schedule_search_performance_batch( 0 );
	}

	public function import_search_performance_batch( int $after_id = 0 ): void {
		$result = $this->search_importer->import_batch( $after_id, 20 );
		if ( ! $result['complete'] ) {
			$this->schedule_search_performance_batch( $result['last_id'] );
		}
	}

	private function schedule_single_scan( int $post_id ): bool {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( 'citeoryx_scan_single_post', array( 'post_id' => $post_id ), 'citeoryx' ) ) {
				return true;
			}
			return (int) as_enqueue_async_action( 'citeoryx_scan_single_post', array( 'post_id' => $post_id ), 'citeoryx', true ) > 0;
		}

		return wp_next_scheduled( 'citeoryx_scan_single_post', array( 'post_id' => $post_id ) )
			|| wp_schedule_single_event( time() + 1, 'citeoryx_scan_single_post', array( 'post_id' => $post_id ) );
	}

	private function schedule_run( int $run_id ): bool {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			$action_id = as_enqueue_async_action( 'citeoryx_run_scan', array( 'run_id' => $run_id ), 'citeoryx', true );
			return (int) $action_id > 0;
		}

		return (bool) wp_schedule_single_event( time() + 1, 'citeoryx_run_scan', array( 'run_id' => $run_id ) );
	}

	private function schedule_health_batch( int $after_id ): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'citeoryx_recalc_health_batch', array( 'after_id' => $after_id ), 'citeoryx', true );
			return;
		}
		wp_schedule_single_event( time() + 1, 'citeoryx_recalc_health_batch', array( 'after_id' => $after_id ) );
	}

	private function schedule_link_batch( int $after_id ): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'citeoryx_check_links_batch', array( 'after_id' => $after_id ), 'citeoryx', true );
			return;
		}
		wp_schedule_single_event( time() + 1, 'citeoryx_check_links_batch', array( 'after_id' => $after_id ) );
	}

	private function schedule_search_performance_batch( int $after_id ): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'citeoryx_import_search_performance_batch', array( 'after_id' => $after_id ), 'citeoryx', true );
			return;
		}
		wp_schedule_single_event( time() + 1, 'citeoryx_import_search_performance_batch', array( 'after_id' => $after_id ) );
	}
}
