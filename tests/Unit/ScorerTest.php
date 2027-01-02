<?php
/**
 * Content score tests.
 *
 * @package Citeoryx\Tests\Unit
 */

namespace Citeoryx\Tests\Unit;

use Citeoryx\Application\Analyze\AiReadinessScorer;
use Citeoryx\Application\Analyze\HealthScorer;
use Citeoryx\Application\Analyze\ContentStatusClassifier;
use Citeoryx\Domain\Issue\Issue;
use Citeoryx\Domain\Content\ContentItem;
use WP_UnitTestCase;

/**
 * Tests score component boundaries.
 */
class ScorerTest extends WP_UnitTestCase {

	public function test_noindex_disables_access_components(): void {
		$item           = new ContentItem();
		$item->metadata = array( 'seo_robots' => array( 'index' => false ) );

		$health = ( new HealthScorer() )->score( $item );
		$ai     = ( new AiReadinessScorer() )->score( $item );

		$this->assertSame( 0, $health['components']['discoverability'] );
		$this->assertSame( 0, $ai['components']['access_eligibility'] );
	}

	public function test_orphan_issue_controls_inventory_status(): void {
		$issue             = new Issue();
		$issue->issue_code = 'CX_LINK_ORPHANED';

		$status = ( new ContentStatusClassifier() )->classify( array( $issue ), 92 );
		$this->assertSame( CITEORYX_STATUS_ORPHANED, $status );
	}

	public function test_health_scorer_applies_issue_penalties_and_reweights_without_search_metrics(): void {
		$item           = new ContentItem();
		$item->metadata = array(
			'word_count'     => 700,
			'author_id'      => 1,
			'internal_links' => 2,
			'headings'       => array( 2 => 2 ),
		);

		$baseline = ( new HealthScorer() )->score( $item );
		$broken   = new Issue();

		$broken->issue_code = 'CX_LINK_BROKEN_EXTERNAL';
		$with_broken        = ( new HealthScorer() )->score( $item, array( $broken ) );

		$this->assertLessThan( $baseline['score'], $with_broken['score'] );
		$this->assertSame( 60, $with_broken['components']['link_integrity'] );
		$this->assertSame( 'medium', $baseline['confidence'] );
	}

	public function test_ai_readiness_scorer_evaluates_structure_extract(): void {
		$item           = new ContentItem();
		$item->metadata = array(
			'word_count'  => 700,
			'author_id'   => 1,
			'block_count' => 1,
			'image_count' => 0,
			'headings'    => array(
				1 => 1,
				2 => 0,
			),
		);

		$ai = ( new AiReadinessScorer() )->score( $item );
		$this->assertLessThan( 100, $ai['components']['structure_extract'] );
	}

	public function test_health_scorer_uses_search_metrics_for_high_confidence_and_ignores_zero_dates(): void {
		$item              = new ContentItem();
		$item->modified_at = '0000-00-00 00:00:00';
		$item->metadata    = array(
			'word_count'     => 700,
			'author_id'      => 1,
			'internal_links' => 2,
			'headings'       => array( 2 => 2 ),
		);

		$scored = ( new HealthScorer() )->score(
			$item,
			array(),
			array(
				'has_data'    => true,
				'impressions' => 120.0,
				'clicks'      => 12.0,
			)
		);

		$this->assertSame( 'high', $scored['confidence'] );
		$this->assertSame( 100, $scored['components']['freshness'] );
		$this->assertSame( 100.0, $scored['score'] );
	}
}
