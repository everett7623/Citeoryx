<?php
/**
 * Issue engine unit test example.
 *
 * @package Citeoryx\Tests\Unit
 */

namespace Citeoryx\Tests\Unit;

use Citeoryx\Domain\Content\ContentItem;
use Citeoryx\Domain\Content\ContentRepository;
use Citeoryx\Domain\Issue\IssueRepository;
use Citeoryx\Domain\Link\LinkRepository;
use Citeoryx\Application\Analyze\HealthScorer;
use Citeoryx\Application\Analyze\AiReadinessScorer;
use Citeoryx\Application\Analyze\IssueEngine;
use Citeoryx\Application\Analyze\ContentStatusClassifier;
use WP_UnitTestCase;

/**
 * Tests for IssueEngine.
 */
class IssueEngineTest extends WP_UnitTestCase {

	private IssueEngine $engine;
	private ContentRepository $content_repo;

	/**
	 * Set up.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		$this->content_repo = new ContentRepository();
		$this->engine       = new IssueEngine(
			new IssueRepository(),
			$this->content_repo,
			new LinkRepository(),
			new HealthScorer(),
			new AiReadinessScorer(),
			new ContentStatusClassifier()
		);
	}

	/**
	 * Test orphan page detection.
	 *
	 * @return void
	 */
	public function test_detects_orphan_page(): void {
		$item                = new ContentItem();
		$item->object_type   = 'post';
		$item->post_type     = 'post';
		$item->canonical_url = home_url( '/orphan-page' );
		$item->url_hash      = md5( $item->canonical_url );
		$item->metadata      = array( 'word_count' => 500 );
		$item->id            = $this->content_repo->save( $item );

		$issues = $this->engine->analyze( $item );

		$codes = array_map( static fn ( $i ) => $i->issue_code, $issues );
		$this->assertContains( 'CX_LINK_ORPHANED', $codes );
	}

	/**
	 * Resolved content should close an issue that was being worked on.
	 *
	 * @return void
	 */
	public function test_resolves_in_progress_issue_when_condition_disappears(): void {
		$item                = new ContentItem();
		$item->object_type   = 'post';
		$item->post_type     = 'post';
		$item->canonical_url = home_url( '/resolved-in-progress' );
		$item->url_hash      = md5( $item->canonical_url );
		$item->metadata      = array( 'word_count' => 500 );
		$item->id            = $this->content_repo->save( $item );

		$this->engine->analyze( $item );
		$repo   = new IssueRepository();
		$issues = $repo->list(
			array(
				'content_id' => $item->id,
				'status'     => 'open',
			),
			1,
			20
		);
		$orphan = null;
		foreach ( $issues['items'] as $issue ) {
			if ( 'CX_LINK_ORPHANED' === $issue->issue_code ) {
				$orphan = $issue;
				break;
			}
		}

		$this->assertNotNull( $orphan );
		$orphan->status = 'in_progress';
		$repo->save( $orphan );

		$item->metadata['word_count'] = 100;
		$this->engine->analyze( $item );

		$refreshed = $repo->find( $orphan->id );
		$this->assertNotNull( $refreshed );
		$this->assertSame( 'resolved', $refreshed->status );
	}

	/**
	 * Standard WordPress body with H2 headings and no body H1 should not trigger title structure issue.
	 *
	 * @return void
	 */
	public function test_body_with_h2_and_no_h1_does_not_flag_title_structure(): void {
		$item                = new ContentItem();
		$item->object_type   = 'post';
		$item->post_type     = 'post';
		$item->canonical_url = home_url( '/valid-headings' );
		$item->url_hash      = md5( $item->canonical_url );
		$item->metadata      = array(
			'word_count' => 600,
			'headings'   => array(
				1 => 0,
				2 => 2,
				3 => 1,
			),
		);
		$item->id            = $this->content_repo->save( $item );

		$issues = $this->engine->analyze( $item );
		$codes  = array_map( static fn ( $i ) => $i->issue_code, $issues );
		$this->assertNotContains( 'CX_CONTENT_TITLE_STRUCTURE', $codes );
	}

	/**
	 * Duplicate H1 in post body or missing H2 in long content should trigger title structure issue.
	 *
	 * @return void
	 */
	public function test_duplicate_body_h1_and_missing_h2_flag_title_structure(): void {
		$duplicate_h1                = new ContentItem();
		$duplicate_h1->object_type   = 'post';
		$duplicate_h1->post_type     = 'post';
		$duplicate_h1->canonical_url = home_url( '/duplicate-h1' );
		$duplicate_h1->url_hash      = md5( $duplicate_h1->canonical_url );
		$duplicate_h1->metadata      = array(
			'word_count' => 250,
			'headings'   => array(
				1 => 1,
				2 => 2,
			),
		);
		$duplicate_h1->id            = $this->content_repo->save( $duplicate_h1 );

		$dup_codes = array_map( static fn ( $i ) => $i->issue_code, $this->engine->analyze( $duplicate_h1 ) );
		$this->assertContains( 'CX_CONTENT_TITLE_STRUCTURE', $dup_codes );

		$missing_h2                = new ContentItem();
		$missing_h2->object_type   = 'post';
		$missing_h2->post_type     = 'post';
		$missing_h2->canonical_url = home_url( '/missing-h2' );
		$missing_h2->url_hash      = md5( $missing_h2->canonical_url );
		$missing_h2->metadata      = array(
			'word_count' => 500,
			'headings'   => array(
				1 => 0,
				2 => 0,
			),
		);
		$missing_h2->id            = $this->content_repo->save( $missing_h2 );

		$missing_codes = array_map( static fn ( $i ) => $i->issue_code, $this->engine->analyze( $missing_h2 ) );
		$this->assertContains( 'CX_CONTENT_TITLE_STRUCTURE', $missing_codes );
	}
}
