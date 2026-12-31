<?php
/**
 * Tests that no content parser publishes text the rendered post hides.
 *
 * Structured parsers read the rendered block tree, so shortcodes, visibility
 * plugins and render filters that remove content from the public page do
 * not reach them. These tests loop over every built-in parser, so a new one
 * fails here until it does the same.
 *
 * @package Atmosphere
 * @group atmosphere
 * @group content-parser
 */

namespace Atmosphere\Tests\Content_Parser;

require_once __DIR__ . '/trait-block-fixtures.php';

use Atmosphere\Atmosphere;
use Atmosphere\Content_Parser\Html;
use Atmosphere\Content_Parser\Leaflet;
use Atmosphere\Content_Parser\Markpub;
use Atmosphere\Content_Parser\Parser_Base;
use Atmosphere\Content_Parser\Pckt;
use Atmosphere\Content_Parser\Registry;
use function Atmosphere\get_publishable_content;
use function Atmosphere\render_publishable_content;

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
	 *
	 * Hooks added here are restored by the test case; shortcodes are not.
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
	 * Restore the registry and drop the test shortcodes.
	 */
	public function tear_down(): void {
		\remove_shortcode( 'atm_hidden' );
		\remove_shortcode( 'atm_inject' );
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
	 * Assert that no parser that applies to the post outputs any of the needles.
	 *
	 * @param \WP_Post $post    The post.
	 * @param string   ...$needles Strings that must not be in any parser's output.
	 */
	private function assert_no_parser_publishes( \WP_Post $post, string ...$needles ): void {
		$parsers = Registry::all();
		$this->assertNotEmpty( $parsers );

		foreach ( $parsers as $type => $parser ) {
			Parser_Base::flush_block_cache();

			if ( ! $parser->applies_to( $post ) ) {
				continue;
			}

			$output = (string) \wp_json_encode( $parser->parse( get_publishable_content( $post ), $post ) );

			foreach ( $needles as $needle ) {
				$this->assertStringNotContainsString( $needle, $output, "{$type} published {$needle}." );
			}
		}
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
		$post = self::factory()->post->create_and_get( array( 'post_content' => $content ) );

		$this->assertStringNotContainsString( self::MARKER, render_publishable_content( $post ), 'The fixture must hide the marker on the page.' );
		$this->assert_no_parser_publishes( $post, self::MARKER );
	}

	/**
	 * An image a plugin replaces with a notice keeps its saved attributes,
	 * but no parser publishes the attachment behind it.
	 */
	public function test_no_parser_publishes_image_replaced_by_notice(): void {
		$attachment_id = $this->make_image_attachment( self::MARKER );
		$post          = self::factory()->post->create_and_get(
			array( 'post_content' => '<!-- wp:paragraph --><p>Public intro.</p><!-- /wp:paragraph -->' . $this->image_block( $attachment_id ) )
		);

		\add_filter(
			'render_block',
			static fn( $content, $block ) => 'core/image' === ( $block['blockName'] ?? '' ) ? '<p>Subscribe to see this image.</p>' : $content,
			10,
			2
		);

		$this->assert_no_parser_publishes( $post, self::MARKER, 'bafyfakecid' );
	}

	/**
	 * When a plugin replaces an image, the selected structured format does
	 * not apply and the HTML format publishes the notice.
	 *
	 * @dataProvider provide_replaced_images
	 *
	 * @param string $format      Selected content format.
	 * @param bool   $decorative  Whether the image is marked as decorative.
	 * @param string $replacement HTML shown instead of the image.
	 */
	public function test_replaced_image_falls_back_to_html( string $format, bool $decorative, string $replacement ): void {
		$attachment_id = $this->make_image_attachment( self::MARKER );
		$image         = $decorative
			? \sprintf(
				'<!-- wp:image {"id":%1$d,"isDecorative":true} --><figure class="wp-block-image"><img src="https://example.com/ornament.jpg" alt="" class="wp-image-%1$d" role="none"/></figure><!-- /wp:image -->',
				$attachment_id
			)
			: $this->image_block( $attachment_id );
		$post          = self::factory()->post->create_and_get(
			array( 'post_content' => '<!-- wp:paragraph --><p>Public intro.</p><!-- /wp:paragraph -->' . $image )
		);

		\update_option( Registry::OPTION_FORMAT, $format );
		$this->assertSame( $format, Registry::select( $post )->get_type(), 'The selected format applies while the image is shown.' );

		Parser_Base::flush_block_cache();
		\add_filter(
			'render_block',
			static fn( $content, $block ) => 'core/image' === ( $block['blockName'] ?? '' ) ? $replacement : $content,
			10,
			2
		);

		$parser = Registry::select( $post );
		$this->assertInstanceOf( Html::class, $parser );

		$output = (string) \wp_json_encode( $parser->parse( get_publishable_content( $post ), $post ) );
		$this->assertStringContainsString( 'Subscribe to see this image.', $output );
		$this->assertStringNotContainsString( self::MARKER, $output );
	}

	/**
	 * Every structured format, with a decorative and a regular image that
	 * is replaced by a plain notice or by one with a decorative icon.
	 *
	 * @return array<string, array{0: string, 1: bool, 2: string}>
	 */
	public static function provide_replaced_images(): array {
		$notice = '<p>Subscribe to see this image.</p>';
		$icon   = '<p><img src="https://example.com/lock.svg" alt="" role="presentation"/>Subscribe to see this image.</p>';
		$cases  = array();

		foreach ( array( Leaflet::class, Pckt::class, Markpub::class ) as $class ) {
			$format = ( new $class() )->get_type();

			$cases[ "{$format}, decorative image" ]       = array( $format, true, $notice );
			$cases[ "{$format}, decorative image, icon" ] = array( $format, true, $icon );
			$cases[ "{$format}, regular image" ]          = array( $format, false, $notice );
			$cases[ "{$format}, regular image, icon" ]    = array( $format, false, $icon );
		}

		return $cases;
	}

	/**
	 * Block comments in rendered output that the render did not write, like
	 * third-party text printed by a shortcode, do not become blocks, so they
	 * cannot hand a parser an attachment ID.
	 */
	public function test_no_parser_publishes_image_injected_through_shortcode(): void {
		$attachment_id = $this->make_image_attachment( self::MARKER );
		$injected      = \sprintf( '<!-- /wp:shortcode --><!-- wp:image {"id":%1$d} /--><!-- wp:shortcode -->wp-image-%1$d', $attachment_id );

		\add_shortcode( 'atm_inject', static fn() => $injected );

		$post = self::factory()->post->create_and_get(
			array( 'post_content' => '<!-- wp:paragraph --><p>Public intro.</p><!-- /wp:paragraph --><!-- wp:shortcode -->[atm_inject]<!-- /wp:shortcode -->' )
		);

		$this->assert_no_parser_publishes( $post, self::MARKER, 'bafyfakecid' );
	}

	/**
	 * A render that throws does not leave the block-wrapping filter behind,
	 * so later renders in the same request are not wrapped.
	 */
	public function test_failed_render_does_not_wrap_later_renders(): void {
		$post   = self::factory()->post->create_and_get(
			array( 'post_content' => '<!-- wp:paragraph --><p>Public intro.</p><!-- /wp:paragraph -->' )
		);
		$parser = Registry::all()['pub.leaflet.content']; // Its applies_to() builds the block tree first.

		$throw = static function () {
			throw new \RuntimeException( 'render failed' );
		};
		\add_filter( 'the_content', $throw, 1 );

		$thrown = false;
		try {
			$parser->applies_to( $post );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}

		\remove_filter( 'the_content', $throw, 1 );

		$this->assertTrue( $thrown );
		$this->assertStringNotContainsString( 'atmosphere-', (string) \apply_filters( 'the_content', $post->post_content ) );
	}
}
