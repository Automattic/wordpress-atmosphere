<?php
/**
 * Tests for the `via` field on `app.bsky.feed.post` records.
 *
 * @package Atmosphere
 * @group atmosphere
 * @group transformer
 */

namespace Atmosphere\Tests\Transformer;

use WP_UnitTestCase;
use Atmosphere\Transformer\Comment;
use Atmosphere\Transformer\Post;

/**
 * Every Bluesky post record names the publishing app.
 */
class Test_Via extends WP_UnitTestCase {

	/**
	 * Remove any filters that tests in this class added.
	 */
	public function tear_down(): void {
		\remove_all_filters( 'atmosphere_long_form_composition' );
		\remove_all_filters( 'atmosphere_transform_bsky_post' );
		\remove_all_filters( 'atmosphere_transform_comment' );

		parent::tear_down();
	}

	/**
	 * Create a post long enough for every long-form strategy.
	 *
	 * @param string $status Post status.
	 * @return \WP_Post
	 */
	private function create_post( string $status = 'publish' ): \WP_Post {
		return self::factory()->post->create_and_get(
			array(
				'post_title'   => 'Hello',
				'post_content' => \str_repeat( 'This is one more sentence of the body. ', 40 ),
				'post_status'  => $status,
			)
		);
	}

	/**
	 * Create a comment on a post.
	 *
	 * @param \WP_Post $post Parent post.
	 * @return \WP_Comment
	 */
	private function create_comment( \WP_Post $post ): \WP_Comment {
		return self::factory()->comment->create_and_get(
			array(
				'comment_post_ID' => $post->ID,
				'comment_content' => 'Reply text.',
			)
		);
	}

	/**
	 * Every path that builds a post record sets `via`.
	 */
	public function test_every_record_has_via() {
		$post  = $this->create_post();
		$draft = $this->create_post( 'draft' );

		$records = array(
			'post'             => array( ( new Post( $post ) )->transform() ),
			'redacted post'    => array( ( new Post( $draft ) )->transform() ),
			'comment'          => array( ( new Comment( $this->create_comment( $post ) ) )->transform() ),
			'redacted comment' => array( ( new Comment( $this->create_comment( $draft ) ) )->transform() ),
		);

		foreach ( array( 'link-card', 'truncate-link', 'teaser-thread' ) as $strategy ) {
			\remove_all_filters( 'atmosphere_long_form_composition' );
			\add_filter( 'atmosphere_long_form_composition', static fn() => $strategy );
			$records[ $strategy ] = ( new Post( $post ) )->build_long_form_records();
		}

		$this->assertGreaterThan( 1, \count( $records['teaser-thread'] ) );

		foreach ( $records as $path => $path_records ) {
			$this->assertNotEmpty( $path_records, $path );
			foreach ( $path_records as $record ) {
				$this->assertSame( 'app.bsky.feed.post', $record['$type'], $path );
				$this->assertSame( 'ATmosphere for WordPress', $record['via'] ?? null, $path );
			}
		}
	}

	/**
	 * A new record literal in any transformer has to set `via` too.
	 */
	public function test_every_record_literal_sets_via() {
		$literals = 0;

		foreach ( \glob( \dirname( __DIR__, 4 ) . '/includes/transformer/*.php' ) as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source file.
			$source = \file_get_contents( $file );
			$count  = \preg_match_all( "/'\\\$type'\s*=>\s*'app\.bsky\.feed\.post'/", $source );

			$this->assertSame( $count, \substr_count( $source, '=> self::BLUESKY_VIA,' ), \basename( $file ) );
			$literals += $count;
		}

		$this->assertGreaterThan( 0, $literals );
	}

	/**
	 * Sites can change or remove `via` through the record filters.
	 */
	public function test_via_is_filterable() {
		$post = $this->create_post();

		\add_filter(
			'atmosphere_transform_bsky_post',
			static function ( $record ) {
				$record['via'] = 'My Site';
				return $record;
			}
		);
		\add_filter(
			'atmosphere_transform_comment',
			static function ( $record ) {
				unset( $record['via'] );
				return $record;
			}
		);

		$this->assertSame( 'My Site', ( new Post( $post ) )->transform()['via'] );
		$this->assertArrayNotHasKey( 'via', ( new Comment( $this->create_comment( $post ) ) )->transform() );
	}
}
