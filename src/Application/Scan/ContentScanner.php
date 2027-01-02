<?php
/**
 * Content scanner.
 *
 * @package Citeoryx\Application\Scan
 */

namespace Citeoryx\Application\Scan;

use Citeoryx\Domain\Content\ContentItem;
use Citeoryx\Domain\Content\ContentRepository;
use Citeoryx\Domain\Content\BlockParser;
use Citeoryx\Domain\Issue\IssueRepository;
use Citeoryx\Domain\Link\Link;
use Citeoryx\Domain\Link\LinkRepository;
use Citeoryx\Domain\Metrics\MetricsRepository;
use Citeoryx\Integrations\SeoPlugins\SeoPluginAdapterFactory;

/**
 * Scans WordPress content and stores inventory / links.
 */
class ContentScanner {

	private ContentRepository $content_repo;
	private LinkRepository $link_repo;
	private SeoPluginAdapterFactory $seo_factory;
	private IssueRepository $issue_repo;
	private MetricsRepository $metrics_repo;
	private BlockParser $parser;

	public function __construct(
		ContentRepository $content_repo,
		LinkRepository $link_repo,
		SeoPluginAdapterFactory $seo_factory,
		?IssueRepository $issue_repo = null,
		?MetricsRepository $metrics_repo = null
	) {
		$this->content_repo = $content_repo;
		$this->link_repo    = $link_repo;
		$this->seo_factory  = $seo_factory;
		$this->issue_repo   = $issue_repo ?? new IssueRepository();
		$this->metrics_repo = $metrics_repo ?? new MetricsRepository();
		$this->parser       = new BlockParser();
	}

