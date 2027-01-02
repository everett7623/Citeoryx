<?php
/**
 * Issue engine.
 *
 * @package Citeoryx\Application\Analyze
 */

namespace Citeoryx\Application\Analyze;

use Citeoryx\Domain\Content\ContentItem;
use Citeoryx\Domain\Content\ContentRepository;
use Citeoryx\Domain\Issue\Issue;
use Citeoryx\Domain\Issue\IssueRepository;
use Citeoryx\Domain\Link\LinkRepository;
use Citeoryx\Domain\Metrics\MetricsRepository;

/**
 * Creates and updates issues from content inventory.
 */
class IssueEngine {

	private IssueRepository $issue_repo;
	private ContentRepository $content_repo;
	private LinkRepository $link_repo;
	private HealthScorer $health_scorer;
	private AiReadinessScorer $ai_scorer;
	private ContentStatusClassifier $status_classifier;
	private MetricsRepository $metrics_repo;

	public function __construct(
		IssueRepository $issue_repo,
		ContentRepository $content_repo,
		LinkRepository $link_repo,
		HealthScorer $health_scorer,
		AiReadinessScorer $ai_scorer,
		ContentStatusClassifier $status_classifier,
		?MetricsRepository $metrics_repo = null
	) {
		$this->issue_repo        = $issue_repo;
		$this->content_repo      = $content_repo;
		$this->link_repo         = $link_repo;
		$this->health_scorer     = $health_scorer;
		$this->ai_scorer         = $ai_scorer;
		$this->status_classifier = $status_classifier;
		$this->metrics_repo      = $metrics_repo ?? new MetricsRepository();
	}

	/**
	 * Analyze a single content item and create/update issues.
	 *
	 * @param ContentItem $item Content item.
	 * @return array<Issue>
	 */
	public function analyze( ContentItem $item ): array {
		$issues = array();

		$issues = array_merge( $issues, $this->check_discoverability( $item ) );
		$issues = array_merge( $issues, $this->check_content( $item ) );
		$issues = array_merge( $issues, $this->check_links( $item ) );
		$issues = array_merge( $issues, $this->check_aeo( $item ) );

		// Save issues.
		$saved = array();
		foreach ( $issues as $issue ) {
			$issue->content_id = $item->id;
			$issue->id         = $this->issue_repo->save( $issue );
			$saved[]           = $issue;
		}

		// Resolve issues no longer present.
		$this->resolve_missing( $item, $issues );

		$active_issues  = array_values(
			array_filter(
				$saved,
				static fn ( Issue $issue ): bool => 'ignored' !== $issue->status
			)
		);
		$search_metrics = $item->id ? $this->metrics_repo->aggregate_recent_all_sources( (int) $item->id, 28 ) : null;

		// Recompute scores using active (non-ignored) issues and recent search performance.
		$health = $this->health_scorer->score( $item, $active_issues, $search_metrics );
		$ai     = $this->ai_scorer->score( $item );

		$item->health_score       = $health['score'];
		$item->health_confidence  = $health['confidence'];
		$item->ai_readiness_score = $ai['score'];
		$item->status             = $this->status_classifier->classify( $active_issues, $health['score'] );
		$this->content_repo->save( $item );

		return $saved;
	}

	/**
	 * Check discoverability issues.
	 *
	 * @param ContentItem $item Content item.
	 * @return array<Issue>
	 */
	private function check_discoverability( ContentItem $item ): array {
		$issues = array();
		$meta   = $item->metadata;
		$robots = $meta['seo_robots'] ?? array();

		if ( isset( $robots['index'] ) && false === $robots['index'] ) {
			$issues[] = $this->issue(
				'CX_INDEX_NOINDEX',
				'discoverability',
				'high',
				'high',
				__( 'Page is set to noindex.', 'citeoryx' ),
				__( 'Search engines are instructed not to index this page. Confirm whether this is intentional.', 'citeoryx' ),
				array( 'robots' => $robots )
			);
		}

		if (
			! empty( $meta['seo_canonical'] ) &&
			is_string( $meta['seo_canonical'] ) &&
			$this->normalize_canonical_url( $meta['seo_canonical'] ) !== $this->normalize_canonical_url( $item->canonical_url )
		) {
			$issues[] = $this->issue(
				'CX_INDEX_CANONICAL_EXTERNAL',
				'discoverability',
				'medium',
				'high',
				__( 'Canonical URL points elsewhere.', 'citeoryx' ),
				__( 'The canonical URL differs from the page URL. Verify the intent.', 'citeoryx' ),
				array(
					'canonical' => $meta['seo_canonical'],
					'url'       => $item->canonical_url,
				)
			);
		}

		return $issues;
	}

