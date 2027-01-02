<?php
/**
 * Yoast SEO adapter.
 *
 * @package Citeoryx\Integrations\SeoPlugins
 */

namespace Citeoryx\Integrations\SeoPlugins;

/**
 * Yoast SEO read-only adapter.
 */
class YoastAdapter implements SeoPluginAdapterInterface {

	/**
	 * {@inheritdoc}
	 */
	public function is_active(): bool {
		return defined( 'WPSEO_VERSION' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_title( int $post_id ): ?string {
		$title = get_post_meta( $post_id, '_yoast_wpseo_title', true );
		return is_string( $title ) && '' !== $title ? $title : null;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_description( int $post_id ): ?string {
		$desc = get_post_meta( $post_id, '_yoast_wpseo_metadesc', true );
		return is_string( $desc ) && '' !== $desc ? $desc : null;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_canonical( int $post_id ): ?string {
		$canonical = get_post_meta( $post_id, '_yoast_wpseo_canonical', true );
		return is_string( $canonical ) && '' !== $canonical ? $canonical : null;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_robots( int $post_id ): array {
		$robots = array();
		// Yoast tri-state noindex: '' / '0' = default, '1' = noindex, '2' = force index.
		$index            = get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true );
		$robots['index']  = '1' !== ( is_scalar( $index ) ? (string) $index : '' );
		$nofollow         = get_post_meta( $post_id, '_yoast_wpseo_meta-robots-nofollow', true );
		$robots['follow'] = '1' !== ( is_scalar( $nofollow ) ? (string) $nofollow : '' );
		return $robots;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_focus_keywords( int $post_id ): array {
		$keywords = get_post_meta( $post_id, '_yoast_wpseo_focuskw', true );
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
		foreach ( array( '_yoast_wpseo_schema_page_type', '_yoast_wpseo_schema_article_type', '_yoast_wpseo_schema_type' ) as $meta_key ) {
			$type = get_post_meta( $post_id, $meta_key, true );
			if ( is_string( $type ) && '' !== $type && 'none' !== strtolower( $type ) ) {
				$types[] = $type;
			}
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
