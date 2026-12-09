<?php
/**
 * Tests for the pub.leaflet.content parser.
 *
 * @package Atmosphere
 * @group atmosphere
 * @group content-parser
 */

namespace Atmosphere\Tests\Content_Parser;

require_once __DIR__ . '/trait-block-fixtures.php';

use Atmosphere\Content_Parser\Leaflet;
use Atmosphere\Content_Parser\Parser_Base;

/**
 * Leaflet parser tests.
 */
class Test_Leaflet extends \WP_UnitTestCase {

	use Block_Fixtures;

	/**
	 * Parser instance.
	 *
	 * @var Leaflet
	 */
	private Leaflet $parser;

	/**
	 * Set up fixtures.
	 */
	public function set_up(): void {
		parent::set_up();
		Parser_Base::flush_block_cache();
		$this->parser = new Leaflet();
	}

	/**
	 * Reports the lexicon NSID.
	 */
	public function test_get_type() {
		$this->assertSame( 'pub.leaflet.content', $this->parser->get_type() );
	}

	/**
	 * Applies only to block-editor posts.
	 */
	public function test_applies_to_block_posts_only() {
		$blocks  = self::factory()->post->create_and_get(
			array( 'post_content' => '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->' )
		);
		$classic = self::factory()->post->create_and_get(
			array( 'post_content' => 'Just classic text.' )
		);

		$this->assertTrue( $this->parser->applies_to( $blocks ) );
		$this->assertFalse( $this->parser->applies_to( $classic ) );
	}

	/**
	 * Core blocks map into a single linearDocument page with wrapped blocks.
	 */
	public function test_parse_maps_core_blocks() {
		$post   = self::factory()->post->create_and_get(
			array( 'post_content' => $this->rich_block_content() )
		);
		$record = $this->parser->parse( $post->post_content, $post );

		$this->assertSame( 'pub.leaflet.content', $record['$type'] );
		$this->assertSame( 'pub.leaflet.pages.linearDocument', $record['pages'][0]['$type'] );

		$blocks = $record['pages'][0]['blocks'];
		$types  = \array_map( static fn( $b ) => $b['block']['$type'], $blocks );

		$this->assertContains( 'pub.leaflet.blocks.header', $types );
		$this->assertContains( 'pub.leaflet.blocks.text', $types );
		$this->assertContains( 'pub.leaflet.blocks.unorderedList', $types );
		$this->assertContains( 'pub.leaflet.blocks.blockquote', $types );
		$this->assertContains( 'pub.leaflet.blocks.code', $types );

		// Every block is wrapped in a `block` key (the #block def).
		foreach ( $blocks as $wrapper ) {
			$this->assertArrayHasKey( 'block', $wrapper );
			$this->assertArrayHasKey( '$type', $wrapper['block'] );
		}
	}

	/**
	 * Heading carries the level; list carries text children.
	 */
	public function test_heading_and_list_shape() {
		$post   = self::factory()->post->create_and_get(
			array( 'post_content' => $this->rich_block_content() )
		);
		$blocks = $this->parser->parse( $post->post_content, $post )['pages'][0]['blocks'];

		$header = $this->find_block( $blocks, 'pub.leaflet.blocks.header' );
		$this->assertSame( 2, $header['level'] );
		$this->assertSame( 'Title', $header['plaintext'] );

		$list = $this->find_block( $blocks, 'pub.leaflet.blocks.unorderedList' );
		$this->assertSame( 'First', $list['children'][0]['content']['plaintext'] );
		$this->assertSame( 'pub.leaflet.blocks.text', $list['children'][0]['content']['$type'] );
	}

	/**
	 * An image maps with its blob, aspect ratio, and alt text.
	 */
	public function test_image_block_carries_blob_and_aspect_ratio() {
		$attachment_id = $this->make_image_attachment( 'A photo', 1600, 900 );
		$post          = self::factory()->post->create_and_get(
			array( 'post_content' => $this->image_block( $attachment_id ) )
		);

		$blocks = $this->parser->parse( $post->post_content, $post )['pages'][0]['blocks'];
		$image  = $this->find_block( $blocks, 'pub.leaflet.blocks.image' );

		$this->assertSame( 'bafyfakecid', $image['image']['ref']['$link'] );
		$this->assertSame(
			array(
				'width'  => 1600,
				'height' => 900,
			),
			$image['aspectRatio']
		);
		$this->assertSame( 'A photo', $image['alt'] );
	}

