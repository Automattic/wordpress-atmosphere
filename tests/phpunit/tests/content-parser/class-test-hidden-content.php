<?php
/**
 * Tests that no content parser publishes text the rendered post hides.
 *
 * Structured parsers read the saved block tree, so shortcodes, visibility
 * plugins and render filters that remove content from the public page do
 * not reach them. Each parser either drops what it cannot verify or opts
 * out through `applies_to()`. These tests loop over every built-in parser,
 * so a new one fails here until it does the same.
 *
 * @package Atmosphere
 * @group atmosphere
 * @group content-parser
 */

namespace Atmosphere\Tests\Content_Parser;

require_once __DIR__ . '/trait-block-fixtures.php';

use Atmosphere\Atmosphere;
use Atmosphere\Content_Parser\Parser_Base;
use Atmosphere\Content_Parser\Registry;
use function Atmosphere\get_publishable_content;

/**
 * Hidden content tests.
 */
class Test_Hidden_Content extends \WP_UnitTestCase {

	use Block_Fixtures;

	/**
	 * Marker that must never reach a record.
	 */
	private const MARKER = 'MEMBERS-ONLY-MARKER';

	/**
	 * Register the built-in parsers and a shortcode that renders nothing.
	 */
	public function set_up(): void {
		parent::set_up();

		Parser_Base::flush_block_cache();
		Registry::reset();
		Atmosphere::register_default_content_parsers();

		\add_shortcode( 'atm_hidden', '__return_empty_string' );
		\add_filter( 'render_block', array( $this, 'hide_marked_blocks' ), 10, 2 );
	}

	/**
	 * Restore the registry and drop the test hooks.
	 */
	public function tear_down(): void {
		\remove_shortcode( 'atm_hidden' );
		\remove_filter( 'render_block', array( $this, 'hide_marked_blocks' ), 10 );
		Registry::reset();
		Atmosphere::register_default_content_parsers();

		parent::tear_down();
	}

	/**
	 * Act like a visibility plugin: blocks with the `atmHidden` attribute render nothing.
	 *
	 * @param string $content Rendered block.
	 * @param array  $block   Parsed block.
	 * @return string
	 */
	public function hide_marked_blocks( $content, $block ) {
		return empty( $block['attrs']['atmHidden'] ) ? $content : '';
	}

	/**
	 * Posts that show only "Public intro." to visitors.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function provide_hidden_content(): array {
		$intro = '<!-- wp:paragraph --><p>Public intro.</p><!-- /wp:paragraph -->';

		return array(
			'shortcode block'            => array( $intro . '<!-- wp:shortcode -->[atm_hidden]' . self::MARKER . '[/atm_hidden]<!-- /wp:shortcode -->' ),
			'hidden custom html'         => array( $intro . '<!-- wp:html {"atmHidden":true} --><div>' . self::MARKER . '</div><!-- /wp:html -->' ),
			'hidden image without an id' => array( $intro . '<!-- wp:image {"atmHidden":true} --><figure class="wp-block-image"><img src="https://example.com/' . self::MARKER . '.jpg" alt="' . self::MARKER . '"/></figure><!-- /wp:image -->' ),
			'hidden inner paragraph'     => array( $intro . '<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph {"atmHidden":true} --><p>' . self::MARKER . '</p><!-- /wp:paragraph --></div><!-- /wp:group -->' ),
		);
	}

	/**
	 * No parser that applies to the post outputs the hidden text.
	 *
	 * @dataProvider provide_hidden_content
	 *
	 * @param string $content Saved post content.
	 */
	public function test_no_parser_publishes_hidden_content( string $content ): void {
		$post    = self::factory()->post->create_and_get( array( 'post_content' => $content ) );
		$parsers = Registry::all();

		$this->assertNotEmpty( $parsers );
		$this->assertStringNotContainsString( self::MARKER, (string) \apply_filters( 'the_content', $post->post_content ), 'The fixture must hide the marker on the page.' );

		foreach ( $parsers as $type => $parser ) {
			if ( ! $parser->applies_to( $post ) ) {
				continue;
			}

			Parser_Base::flush_block_cache();
			$output = (string) \wp_json_encode( $parser->parse( get_publishable_content( $post ), $post ) );

			$this->assertStringNotContainsString( self::MARKER, $output, "{$type} published hidden content." );
		}
	}

	/**
	 * An image a plugin replaces with a notice keeps none of its attributes,
	 * so no parser publishes the attachment behind it.
	 */
	public function test_no_parser_publishes_image_replaced_by_notice(): void {
		$attachment_id = $this->make_image_attachment( self::MARKER );
		$post          = self::factory()->post->create_and_get(
			array( 'post_content' => '<!-- wp:paragraph --><p>Public intro.</p><!-- /wp:paragraph -->' . $this->image_block( $attachment_id ) )
		);

		$notice = static function ( $content, $block ) {
			return 'core/image' === ( $block['blockName'] ?? '' ) ? '<p>Subscribe to see this image.</p>' : $content;
		};
		\add_filter( 'render_block', $notice, 10, 2 );

		foreach ( Registry::all() as $type => $parser ) {
			Parser_Base::flush_block_cache();

			if ( ! $parser->applies_to( $post ) ) {
				continue;
			}

			$output = (string) \wp_json_encode( $parser->parse( get_publishable_content( $post ), $post ) );

			$this->assertStringNotContainsString( self::MARKER, $output, "{$type} published the replaced image's alt text." );
			$this->assertStringNotContainsString( 'bafyfakecid', $output, "{$type} published the replaced image." );
		}

		\remove_filter( 'render_block', $notice, 10 );
	}
}
