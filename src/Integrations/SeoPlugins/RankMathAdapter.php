<?php
/**
 * Rank Math adapter.
 *
 * @package Citeoryx\Integrations\SeoPlugins
 */

namespace Citeoryx\Integrations\SeoPlugins;

/**
 * Rank Math SEO read-only adapter.
 */
class RankMathAdapter implements SeoPluginAdapterInterface {

	/**
	 * {@inheritdoc}
	 */
	public function is_active(): bool {
		return class_exists( 'RankMath' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_title( int $post_id ): ?string {
		$title = get_post_meta( $post_id, 'rank_math_title', true );
		return is_string( $title ) && '' !== $title ? $title : null;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_description( int $post_id ): ?string {
		$desc = get_post_meta( $post_id, 'rank_math_description', true );
		return is_string( $desc ) && '' !== $desc ? $desc : null;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_canonical( int $post_id ): ?string {
		$canonical = get_post_meta( $post_id, 'rank_math_canonical_url', true );
		return is_string( $canonical ) && '' !== $canonical ? $canonical : null;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_robots( int $post_id ): array {
		$robots = get_post_meta( $post_id, 'rank_math_advanced_robots', true );
		if ( ! is_array( $robots ) ) {
			$robots = array();
		}

		$raw_robots = get_post_meta( $post_id, 'rank_math_robots', true );
		$directives = array();
		if ( is_array( $raw_robots ) ) {
			$directives = array_map( 'strtolower', array_filter( $raw_robots, 'is_string' ) );
		} elseif ( is_string( $raw_robots ) && '' !== $raw_robots ) {
			$directives = array_map(
				'strtolower',
				array_filter( array_map( 'trim', explode( ',', $raw_robots ) ), 'strlen' )
			);
		}

		$robots['index']  = ! in_array( 'noindex', $directives, true );
		$robots['follow'] = ! in_array( 'nofollow', $directives, true );
		return $robots;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_focus_keywords( int $post_id ): array {
		$keywords = get_post_meta( $post_id, 'rank_math_focus_keyword', true );
		if ( ! is_string( $keywords ) || '' === $keywords ) {
			return array();
		}
		return array_values( array_filter( array_map( 'trim', explode( ',', $keywords ) ), 'strlen' ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_schema_types( int $post_id ): array {
		$types    = array();
		$all_meta = get_post_meta( $post_id );
		if ( is_array( $all_meta ) ) {
			foreach ( $all_meta as $meta_key => $values ) {
				if ( ! is_string( $meta_key ) || ! str_starts_with( $meta_key, 'rank_math_schema_' ) || ! is_array( $values ) ) {
					continue;
				}
				foreach ( $values as $raw_value ) {
					$decoded = maybe_unserialize( $raw_value );
					if ( is_array( $decoded ) && is_string( $decoded['@type'] ?? null ) && '' !== $decoded['@type'] ) {
						$types[] = $decoded['@type'];
					} else {
						$suffix = substr( $meta_key, strlen( 'rank_math_schema_' ) );
						if ( '' !== $suffix ) {
							$types[] = $suffix;
						}
					}
				}
			}
		}

		if ( empty( $types ) ) {
			$legacy = get_post_meta( $post_id, 'rank_math_rich_snippet', true );
			if ( is_string( $legacy ) && '' !== $legacy && ! in_array( strtolower( $legacy ), array( 'off', 'none' ), true ) ) {
				$types[] = $legacy;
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
