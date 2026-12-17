<?php
/**
 * Tests that images marked as decorative are handled by every image path.
 *
 * @package Atmosphere
 * @group atmosphere
 * @group content-parser
 * @group transformer
 */

namespace Atmosphere\Tests\Content_Parser;

require_once __DIR__ . '/trait-block-fixtures.php';

use Atmosphere\Content_Parser\Content_Parser;
use Atmosphere\Content_Parser\Html;
use Atmosphere\Content_Parser\Leaflet;
use Atmosphere\Content_Parser\Markpub;
use Atmosphere\Content_Parser\Parser_Base;
use Atmosphere\Content_Parser\Pckt;
use Atmosphere\Transformer\Post;

/**
 * Decorative image tests across the content parsers and the Bluesky embed.
 */
class Test_Decorative_Images extends \WP_UnitTestCase {

	use Block_Fixtures;

	/**
	 * What each content parser does with a decorative image.
	 *
	 * `drop` leaves the image out of the record. `keep` publishes the
	 * rendered HTML as it is, where `role="none"` and the empty `alt`
	 * still mark the image as decorative.
	 *
	 * The second value is how the regular image next to it shows up in
	 * the record: by its blob, or by its `src`.
	 *
	 * A new parser has to be added here, with a decision.
	 *
	 * @var array<class-string<Content_Parser>, array{0:string, 1:string}>
	 */
	const DECISIONS = array(
		Html::class    => array( 'keep', 'photo.jpg' ),
		Leaflet::class => array( 'drop', 'bafyfakecid' ),
		Markpub::class => array( 'drop', 'photo.jpg' ),
		Pckt::class    => array( 'drop', 'bafyfakecid' ),
	);

	/**
	 * Set up fixtures.
	 */
	public function set_up(): void {
		parent::set_up();
		Parser_Base::flush_block_cache();
	}

	/**
	 * Content parser classes shipped in `includes/content-parser/`.
	 *
	 * @return array<int, class-string<Content_Parser>>
	 */
	private static function shipped_parsers(): array {
		$parsers = array();

		foreach ( \glob( \dirname( __DIR__, 4 ) . '/includes/content-parser/class-*.php' ) as $file ) {
			$name  = \substr( \basename( $file, '.php' ), \strlen( 'class-' ) );
			$class = 'Atmosphere\\Content_Parser\\' . \str_replace( ' ', '_', \ucwords( \str_replace( '-', ' ', $name ) ) );

			if ( ! \is_subclass_of( $class, Content_Parser::class ) || ( new \ReflectionClass( $class ) )->isAbstract() ) {
				continue;
			}

			$parsers[] = $class;
		}

		\sort( $parsers );

		return $parsers;
	}

	/**
	 * An image attachment that is only used decoratively in the tests.
	 *
	 * Its file name, blob and Media Library alt text differ from the
	 * regular fixture image, so each can be found in a record.
	 *
	 * @return int Attachment ID.
	 */
	private function make_decorative_attachment(): int {
		$attachment_id = $this->make_image_attachment( 'Media Library alt' );

		\update_attached_file( $attachment_id, 'ornament.jpg' );
		\update_post_meta(
			$attachment_id,
			'_atmosphere_blob_ref',
			array(
				'$type'    => 'blob',
				'ref'      => array( '$link' => 'bafyornament' ),
				'cid'      => 'bafyornament',
				'mimeType' => 'image/jpeg',
				'size'     => 4096,
			)
		);

		return $attachment_id;
	}

	/**
	 * An image block as the editor saves it with "Mark as decorative".
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string
	 */
	private function decorative_image_block( int $attachment_id ): string {
		return \sprintf(
			'<!-- wp:image {"id":%1$d,"isDecorative":true} --><figure class="wp-block-image"><img src="https://example.com/ornament.jpg" alt="" class="wp-image-%1$d" role="none"/></figure><!-- /wp:image -->',
			$attachment_id
		);
	}

	/**
	 * Every shipped content parser has a decision.
	 */
	public function test_every_content_parser_has_a_decision() {
		$decided = \array_keys( self::DECISIONS );
		\sort( $decided );

		$this->assertSame(
			$decided,
			self::shipped_parsers(),
			'Decide what a new content parser does with a decorative image, and add it to DECISIONS.'
		);
	}

