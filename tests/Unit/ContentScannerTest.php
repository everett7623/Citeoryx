<?php
/**
 * Content scanner tests.
 *
 * @package Citeoryx\Tests\Unit
 */

namespace Citeoryx\Tests\Unit;

use Citeoryx\Application\Scan\ContentScanner;
use Citeoryx\Domain\Content\BlockParser;
use Citeoryx\Domain\Content\ContentRepository;
use Citeoryx\Domain\Issue\Issue;
use Citeoryx\Domain\Issue\IssueRepository;
use Citeoryx\Domain\Link\LinkRepository;
use Citeoryx\Domain\Metrics\MetricsRepository;
use Citeoryx\Integrations\SeoPlugins\SeoPluginAdapterFactory;
use WP_UnitTestCase;

/**
 * Tests for scan scope selection.
 */
class ContentScannerTest extends WP_UnitTestCase {

	public function tearDown(): void {
		delete_option( 'citeoryx_site_profile' );
		parent::tearDown();
	}

	public function test_saved_profile_controls_default_post_types(): void {
		update_option( 'citeoryx_site_profile', array( 'core_content_types' => array( 'page' ) ) );
		$scanner = new ContentScanner(
			new ContentRepository(),
			new LinkRepository(),
			new SeoPluginAdapterFactory()
		);

		$this->assertSame( array( 'page' ), $scanner->get_scan_post_types() );
	}

