<?php
/**
 * Main plugin class.
 *
 * @package Citeoryx\Core
 */

namespace Citeoryx\Core;

use Citeoryx\Admin\Menu;
use Citeoryx\Admin\Assets;
use Citeoryx\Admin\Notices;
use Citeoryx\Rest\Router;
use Citeoryx\Infrastructure\Queue\Scheduler;
use Citeoryx\Infrastructure\Queue\AiAnalysisQueue;
use Citeoryx\Infrastructure\Database\SchemaManager;
use Citeoryx\Infrastructure\Cache\RestResponseCache;
use Citeoryx\Support\Privacy;
use Citeoryx\Integrations\SearchConsole\GoogleOAuth;
use Citeoryx\Application\Notifications\WeeklyDigest;
use Citeoryx\Application\Notifications\CriticalIssueNotifier;
use Citeoryx\Application\Scan\ContentScanner;
use Citeoryx\Application\Search\SearchIntegrationHealth;

/**
 * Main plugin orchestrator.
 */
class Plugin {

	/**
	 * Service container.
	 *
	 * @var Container
	 */
	private Container $container;

	/**
	 * Constructor.
	 *
	 * @param Container $container Service container.
	 */
	public function __construct( Container $container ) {
		$this->container = $container;
	}

	/**
	 * Run the plugin.
	 *
	 * @return void
	 */
	public function run(): void {
		$this->set_locale();
		$this->register_cache_invalidation();
		$this->register_content_lifecycle();
		$this->register_admin();
		$this->register_rest();
		$this->register_queue();
		$this->register_privacy();
		$this->run_migrations();
		$this->register_cli();
	}

	/**
	 * Keep indexed content inventory aligned when posts are trashed or deleted.
	 *
	 * @return void
	 */
	private function register_content_lifecycle(): void {
		add_action( 'wp_trash_post', array( $this, 'handle_post_removed' ) );
		add_action( 'before_delete_post', array( $this, 'handle_post_removed' ) );
	}

	/**
	 * Remove trashed or deleted WordPress posts from inventory.
	 *
	 * @param int|string $post_id WordPress post ID.
	 * @return void
	 */
	public function handle_post_removed( $post_id ): void {
		$this->container->get( ContentScanner::class )->remove_post( (int) $post_id );
	}

	/**
	 * Invalidate aggregate payloads when detected SEO plugins change.
	 *
	 * @return void
	 */
	private function register_cache_invalidation(): void {
		add_action( 'activated_plugin', array( RestResponseCache::class, 'invalidate' ), 10, 0 );
		add_action( 'deactivated_plugin', array( RestResponseCache::class, 'invalidate' ), 10, 0 );
	}

	/**
	 * Register WP-CLI commands.
	 *
	 * @return void
	 */
	private function register_cli(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}

