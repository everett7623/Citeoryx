<?php
/**
 * SEOPress adapter.
 *
 * @package Citeoryx\Integrations\SeoPlugins
 */

namespace Citeoryx\Integrations\SeoPlugins;

/**
 * SEOPress read-only adapter.
 */
class SeopressAdapter implements SeoPluginAdapterInterface {

	/**
	 * {@inheritdoc}
	 */
	public function is_active(): bool {
		return defined( 'SEOPRESS_VERSION' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_title( int $post_id ): ?string {
		$title = get_post_meta( $post_id, '_seopress_titles_title', true );
		return is_string( $title ) && '' !== $title ? $title : null;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_description( int $post_id ): ?string {
		$desc = get_post_meta( $post_id, '_seopress_titles_desc', true );
		return is_string( $desc ) && '' !== $desc ? $desc : null;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_canonical( int $post_id ): ?string {
		$canonical = get_post_meta( $post_id, '_seopress_robots_canonical', true );
		return is_string( $canonical ) && '' !== $canonical ? $canonical : null;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_robots( int $post_id ): array {
		$robots           = array();
		$noindex          = get_post_meta( $post_id, '_seopress_robots_index', true );
		$robots['index']  = 'yes' !== ( is_scalar( $noindex ) ? strtolower( trim( (string) $noindex ) ) : '' );
		$nofollow         = get_post_meta( $post_id, '_seopress_robots_follow', true );
		$robots['follow'] = 'yes' !== ( is_scalar( $nofollow ) ? strtolower( trim( (string) $nofollow ) ) : '' );
		return $robots;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_focus_keywords( int $post_id ): array {
		$keywords = get_post_meta( $post_id, '_seopress_analysis_target_keywords', true );
		if ( ! is_string( $keywords ) || '' === $keywords ) {
			return array();
		}
		return array_values( array_filter( array_map( 'trim', explode( ',', $keywords ) ), 'strlen' ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_schema_types( int $post_id ): array {
		$types = array();

		$manual = get_post_meta( $post_id, '_seopress_pro_schemas_manual', true );
		if ( is_array( $manual ) ) {
			foreach ( $manual as $schema ) {
				if ( is_array( $schema ) && is_string( $schema['_seopress_pro_rich_snippets_type'] ?? null ) ) {
					$schema_type = trim( $schema['_seopress_pro_rich_snippets_type'] );
					if ( '' !== $schema_type && 'none' !== strtolower( $schema_type ) ) {
						$types[] = $schema_type;
					}
				}
			}
		}

		$type = get_post_meta( $post_id, '_seopress_pro_rich_snippets_type', true );
		if ( is_string( $type ) && '' !== trim( $type ) && 'none' !== strtolower( trim( $type ) ) ) {
			$types[] = trim( $type );
		}

		return array_values( array_unique( $types ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_edit_url( int $post_id ): ?string {
		return null;
	}
}