	public function test_non_http_links_are_excluded_and_protocol_relative_links_are_external(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_content' => '<p><a href="//example.com/docs">External</a><a href="mailto:test@example.com">Email</a></p>',
			)
		);
		$scanner = new ContentScanner(
			new ContentRepository(),
			new LinkRepository(),
			new SeoPluginAdapterFactory()
		);
		$item    = $scanner->scan_post( $post_id, 'post' );

		$this->assertNotNull( $item );
		$this->assertSame( 1, $item->metadata['external_links'] );
		global $wpdb;
		$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE source_content_id = %d', $wpdb->prefix . CITEORYX_TABLE_LINKS, $item->id ) );
		$this->assertSame( '1', (string) $count );
	}

	public function test_invalid_explicit_post_types_do_not_expand_scan_scope(): void {
		$scanner = new ContentScanner(
			new ContentRepository(),
			new LinkRepository(),
			new SeoPluginAdapterFactory()
		);

		$this->assertSame( 0, $scanner->count_items( array( 'not-a-post-type' ) ) );
		$this->assertTrue( $scanner->scan_batch( array( 'not-a-post-type' ) )['complete'] );
	}

	public function test_incremental_scan_includes_posts_modified_at_watermark(): void {
		$post_id = self::factory()->post->create();
		$post    = get_post( $post_id );
		$scanner = new ContentScanner( new ContentRepository(), new LinkRepository(), new SeoPluginAdapterFactory() );
		$this->assertSame( 1, $scanner->count_items( array( 'post' ), $post->post_modified ) );
		$batch = $scanner->scan_batch( array( 'post' ), 0, 50, $post->post_modified );
		$this->assertSame( array( $post_id ), array_column( $batch['items'], 'object_id' ) );
	}

	public function test_slug_change_reuses_inventory_record_and_preserves_review_state(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$post_id = self::factory()->post->create( array( 'post_name' => 'original-slug' ) );
		$repo    = new ContentRepository();
		$scanner = new ContentScanner( $repo, new LinkRepository(), new SeoPluginAdapterFactory() );
		$first   = $scanner->scan_post( $post_id );
		$this->assertNotNull( $first );
		$old_hash                = $first->url_hash;
		$first->last_reviewed_at = '2026-10-15 09:00:00';
		$first->assigned_user_id = 42;
		$repo->save( $first );
		wp_update_post(
			array(
				'ID'        => $post_id,
				'post_name' => 'updated-slug',
			)
		);

		$updated = $scanner->scan_post( $post_id );
		$this->assertSame( $first->id, $updated->id );
		$this->assertSame( get_permalink( $post_id ), $updated->canonical_url );
		$this->assertSame( md5( get_permalink( $post_id ) ), $updated->url_hash );
		$this->assertNull( $repo->find_by_url_hash( $old_hash ) );
		$this->assertSame( '2026-10-15 09:00:00', $updated->last_reviewed_at );
		$this->assertSame( 42, $updated->assigned_user_id );
	}

	public function test_block_parser_counts_cjk_and_mixed_words_and_html_headings(): void {
		$parser = new BlockParser();

		$this->assertSame( 10, $parser->word_count( '<p>这是一段中文测试文章</p>' ) );
		$this->assertSame( 9, $parser->word_count( '<!-- wp:paragraph --><p>WordPress 内容健康度监控 2026</p><!-- /wp:paragraph -->' ) );

		$block_html = '<!-- wp:heading {"level":2} --><h2>Section</h2><!-- /wp:heading --><!-- wp:html --><h3>Raw HTML Heading</h3><!-- /wp:html -->';
		$headings   = $parser->count_headings( $block_html );
		$this->assertSame( 0, $headings[1] );
		$this->assertSame( 1, $headings[2] );
		$this->assertSame( 1, $headings[3] );
	}

	public function test_inbound_link_target_content_id_is_backfilled_when_target_is_scanned_later(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$target_id = self::factory()->post->create( array( 'post_name' => 'target-article' ) );
		$source_id = self::factory()->post->create(
			array(
				'post_name'    => 'source-article',
				'post_content' => '<p><a href="' . esc_url( get_permalink( $target_id ) ) . '">Read target</a></p>',
			)
		);

		$content_repo = new ContentRepository();
		$link_repo    = new LinkRepository();
		$scanner      = new ContentScanner( $content_repo, $link_repo, new SeoPluginAdapterFactory() );

		$source_item = $scanner->scan_post( $source_id );
		$target_item = $scanner->scan_post( $target_id );

		$this->assertNotNull( $source_item );
		$this->assertNotNull( $target_item );
		$this->assertSame( 1, $link_repo->count_inbound( $target_item->id ) );
	}

	public function test_remove_post_cleans_inventory_issues_links_and_metrics(): void {
		$post_id      = self::factory()->post->create(
			array(
				'post_content' => '<p><a href="https://example.com/ref">Reference</a></p>',
			)
		);
		$content_repo = new ContentRepository();
		$link_repo    = new LinkRepository();
		$issue_repo   = new IssueRepository();
		$metrics_repo = new MetricsRepository();
		$scanner      = new ContentScanner( $content_repo, $link_repo, new SeoPluginAdapterFactory(), $issue_repo, $metrics_repo );

		$item = $scanner->scan_post( $post_id );
		$this->assertNotNull( $item );

		$issue             = new Issue();
		$issue->content_id = $item->id;
		$issue->issue_code = 'CX_CONTENT_THIN_VALUE';
		$issue->category   = 'content';
		$issue->title      = 'Thin';
		$issue_repo->save( $issue );
		$metrics_repo->save(
			$item->id,
			'2026-10-15',
			'gsc',
			array(
				'impressions' => 10,
				'clicks'      => 2,
			)
		);

		$this->assertTrue( $scanner->remove_post( $post_id ) );
		$this->assertNull( $content_repo->find( $item->id ) );
		$this->assertSame( 0, $issue_repo->list( array( 'content_id' => $item->id ) )['total'] );
		$this->assertSame( 0, $link_repo->count_outbound( $item->id ) );
		$this->assertSame( array(), $metrics_repo->get_recent( $item->id, 'gsc', 365 ) );
	}

	public function test_rescan_preserves_external_link_http_status_and_ignores_self_and_anchor_links(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$post_id = self::factory()->post->create(
			array(
				'post_name'    => 'rescan-links',
				'post_content' => '<p><a href="#section">Anchor</a> <a href="https://example.com/broken">Broken</a></p>',
			)
		);
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => '<p><a href="#section">Anchor</a> <a href="' . esc_url( get_permalink( $post_id ) ) . '">Self</a> <a href="https://example.com/broken">Broken</a></p>',
			)
		);

		$content_repo = new ContentRepository();
		$link_repo    = new LinkRepository();
		$scanner      = new ContentScanner( $content_repo, $link_repo, new SeoPluginAdapterFactory() );

		$item = $scanner->scan_post( $post_id );
		$this->assertNotNull( $item );
		$this->assertSame( 0, $item->metadata['internal_links'] );
		$this->assertSame( 0, $link_repo->count_inbound( $item->id ) );

		$existing = $link_repo->find_existing( $item->id, md5( 'https://example.com/broken' ) );
		$this->assertNotNull( $existing );
		$link_repo->update_status( $existing->id, 404, 'Not Found' );

		$scanner->scan_post( $post_id );
		$this->assertSame( 1, $link_repo->count_broken_outbound( $item->id ) );
	}
}
