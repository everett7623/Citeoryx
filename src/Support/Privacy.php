<?php
/**
 * Privacy API support.
 *
 * @package Citeoryx\Support
 */

namespace Citeoryx\Support;

use Citeoryx\Infrastructure\Cache\RestResponseCache;

/**
 * WordPress privacy exporter / eraser integration.
 */
class Privacy {

	/**
	 * Register privacy hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
	}

	/**
	 * Register personal data exporter.
	 *
	 * @param array<string, array<string, mixed>> $exporters Exporters.
	 * @return array<string, array<string, mixed>>
	 */
	public function register_exporter( array $exporters ): array {
		$exporters['citeoryx'] = array(
			'exporter_friendly_name' => __( 'Citeoryx Content Health Data', 'citeoryx' ),
			'callback'               => array( $this, 'export_data' ),
		);

		return $exporters;
	}

	/**
	 * Register personal data eraser.
	 *
	 * @param array<string, array<string, mixed>> $erasers Erasers.
	 * @return array<string, array<string, mixed>>
	 */
	public function register_eraser( array $erasers ): array {
		$erasers['citeoryx'] = array(
			'eraser_friendly_name' => __( 'Citeoryx Content Health Data', 'citeoryx' ),
			'callback'             => array( $this, 'erase_data' ),
		);

		return $erasers;
	}

	/**
	 * Export user-related data using the standard WordPress personal data exporter structure.
	 *
	 * @param string $email_address Email.
	 * @param int    $page Page.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress privacy callback signature.
	public function export_data( string $email_address, int $page = 1 ): array {
		$user = get_user_by( 'email', $email_address );
		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$assigned_issues  = $this->count_assigned_issues( $user->ID );
		$assigned_content = $this->count_assigned_content( $user->ID );
		$export_items     = array();

		if ( $assigned_issues > 0 || $assigned_content > 0 ) {
			$export_items[] = array(
				'group_id'    => 'citeoryx',
				'group_label' => __( 'Citeoryx Content Health Data', 'citeoryx' ),
				'item_id'     => 'citeoryx-user-' . $user->ID,
				'data'        => array(
					array(
						'name'  => __( 'Assigned Issues', 'citeoryx' ),
						'value' => $assigned_issues,
					),
					array(
						'name'  => __( 'Assigned Content Items', 'citeoryx' ),
						'value' => $assigned_content,
					),
				),
			);
		}

		return array(
			'data' => $export_items,
			'done' => true,
		);
	}

	/**
	 * Erase user-related data.
	 *
	 * @param string $email_address Email.
	 * @param int    $page Page.
	 * @return array{items_removed: bool, items_retained: bool, messages: array<string>, done: bool}
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress privacy callback signature.
	public function erase_data( string $email_address, int $page = 1 ): array {
		$user = get_user_by( 'email', $email_address );
		if ( ! $user ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}

		global $wpdb;
		$issues_table  = $wpdb->prefix . CITEORYX_TABLE_ISSUES;
		$content_table = $wpdb->prefix . CITEORYX_TABLE_CONTENT_ITEMS;

		$updated_issues = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'UPDATE %i SET assigned_user_id = NULL WHERE assigned_user_id = %d',
				$issues_table,
				$user->ID
			)
		);

		$updated_content = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'UPDATE %i SET assigned_user_id = NULL WHERE assigned_user_id = %d',
				$content_table,
				$user->ID
			)
		);

		$removed = ( is_int( $updated_issues ) && $updated_issues > 0 )
			|| ( is_int( $updated_content ) && $updated_content > 0 );
		if ( $removed ) {
			RestResponseCache::invalidate();
		}

		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => $removed ? array( __( 'Citeoryx issue and content assignments removed.', 'citeoryx' ) ) : array(),
			'done'           => true,
		);
	}

	/**
	 * Count assigned issues.
	 *
	 * @param int $user_id User ID.
	 * @return int
	 */
	private function count_assigned_issues( int $user_id ): int {
		global $wpdb;
		$table = $wpdb->prefix . CITEORYX_TABLE_ISSUES;

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE assigned_user_id = %d',
				$table,
				$user_id
			)
		);
	}

	/**
	 * Count assigned content items.
	 *
	 * @param int $user_id User ID.
	 * @return int
	 */
	private function count_assigned_content( int $user_id ): int {
		global $wpdb;
		$table = $wpdb->prefix . CITEORYX_TABLE_CONTENT_ITEMS;

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE assigned_user_id = %d',
				$table,
				$user_id
			)
		);
	}
}
