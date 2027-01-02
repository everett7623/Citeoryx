<?php
/**
 * Block parser utility.
 *
 * @package Citeoryx\Domain\Content
 */

namespace Citeoryx\Domain\Content;

/**
 * Parse Gutenberg blocks and HTML content.
 */
class BlockParser {

	/**
	 * Parse blocks from post content.
	 *
	 * @param string $content Post content.
	 * @return array<int, array<string, mixed>>
	 */
	public function parse_blocks( string $content ): array {
		if ( ! has_blocks( $content ) ) {
			return array();
		}

		$blocks = parse_blocks( $content );
		$flat   = array();

		foreach ( $blocks as $block ) {
			$flat = array_merge( $flat, $this->flatten_blocks( $block ) );
		}

		return $flat;
	}

	/**
	 * Flatten nested blocks.
	 *
	 * @param array<string, mixed> $block Block.
	 * @return array<int, array<string, mixed>>
	 */
	private function flatten_blocks( array $block ): array {
		$flat = array();

		if ( ! empty( $block['blockName'] ) ) {
			$flat[] = array(
				'name'  => $block['blockName'],
				'attrs' => $block['attrs'] ?? array(),
				'inner' => $this->strip_inner_blocks( $block['innerHTML'] ?? '' ),
			);
		}

		if ( ! empty( $block['innerBlocks'] ) ) {
			foreach ( $block['innerBlocks'] as $inner ) {
				$flat = array_merge( $flat, $this->flatten_blocks( $inner ) );
			}
		}

		return $flat;
	}

	/**
	 * Strip block markers from inner HTML.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private function strip_inner_blocks( string $html ): string {
		$text = wp_strip_all_tags( $html );
		return trim( $text );
	}

	/**
	 * Count heading levels.
	 *
	 * @param string $content Post content.
	 * @return array<int, int>
	 */
	public function count_headings( string $content ): array {
		$counts = array(
			1 => 0,
			2 => 0,
			3 => 0,
			4 => 0,
			5 => 0,
			6 => 0,
		);

		if ( has_blocks( $content ) ) {
			foreach ( parse_blocks( $content ) as $block ) {
				$this->count_block_headings( $block, $counts );
			}
		} else {
			$this->count_html_headings( $content, $counts );
		}

		return $counts;
	}

	/**
	 * Recursively count headings inside parsed blocks and raw HTML blocks.
	 *
	 * @param array<string, mixed> $block  Parsed block.
	 * @param array<int, int>      $counts Heading counts by level.
	 * @return void
	 */
	private function count_block_headings( array $block, array &$counts ): void {
		$name = (string) ( $block['blockName'] ?? '' );

		if ( '' !== $name && false !== strpos( $name, 'heading' ) ) {
			$level = (int) ( $block['attrs']['level'] ?? 2 );
			if ( isset( $counts[ $level ] ) ) {
				++$counts[ $level ];
			}
		} elseif ( ! empty( $block['innerHTML'] ) ) {
			$this->count_html_headings( (string) $block['innerHTML'], $counts );
		}

		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			foreach ( $block['innerBlocks'] as $inner ) {
				if ( is_array( $inner ) ) {
					$this->count_block_headings( $inner, $counts );
				}
			}
		}
	}

	/**
	 * Count HTML heading tags in a markup fragment.
	 *
	 * @param string          $html   HTML fragment.
	 * @param array<int, int> $counts Heading counts by level.
	 * @return void
	 */
	private function count_html_headings( string $html, array &$counts ): void {
		preg_match_all( '/<h([1-6])\b[^>]*>/i', $html, $matches );
		foreach ( $matches[1] as $level ) {
			$level_int = (int) $level;
			if ( isset( $counts[ $level_int ] ) ) {
				++$counts[ $level_int ];
			}
		}
	}

	/**
	 * Extract internal and external links.
	 *
	 * @param string $content Post content.
	 * @return array<int, array{url: string, anchor: string, rel: string}>
	 */
	public function extract_links( string $content ): array {
		$links = array();

		preg_match_all( '/<a\b[^>]*\shref=["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/is', $content, $matches, PREG_SET_ORDER );

		foreach ( $matches as $match ) {
			$links[] = array(
				'url'    => html_entity_decode( trim( $match[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'anchor' => trim( wp_strip_all_tags( $match[2] ) ),
				'rel'    => $this->extract_rel( $match[0] ),
			);
		}

		return $links;
	}

	/**
	 * Extract rel attribute.
	 *
	 * @param string $anchor_tag Anchor tag.
	 * @return string
	 */
	private function extract_rel( string $anchor_tag ): string {
		if ( preg_match( '/\srel=["\']([^"\']+)["\']/i', $anchor_tag, $rel_match ) ) {
			return $rel_match[1];
		}
		return '';
	}

	/**
	 * Count words in content, supporting both CJK characters and alphabetic words.
	 *
	 * @param string $content Post content.
	 * @return int
	 */
	public function word_count( string $content ): int {
		$without_shortcodes = function_exists( 'strip_shortcodes' ) ? strip_shortcodes( $content ) : $content;
		$without_comments   = preg_replace( '/<!--.*?-->/s', ' ', $without_shortcodes );
		$text               = html_entity_decode(
			wp_strip_all_tags( is_string( $without_comments ) ? $without_comments : $without_shortcodes, true ),
			ENT_QUOTES | ENT_HTML5,
			'UTF-8'
		);
		$text               = trim( $text );

		if ( '' === $text ) {
			return 0;
		}

		$cjk_pattern = '/[\x{4e00}-\x{9fff}\x{3400}-\x{4dbf}\x{f900}-\x{faff}\x{3040}-\x{30ff}\x{ac00}-\x{d7af}]/u';
		$cjk_count   = (int) preg_match_all( $cjk_pattern, $text );
		$non_cjk     = preg_replace( $cjk_pattern, ' ', $text );
		$word_count  = 0;

		if ( is_string( $non_cjk ) && '' !== trim( $non_cjk ) ) {
			$word_count = (int) preg_match_all( '/[\p{L}\p{N}]+(?:[\'\-][\p{L}\p{N}]+)*/u', $non_cjk );
		}

		return $cjk_count + $word_count;
	}
}