	/**
	 * Check content issues.
	 *
	 * @param ContentItem $item Content item.
	 * @return array<Issue>
	 */
	private function check_content( ContentItem $item ): array {
		$issues   = array();
		$meta     = $item->metadata;
		$modified = $this->parse_site_timestamp( $item->modified_at );
		$now      = current_datetime()->getTimestamp();

		if ( null !== $modified && ( $now - $modified ) > 2 * YEAR_IN_SECONDS ) {
			$issues[] = $this->issue(
				'CX_CONTENT_STALE',
				'content',
				'medium',
				'medium',
				__( 'Content has not been updated in over 2 years.', 'citeoryx' ),
				__( 'Review the page for outdated facts and refresh if still relevant.', 'citeoryx' ),
				array( 'days_since_update' => (int) floor( ( $now - $modified ) / DAY_IN_SECONDS ) )
			);
		}

		$word_count = $meta['word_count'] ?? 0;
		if ( $word_count < 150 ) {
			$issues[] = $this->issue(
				'CX_CONTENT_THIN_VALUE',
				'content',
				'medium',
				'low',
				__( 'Page has very little textual content.', 'citeoryx' ),
				__( 'Consider whether the page provides unique value or should be merged.', 'citeoryx' ),
				array( 'word_count' => $word_count )
			);
		}

		$headings = $meta['headings'] ?? array();
		if ( ( $headings[1] ?? 0 ) > 0 ) {
			$issues[] = $this->issue(
				'CX_CONTENT_TITLE_STRUCTURE',
				'content',
				'low',
				'high',
				__( 'Post body contains an H1 heading.', 'citeoryx' ),
				__( 'WordPress themes usually render the post title as H1. Use H2 and H3 headings in the body instead to avoid duplicate H1 tags.', 'citeoryx' ),
				array( 'headings' => $headings )
			);
		} elseif ( ( $headings[2] ?? 0 ) === 0 && $word_count > 300 ) {
			$issues[] = $this->issue(
				'CX_CONTENT_TITLE_STRUCTURE',
				'content',
				'low',
				'medium',
				__( 'Long content is missing H2 section headings.', 'citeoryx' ),
				__( 'Add clear H2 and H3 headings to organize sections for readers and AI crawlers.', 'citeoryx' ),
				array( 'headings' => $headings )
			);
		}

		return $issues;
	}

	/**
	 * Check link issues.
	 *
	 * @param ContentItem $item Content item.
	 * @return array<Issue>
	 */
	private function check_links( ContentItem $item ): array {
		$issues = array();
		$meta   = $item->metadata;

		$inbound = $this->link_repo->count_inbound( $item->id );
		if ( 0 === $inbound && ( $meta['word_count'] ?? 0 ) > 200 ) {
			$issues[] = $this->issue(
				'CX_LINK_ORPHANED',
				'links',
				'medium',
				'high',
				__( 'Page appears to be orphaned.', 'citeoryx' ),
				__( 'No other page links to this content. Add relevant internal links.', 'citeoryx' ),
				array( 'inbound_internal' => $inbound )
			);
		}

		$broken = $this->link_repo->count_broken_outbound( $item->id );
		if ( $broken > 0 ) {
			$issues[] = $this->issue(
				'CX_LINK_BROKEN_EXTERNAL',
				'links',
				'medium',
				'high',
				__( 'Page contains broken external links.', 'citeoryx' ),
				__( 'Some external links return errors. Update or remove them.', 'citeoryx' ),
				array( 'broken_count' => $broken )
			);
		}

		return $issues;
	}

