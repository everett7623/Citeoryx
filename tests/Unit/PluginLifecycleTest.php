<?php
/**
 * Plugin lifecycle, deactivation, and key-storage regression tests.
 *
 * @package Citeoryx\Tests\Unit
 */

namespace Citeoryx\Tests\Unit;

use Citeoryx\Core\Activator;
use Citeoryx\Core\Deactivator;
use Citeoryx\Domain\Content\ContentItem;
use Citeoryx\Domain\Content\ContentRepository;
use Citeoryx\Domain\Issue\Issue;
use Citeoryx\Domain\Issue\IssueRepository;
use Citeoryx\Infrastructure\Encryption\KeyStore;
use Citeoryx\Infrastructure\Queue\AiAnalysisQueue;
use Citeoryx\Support\Privacy;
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

	/**
	 * Privacy export must follow WordPress exporter schema and erase both issue and content assignments.
	 *
	 * @return void
	 */
	public function test_privacy_export_and_erase_follow_wordpress_contract(): void {
		$user_id = self::factory()->user->create( array( 'user_email' => 'privacy-check@example.com' ) );
		$c_repo  = new ContentRepository();
		$i_repo  = new IssueRepository();

		$item                   = new ContentItem();
		$item->object_type      = 'post';
		$item->post_type        = 'post';
		$item->canonical_url    = home_url( '/privacy-item' );
		$item->url_hash         = md5( $item->canonical_url );
		$item->assigned_user_id = $user_id;
		$item->id               = $c_repo->save( $item );

		$issue                   = new Issue();
		$issue->content_id       = $item->id;
		$issue->issue_code       = 'CX_CONTENT_THIN_VALUE';
		$issue->category         = 'content';
		$issue->title            = 'Privacy test issue';
		$issue->assigned_user_id = $user_id;
		$issue->id               = $i_repo->save( $issue );

		$privacy  = new Privacy();
		$exported = $privacy->export_data( 'privacy-check@example.com' );
		$this->assertTrue( $exported['done'] );
		$this->assertCount( 1, $exported['data'] );
		$this->assertSame( 'citeoryx', $exported['data'][0]['group_id'] );
		$this->assertSame( 'citeoryx-user-' . $user_id, $exported['data'][0]['item_id'] );

		$erased = $privacy->erase_data( 'privacy-check@example.com' );
		$this->assertTrue( $erased['items_removed'] );
		$this->assertNull( $c_repo->find( $item->id )->assigned_user_id );
		$this->assertNull( $i_repo->find( $issue->id )->assigned_user_id );

		$erased_again = $privacy->erase_data( 'privacy-check@example.com' );
		$this->assertFalse( $erased_again['items_removed'] );
	}
}
