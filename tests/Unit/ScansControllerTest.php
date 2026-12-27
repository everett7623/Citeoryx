<?php
/**
 * Scan REST controller tests.
 *
 * @package Citeoryx\Tests\Unit
 */

namespace Citeoryx\Tests\Unit;

use Citeoryx\Core\Container;
use Citeoryx\Domain\Scan\ScanRunRepository;
use Citeoryx\Infrastructure\Queue\Scheduler;
use Citeoryx\Rest\Controllers\ScansController;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Tests for asynchronous scan creation.
 */
class ScansControllerTest extends WP_UnitTestCase {

	private int $run_id = 0;

	public function tearDown(): void {
		if ( $this->run_id ) {
			wp_clear_scheduled_hook( 'citeoryx_run_scan', array( 'run_id' => $this->run_id ) );
			global $wpdb;
			$wpdb->delete( $wpdb->prefix . CITEORYX_TABLE_SCAN_RUNS, array( 'id' => $this->run_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		parent::tearDown();
	}

	public function test_create_scan_returns_queued_task(): void {
		$request = new WP_REST_Request( 'POST', '/citeoryx/v1/scans' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'scan_type' => 'incremental' ) ) );

		$response     = ( new ScansController( new Container() ) )->create_scan( $request );
		$data         = $response->get_data()['data'];
		$this->run_id = (int) $data['id'];

		$this->assertSame( 202, $response->get_status() );
		$this->assertSame( 'queued', $data['status'] );
		$this->assertSame( 'incremental', $data['scan_type'] );
		$this->assertGreaterThan( 0, $data['id'] );
	}

	public function test_create_scan_rejects_unknown_type(): void {
		$request = new WP_REST_Request( 'POST', '/citeoryx/v1/scans' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'scan_type' => 'unknown' ) ) );

		$response = ( new ScansController( new Container() ) )->create_scan( $request );
		$this->assertSame( 400, $response->get_status() );
	}

	public function test_incremental_watermark_uses_enqueue_time(): void {
		$scheduler    = ( new Container() )->get( Scheduler::class );
		$run          = $scheduler->enqueue_scan( 'incremental' );
		$this->run_id = (int) $run->id;
		$this->assertArrayHasKey( 'scan_started_at', $run->config );
		$run->config['scan_started_at'] = '2020-01-01 00:00:00';
		( new ScanRunRepository() )->update_config( $run->id, $run->config );
		try {
			$scheduler->run_scan( $run->id );
			$this->assertSame( '2020-01-01 00:00:00', get_option( 'citeoryx_last_incremental_scan' ) );
		} finally {
			delete_option( 'citeoryx_last_incremental_scan' );
		}
	}

	public function test_stale_running_scan_auto_fails_and_unblocks_new_scan(): void {
		$repo       = new ScanRunRepository();
		$scheduler  = ( new Container() )->get( Scheduler::class );
		$stale_run  = $scheduler->enqueue_scan( 'full' );
		$stale_time = current_datetime()->modify( '-2 hours' )->format( 'Y-m-d H:i:s' );

		$stale_run->config['last_activity_at'] = $stale_time;
		$repo->update_config( $stale_run->id, $stale_run->config );

		$this->assertNull( $repo->find_running() );
		$refreshed = $repo->find( $stale_run->id );
		$this->assertNotNull( $refreshed );
		$this->assertSame( 'failed', $refreshed->status );

		$fresh_run    = $scheduler->enqueue_scan( 'full' );
		$this->run_id = (int) $fresh_run->id;
		$this->assertNotSame( $stale_run->id, $fresh_run->id );
		$this->assertSame( 'queued', $fresh_run->status );
	}

	public function test_cancel_scan_endpoint_cancels_active_run(): void {
		$controller   = new ScansController( new Container() );
		$scheduler    = ( new Container() )->get( Scheduler::class );
		$run          = $scheduler->enqueue_scan( 'full' );
		$this->run_id = (int) $run->id;

		$request = new WP_REST_Request( 'POST', '/citeoryx/v1/scans/' . $run->id . '/cancel' );
		$request->set_param( 'id', $run->id );
		$response = $controller->cancel_scan( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'cancelled', $response->get_data()['data']['status'] );
	}
}