	/**
	 * Every content parser follows its decision, for a decorative image at
	 * the top level and for one nested in a group, and still publishes the
	 * regular image next to them.
	 */
	public function test_content_parsers_follow_their_decision() {
		foreach ( self::DECISIONS as $class => list( $decision, $regular_image ) ) {
			Parser_Base::flush_block_cache();

			$decorative_id = $this->make_decorative_attachment();
			$regular_id    = $this->make_image_attachment( 'A photo' );
			$post          = self::factory()->post->create_and_get(
				array(
					'post_content' => '<!-- wp:paragraph --><p>Visible text.</p><!-- /wp:paragraph -->'
						. "\n" . $this->decorative_image_block( $decorative_id )
						. "\n" . '<!-- wp:group --><div class="wp-block-group">' . $this->decorative_image_block( $decorative_id ) . '</div><!-- /wp:group -->'
						. "\n" . $this->image_block( $regular_id ),
				)
			);

			$parser = new $class();

			$this->assertTrue( $parser->applies_to( $post ), $class );

			$record = \wp_json_encode( $parser->parse( $post->post_content, $post ), JSON_UNESCAPED_SLASHES );

			$this->assertStringContainsString( 'Visible text.', $record, $class );
			$this->assertStringContainsString( $regular_image, $record, $class . ' must keep the regular image.' );
			$this->assertStringNotContainsString( 'Media Library alt', $record, $class );

			if ( 'keep' === $decision ) {
				$this->assertStringContainsString( 'ornament.jpg', $record, $class );
				$this->assertStringContainsString( 'role=\"none\"', $record, $class . ' must keep the decorative marker.' );
				continue;
			}

			$this->assertStringNotContainsString( 'ornament.jpg', $record, $class . ' must drop the decorative image.' );
			$this->assertStringNotContainsString( 'bafyornament', $record, $class . ' must drop the decorative image.' );
		}
	}

	/**
	 * The parser base's attachment collector skips a decorative image.
	 */
	public function test_parser_base_collector_skips_decorative_image() {
		$decorative_id = $this->make_decorative_attachment();
		$regular_id    = $this->make_image_attachment( 'A photo' );
		$post          = self::factory()->post->create_and_get(
			array(
				'post_content' => $this->decorative_image_block( $decorative_id ) . "\n" . $this->image_block( $regular_id ),
			)
		);

		$collect = new \ReflectionMethod( Parser_Base::class, 'collect_image_attachments' );
		$collect->setAccessible( true );

		$this->assertSame( array( $regular_id ), $collect->invoke( new Leaflet(), $post ) );
	}

	/**
	 * The Bluesky images embed leaves a decorative image out and keeps
	 * the regular one.
	 */
	public function test_bluesky_images_embed_drops_decorative_image() {
		$decorative_id = $this->make_decorative_attachment();
		$regular_id    = $this->make_image_attachment( 'A photo' );
		$post_id       = self::factory()->post->create(
			array(
				'post_title'   => 'Aside with an ornament',
				'post_content' => '<!-- wp:paragraph --><p>Visible text.</p><!-- /wp:paragraph -->'
					. "\n" . $this->decorative_image_block( $decorative_id )
					. "\n" . $this->image_block( $regular_id ),
			)
		);
		\set_post_format( $post_id, 'aside' );

		$record = ( new Post( \get_post( $post_id ) ) )->transform();

		$this->assertSame( 'app.bsky.embed.images', $record['embed']['$type'] );
		$this->assertCount( 1, $record['embed']['images'] );
		$this->assertSame( 'bafyfakecid', $record['embed']['images'][0]['image']['ref']['$link'] );
		$this->assertSame( 'A photo', $record['embed']['images'][0]['alt'] );
	}

	/**
	 * An attachment used once decoratively and once as a regular image is
	 * attached once, with the alt text of the regular copy.
	 */
	public function test_bluesky_images_embed_keeps_regular_copy_of_decorative_image() {
		$attachment_id = $this->make_decorative_attachment();
		$post_id       = self::factory()->post->create(
			array(
				'post_title'   => 'Aside with the same image twice',
				'post_content' => $this->decorative_image_block( $attachment_id )
					. "\n" . \sprintf(
						'<!-- wp:image {"id":%1$d} --><figure class="wp-block-image"><img src="https://example.com/ornament.jpg" alt="Described copy" class="wp-image-%1$d"/></figure><!-- /wp:image -->',
						$attachment_id
					),
			)
		);
		\set_post_format( $post_id, 'aside' );

		$record = ( new Post( \get_post( $post_id ) ) )->transform();

		$this->assertCount( 1, $record['embed']['images'] );
		$this->assertSame( 'Described copy', $record['embed']['images'][0]['alt'] );
	}
}
