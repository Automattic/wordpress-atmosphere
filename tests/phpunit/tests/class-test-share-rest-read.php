<?php
/**
 * Tests for who can read the plugin's data in a post's REST response.
 *
 * The share meta and the share-status fields are only for the editor
 * panel, so they are limited to the `edit` context, which core grants per
 * post to users who can edit it. These tests loop over every `atmosphere_`
 * meta key and field the plugin registers, so a new one fails here until
 * it is limited the same way.
 *
 * @package Atmosphere
 * @group atmosphere
 */

namespace Atmosphere\Tests;

use Atmosphere\Atmosphere;

/**
 * Share data REST read tests.
 */
class Test_Share_Rest_Read extends \WP_UnitTestCase {

	/**
	 * Author of the test post.
	 *
	 * @var int
	 */
	private int $author_id;

	/**
	 * Register the share meta and rebuild the REST server so the plugin's
	 * fields are registered.
	 */
	public function set_up(): void {
		parent::set_up();

		( new Atmosphere() )->register_share_meta();

		/*
		 * The post type keeps its REST controller, and the controller its
		 * schema, across tests. Drop it so the schema is built with the
		 * meta registered above.
		 */
		\get_post_type_object( 'post' )->rest_controller = null;

		global $wp_rest_server;
		$wp_rest_server = null;
		\rest_get_server();

		$this->author_id = self::factory()->user->create( array( 'role' => 'author' ) );
	}

	/**
	 * Reset the current user and the REST server.
	 */
	public function tear_down(): void {
		\wp_set_current_user( 0 );

		global $wp_rest_server;
		$wp_rest_server = null;

		parent::tear_down();
	}

	/**
	 * Every `atmosphere_` meta key registered for posts.
	 *
	 * @return string[]
	 */
	private function plugin_meta_keys(): array {
		return \array_values(
			\array_filter(
				\array_keys( \get_registered_meta_keys( 'post', 'post' ) ),
				static fn ( $key ) => \str_starts_with( $key, 'atmosphere_' )
			)
		);
	}

	/**
	 * Every `atmosphere_` REST field registered for posts.
	 *
	 * @return string[]
	 */
	private function plugin_fields(): array {
		global $wp_rest_additional_fields;

		return \array_values(
			\array_filter(
				\array_keys( $wp_rest_additional_fields['post'] ?? array() ),
				static fn ( $key ) => \str_starts_with( $key, 'atmosphere_' )
			)
		);
	}

	/**
	 * Create a published post by the test author.
	 *
	 * @param array $args Extra post arguments.
	 * @return int Post ID.
	 */
	private function create_post( array $args = array() ): int {
		$post_id = self::factory()->post->create(
			\array_merge(
				array(
					'post_author' => $this->author_id,
					'post_status' => 'publish',
				),
				$args
			)
		);

		\update_post_meta( $post_id, ATMOSPHERE_META_CUSTOM_TEXT, 'CUSTOM-TEXT-MARKER' );

		return $post_id;
	}

	/**
	 * Run a REST request and return the item for the given post.
	 *
	 * @param string $route   Route to request.
	 * @param int    $post_id Post to pick from a collection response.
	 * @param string $context Request context.
	 * @return array The post's response data, empty when it is not in the response.
	 */
	private function fetch( string $route, int $post_id, string $context = 'view' ): array {
		$request = new \WP_REST_Request( 'GET', $route );
		$request->set_param( 'context', $context );

		$data = \rest_do_request( $request )->get_data();

		if ( isset( $data['id'] ) ) {
			return $data;
		}

		foreach ( (array) $data as $item ) {
			if ( \is_array( $item ) && ( $item['id'] ?? 0 ) === $post_id ) {
				return $item;
			}
		}

		return array();
	}

	/**
	 * Assert the response carries none of the plugin's keys.
	 *
	 * @param array  $data    The post's response data.
	 * @param string $message Failure context.
	 */
	private function assert_no_plugin_data( array $data, string $message ): void {
		foreach ( $this->plugin_fields() as $field ) {
			$this->assertArrayNotHasKey( $field, $data, "{$message}: field {$field}" );
		}

		foreach ( $this->plugin_meta_keys() as $key ) {
			$this->assertArrayNotHasKey( $key, (array) ( $data['meta'] ?? array() ), "{$message}: meta {$key}" );
		}
	}

	/**
	 * The loops below are only meaningful when there is something to loop over.
	 */
	public function test_plugin_registers_meta_and_fields(): void {
		$this->assertGreaterThanOrEqual( 3, \count( $this->plugin_meta_keys() ) );
		$this->assertGreaterThanOrEqual( 3, \count( $this->plugin_fields() ) );
	}

	/**
	 * The author still gets every key in the edit context, so the editor panel works.
	 */
	public function test_author_reads_all_plugin_data(): void {
		$post_id = $this->create_post();
		\wp_set_current_user( $this->author_id );

		$data = $this->fetch( '/wp/v2/posts/' . $post_id, $post_id, 'edit' );

		foreach ( $this->plugin_fields() as $field ) {
			$this->assertArrayHasKey( $field, $data, "field {$field}" );
		}

		foreach ( $this->plugin_meta_keys() as $key ) {
			$this->assertArrayHasKey( $key, $data['meta'], "meta {$key}" );
		}

		$this->assertSame( 'CUSTOM-TEXT-MARKER', $data['meta'][ ATMOSPHERE_META_CUSTOM_TEXT ] );
	}

	/**
	 * A logged-out reader gets none of it, on the single and the collection route.
	 */
	public function test_anonymous_reader_gets_no_plugin_data(): void {
		$post_id = $this->create_post();

		$this->assert_no_plugin_data( $this->fetch( '/wp/v2/posts/' . $post_id, $post_id ), 'single' );
		$this->assert_no_plugin_data( $this->fetch( '/wp/v2/posts', $post_id ), 'collection' );
	}

	/**
	 * A password-protected post does not leak the custom Bluesky text.
	 */
	public function test_password_protected_post_hides_plugin_data(): void {
		$post_id = $this->create_post( array( 'post_password' => 'secret' ) );

		$data = $this->fetch( '/wp/v2/posts/' . $post_id, $post_id );

		$this->assertNotEmpty( $data );
		$this->assert_no_plugin_data( $data, 'password-protected' );
	}

	/**
	 * A Contributor listing posts in the edit context does not get another
	 * author's plugin data.
	 */
	public function test_contributor_edit_context_collection_hides_other_authors_data(): void {
		$post_id = $this->create_post();
		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );

		$this->assert_no_plugin_data( $this->fetch( '/wp/v2/posts', $post_id, 'edit' ), 'contributor' );
	}
}