		\WP_CLI::add_command( 'citeoryx', 'Citeoryx\Cli\ScanCommand' );
	}

	/**
	 * Register plugin textdomain loading on init (WordPress 6.7+ requirement).
	 *
	 * @return void
	 */
	private function set_locale(): void {
		add_action( 'init', array( $this, 'load_textdomain' ) );
	}

	/**
	 * Load plugin translations.
	 *
	 * @return void
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain( 'citeoryx', false, dirname( plugin_basename( CITEORYX_PLUGIN_FILE ) ) . '/languages' );
	}

	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	private function register_admin(): void {
		$menu    = new Menu();
		$assets  = new Assets( $this->container );
		$notices = new Notices( $this->container->get( SearchIntegrationHealth::class ) );

		add_action( 'admin_menu', array( $menu, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( $assets, 'enqueue' ) );
		add_action( 'admin_notices', array( $notices, 'render' ) );
		add_action( 'admin_init', array( $notices, 'activation_redirect' ) );
		add_action( 'admin_init', array( $this, 'handle_gsc_oauth_callback' ) );
	}

	public function handle_gsc_oauth_callback(): void {
		// OAuth callbacks validate the provider state token instead of a WordPress nonce.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$page   = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		if ( 'citeoryx-dashboard' !== $page || GoogleOAuth::REDIRECT_ACTION !== $action ) {
			return;
		}

		if ( ! current_user_can( Capabilities::MANAGE_INTEGRATIONS ) ) {
			wp_die(
				esc_html__( 'You do not have permission to connect Google Search Console.', 'citeoryx' ),
				'',
				array( 'response' => 403 )
			);
		}

		// Preserve OAuth authorization code verbatim without stripping percent-encoded bytes.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- OAuth codes are opaque tokens sent to Google's token endpoint.
		$code  = isset( $_GET['code'] ) ? trim( (string) wp_unslash( $_GET['code'] ) ) : '';
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$oauth  = $this->container->get( GoogleOAuth::class );
		$result = '' !== $code && '' !== $state && $oauth->handle_callback( $code, $state );

		set_transient( GoogleOAuth::connection_result_transient_key(), $result ? 'connected' : 'failed', 60 );
		wp_safe_redirect( admin_url( 'admin.php?page=citeoryx-dashboard#/integrations' ) );
		exit;
	}

	/**
	 * Register REST API routes.
	 *
	 * @return void
	 */
	private function register_rest(): void {
		$router = new Router( $this->container );
		add_action( 'rest_api_init', array( $router, 'register_routes' ) );
	}

	/**
	 * Register queue / scheduled tasks.
	 *
	 * @return void
	 */
	private function register_queue(): void {
		$scheduler = $this->container->get( Scheduler::class );
		add_action( 'citeoryx_hourly_change_detection', array( $scheduler, 'detect_changes' ) );
		add_action( 'citeoryx_change_detection_batch', array( $scheduler, 'detect_changes' ), 10, 0 );
		add_action( 'citeoryx_daily_incremental_scan', array( $scheduler, 'run_incremental_scan' ) );
		add_action( 'citeoryx_weekly_health_recalc', array( $scheduler, 'recalc_health' ) );
		add_action( 'citeoryx_weekly_link_check', array( $scheduler, 'check_links' ) );
		add_action( 'citeoryx_daily_search_performance_import', array( $scheduler, 'import_search_performance' ) );
		add_action( 'init', array( $scheduler, 'ensure_search_performance_schedule' ) );
		add_action( 'citeoryx_recalc_health_batch', array( $scheduler, 'recalc_health_batch' ) );
		add_action( 'citeoryx_check_links_batch', array( $scheduler, 'check_links_batch' ) );
		add_action( 'citeoryx_import_search_performance_batch', array( $scheduler, 'import_search_performance_batch' ) );
		add_action( 'citeoryx_scan_single_post', array( $scheduler, 'scan_single_post' ) );
		add_action( 'citeoryx_run_scan', array( $scheduler, 'run_scan' ) );

		$ai_queue = $this->container->get( AiAnalysisQueue::class );
		add_action( AiAnalysisQueue::HOOK, array( $ai_queue, 'run' ) );

		$digest = $this->container->get( WeeklyDigest::class );
		add_action( 'init', array( $digest, 'ensure_scheduled' ) );
		add_action( WeeklyDigest::HOOK, array( $digest, 'send_scheduled' ) );

		$critical_notifier = $this->container->get( CriticalIssueNotifier::class );
		add_action( 'citeoryx_scan_completed', array( $critical_notifier, 'send_after_scan' ) );
	}

	/**
	 * Register privacy API.
	 *
	 * @return void
	 */
	private function register_privacy(): void {
		$privacy = new Privacy();
		add_action( 'admin_init', array( $privacy, 'register' ) );
	}

	/**
	 * Run database migrations if needed.
	 *
	 * @return void
	 */
	private function run_migrations(): void {
		$schema_manager = $this->container->get( SchemaManager::class );
		$schema_manager->maybe_upgrade();
		Capabilities::maybe_upgrade();
		if ( CITEORYX_VERSION !== get_option( 'citeoryx_version', '' ) ) {
			update_option( 'citeoryx_version', CITEORYX_VERSION, true );
		}
	}
}
