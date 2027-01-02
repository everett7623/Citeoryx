<?php
/**
 * SEO plugin read-only adapter tests.
 *
 * @package Citeoryx\Tests\Unit
 */

namespace Citeoryx\Tests\Unit;

use Citeoryx\Integrations\SeoPlugins\AioseoAdapter;
use Citeoryx\Integrations\SeoPlugins\RankMathAdapter;
use Citeoryx\Integrations\SeoPlugins\SeopressAdapter;
use Citeoryx\Integrations\SeoPlugins\YoastAdapter;
use WP_UnitTestCase;

/**
 * Verifies robots, focus keyword, and schema parsing for third-party SEO plugins.
 */
class SeoPluginAdaptersTest extends WP_UnitTestCase {

	public function test_rank_math_reads_array_robots_and_modern_schema_meta(): void {
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, 'rank_math_robots', array( 'noindex', 'nofollow' ) );
		update_post_meta( $post_id, 'rank_math_focus_keyword', 'seo, , content health,' );
		update_post_meta( $post_id, 'rank_math_schema_Article', array( '@type' => 'BlogPosting' ) );

		$adapter = new RankMathAdapter();
		$robots  = $adapter->get_robots( $post_id );

		$this->assertFalse( $robots['index'] );
		$this->assertFalse( $robots['follow'] );
		$this->assertSame( array( 'seo', 'content health' ), $adapter->get_focus_keywords( $post_id ) );
		$this->assertSame( array( 'BlogPosting' ), $adapter->get_schema_types( $post_id ) );
	}

	public function test_yoast_respects_tristate_noindex_and_schema_keys(): void {
		$noindex_post     = self::factory()->post->create();
		$force_index_post = self::factory()->post->create();
		update_post_meta( $noindex_post, '_yoast_wpseo_meta-robots-noindex', '1' );
		update_post_meta( $force_index_post, '_yoast_wpseo_meta-robots-noindex', '2' );
		update_post_meta( $force_index_post, '_yoast_wpseo_schema_page_type', 'FAQPage' );
		update_post_meta( $force_index_post, '_yoast_wpseo_schema_article_type', 'TechArticle' );

		$adapter = new YoastAdapter();

		$this->assertFalse( $adapter->get_robots( $noindex_post )['index'] );
		$this->assertTrue( $adapter->get_robots( $force_index_post )['index'] );
		$this->assertSame( array( 'FAQPage', 'TechArticle' ), $adapter->get_schema_types( $force_index_post ) );
	}

	public function test_seopress_ignores_no_robots_flag_and_none_schema(): void {
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, '_seopress_robots_index', 'no' );
		update_post_meta( $post_id, '_seopress_robots_follow', 'yes' );
		update_post_meta( $post_id, '_seopress_pro_rich_snippets_type', 'none' );
		update_post_meta(
			$post_id,
			'_seopress_pro_schemas_manual',
			array(
				array( '_seopress_pro_rich_snippets_type' => 'Article' ),
			)
		);

		$adapter = new SeopressAdapter();
		$robots  = $adapter->get_robots( $post_id );

		$this->assertTrue( $robots['index'] );
		$this->assertFalse( $robots['follow'] );
		$this->assertSame( array( 'Article' ), $adapter->get_schema_types( $post_id ) );
	}

	public function test_aioseo_fallback_reads_legacy_meta_without_errors(): void {
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, '_aioseo_title', 'AIOSEO Title' );
		update_post_meta( $post_id, '_aioseo_noindex', '1' );
		update_post_meta( $post_id, '_aioseo_keywords', 'alpha, , beta' );

		$adapter = new AioseoAdapter();

		$this->assertSame( 'AIOSEO Title', $adapter->get_title( $post_id ) );
		$this->assertFalse( $adapter->get_robots( $post_id )['index'] );
		$this->assertSame( array( 'alpha', 'beta' ), $adapter->get_focus_keywords( $post_id ) );
	}
}