	/**
	 * An image takes the alt text typed on its block, which WordPress does
	 * not copy to the attachment, and falls back to the Media Library alt.
	 *
	 * @dataProvider data_image_alt_sources
	 *
	 * @param string $block_alt Alt attribute markup on the block's `<img>`.
	 * @param string $meta_alt  Media Library alt text.
	 * @param string $expected  Expected alt in the record.
	 */
	public function test_image_alt_prefers_block_alt( string $block_alt, string $meta_alt, string $expected ) {
		$attachment_id = $this->make_image_attachment( $meta_alt );
		$post          = self::factory()->post->create_and_get(
			array( 'post_content' => $this->image_block( $attachment_id, $block_alt ) )
		);

		$blocks = $this->parser->parse( $post->post_content, $post )['pages'][0]['blocks'];
		$image  = $this->find_block( $blocks, 'pub.leaflet.blocks.image' );

		$this->assertSame( $expected, $image['alt'] );
	}

	/**
	 * Each copy of a reused attachment keeps its own block alt text, and a
	 * copy without one falls back to the Media Library alt.
	 */
	public function test_reused_image_keeps_alt_per_block() {
		$attachment_id = $this->make_image_attachment( 'Alt from the Media Library' );
		$post          = self::factory()->post->create_and_get(
			array(
				'post_content' => $this->image_block( $attachment_id, 'First copy' )
					. $this->image_block( $attachment_id, 'Second copy' )
					. $this->image_block( $attachment_id, '' ),
			)
		);

		$blocks = $this->parser->parse( $post->post_content, $post )['pages'][0]['blocks'];
		$alts   = array();
		foreach ( $blocks as $wrapper ) {
			if ( 'pub.leaflet.blocks.image' === ( $wrapper['block']['$type'] ?? '' ) ) {
				$alts[] = $wrapper['block']['alt'] ?? null;
			}
		}

		$this->assertSame( array( 'First copy', 'Second copy', 'Alt from the Media Library' ), $alts );
	}

	/**
	 * An ordered list maps to the orderedList block.
	 */
	public function test_maps_ordered_list() {
		$post   = self::factory()->post->create_and_get(
			array( 'post_content' => $this->ordered_list_block() )
		);
		$blocks = $this->parser->parse( $post->post_content, $post )['pages'][0]['blocks'];

		$this->assertNotNull( $this->find_block( $blocks, 'pub.leaflet.blocks.orderedList' ) );
	}

	/**
	 * Container blocks (group/columns) are flattened to their children.
	 */
	public function test_flattens_container_blocks() {
		$post   = self::factory()->post->create_and_get(
			array( 'post_content' => $this->grouped_paragraph_block() )
		);
		$blocks = $this->parser->parse( $post->post_content, $post )['pages'][0]['blocks'];

		$text = $this->find_block( $blocks, 'pub.leaflet.blocks.text' );
		$this->assertNotNull( $text, 'Paragraph inside a group should surface as a top-level text block.' );
		$this->assertSame( 'Grouped paragraph.', $text['plaintext'] );
	}

	/**
	 * An image whose blob can't be resolved is skipped (the lexicon
	 * requires both the blob and an aspect ratio), while other blocks
	 * still map.
	 */
	public function test_image_skipped_when_blob_unresolvable() {
		$attachment_id = $this->make_unresolvable_image_attachment();
		$post          = self::factory()->post->create_and_get(
			array(
				'post_content' => '<!-- wp:paragraph --><p>Body.</p><!-- /wp:paragraph -->' . $this->image_block( $attachment_id ),
			)
		);

		$blocks = $this->parser->parse( $post->post_content, $post )['pages'][0]['blocks'];

		$this->assertNull( $this->find_block( $blocks, 'pub.leaflet.blocks.image' ) );
		$this->assertNotNull( $this->find_block( $blocks, 'pub.leaflet.blocks.text' ) );
	}

	/**
	 * A post with no mappable blocks yields null.
	 */
	public function test_parse_returns_null_without_mappable_blocks() {
		$post = self::factory()->post->create_and_get(
			array( 'post_content' => '<!-- wp:spacer --><div class="wp-block-spacer"></div><!-- /wp:spacer -->' )
		);

		$this->assertNull( $this->parser->parse( $post->post_content, $post ) );
	}

	/**
	 * Find the first block of a given type in a wrapped block list.
	 *
	 * @param array  $blocks Wrapped blocks.
	 * @param string $type   Block NSID.
	 * @return array|null
	 */
	private function find_block( array $blocks, string $type ): ?array {
		foreach ( $blocks as $wrapper ) {
			if ( $type === $wrapper['block']['$type'] ) {
				return $wrapper['block'];
			}
		}

		return null;
	}
}