	/**
	 * Scan a single post.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $post_type Post type.
	 * @return ContentItem|null
	 */
	public function scan_post( int $post_id, string $post_type = 'post' ): ?ContentItem {
		$post = get_post( $post_id );
		if ( ! $post || ! in_array( $post->post_status, array( 'publish', 'future', 'draft', 'private' ), true ) ) {
			return null;
		}

		$seo = $this->seo_factory->active();

		$canonical = get_permalink( $post_id );
		if ( empty( $canonical ) ) {
			return null;
		}

		$url_hash = md5( $canonical );
		$item     = $this->content_repo->find_by_object( 'post', $post_id );
		if ( ! $item ) {
			$item              = new ContentItem();
			$item->object_id   = $post_id;
			$item->object_type = 'post';
		}
		$item->post_type     = $post_type;
		$item->canonical_url = $canonical;
		$item->url_hash      = $url_hash;

		$item->published_at    = $post->post_date;
		$item->modified_at     = $post->post_modified;
		$item->last_scanned_at = current_time( 'mysql' );
		$item->content_hash    = hash( 'sha256', $post->post_content );
		$item->language_code   = $this->detect_language( $post_id );

		$headings   = $this->parser->count_headings( $post->post_content );
		$word_count = $this->parser->word_count( $post->post_content );
		$links      = $this->parser->extract_links( $post->post_content );

		$robots = $seo->get_robots( $post_id );

		$img_tags    = (int) preg_match_all( '/<img\b/i', $post->post_content );
		$image_count = $img_tags > 0
			? $img_tags
			: (int) preg_match_all( '/<!--\s*wp:image\b/i', $post->post_content );

		$metadata = array(
			'title'           => $seo->get_title( $post_id ) ?: $post->post_title,
			'excerpt'         => $post->post_excerpt,
			'author_id'       => (int) $post->post_author,
			'word_count'      => $word_count,
			'block_count'     => count( $this->parser->parse_blocks( $post->post_content ) ),
			'headings'        => $headings,
			'image_count'     => $image_count,
			'internal_links'  => 0,
			'external_links'  => 0,
			'seo_plugin'      => $this->seo_factory->detect(),
			'seo_title'       => $seo->get_title( $post_id ),
			'seo_description' => $seo->get_description( $post_id ),
			'seo_canonical'   => $seo->get_canonical( $post_id ),
			'seo_robots'      => $robots,
			'focus_keywords'  => $seo->get_focus_keywords( $post_id ),
			'schema_types'    => $seo->get_schema_types( $post_id ),
		);

		$item->metadata = $metadata;
		if ( ! $item->id ) {
			$item->id = $this->content_repo->save( $item );
		}
		if ( ! $item->id || $item->id <= 0 ) {
			return null;
		}

		$this->link_repo->backfill_target_content_id( $item->id, $item->url_hash );
		$alt_hash = $this->alternate_slash_hash( $canonical );
		if ( $alt_hash && $alt_hash !== $item->url_hash ) {
			$this->link_repo->backfill_target_content_id( $item->id, $alt_hash );
		}

		$seen_hashes     = array();
		$canonical_match = $this->normalize_url_for_matching( $canonical );

		foreach ( $links as $link_data ) {
			$url = trim( $link_data['url'] );
			if ( '' === $url || 0 === strpos( $url, '#' ) || ! $this->is_trackable_url( $url ) ) {
				continue;
			}
			$resolved = $this->resolve_url( $url, $canonical );
			if ( ! $resolved ) {
				continue;
			}

			$is_internal = $this->is_internal_url( $resolved );
			$target_item = null;
			$stored_url  = $resolved;

			if ( $is_internal ) {
				$normalized_internal = $this->normalize_url_for_matching( $resolved );
				if ( '' !== $canonical_match && $normalized_internal === $canonical_match ) {
					// Skip self-links so a post cannot satisfy inbound link checks by linking to itself.
					continue;
				}
				$stored_url  = $normalized_internal ?: $resolved;
				$target_item = $this->find_target_content( $stored_url );
				if ( $target_item && $target_item->id === $item->id ) {
					continue;
				}
				if ( $target_item && ! empty( $target_item->canonical_url ) ) {
					$stored_url = $target_item->canonical_url;
				}
				$metadata['internal_links'] = ( $metadata['internal_links'] ?? 0 ) + 1;
			} else {
				$metadata['external_links'] = ( $metadata['external_links'] ?? 0 ) + 1;
			}

			$target_hash   = md5( $stored_url );
			$seen_hashes[] = $target_hash;

			$link                    = new Link();
			$link->source_content_id = $item->id;
			$link->target_content_id = $target_item ? $target_item->id : null;
			$link->target_url        = $stored_url;
			$link->target_url_hash   = $target_hash;
			$link->anchor_text       = $link_data['anchor'];
			$link->link_context      = 'content';
			$link->rel_flags         = $link_data['rel'];
			$link->is_internal       = $is_internal;
			$link->http_status       = null;

			$this->link_repo->save( $link );
		}

		$this->link_repo->delete_stale_by_source( $item->id, $seen_hashes );

		$item->metadata = $metadata;
		$this->content_repo->save( $item );

		return $item;
	}

	/**
	 * Scan all public post types.
	 *
	 * @param array<string> $post_types Post types.
	 * @return int Number of scanned items.
	 */
	public function scan_all( array $post_types = array() ): int {
		$post_types = $this->get_scan_post_types( $post_types );

		$count = 0;
		foreach ( $post_types as $post_type ) {
			$posts = get_posts(
				array(
					'post_type'      => $post_type,
					'post_status'    => array( 'publish', 'future', 'draft', 'private' ),
					'posts_per_page' => -1,
					'fields'         => 'ids',
				)
			);

			foreach ( $posts as $post_id ) {
				if ( $this->scan_post( (int) $post_id, $post_type ) ) {
					++$count;
				}
			}
		}

		return $count;
	}

