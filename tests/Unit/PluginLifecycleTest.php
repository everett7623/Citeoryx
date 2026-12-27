<?php
/**
 * Plugin lifecycle, deactivation, and key-storage regression tests.
 *
 * @package Citeoryx\Tests\Unit
 */

namespace Citeoryx\Tests\Unit;

use Citeoryx\Core\Activator;
use Citeoryx\Core\Deactivator;
use Citeoryx\Infrastructure\Encryption\KeyStore;
use Citeoryx\Infrastructure\Queue\AiAnalysisQueue;
use WP_UnitTestCase;

/**
 * Verifies activation option preservation, cron cleanup, and non-autoloaded key storage.
 */
class PluginLifecycleTest extends WP_UnitTestCase {

	/**
	 * Clean up test options and hooks.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		delete_option( 'citeoryx_remove_data_on_uninstall' );
		delete_option( 'citeoryx_activated_at' );
		( new KeyStore() )->delete( 'lifecycle_test_key' );
		Deactivator::deactivate();
		parent::tearDown();
	}

	/**
	 * Deactivation must clear parameterized single cron events including AI analysis tasks.
	 *
	 * @return void
	 */
	public function test_deactivate_unschedules_parameterized_cron_events(): void {
		wp_schedule_single_event( time() + 60, 'citeoryx_run_scan', array( 'run_id' => 999 ) );
		wp_schedule_single_event( time() + 60, AiAnalysisQueue::HOOK, array( 'task_id' => 'task-abc' ) );

		$this->assertNotFalse( wp_next_scheduled( 'citeoryx_run_scan', array( 'run_id' => 999 ) ) );
		$this->assertNotFalse( wp_next_scheduled( AiAnalysisQueue::HOOK, array( 'task_id' => 'task-abc' ) ) );

		Deactivator::deactivate();

		$this->assertFalse( wp_next_scheduled( 'citeoryx_run_scan', array( 'run_id' => 999 ) ) );
		$this->assertFalse( wp_next_scheduled( AiAnalysisQueue::HOOK, array( 'task_id' => 'task-abc' ) ) );
	}

	/**
	 * KeyStore must store encrypted keys with autoload disabled.
	 *
	 * @return void
	 */
	public function test_key_store_disables_autoload_and_round_trips_secret(): void {
		global $wpdb;

		$store = new KeyStore();
		$this->assertTrue( $store->set( 'lifecycle_test_key', 'secret-value-123' ) );
		$this->assertSame( 'secret-value-123', $store->get( 'lifecycle_test_key' ) );

		$autoload = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT autoload FROM %i WHERE option_name = %s',
				$wpdb->options,
				'citeoryx_key_lifecycle_test_key'
			)
		);
		$this->assertContains( $autoload, array( 'no', 'off' ) );
	}

	/**
	 * Re-activation must not overwrite an existing uninstall preference.
	 *
	 * @return void
	 */
	public function test_activate_preserves_existing_uninstall_preference(): void {
		update_option( 'citeoryx_remove_data_on_uninstall', true, false );

		Activator::initialize_options();

		$this->assertTrue( (bool) get_option( 'citeoryx_remove_data_on_uninstall', false ) );
	}
}
