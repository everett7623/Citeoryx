<?php
/**
 * Plugin activation handler.
 *
 * @package Citeoryx\Core
 */

namespace Citeoryx\Core;

use Citeoryx\Infrastructure\Database\SchemaManager;

/**
 * Handles plugin activation.
 */
class Activator {

	/**
	 * Activate the plugin for a single site or across a Multisite network.
	 *
	 * @param bool $network_wide Whether activated network-wide.
	 * @return void
	 */
	public static function activate( bool $network_wide = false ): void {
		self::check_requirements();

		if ( is_multisite() && $network_wide ) {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				try {
					self::activate_site( false );
				} finally {
					restore_current_blog();
				}
			}
			return;
		}

		self::activate_site( true );
	}

	/**
	 * Activate the plugin on the current site.
	 *
	 * @param bool $allow_redirect Whether to set the post-activation redirect transient.
	 * @return void
	 */
	private static function activate_site( bool $allow_redirect ): void {
		$schema_manager = new SchemaManager();
		$schema_manager->install();

		Capabilities::assign();
		self::initialize_options();

		if ( $allow_redirect ) {
			set_transient( 'citeoryx_activation_redirect', true, 30 );
		}

		if ( ! wp_next_scheduled( 'citeoryx_hourly_change_detection' ) ) {
			wp_schedule_event( time(), 'hourly', 'citeoryx_hourly_change_detection' );
		}
		if ( ! wp_next_scheduled( 'citeoryx_daily_incremental_scan' ) ) {
			wp_schedule_event( time(), 'daily', 'citeoryx_daily_incremental_scan' );
		}
		if ( ! wp_next_scheduled( 'citeoryx_weekly_health_recalc' ) ) {
			wp_schedule_event( time(), 'weekly', 'citeoryx_weekly_health_recalc' );
		}
		if ( ! wp_next_scheduled( 'citeoryx_weekly_link_check' ) ) {
			wp_schedule_event( time(), 'weekly', 'citeoryx_weekly_link_check' );
		}
		if ( ! wp_next_scheduled( 'citeoryx_daily_search_performance_import' ) ) {
			wp_schedule_event( time(), 'daily', 'citeoryx_daily_search_performance_import' );
		}
	}

	/**
	 * Initialize plugin version and default options without overwriting user preferences.
	 *
	 * @return void
	 */
	public static function initialize_options(): void {
		update_option( 'citeoryx_version', CITEORYX_VERSION, true );
		update_option( 'citeoryx_db_version', CITEORYX_DB_VERSION, true );
		add_option( 'citeoryx_activated_at', current_time( 'mysql' ), '', false );
		add_option( 'citeoryx_remove_data_on_uninstall', false, '', false );
	}

	/**
	 * Check minimum requirements.
	 *
	 * @return void
	 */
	private static function check_requirements(): void {
		if ( version_compare( phpversion(), '8.0', '<' ) ) {
			wp_die( esc_html__( 'Citeoryx requires PHP 8.0 or higher.', 'citeoryx' ) );
		}
		if ( version_compare( $GLOBALS['wp_version'], '6.6', '<' ) ) {
			wp_die( esc_html__( 'Citeoryx requires WordPress 6.6 or higher.', 'citeoryx' ) );
		}
	}
}