	/**
	 * Scan one bounded batch for an asynchronous task.
	 *
	 * @param array<string> $post_types Post types.
	 * @param int           $offset Query offset.
	 * @param int           $limit Batch size.
	 * @param string|null   $modified_after Only include newer content.
	 * @return array{items: array<ContentItem>, scanned: int, failed: int, next_offset: int, complete: bool}
	 */
	public function scan_batch( array $post_types, int $offset = 0, int $limit = 50, ?string $modified_after = null ): array {
		$post_types = $this->get_scan_post_types( $post_types );
		$limit      = max( 1, min( 100, $limit ) );
		if ( empty( $post_types ) ) {
			return array(
				'items'       => array(),
				'scanned'     => 0,
				'failed'      => 0,
				'next_offset' => max( 0, $offset ),
				'complete'    => true,
			);
		}
		$query_args = array(
			'post_type'      => $post_types,
			'post_status'    => array( 'publish', 'future', 'draft', 'private' ),
			'posts_per_page' => $limit,
			'offset'         => max( 0, $offset ),
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'fields'         => 'ids',
		);

		if ( $modified_after ) {
			$query_args['date_query'] = array(
				array(
					'column'    => 'post_modified',
					'after'     => $modified_after,
					'inclusive' => true,
				),
			);
		}

		$post_ids = get_posts( $query_args );
		$items    = array();
		$failed   = 0;

		foreach ( $post_ids as $post_id ) {
			$post = get_post( (int) $post_id );
			$item = $post ? $this->scan_post( (int) $post_id, $post->post_type ) : null;
			if ( $item ) {
				$items[] = $item;
			} else {
				++$failed;
			}
		}

		return array(
			'items'       => $items,
			'scanned'     => count( $items ),
			'failed'      => $failed,
			'next_offset' => max( 0, $offset ) + count( $post_ids ),
			'complete'    => count( $post_ids ) < $limit,
		);
	}

	/**
	 * Scan one bounded batch using an immutable post ID cursor.
	 *
	 * @param array<string> $post_types     Post types.
	 * @param int           $after_id       Exclusive post ID cursor.
	 * @param int           $limit          Batch size.
	 * @param string|null   $modified_after Only include content modified at or after this timestamp.
	 * @return array{items: array<ContentItem>, scanned: int, failed: int, last_id: int, complete: bool}
	 */
	public function scan_batch_after_id( array $post_types, int $after_id = 0, int $limit = 50, ?string $modified_after = null ): array {
		$post_types = $this->get_scan_post_types( $post_types );
		$limit      = max( 1, min( 100, $limit ) );
		if ( empty( $post_types ) ) {
			return array(
				'items'    => array(),
				'scanned'  => 0,
				'failed'   => 0,
				'last_id'  => max( 0, $after_id ),
				'complete' => true,
			);
		}

		$post_ids = $this->content_repo->scan_post_ids_after( $post_types, $after_id, $limit, $modified_after );
		$items    = array();
		$failed   = 0;
		$last_id  = max( 0, $after_id );

		foreach ( $post_ids as $post_id ) {
			$last_id = (int) $post_id;
			$post    = get_post( $last_id );
			$item    = $post ? $this->scan_post( $last_id, $post->post_type ) : null;
			if ( $item ) {
				$items[] = $item;
			} else {
				++$failed;
			}
		}

		return array(
			'items'    => $items,
			'scanned'  => count( $items ),
			'failed'   => $failed,
			'last_id'  => $last_id,
			'complete' => count( $post_ids ) < $limit,
		);
	}

	/**
	 * Remove a deleted or trashed WordPress post and all associated records from inventory.
	 *
	 * @param int $post_id WordPress post ID.
	 * @return bool True when an indexed inventory record was removed.
	 */
	public function remove_post( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}

		$item = $this->content_repo->find_by_object( 'post', $post_id );
		if ( ! $item || ! $item->id ) {
			return false;
		}

		$this->issue_repo->delete_by_content( $item->id );
		$this->link_repo->delete_by_content( $item->id );
		$this->metrics_repo->delete_by_content( $item->id );