	/**
	 * Check AEO / AI readiness issues.
	 *
	 * @param ContentItem $item Content item.
	 * @return array<Issue>
	 */
	private function check_aeo( ContentItem $item ): array {
		$issues = array();
		$meta   = $item->metadata;

		if ( empty( $meta['author_id'] ) ) {
			$issues[] = $this->issue(
				'CX_AEO_AUTHOR_UNCLEAR',
				'aeo',
				'low',
				'medium',
				__( 'Author information is missing.', 'citeoryx' ),
				__( 'Add author metadata to improve trust and entity clarity.', 'citeoryx' ),
				array()
			);
		}

		if ( ( $meta['external_links'] ?? 0 ) < 1 && ( $meta['word_count'] ?? 0 ) > 600 ) {
			$issues[] = $this->issue(
				'CX_AEO_EVIDENCE_MISSING',
				'aeo',
				'low',
				'low',
				__( 'Long content lacks external sources.', 'citeoryx' ),
				__( 'Consider adding verifiable citations for factual claims.', 'citeoryx' ),
				array( 'external_links' => $meta['external_links'] ?? 0 )
			);
		}

		return $issues;
	}

	/**
	 * Create an issue object.
	 *
	 * @param string               $code Issue code.
	 * @param string               $category Category.
	 * @param string               $severity Severity.
	 * @param string               $confidence Confidence.
	 * @param string               $title Title.
	 * @param string               $recommendation Recommendation.
	 * @param array<string, mixed> $evidence Evidence.
	 * @return Issue
	 */
	private function issue( string $code, string $category, string $severity, string $confidence, string $title, string $recommendation, array $evidence ): Issue {
		$issue                 = new Issue();
		$issue->issue_code     = $code;
		$issue->category       = $category;
		$issue->severity       = $severity;
		$issue->confidence     = $confidence;
		$issue->title          = $title;
		$issue->recommendation = $recommendation;
		$issue->evidence       = $evidence;
		$issue->impact_score   = $this->severity_to_score( $severity );
		$issue->effort_score   = 3;
		$issue->priority_score = $this->compute_priority( $issue );

		return $issue;
	}

	/**
	 * Compute priority score.
	 *
	 * @param Issue $issue Issue.
	 * @return float
	 */
	private function compute_priority( Issue $issue ): float {
		$impact_map = array(
			'critical' => 5,
			'high'     => 4,
			'medium'   => 3,
			'low'      => 2,
		);
		$conf_map   = array(
			'high'   => 1.5,
			'medium' => 1.2,
			'low'    => 1.0,
		);

		$impact = $impact_map[ $issue->severity ] ?? 2;
		$conf   = $conf_map[ $issue->confidence ] ?? 1.0;

		return round( $impact * $conf, 3 );
	}

	/**
	 * Map severity to score.
	 *
	 * @param string $severity Severity.
	 * @return float
	 */
	private function severity_to_score( string $severity ): float {
		$map = array(
			'critical' => 5,
			'high'     => 4,
			'medium'   => 3,
			'low'      => 2,
		);
		return $map[ $severity ] ?? 2;
	}

	/**
	 * Resolve issues no longer present.
	 *
	 * @param ContentItem  $item           Content item.
	 * @param array<Issue> $current_issues Current issues.
	 * @return void
	 */
	private function resolve_missing( ContentItem $item, array $current_issues ): void {
		$codes = array();
		foreach ( $current_issues as $issue ) {
			$codes[] = $issue->issue_code;
		}

		$this->issue_repo->resolve_missing( (int) $item->id, $codes );
	}

	/**
	 * Normalize canonical URLs before comparison to avoid trailing-slash or case false positives.
	 *
	 * @param string $url URL to normalize.
	 * @return string
	 */
	private function normalize_canonical_url( string $url ): string {
		$parts = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return untrailingslashit( trim( $url ) );
		}

		$scheme = strtolower( (string) ( $parts['scheme'] ?? 'https' ) );
		$host   = strtolower( (string) $parts['host'] );
		$port   = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$path   = untrailingslashit( (string) ( $parts['path'] ?? '' ) );
		$query  = isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '';

		return $scheme . '://' . $host . $port . $path . $query;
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
