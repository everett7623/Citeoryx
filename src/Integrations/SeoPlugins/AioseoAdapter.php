<?php
/**
 * AIOSEO adapter.
 *
 * @package Citeoryx\Integrations\SeoPlugins
 */

namespace Citeoryx\Integrations\SeoPlugins;

/**
 * All in One SEO read-only adapter.
 */
class AioseoAdapter implements SeoPluginAdapterInterface {

	/**
	 * Per-request row cache keyed by post ID.
	 *
	 * @var array<int, array<string, mixed>|null>
	 */
	private array $row_cache = array();

	/**
	 * {@inheritdoc}
	 */
	public function is_active(): bool {
		return class_exists( 'AIOSEO\\Plugin\\AIOSEO' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_title( int $post_id ): ?string {
		$row = $this->get_v4_row( $post_id );
		if ( is_array( $row ) && is_string( $row['title'] ?? null ) && '' !== $row['title'] ) {
			return $row['title'];
		}

		$title = get_post_meta( $post_id, '_aioseo_title', true );
		return is_string( $title ) && '' !== $title ? $title : null;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_description( int $post_id ): ?string {
		$row = $this->get_v4_row( $post_id );
		if ( is_array( $row ) && is_string( $row['description'] ?? null ) && '' !== $row['description'] ) {
			return $row['description'];
		}

		$desc = get_post_meta( $post_id, '_aioseo_description', true );
		return is_string( $desc ) && '' !== $desc ? $desc : null;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_canonical( int $post_id ): ?string {
		$row = $this->get_v4_row( $post_id );
		if ( is_array( $row ) && is_string( $row['canonical_url'] ?? null ) && '' !== $row['canonical_url'] ) {
			return $row['canonical_url'];
		}

		$canonical = get_post_meta( $post_id, '_aioseo_canonical_url', true );
		return is_string( $canonical ) && '' !== $canonical ? $canonical : null;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_robots( int $post_id ): array {
		$row = $this->get_v4_row( $post_id );
		if ( is_array( $row ) ) {
			$use_default = ! empty( $row['robots_default'] );
			if ( $use_default ) {
				return array(
					'index'  => true,
					'follow' => true,
				);
			}

			return array(
				'index'  => empty( $row['robots_noindex'] ),
				'follow' => empty( $row['robots_nofollow'] ),
			);
		}

		$robots           = array();
		$noindex          = get_post_meta( $post_id, '_aioseo_noindex', true );
		$robots['index']  = empty( $noindex );
		$nofollow         = get_post_meta( $post_id, '_aioseo_nofollow', true );
		$robots['follow'] = empty( $nofollow );
		return $robots;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_focus_keywords( int $post_id ): array {
		$row = $this->get_v4_row( $post_id );
		if ( is_array( $row ) && is_string( $row['keyphrases'] ?? null ) && '' !== $row['keyphrases'] ) {
			$decoded = json_decode( $row['keyphrases'], true );
			if ( is_array( $decoded ) ) {
				$keywords = array();
				if ( is_string( $decoded['focus']['keyphrase'] ?? null ) && '' !== trim( $decoded['focus']['keyphrase'] ) ) {
					$keywords[] = trim( $decoded['focus']['keyphrase'] );
				}
				foreach ( $decoded['additional'] ?? array() as $entry ) {
					if ( is_array( $entry ) && is_string( $entry['keyphrase'] ?? null ) && '' !== trim( $entry['keyphrase'] ) ) {
						$keywords[] = trim( $entry['keyphrase'] );
					}
				}
				return array_values( array_unique( $keywords ) );
			}
		}

		$keywords = get_post_meta( $post_id, '_aioseo_keywords', true );
		if ( ! is_string( $keywords ) || '' === $keywords ) {
			return array();
		}
		return array_values( array_filter( array_map( 'trim', explode( ',', $keywords ) ), 'strlen' ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_schema_types( int $post_id ): array {
		$row = $this->get_v4_row( $post_id );
		if ( is_array( $row ) ) {
			$types = array();
			if ( is_string( $row['schema'] ?? null ) && '' !== $row['schema'] ) {
				$decoded = json_decode( $row['schema'], true );
				if ( is_array( $decoded ) ) {
					if ( is_string( $decoded['default']['graphName'] ?? null ) && '' !== $decoded['default']['graphName'] ) {
						$types[] = $decoded['default']['graphName'];
					}
					foreach ( $decoded['graphs'] ?? array() as $graph ) {
						if ( is_array( $graph ) && is_string( $graph['graphName'] ?? null ) && '' !== $graph['graphName'] ) {
							$types[] = $graph['graphName'];
						}
					}
				}
			}
			if ( empty( $types ) && is_string( $row['schema_type'] ?? null ) && '' !== $row['schema_type'] && 'none' !== strtolower( $row['schema_type'] ) ) {
				$types[] = $row['schema_type'];
			}
			return array_values( array_unique( $types ) );
		}

		$type = get_post_meta( $post_id, '_aioseo_schema_type', true );
		return is_string( $type ) && '' !== $type && 'none' !== strtolower( $type ) ? array( $type ) : array();
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_edit_url( int $post_id ): ?string {
		return null;
	}

	/**
	 * Read a single row from the AIOSEO v4 custom table when available.
	 *
	 * @param int $post_id WordPress post ID.
	 * @return array<string, mixed>|null
	 */
	private function get_v4_row( int $post_id ): ?array {
		if ( array_key_exists( $post_id, $this->row_cache ) ) {
			return $this->row_cache[ $post_id ];
		}

		global $wpdb;
		$table  = $wpdb->prefix . 'aioseo_posts';
		$exists = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) )
		);

		if ( $table !== $exists ) {
			$this->row_cache[ $post_id ] = null;
			return null;
		}

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT * FROM %i WHERE post_id = %d LIMIT 1',
				$table,
				$post_id
			),
			ARRAY_A
		);

		$this->row_cache[ $post_id ] = is_array( $row ) ? $row : null;
		return $this->row_cache[ $post_id ];
	}
}
