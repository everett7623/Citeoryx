<?php
/**
 * Health scorer.
 *
 * @package Citeoryx\Application\Analyze
 */

namespace Citeoryx\Application\Analyze;

use Citeoryx\Domain\Content\ContentItem;

/**
 * Computes content health score.
 */
class HealthScorer {

	/**
	 * Calculate health score.
	 *
	 * @param ContentItem               $item           Content item.
	 * @param array<mixed>              $issues         Active issues for this item.
	 * @param array<string, mixed>|null $search_metrics Optional recent 28-day search aggregate.
	 * @return array{score: float, confidence: string, components: array<string, float>}
	 */
	public function score( ContentItem $item, array $issues = array(), ?array $search_metrics = null ): array {
		$components = array(
			'discoverability'    => 100,
			'search_performance' => 100,
			'freshness'          => 100,
			'intent_coverage'    => 100,
			'answerability'      => 100,
			'trust_evidence'     => 100,
			'link_integrity'     => 100,
		);

		$meta        = $item->metadata;
		$issue_codes = $this->extract_issue_codes( $issues );

		// Discoverability.
		if ( isset( $meta['seo_robots']['index'] ) && false === $meta['seo_robots']['index'] ) {
			$components['discoverability'] = 0;
		} elseif ( in_array( 'CX_INDEX_CANONICAL_EXTERNAL', $issue_codes, true ) ) {
			$components['discoverability'] -= 30;
		}

		// Search performance (only weighted when search data is present).
		$has_search_metrics = ( is_array( $search_metrics ) && ! empty( $search_metrics['has_data'] ) )
			|| isset( $meta['search_impressions_28d'] )
			|| isset( $meta['search_clicks_28d'] );
		if ( $has_search_metrics ) {
			$impressions = is_array( $search_metrics ) && array_key_exists( 'impressions', $search_metrics )
				? (float) $search_metrics['impressions']
				: (float) ( $meta['search_impressions_28d'] ?? 0 );
			$clicks      = is_array( $search_metrics ) && array_key_exists( 'clicks', $search_metrics )
				? (float) $search_metrics['clicks']
				: (float) ( $meta['search_clicks_28d'] ?? 0 );
			if ( $impressions <= 0 ) {
				$components['search_performance'] = 40;
			} elseif ( $clicks <= 0 ) {
				$components['search_performance'] = 65;
			}
		}

		// Freshness.
		$modified = $this->parse_site_timestamp( $item->modified_at );
		$now      = current_datetime()->getTimestamp();
		if ( null !== $modified && ( $now - $modified ) > 2 * YEAR_IN_SECONDS ) {
			$components['freshness'] -= 45;
		} elseif ( null !== $modified && ( $now - $modified ) > YEAR_IN_SECONDS ) {
			$components['freshness'] -= 30;
		}

		// Intent & coverage.
		$word_count = (int) ( $meta['word_count'] ?? 0 );
		if ( $word_count < 150 ) {
			$components['intent_coverage'] -= 50;
		} elseif ( $word_count < 300 ) {
			$components['intent_coverage'] -= 35;
		} elseif ( $word_count < 600 ) {
			$components['intent_coverage'] -= 15;
		}

		// Answerability.
		$headings = $meta['headings'] ?? array();
		$h2_count = (int) ( $headings[2] ?? 0 );
		if ( $h2_count < 2 && $word_count > 300 ) {
			$components['answerability'] -= 20;
		}
		if ( in_array( 'CX_CONTENT_TITLE_STRUCTURE', $issue_codes, true ) ) {
			$components['answerability'] -= 15;
		}

		// Trust.
		if ( empty( $meta['author_id'] ) ) {
			$components['trust_evidence'] -= 20;
		}
		if ( in_array( 'CX_AEO_EVIDENCE_MISSING', $issue_codes, true ) ) {
			$components['trust_evidence'] -= 15;
		}

		// Links.
		$internal = (int) ( $meta['internal_links'] ?? 0 );
		if ( $internal < 1 && $word_count > 200 ) {
			$components['link_integrity'] -= 30;
		}
		if ( in_array( 'CX_LINK_ORPHANED', $issue_codes, true ) ) {
			$components['link_integrity'] -= 30;
		}
		if ( in_array( 'CX_LINK_BROKEN_EXTERNAL', $issue_codes, true ) ) {
			$components['link_integrity'] -= 40;
		}

		$weights = array(
			'discoverability'    => 0.20,
			'search_performance' => $has_search_metrics ? 0.20 : 0.0,
			'freshness'          => 0.15,
			'intent_coverage'    => 0.15,
			'answerability'      => 0.15,
			'trust_evidence'     => 0.10,
			'link_integrity'     => 0.05,
		);

		$total_weight = array_sum( $weights );
		$score        = 0.0;
		foreach ( $components as $key => $value ) {
			$weight = $total_weight > 0 ? $weights[ $key ] / $total_weight : 0.0;
			$score += max( 0, min( 100, $value ) ) * $weight;
		}

		$confidence = 'medium';
		if ( $has_search_metrics && $word_count >= 150 ) {
			$confidence = 'high';
		} elseif ( $word_count < 150 && ! $has_search_metrics ) {
			$confidence = 'low';
		}

		return array(
			'score'      => round( $score, 2 ),
			'confidence' => $confidence,
			'components' => array_map(
				static function ( $v ) {
					return max( 0, min( 100, $v ) );
				},
				$components
			),
		);
	}

	/**
	 * Extract active issue code strings from issue objects or arrays.
	 *
	 * @param array<mixed> $issues Issue list.
	 * @return array<int, string>
	 */
	private function extract_issue_codes( array $issues ): array {
		$codes = array();
		foreach ( $issues as $issue ) {
			if ( is_object( $issue ) ) {
				if ( isset( $issue->status ) && in_array( $issue->status, array( 'ignored', 'resolved' ), true ) ) {
					continue;
				}
				if ( isset( $issue->issue_code ) && is_string( $issue->issue_code ) ) {
					$codes[] = $issue->issue_code;
				}
			} elseif ( is_array( $issue ) ) {
				if ( isset( $issue['status'] ) && in_array( $issue['status'], array( 'ignored', 'resolved' ), true ) ) {
					continue;
				}
				if ( isset( $issue['issue_code'] ) && is_string( $issue['issue_code'] ) ) {
					$codes[] = $issue['issue_code'];
				}
			}
		}

		return array_values( array_unique( $codes ) );
	}

	/**
	 * Parse a site-local MySQL datetime while rejecting zero-dates.
	 *
	 * @param string|null $datetime Datetime string.
	 * @return int|null
	 */
	private function parse_site_timestamp( ?string $datetime ): ?int {
		if ( null === $datetime || '' === trim( $datetime ) || str_starts_with( trim( $datetime ), '0000-00-00' ) ) {
			return null;
		}

		$parsed = date_create_immutable( $datetime, wp_timezone() );
		if ( false === $parsed ) {
			return null;
		}

		$timestamp = $parsed->getTimestamp();
		return $timestamp > 0 ? $timestamp : null;
	}
}
