<?php
/**
 * Fired when the plugin is uninstalled.
 *
 * @package Citeoryx
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once plugin_dir_path( __FILE__ ) . 'src/Core/constants.php';

if ( is_multisite() ) {
	$citeoryx_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $citeoryx_site_ids as $citeoryx_site_id ) {
		switch_to_blog( (int) $citeoryx_site_id );
		try {
			citeoryx_uninstall_current_site();
		} finally {
			restore_current_blog();
		}
	}
} else {
	citeoryx_uninstall_current_site();
}

/**
 * Run uninstall cleanup for the current WordPress site.
 *
 * @return void
 */
function citeoryx_uninstall_current_site(): void {
	$remove_data = get_option( 'citeoryx_remove_data_on_uninstall', false );

	citeoryx_clear_scheduled_hooks();

	if ( $remove_data ) {
		citeoryx_drop_tables();
		citeoryx_delete_options();
		citeoryx_delete_post_meta();
	}

	citeoryx_remove_capabilities();
}

/**
 * Clear all plugin scheduled events in case uninstall runs without deactivation.
 *
 * @return void
 */
function citeoryx_clear_scheduled_hooks(): void {
	$hooks = array(
		'citeoryx_hourly_change_detection',
		'citeoryx_change_detection_batch',
		'citeoryx_daily_incremental_scan',
		'citeoryx_weekly_health_recalc',
		'citeoryx_weekly_link_check',
		'citeoryx_daily_search_performance_import',
		'citeoryx_scan_single_post',
		'citeoryx_run_scan',
		'citeoryx_recalc_health_batch',
		'citeoryx_check_links_batch',
		'citeoryx_import_search_performance_batch',
		'citeoryx_run_ai_analysis',
		'citeoryx_send_weekly_digest',
	);

	foreach ( $hooks as $hook ) {
		wp_unschedule_hook( $hook );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $hook, null, 'citeoryx' );
		}
	}
}

/**
 * Drop plugin tables.
 *
 * @return void
 */
function citeoryx_drop_tables(): void {
	global $wpdb;

	$tables = array(
		'cx_content_items',
		'cx_metrics_daily',
		'cx_query_pages',
		'cx_issues',
		'cx_links',
		'cx_scan_runs',
		'cx_ai_prompt_runs',
	);

	foreach ( $tables as $table ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}

/**
 * Delete plugin options and dynamic transients.
 *
 * @return void
 */
function citeoryx_delete_options(): void {
	global $wpdb;

	$options = array(
		'citeoryx_version',
		'citeoryx_db_version',
		'citeoryx_activated_at',
		'citeoryx_site_profile',
		'citeoryx_installed_seo_plugin',
		'citeoryx_settings',
		'citeoryx_remove_data_on_uninstall',
		'citeoryx_gsc_client',
		'citeoryx_ai_provider',
		'citeoryx_ai_provider_settings',
		'citeoryx_ai_enabled',
		'citeoryx_ai_timeout',
		'citeoryx_last_change_detection',
		'citeoryx_change_detection_window',
		'citeoryx_last_incremental_scan',
		'citeoryx_last_weekly_digest_period',
		'citeoryx_notification_status',
		'citeoryx_critical_alert_status',
		'citeoryx_critical_alert_fingerprint',
		'citeoryx_search_integration_health',
		'citeoryx_rest_response_cache_version',
		'citeoryx_capabilities_version',
		'citeoryx_key_gsc_tokens',
		'citeoryx_key_gsc_client_secret',
		'citeoryx_key_bing_webmaster_api_key',
		'citeoryx_key_openai_api_key',
		'citeoryx_key_anthropic_api_key',
		'citeoryx_key_deepseek_api_key',
		'citeoryx_key_openai_compatible_api_key',
		'citeoryx_key_openai_responses_api_key',
		'citeoryx_key_anthropic_compatible_api_key',
	);

	foreach ( $options as $option ) {
		delete_option( $option );
	}

	foreach ( array( 'citeoryx_activation_redirect', 'citeoryx_gsc_connection_result', 'citeoryx_gsc_oauth_state' ) as $transient ) {
		delete_transient( $transient );
	}

	$prefixes = array(
		$wpdb->esc_like( 'citeoryx_ai_analysis_lock_' ) . '%',
		$wpdb->esc_like( 'citeoryx_ai_run_lock_' ) . '%',
		$wpdb->esc_like( 'citeoryx_scan_batch_lock_' ) . '%',
		$wpdb->esc_like( '_transient_citeoryx_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_citeoryx_' ) . '%',
	);

	foreach ( $prefixes as $pattern ) {
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'DELETE FROM %i WHERE option_name LIKE %s',
				$wpdb->options,
				$pattern
			)
		);
	}
}

/**
 * Delete plugin revision metadata.
 *
 * @return void
 */
function citeoryx_delete_post_meta(): void {
	global $wpdb;

	$meta_keys = array(
		'_citeoryx_proposal_hash',
		'_citeoryx_base_content_hash',
		'_citeoryx_change_summary',
		'_citeoryx_proposal_published_at',
		'_citeoryx_proposal_verified_at',
	);

	foreach ( $meta_keys as $meta_key ) {
		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->postmeta,
			array( 'meta_key' => $meta_key ),
			array( '%s' )
		);
	}
}

/**
 * Remove capabilities added by the plugin from built-in roles.
 *
 * @return void
 */
function citeoryx_remove_capabilities(): void {
	$capabilities = array(
		'citeoryx_view_dashboard',
		'citeoryx_view_content',
		'citeoryx_run_scans',
		'citeoryx_manage_issues',
		'citeoryx_use_ai',
		'citeoryx_apply_changes',
		'citeoryx_manage_integrations',
		'citeoryx_manage_settings',
		'citeoryx_export_data',
	);

	foreach ( array( 'administrator', 'editor', 'author', 'contributor' ) as $role_name ) {
		$role = get_role( $role_name );
		if ( ! $role ) {
			continue;
		}
		foreach ( $capabilities as $capability ) {
			$role->remove_cap( $capability );
		}
	}
}