		return $this->content_repo->delete( $item->id );
	}

	/**
	 * Count the content selected for a scan without loading every post.
	 *
	 * @param array<string> $post_types Post types.
	 * @param string|null   $modified_after Only include newer content.
	 * @return int
	 */
	public function count_items( array $post_types, ?string $modified_after = null ): int {
		$post_types = $this->get_scan_post_types( $post_types );
		if ( empty( $post_types ) ) {
			return 0;
		}
		$query_args = array(
			'post_type'      => $post_types,
			'post_status'    => array( 'publish', 'future', 'draft', 'private' ),
			'posts_per_page' => 1,
			'no_found_rows'  => false,
			'fields'         => 'ids',
		);

		if ( $modified_after ) {
			$query_args['date_query'] = array(
				array(
					'column'    => 'post_modified',
					'after'     => $modified_after,
					'inclusive' => true,
				),
			);
		}

		$query = new \WP_Query( $query_args );
		return (int) $query->found_posts;
	}

	/**
	 * Resolve requested post types against the current site and saved profile.
	 *
	 * @param array<string> $requested Requested post types.
	 * @return array<string>
	 */
	public function get_scan_post_types( array $requested = array() ): array {
		$allowed = get_post_types(
			array(
				'public'  => true,
				'show_ui' => true,
			),
			'names'
		);
		$allowed = array_values( array_diff( $allowed, array( 'attachment' ) ) );

		if ( ! empty( $requested ) ) {
			return array_values( array_intersect( $requested, $allowed ) );
		}

		$profile  = get_option( 'citeoryx_site_profile', array() );
		$selected = is_array( $profile ) && ! empty( $profile['core_content_types'] )
			? (array) $profile['core_content_types']
			: array();
		$selected = array_values( array_intersect( $selected, $allowed ) );

		return ! empty( $selected ) ? $selected : $allowed;
	}

	/**
	 * Resolve a relative or protocol-relative URL against a base URL (RFC 3986).
	 *
	 * @param string $url  Raw link URL.
	 * @param string $base Base document URL.
	 * @return string
	 */
	private function resolve_url( string $url, string $base ): string {
		$url = trim( $url );
		if ( '' === $url || 0 === strpos( $url, '#' ) ) {
			return '';
		}

		$base_parts = wp_parse_url( $base );
		$scheme     = strtolower( (string) ( $base_parts['scheme'] ?? ( is_ssl() ? 'https' : 'http' ) ) );
		$host       = strtolower( (string) ( $base_parts['host'] ?? '' ) );
		$port       = isset( $base_parts['port'] ) ? ':' . $base_parts['port'] : '';
		$origin     = '' !== $host ? $scheme . '://' . $host . $port : untrailingslashit( home_url() );

		if ( 0 === strpos( $url, '//' ) ) {
			return $scheme . ':' . $url;
		}
		$url_scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		if ( is_string( $url_scheme ) && in_array( strtolower( $url_scheme ), array( 'http', 'https' ), true ) ) {
			return $url;
		}
		if ( 0 === strpos( $url, '/' ) ) {
			return $origin . $this->normalize_path( $url );
		}
		if ( 0 === strpos( $url, '?' ) ) {
			$base_without_query = strtok( $base, '?#' );
			return ( false !== $base_without_query ? $base_without_query : $base ) . $url;
		}

		$base_path = (string) ( $base_parts['path'] ?? '/' );
		$base_dir  = '/' === substr( $base_path, -1 ) ? $base_path : dirname( $base_path ) . '/';
		return $origin . $this->normalize_path( $base_dir . $url );
	}

	/**
	 * Collapse dot segments in a URL path.
	 *
	 * @param string $path URL path (optionally with query/fragment).
	 * @return string
	 */
	private function normalize_path( string $path ): string {
		$suffix = '';
		$split  = strcspn( $path, '?#' );
		if ( $split < strlen( $path ) ) {
			$suffix = substr( $path, $split );
			$path   = substr( $path, 0, $split );
		}

		$trailing = strlen( $path ) > 1 && '/' === substr( $path, -1 );
		$segments = array();
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}
			if ( '..' === $segment ) {
				array_pop( $segments );
				continue;
			}
			$segments[] = $segment;
		}

		$normalized = '/' . implode( '/', $segments );
		if ( $trailing && '/' !== $normalized ) {
			$normalized .= '/';
		}

		return $normalized . $suffix;
	}

	/**
	 * Determine whether a resolved URL belongs to this WordPress installation.
	 *
	 * @param string $url Resolved absolute URL.
	 * @return bool
	 */
	private function is_internal_url( string $url ): bool {
		$home_parts = wp_parse_url( home_url() );
		$url_parts  = wp_parse_url( $url );
		if ( ! is_array( $home_parts ) || ! is_array( $url_parts ) ) {
			return false;
		}

		$home_host = strtolower( (string) ( $home_parts['host'] ?? '' ) );
		$url_host  = strtolower( (string) ( $url_parts['host'] ?? '' ) );
		if ( '' === $home_host || $home_host !== $url_host ) {
			return false;
		}

		$home_port = (int) ( $home_parts['port'] ?? ( 'https' === strtolower( (string) ( $home_parts['scheme'] ?? '' ) ) ? 443 : 80 ) );
		$url_port  = (int) ( $url_parts['port'] ?? ( 'https' === strtolower( (string) ( $url_parts['scheme'] ?? '' ) ) ? 443 : 80 ) );
		if ( $home_port !== $url_port ) {
			return false;
		}

		$home_path = trim( (string) ( $home_parts['path'] ?? '' ), '/' );
		if ( '' === $home_path ) {
			return true;
		}

		$url_path = trim( (string) ( $url_parts['path'] ?? '' ), '/' );
		return $url_path === $home_path || str_starts_with( $url_path, $home_path . '/' );
	}

	/**
	 * Normalize an internal URL for deterministic matching (strip fragment & tracking params, lowercase host).
	 *
	 * @param string $url Internal URL.
	 * @return string
	 */
	private function normalize_url_for_matching( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return $url;
		}

		$home_scheme = strtolower( (string) ( wp_parse_url( home_url(), PHP_URL_SCHEME ) ?: 'https' ) );
		$host        = strtolower( (string) $parts['host'] );
		$port        = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$path        = $this->normalize_path( (string) ( $parts['path'] ?? '/' ) );
		$query       = '';

		if ( isset( $parts['query'] ) && '' !== $parts['query'] ) {
			parse_str( $parts['query'], $params );
			$filtered = array();
			foreach ( $params as $key => $value ) {
				$lower_key = strtolower( (string) $key );
				if ( str_starts_with( $lower_key, 'utm_' ) || in_array( $lower_key, array( 'fbclid', 'gclid', 'msclkid' ), true ) ) {
					continue;
				}
				$filtered[ $key ] = $value;
			}
			if ( ! empty( $filtered ) ) {
				ksort( $filtered );
				$query = '?' . http_build_query( $filtered );
			}
		}

		return $home_scheme . '://' . $host . $port . $path . $query;
	}

	/**
	 * Look up an internal target content item tolerating trailing-slash differences.
	 *
	 * @param string $url Normalized internal URL.
	 * @return ContentItem|null
	 */
	private function find_target_content( string $url ): ?ContentItem {
		$found = $this->content_repo->find_by_url_hash( md5( $url ) );
		if ( $found ) {
			return $found;
		}

		$alt_hash = $this->alternate_slash_hash( $url );
		if ( $alt_hash ) {
			return $this->content_repo->find_by_url_hash( $alt_hash );
		}

		return null;
	}

	/**
	 * Compute the URL hash with the opposite trailing slash on the path component.
	 *
	 * @param string $url URL.
	 * @return string|null
	 */
	private function alternate_slash_hash( string $url ): ?string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return null;
		}

		$scheme = strtolower( (string) ( $parts['scheme'] ?? 'https' ) );
		$host   = strtolower( (string) $parts['host'] );
		$port   = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$path   = (string) ( $parts['path'] ?? '/' );
		$query  = isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '';

		if ( '/' === $path ) {
			return null;
		}

		$alt_path = '/' === substr( $path, -1 ) ? rtrim( $path, '/' ) : $path . '/';
		return md5( $scheme . '://' . $host . $port . $alt_path . $query );
	}

	/**
	 * Determine whether a link can be checked over HTTP.
	 *
	 * @param string $url Raw link URL.
	 * @return bool
	 */
	private function is_trackable_url( string $url ): bool {
		$scheme = wp_parse_url( trim( $url ), PHP_URL_SCHEME );
		return null === $scheme || in_array( strtolower( $scheme ), array( 'http', 'https' ), true );
	}

	/**
	 * Simple language detection.
	 *
	 * @param int $post_id Post ID.
	 * @return string|null
	 */
	private function detect_language( int $post_id ): ?string {
		// Use WPML / Polylang if available.
		if ( function_exists( 'pll_get_post_language' ) ) {
			$lang = pll_get_post_language( $post_id );
			if ( $lang ) {
				return $lang;
			}
		}
		return get_locale();
	}
}
