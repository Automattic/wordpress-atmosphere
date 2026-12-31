<?php
/**
 * Tests for the Publisher class.
 *
 * Verifies publish, update, and delete flows including the
 * URI-based existence check and standard.site document strong refs.
 *
 * @package Atmosphere
 * @group atmosphere
 * @group publisher
 */

namespace Atmosphere\Tests;

use WP_UnitTestCase;
use Atmosphere\CID;
use Atmosphere\Publisher;
use Atmosphere\Reaction_Sync;
use Atmosphere\OAuth\DPoP;
use Atmosphere\OAuth\Encryption;
use Atmosphere\Transformer\Comment;
use Atmosphere\Transformer\Document;
use Atmosphere\Transformer\Post;
use Atmosphere\Transformer\Publication;
use Atmosphere\Transformer\Threadgate;
use Atmosphere\Transformer\TID;

/**
 * Publisher tests.
 */
class Test_Publisher extends WP_UnitTestCase {

	/**
	 * Set up each test.
	 */
	public function set_up(): void {
		parent::set_up();

		// Simulate a connected state with a DID.
		\update_option(
			'atmosphere_connection',
			array(
				'access_token' => Encryption::encrypt( 'test-token' ),
				'did'          => 'did:plc:test123',
				'pds_endpoint' => 'https://pds.example.com',
				'dpop_jwk'     => Encryption::encrypt( (string) \wp_json_encode( DPoP::generate_key() ) ),
				'expires_at'   => \time() + HOUR_IN_SECONDS,
			)
		);
		\update_option( 'atmosphere_did', 'did:plc:test123' );
	}

	/**
	 * Tear down each test.
	 */
	public function tear_down(): void {
		\delete_option( 'atmosphere_connection' );
		\delete_option( 'atmosphere_did' );
		\delete_option( 'atmosphere_publication_tid' );
		\delete_option( 'atmosphere_publication_cid' );
		\delete_option( 'atmosphere_publish_comments' );

		\remove_all_filters( 'atmosphere_pre_apply_writes' );
		\remove_all_filters( 'atmosphere_pre_get_record' );
		\remove_all_filters( 'atmosphere_long_form_composition' );
		\remove_all_filters( 'atmosphere_teaser_thread_posts' );
		\remove_all_filters( 'atmosphere_transform_bsky_post' );
		\remove_all_filters( 'atmosphere_transform_document' );
		\remove_all_filters( 'atmosphere_is_short_form_post' );
		\remove_all_filters( 'atmosphere_pre_upload_blob' );
		\remove_all_filters( 'atmosphere_should_publish_bluesky_post' );
		\remove_all_filters( 'atmosphere_update_skipped_unsynced_post' );

		foreach ( $this->temp_files as $path ) {
			if ( \file_exists( $path ) ) {
				\unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		$this->temp_files = array();

		parent::tear_down();
	}

	/**
	 * Temp files created by {@see self::create_post_with_featured_image()},
	 * removed in {@see self::tear_down()}.
	 *
	 * @var string[]
	 */
	private array $temp_files = array();

	/**
	 * Create a published post with a real featured-image file on disk.
	 *
	 * The blob-upload path needs a readable file, so this writes one and
	 * registers it for teardown cleanup.
	 *
	 * @param string $suffix Unique filename suffix.
	 * @return array{0: \WP_Post, 1: int} The post and its featured attachment ID.
	 */
	private function create_post_with_featured_image( string $suffix ): array {
		$post = self::factory()->post->create_and_get(
			array(
				'post_status'  => 'publish',
				'post_content' => 'Short body.',
			)
		);

		$upload_dir         = \wp_upload_dir();
		$path               = $upload_dir['basedir'] . "/atmosphere-{$suffix}.jpg";
		$this->temp_files[] = $path;
		\file_put_contents( $path, 'FEATURED-IMAGE-BYTES' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$attachment_id = self::factory()->attachment->create_object(
			$path,
			$post->ID,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'Featured image',
			)
		);
		\set_post_thumbnail( $post->ID, $attachment_id );

		return array( $post, $attachment_id );
	}

	/**
	 * Synthesize a plausible applyWrites response for a batch of writes.
	 *
	 * One result per write, with a stable URI + CID derived from the
	 * write's collection + rkey.  Delete writes produce empty result
	 * entries so Publisher's `store_document_meta()` treats them as no-ops.
	 *
	 * @param array $writes Write batch.
	 * @return array applyWrites response shape.
	 */
	private function mock_response( array $writes ): array {
		$results = array();
		foreach ( $writes as $write ) {
			$type = $write['$type'] ?? '';
			if ( 'com.atproto.repo.applyWrites#delete' === $type ) {
				$results[] = array();
				continue;
			}

			$collection = $write['collection'] ?? 'app.bsky.feed.post';
			$rkey       = $write['rkey'] ?? '';
			$cid_seed   = \md5( \wp_json_encode( $write['value'] ?? array() ) );

			$results[] = array(
				'uri' => "at://did:plc:test123/{$collection}/{$rkey}",
				'cid' => 'bafyreib' . \substr( $cid_seed, 0, 20 ),
			);
		}

		return array( 'results' => $results );
	}

	/**
	 * Register the `atmosphere_pre_apply_writes` capture filter.
	 *
	 * Every call is appended to `$this->captured_calls` with the write
	 * batch, the synthesized response, and a snapshot of
	 * `META_THREAD_RECORDS` at call time (useful for asserting partial
	 * meta between thread writes). Tests can flip individual calls to
	 * a `WP_Error` by pushing entries to `$this->fail_call_indexes`
	 * before invoking Publisher — any call whose 1-based index is in
	 * that array returns the associated error instead of a success
	 * response.
	 *
	 * @param int $post_id Post being published; used to snapshot meta.
	 */
	private function register_capture( int $post_id ): void {
		$this->captured_calls    = array();
		$this->fail_call_indexes = $this->fail_call_indexes ?? array();

		\add_filter(
			'atmosphere_pre_apply_writes',
			function ( $short_circuit, array $writes ) use ( $post_id ) {
				$call_number = \count( $this->captured_calls ) + 1;

				$meta_snapshot = \get_post_meta( $post_id, Post::META_THREAD_RECORDS, true );

				if ( isset( $this->fail_call_indexes[ $call_number ] ) ) {
					$response               = $this->fail_call_indexes[ $call_number ];
					$this->captured_calls[] = array(
						'writes'        => $writes,
						'meta_snapshot' => $meta_snapshot,
						'response'      => $response,
					);
					return $response;
				}

				$response               = $this->mock_response( $writes );
				$this->captured_calls[] = array(
					'writes'        => $writes,
					'meta_snapshot' => $meta_snapshot,
					'response'      => $response,
				);
				return $response;
			},
			10,
			2
		);
	}

	/**
	 * Captured applyWrites calls (set by register_capture()).
	 *
	 * @var array
	 */
	private array $captured_calls = array();

	/**
	 * 1-indexed map of call number → WP_Error to return for that call.
	 *
	 * @var array<int,\WP_Error>
	 */
	private array $fail_call_indexes = array();

	/**
	 * Test that update() falls back to publish() when no URIs exist.
	 *
	 * TIDs may exist (generated locally by get_rkey) but URIs are
	 * only set after a successful API call. Missing URIs means the
	 * records were never created on the PDS.
	 */
	public function test_update_falls_back_to_publish_without_uris() {
		$post = self::factory()->post->create_and_get(
			array( 'post_status' => 'publish' )
		);

		// Set TIDs but no URIs — simulates a failed initial publish.
		\update_post_meta( $post->ID, Post::META_TID, 'bsky-tid-123' );
		\update_post_meta( $post->ID, Document::META_TID, 'doc-tid-456' );

		/*
		 * The publish fallback will try to call API::apply_writes()
		 * which makes an HTTP request. The bootstrap blocks all HTTP,
		 * so we'll get a WP_Error back — but the important thing is
		 * that it attempted a publish (create), not an update.
		 */
		$result = Publisher::update_post( $post );

		$this->assertWPError( $result );
	}

	/**
	 * Test that update() falls back to publish() when only bsky URI exists.
	 */
	public function test_update_falls_back_without_doc_uri() {
		$post = self::factory()->post->create_and_get(
			array( 'post_status' => 'publish' )
		);

		\update_post_meta( $post->ID, Post::META_TID, 'bsky-tid-123' );
		\update_post_meta( $post->ID, Document::META_TID, 'doc-tid-456' );
		\update_post_meta( $post->ID, Post::META_URI, 'at://did:plc:test/app.bsky.feed.post/bsky-tid-123' );
		// No document URI.

		$result = Publisher::update_post( $post );

		$this->assertWPError( $result );
	}

	/**
	 * Test that update() returns an error when URIs exist but TIDs are missing.
	 */
	public function test_update_errors_with_uris_but_no_tids() {
		$post = self::factory()->post->create_and_get(
			array( 'post_status' => 'publish' )
		);

		// URIs without TIDs — should not happen, but guard against it.
		\update_post_meta( $post->ID, Post::META_URI, 'at://did:plc:test/app.bsky.feed.post/bsky-tid-123' );
		\update_post_meta( $post->ID, Document::META_URI, 'at://did:plc:test/site.standard.document/doc-tid-456' );

		$result = Publisher::update_post( $post );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_missing_tid', $result->get_error_code() );
	}

	/**
	 * A pristine post (never attempted, never published) skips the
	 * fallback fresh-publish path. Auto-publishing edits of legacy
	 * content is the documented bug the skip addresses: routine edits
	 * of pre-connection posts must not silently mint Bluesky records.
	 * The user-facing path for syncing legacy posts is Backfill.
	 *
	 * Asserts the skip return shape (empty array), the
	 * `atmosphere_update_skipped_unsynced_post` action fires with the
	 * post, and no `Post::META_TID` is written (which would prove
	 * `publish_post()` reached `get_rkey()`).
	 */
	public function test_update_skips_post_with_no_publication_history() {
		$post = self::factory()->post->create_and_get(
			array( 'post_status' => 'publish' )
		);

		$skipped = array();
		\add_action(
			'atmosphere_update_skipped_unsynced_post',
			static function ( \WP_Post $skipped_post ) use ( &$skipped ): void {
				$skipped[] = $skipped_post->ID;
			}
		);

		// Capture any applyWrites attempt so a regression that retries
		// publish_post() trips an assertion rather than going to the
		// network. The short-circuit returns an empty applyWrites response
		// to keep the publish path from erroring out before we check.
		$this->fail_call_indexes = array();
		$this->register_capture( $post->ID );

		$result = Publisher::update_post( $post );

		$this->assertSame( array(), $result );
		$this->assertSame( array( $post->ID ), $skipped );
		$this->assertSame( array(), $this->captured_calls, 'No applyWrites should be attempted for a pristine post.' );
		$this->assertSame( '', \get_post_meta( $post->ID, Post::META_TID, true ), 'No bsky TID should be reserved.' );
		$this->assertSame( '', \get_post_meta( $post->ID, Document::META_TID, true ), 'No document TID should be reserved.' );
	}

	/**
	 * Test that update() sends applyWrites#update when URIs and TIDs exist.
	 *
	 * Uses the `atmosphere_pre_apply_writes` short-circuit so the test
	 * runs to completion regardless of the DPoP/auth state in the test
	 * environment, and assertions are unconditional.
	 */
	public function test_update_sends_update_writes() {
		$post = self::factory()->post->create_and_get(
			array( 'post_status' => 'publish' )
		);

		\update_post_meta( $post->ID, Post::META_TID, 'bsky-tid-123' );
		\update_post_meta( $post->ID, Document::META_TID, 'doc-tid-456' );
		\update_post_meta( $post->ID, Post::META_URI, 'at://did:plc:test/app.bsky.feed.post/bsky-tid-123' );
		\update_post_meta( $post->ID, Document::META_URI, 'at://did:plc:test/site.standard.document/doc-tid-456' );

		$this->fail_call_indexes = array();
		$this->register_capture( $post->ID );

		$result = Publisher::update_post( $post );

		$this->assertIsArray( $result );
		$this->assertCount( 1, $this->captured_calls );

		$writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 2, $writes );
		$this->assertSame( 'com.atproto.repo.applyWrites#update', $writes[0]['$type'] );
		$this->assertSame( 'com.atproto.repo.applyWrites#update', $writes[1]['$type'] );
		$this->assertSame( 'bsky-tid-123', $writes[0]['rkey'] );
		$this->assertSame( 'doc-tid-456', $writes[1]['rkey'] );
	}

	/**
	 * A cached blob CID that the PDS no longer holds must self-heal.
	 *
	 * Featured-image blob refs are cached in `_atmosphere_blob_ref`
	 * postmeta and reused on subsequent publishes without re-uploading.
	 * When the active PDS does not have that blob — because it was
	 * uploaded to a different account/PDS, or the reference PDS garbage
	 * collected an orphaned blob — `applyWrites` fails with
	 * "Could not find blob". Publisher must drop the stale ref, re-upload,
	 * and retry the publish once so the post lands without operator
	 * intervention.
	 */
	public function test_publish_post_self_heals_stale_blob_ref() {
		list( $post, $attachment_id ) = $this->create_post_with_featured_image( 'self-heal-test' );

		// Pre-seed a stale blob ref, as a prior publish to another PDS would.
		$stale_ref = array(
			'$type'    => 'blob',
			'ref'      => array( '$link' => 'bafkreistalecid' ),
			'mimeType' => 'image/jpeg',
			'size'     => 123,
		);
		\update_post_meta( $attachment_id, '_atmosphere_blob_ref', $stale_ref );

		// The re-upload after the cache is cleared returns a fresh blob.
		$fresh_ref = array(
			'$type'    => 'blob',
			'ref'      => array( '$link' => 'bafkreifreshcid' ),
			'mimeType' => 'image/jpeg',
			'size'     => 456,
		);
		\add_filter(
			'atmosphere_pre_upload_blob',
			static function () use ( $fresh_ref ) {
				return array( 'blob' => $fresh_ref );
			}
		);

		// First applyWrites is rejected for the missing blob; the retry succeeds.
		$this->fail_call_indexes = array(
			1 => new \WP_Error(
				'atmosphere_pds',
				'Could not find blob: bafkreistalecid',
				array( 'status' => 400 )
			),
		);
		$this->register_capture( $post->ID );

		$result = Publisher::publish_post( $post );

		$this->assertIsArray( $result, 'Publish should ultimately succeed after self-heal.' );
		$this->assertCount( 2, $this->captured_calls, 'Publisher should retry applyWrites once after the blob error.' );
		$this->assertSame(
			$fresh_ref,
			\get_post_meta( $attachment_id, '_atmosphere_blob_ref', true ),
			'The stale blob ref should be replaced by the freshly uploaded one.'
		);
	}

	/**
	 * The blob-error self-heal retries at most once.
	 *
	 * If the re-uploaded blob is also rejected (a misconfigured PDS, a
	 * persistent upload problem), Publisher must surface the error rather
	 * than retry forever.
	 */
	public function test_publish_post_blob_self_heal_retries_only_once() {
		list( $post ) = $this->create_post_with_featured_image( 'self-heal-loop-test' );

		\add_filter(
			'atmosphere_pre_upload_blob',
			static function () {
				return array(
					'blob' => array(
						'$type' => 'blob',
						'ref'   => array( '$link' => 'bafkreiwhatever' ),
					),
				);
			}
		);

		// Both attempts are rejected for the same missing blob.
		$this->fail_call_indexes = array(
			1 => new \WP_Error( 'atmosphere_pds', 'Could not find blob: bafkreiwhatever', array( 'status' => 400 ) ),
			2 => new \WP_Error( 'atmosphere_pds', 'Could not find blob: bafkreiwhatever', array( 'status' => 400 ) ),
		);
		$this->register_capture( $post->ID );

		$result = Publisher::publish_post( $post );

		$this->assertWPError( $result, 'A persistently missing blob should surface the error.' );
		$this->assertCount( 2, $this->captured_calls, 'Self-heal must retry exactly once, not loop.' );
	}

	/**
	 * An unrelated `atmosphere_pds` 400 must not trigger the self-heal
	 * retry — only a blob-missing rejection does.
	 *
	 * Without this guard a second `applyWrites` would fire for any 400,
	 * risking an accidental double-publish on an error that a re-upload
	 * cannot fix.
	 */
	public function test_unrelated_pds_400_does_not_retry() {
		list( $post ) = $this->create_post_with_featured_image( 'no-retry-test' );

		\add_filter(
			'atmosphere_pre_upload_blob',
			static function () {
				return array(
					'blob' => array(
						'$type' => 'blob',
						'ref'   => array( '$link' => 'bafok' ),
					),
				);
			}
		);

		$this->fail_call_indexes = array(
			1 => new \WP_Error( 'atmosphere_pds', 'Invalid record: missing required field.', array( 'status' => 400 ) ),
		);
		$this->register_capture( $post->ID );

		$result = Publisher::publish_post( $post );

		$this->assertWPError( $result, 'A non-blob 400 should surface, not self-heal.' );
		$this->assertCount( 1, $this->captured_calls, 'A non-blob 400 must not trigger a second applyWrites.' );
	}

	/**
	 * The "blob not found" wording triggers the self-heal too, not only the
	 * reference PDS's "could not find blob".
	 */
	public function test_self_heals_on_blob_not_found_wording() {
		list( $post, $attachment_id ) = $this->create_post_with_featured_image( 'not-found-wording-test' );

		$fresh_ref = array(
			'$type'    => 'blob',
			'ref'      => array( '$link' => 'bafkreifreshwording' ),
			'mimeType' => 'image/jpeg',
			'size'     => 456,
		);
		\add_filter(
			'atmosphere_pre_upload_blob',
			static function () use ( $fresh_ref ) {
				return array( 'blob' => $fresh_ref );
			}
		);

		$this->fail_call_indexes = array(
			1 => new \WP_Error( 'atmosphere_pds', 'Blob not found: bafkreistalewording', array( 'status' => 400 ) ),
		);
		$this->register_capture( $post->ID );

		$result = Publisher::publish_post( $post );

		$this->assertIsArray( $result, 'The "blob not found" wording should also self-heal.' );
		$this->assertCount( 2, $this->captured_calls, 'Publisher should retry once on the "blob not found" wording.' );
		$this->assertSame(
			$fresh_ref,
			\get_post_meta( $attachment_id, '_atmosphere_blob_ref', true ),
			'The stale ref should be replaced after the "blob not found" self-heal.'
		);
	}

	/**
	 * The self-heal also covers in-body images, not just the featured image.
	 *
	 * Inline `core/image` blobs are cached under the same
	 * `_atmosphere_blob_ref` key as the featured image, so a post whose
	 * stale blob belongs to an in-body image (and which has no featured
	 * image at all) must still self-heal.
	 */
	public function test_publish_post_self_heals_stale_inline_image_blob() {
		$upload_dir         = \wp_upload_dir();
		$path               = $upload_dir['basedir'] . '/atmosphere-self-heal-inline-test.jpg';
		$this->temp_files[] = $path;
		\file_put_contents( $path, 'INLINE-IMAGE-BYTES' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$attachment_id = self::factory()->attachment->create_object(
			$path,
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'Inline image',
			)
		);

		$post = self::factory()->post->create_and_get(
			array(
				'post_status'  => 'publish',
				'post_content' => \sprintf(
					'<!-- wp:image {"id":%1$d} --><figure class="wp-block-image"><img src="%2$s" alt="" class="wp-image-%1$d"/></figure><!-- /wp:image -->',
					$attachment_id,
					\wp_get_attachment_url( $attachment_id )
				),
			)
		);

		// Force the short-form path so the in-body image is uploaded as a
		// native `app.bsky.embed.images` blob (long-form uses a link card).
		\add_filter( 'atmosphere_is_short_form_post', '__return_true' );

		// No featured image — the stale ref is on the in-body image only.
		$stale_ref = array(
			'$type'    => 'blob',
			'ref'      => array( '$link' => 'bafkreistaleinline' ),
			'mimeType' => 'image/jpeg',
			'size'     => 123,
		);
		\update_post_meta( $attachment_id, '_atmosphere_blob_ref', $stale_ref );

		$fresh_ref = array(
			'$type'    => 'blob',
			'ref'      => array( '$link' => 'bafkreifreshinline' ),
			'mimeType' => 'image/jpeg',
			'size'     => 456,
		);
		\add_filter(
			'atmosphere_pre_upload_blob',
			static function () use ( $fresh_ref ) {
				return array( 'blob' => $fresh_ref );
			}
		);

		$this->fail_call_indexes = array(
			1 => new \WP_Error( 'atmosphere_pds', 'Could not find blob: bafkreistaleinline', array( 'status' => 400 ) ),
		);
		$this->register_capture( $post->ID );

		$result = Publisher::publish_post( $post );

		$this->assertIsArray( $result, 'Publish should self-heal an in-body image blob too.' );
		$this->assertCount( 2, $this->captured_calls, 'Publisher should retry once after the inline-image blob error.' );
		$this->assertSame(
			$fresh_ref,
			\get_post_meta( $attachment_id, '_atmosphere_blob_ref', true ),
			'The stale in-body image ref should be replaced by the freshly uploaded one.'
		);
	}

	/**
	 * A reply-restricted post writes a threadgate in the same batch,
	 * sharing the post's rkey.
	 */
	public function test_publish_post_includes_threadgate_when_restricted() {
		$post = self::factory()->post->create_and_get(
			array( 'post_status' => 'publish' )
		);
		\update_post_meta(
			$post->ID,
			Threadgate::META_RESTRICTION,
			array( Threadgate::AUDIENCE_FOLLOWING )
		);
		$this->stub_threadgate_read( $this->threadgate_absent() );

		\add_filter( 'atmosphere_is_short_form_post', '__return_true' );
		$this->register_capture( $post->ID );

		$result = Publisher::publish_post( $post );

		$this->assertIsArray( $result );
		$this->assertCount( 1, $this->captured_calls );

		$writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 3, $writes, 'The batch should carry the post, document, and threadgate.' );
		$this->assertSame( 'app.bsky.feed.threadgate', $writes[2]['collection'] );
		$this->assertSame( $writes[0]['rkey'], $writes[2]['rkey'], 'The threadgate must share the post rkey.' );
		$this->assertSame(
			array( array( '$type' => 'app.bsky.feed.threadgate#followingRule' ) ),
			$writes[2]['value']['allow']
		);
	}

	/**
	 * A connection known to lack the threadgate scope publishes the post
	 * without the gate, rather than failing the whole batch.
	 *
	 * `set_up()` seeds a connection with no stored scope, so the sibling
	 * test above already proves an unknown grant is allowed through. This
	 * one stores a grant that is known and missing the scope: the post and
	 * document still go out, the gate stays home, and the written marker
	 * is left untouched so the first update after a reconnect creates it.
	 */
	public function test_publish_post_skips_threadgate_when_scope_is_missing() {
		$connection          = \get_option( 'atmosphere_connection' );
		$connection['scope'] = 'atproto repo:app.bsky.feed.post repo:site.standard.document';
		\update_option( 'atmosphere_connection', $connection );

		$post = self::factory()->post->create_and_get(
			array( 'post_status' => 'publish' )
		);
		\update_post_meta(
			$post->ID,
			Threadgate::META_RESTRICTION,
			array( Threadgate::AUDIENCE_FOLLOWING )
		);

		\add_filter( 'atmosphere_is_short_form_post', '__return_true' );
		$this->register_capture( $post->ID );

		$result = Publisher::publish_post( $post );

		$this->assertIsArray( $result );
		$writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 2, $writes, 'The post and document publish; the gate is skipped.' );
		foreach ( $writes as $write ) {
			$this->assertNotSame( 'app.bsky.feed.threadgate', $write['collection'] );
		}
		$this->assertFalse( Threadgate::is_written( $post->ID ), 'Nothing was written, so the marker stays unset.' );
	}

	/**
	 * An unrestricted post writes no threadgate record.
	 */
	public function test_publish_post_omits_threadgate_when_everybody() {
		$post = self::factory()->post->create_and_get(
			array( 'post_status' => 'publish' )
		);

		\add_filter( 'atmosphere_is_short_form_post', '__return_true' );
		$this->register_capture( $post->ID );

		$result = Publisher::publish_post( $post );

		$this->assertIsArray( $result );
		$writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 2, $writes, 'No threadgate should be written for an unrestricted post.' );
	}

	/**
	 * Initial publish creates the gate without reading — so a transient read
	 * failure can never silently drop a brand-new restriction.
	 */
	public function test_publish_creates_threadgate_without_a_read() {
		$post = self::factory()->post->create_and_get( array( 'post_status' => 'publish' ) );
		\update_post_meta(
			$post->ID,
			Threadgate::META_RESTRICTION,
			array( Threadgate::AUDIENCE_FOLLOWING )
		);
		// A failing read must not matter on initial publish.
		$this->stub_threadgate_read( $this->threadgate_read_error() );

		\add_filter( 'atmosphere_is_short_form_post', '__return_true' );
		$this->register_capture( $post->ID );

		$result = Publisher::publish_post( $post );

		$this->assertIsArray( $result );
		$writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 3, $writes );
		$this->assertSame( 'com.atproto.repo.applyWrites#create', $writes[2]['$type'] );
		$this->assertSame( 'app.bsky.feed.threadgate', $writes[2]['collection'] );
		$this->assertSame( '1', \get_post_meta( $post->ID, Threadgate::META_WRITTEN, true ) );
	}

	/**
	 * Stub the threadgate getRecord read with a canned response.
	 *
	 * @param array|\WP_Error $response getRecord response (array with `value`),
	 *                                 or a WP_Error (absent / transport failure).
	 */
	private function stub_threadgate_read( $response ): void {
		\add_filter(
			'atmosphere_pre_get_record',
			static function ( $short, $collection ) use ( $response ) {
				return 'app.bsky.feed.threadgate' === $collection ? $response : $short;
			},
			10,
			2
		);
	}

	/**
	 * A getRecord error standing in for a genuinely-absent record.
	 *
	 * @return \WP_Error
	 */
	private function threadgate_absent(): \WP_Error {
		return new \WP_Error(
			'atmosphere_pds',
			'Could not locate record.',
			array(
				'status' => 400,
				'error'  => 'RecordNotFound',
			)
		);
	}

	/**
	 * A getRecord success wrapping a threadgate record value.
	 *
	 * @param array $value Record value.
	 * @return array
	 */
	private function threadgate_found( array $value ): array {
		return array( 'value' => $value );
	}

	/**
	 * A getRecord transport failure (unknown remote state).
	 *
	 * @return \WP_Error
	 */
	private function threadgate_read_error(): \WP_Error {
		return new \WP_Error( 'http_request_failed', 'Connection reset.' );
	}

	/**
	 * Seed a published single-record post ready for an update_post() call.
	 *
	 * @param array $restriction Reply-restriction tokens to store.
	 * @param bool  $gate_written Whether a threadgate is already live on the PDS.
	 * @return \WP_Post
	 */
	private function published_post_for_update( array $restriction = array(), bool $gate_written = false ): \WP_Post {
		$post = self::factory()->post->create_and_get( array( 'post_status' => 'publish' ) );
		\update_post_meta( $post->ID, Post::META_TID, 'bsky-tid-123' );
		\update_post_meta( $post->ID, Document::META_TID, 'doc-tid-456' );
		\update_post_meta( $post->ID, Post::META_URI, 'at://did:plc:test/app.bsky.feed.post/bsky-tid-123' );
		\update_post_meta( $post->ID, Document::META_URI, 'at://did:plc:test/site.standard.document/doc-tid-456' );
		if ( ! empty( $restriction ) ) {
			\update_post_meta( $post->ID, Threadgate::META_RESTRICTION, $restriction );
		}
		if ( $gate_written ) {
			\update_post_meta( $post->ID, Threadgate::META_WRITTEN, '1' );
		}

		return $post;
	}

	/**
	 * Adding a restriction to a live post creates its threadgate on update.
	 */
	public function test_update_creates_threadgate_when_newly_restricted() {
		$post = $this->published_post_for_update( array( Threadgate::AUDIENCE_FOLLOWING ) );
		$this->stub_threadgate_read( $this->threadgate_absent() );
		$this->register_capture( $post->ID );

		$result = Publisher::update_post( $post );

		$this->assertIsArray( $result );
		$writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 3, $writes );
		$this->assertSame( 'com.atproto.repo.applyWrites#create', $writes[2]['$type'] );
		$this->assertSame( 'app.bsky.feed.threadgate', $writes[2]['collection'] );
		$this->assertSame( 'bsky-tid-123', $writes[2]['rkey'] );
		$this->assertSame( '1', \get_post_meta( $post->ID, Threadgate::META_WRITTEN, true ) );
	}

	/**
	 * Changing the restriction on an already-gated post updates the gate.
	 */
	public function test_update_updates_existing_threadgate() {
		$post = $this->published_post_for_update( array( Threadgate::AUDIENCE_FOLLOWING ), true );
		$this->stub_threadgate_read(
			$this->threadgate_found(
				array(
					'$type'     => 'app.bsky.feed.threadgate',
					'post'      => 'at://did:plc:test/app.bsky.feed.post/bsky-tid-123',
					'allow'     => array( array( '$type' => 'app.bsky.feed.threadgate#mentionRule' ) ),
					'createdAt' => '2026-01-01T00:00:00.000Z',
				)
			)
		);
		$this->register_capture( $post->ID );

		Publisher::update_post( $post );

		$writes = $this->captured_calls[0]['writes'];
		$this->assertSame( 'com.atproto.repo.applyWrites#update', $writes[2]['$type'] );
		$this->assertSame( 'app.bsky.feed.threadgate', $writes[2]['collection'] );
		$this->assertSame( '1', \get_post_meta( $post->ID, Threadgate::META_WRITTEN, true ) );
	}

	/**
	 * Clearing the restriction deletes the gate and forgets the marker.
	 */
	public function test_update_deletes_threadgate_when_unrestricted() {
		$post = $this->published_post_for_update( array(), true );
		$this->stub_threadgate_read(
			$this->threadgate_found(
				array(
					'$type'     => 'app.bsky.feed.threadgate',
					'post'      => 'at://did:plc:test/app.bsky.feed.post/bsky-tid-123',
					'allow'     => array( array( '$type' => 'app.bsky.feed.threadgate#followingRule' ) ),
					'createdAt' => '2026-01-01T00:00:00.000Z',
				)
			)
		);
		$this->register_capture( $post->ID );

		Publisher::update_post( $post );

		$writes = $this->captured_calls[0]['writes'];
		$this->assertSame( 'com.atproto.repo.applyWrites#delete', $writes[2]['$type'] );
		$this->assertSame( 'app.bsky.feed.threadgate', $writes[2]['collection'] );
		$this->assertSame( 'bsky-tid-123', $writes[2]['rkey'] );
		$this->assertSame( '', \get_post_meta( $post->ID, Threadgate::META_WRITTEN, true ) );
	}

	/**
	 * Updating a gate preserves Bluesky-native fields it does not own.
	 */
	public function test_update_preserves_externally_managed_fields() {
		$post = $this->published_post_for_update( array( Threadgate::AUDIENCE_FOLLOWING ), true );
		$this->stub_threadgate_read(
			$this->threadgate_found(
				array(
					'$type'         => 'app.bsky.feed.threadgate',
					'post'          => 'at://did:plc:test/app.bsky.feed.post/bsky-tid-123',
					'allow'         => array( array( '$type' => 'app.bsky.feed.threadgate#mentionRule' ) ),
					'createdAt'     => '2026-01-01T00:00:00.000Z',
					'hiddenReplies' => array( 'at://did:plc:other/app.bsky.feed.post/xyz' ),
				)
			)
		);
		$this->register_capture( $post->ID );

		Publisher::update_post( $post );

		$value = $this->captured_calls[0]['writes'][2]['value'];
		$this->assertSame(
			array( array( '$type' => 'app.bsky.feed.threadgate#followingRule' ) ),
			$value['allow'],
			'Our allow should replace the old one.'
		);
		$this->assertSame(
			array( 'at://did:plc:other/app.bsky.feed.post/xyz' ),
			$value['hiddenReplies'],
			'Externally-set hiddenReplies must survive the update.'
		);
		$this->assertSame( '2026-01-01T00:00:00.000Z', $value['createdAt'], 'The original createdAt is kept.' );
	}

	/**
	 * Selecting Everybody keeps a gate that still carries moderation state,
	 * dropping only our allow.
	 */
	public function test_update_strips_allow_but_keeps_hidden_replies() {
		$post = $this->published_post_for_update( array(), true );
		$this->stub_threadgate_read(
			$this->threadgate_found(
				array(
					'$type'         => 'app.bsky.feed.threadgate',
					'post'          => 'at://did:plc:test/app.bsky.feed.post/bsky-tid-123',
					'allow'         => array( array( '$type' => 'app.bsky.feed.threadgate#followingRule' ) ),
					'createdAt'     => '2026-01-01T00:00:00.000Z',
					'hiddenReplies' => array( 'at://did:plc:other/app.bsky.feed.post/xyz' ),
				)
			)
		);
		$this->register_capture( $post->ID );

		Publisher::update_post( $post );

		$write = $this->captured_calls[0]['writes'][2];
		$this->assertSame( 'com.atproto.repo.applyWrites#update', $write['$type'], 'Keep the record, do not delete it.' );
		$this->assertArrayNotHasKey( 'allow', $write['value'], 'Our allow is removed.' );
		$this->assertSame( array( 'at://did:plc:other/app.bsky.feed.post/xyz' ), $write['value']['hiddenReplies'] );
		// The record is still live, so the marker stays set — the post's own
		// delete must still clean it up.
		$this->assertSame( '1', \get_post_meta( $post->ID, Threadgate::META_WRITTEN, true ) );
	}

	/**
	 * A gate created directly on Bluesky is merged into, not collided with.
	 */
	public function test_update_merges_into_externally_created_gate() {
		$post = $this->published_post_for_update( array( Threadgate::AUDIENCE_FOLLOWING ) );
		$this->stub_threadgate_read(
			$this->threadgate_found(
				array(
					'$type'         => 'app.bsky.feed.threadgate',
					'post'          => 'at://did:plc:test/app.bsky.feed.post/bsky-tid-123',
					'createdAt'     => '2026-01-01T00:00:00.000Z',
					'hiddenReplies' => array( 'at://did:plc:other/app.bsky.feed.post/xyz' ),
				)
			)
		);
		$this->register_capture( $post->ID );

		Publisher::update_post( $post );

		$write = $this->captured_calls[0]['writes'][2];
		$this->assertSame( 'com.atproto.repo.applyWrites#update', $write['$type'], 'Merge into the existing record, not create.' );
		$this->assertSame( array( 'at://did:plc:other/app.bsky.feed.post/xyz' ), $write['value']['hiddenReplies'] );
	}

	/**
	 * A failed read leaves the gate and the marker untouched.
	 */
	public function test_update_skips_gate_on_read_error() {
		$post = $this->published_post_for_update( array( Threadgate::AUDIENCE_FOLLOWING ) );
		$this->stub_threadgate_read( $this->threadgate_read_error() );
		$this->register_capture( $post->ID );

		Publisher::update_post( $post );

		$this->assertCount( 2, $this->captured_calls[0]['writes'], 'No gate write when the read fails.' );
		$this->assertSame( '', \get_post_meta( $post->ID, Threadgate::META_WRITTEN, true ), 'Marker left unchanged.' );
	}

	/**
	 * An unrestricted, never-gated post touches no threadgate on update.
	 */
	public function test_update_leaves_threadgate_alone_when_never_gated() {
		$post = $this->published_post_for_update();
		$this->register_capture( $post->ID );

		Publisher::update_post( $post );

		$writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 2, $writes, 'No threadgate write for an ungated post.' );
	}

	/**
	 * Deleting a post removes its written threadgate at the root rkey.
	 */
	public function test_delete_post_deletes_threadgate() {
		$post = self::factory()->post->create_and_get( array( 'post_status' => 'trash' ) );
		\update_post_meta( $post->ID, Post::META_TID, 'root-tid' );
		\update_post_meta( $post->ID, Document::META_TID, 'doc-tid' );
		\update_post_meta( $post->ID, Threadgate::META_WRITTEN, '1' );

		$this->register_capture( $post->ID );
		Publisher::delete_post( $post );

		$gate = $this->threadgate_writes_in( $this->captured_calls[0]['writes'] );
		$this->assertCount( 1, $gate );
		$this->assertSame( 'com.atproto.repo.applyWrites#delete', $gate[0]['$type'] );
		$this->assertSame( 'root-tid', $gate[0]['rkey'] );
	}

	/**
	 * The hard-delete path deletes the threadgate at the carried root rkey.
	 */
	public function test_delete_post_by_tids_deletes_threadgate() {
		$this->register_capture( 0 );

		Publisher::delete_post_by_tids( array( 'root-tid' ), 'doc-tid', array(), 'root-tid' );

		$gate = $this->threadgate_writes_in( $this->captured_calls[0]['writes'] );
		$this->assertCount( 1, $gate );
		$this->assertSame( 'com.atproto.repo.applyWrites#delete', $gate[0]['$type'] );
		$this->assertSame( 'root-tid', $gate[0]['rkey'] );
	}

	/**
	 * Filter the threadgate entries out of an applyWrites batch.
	 *
	 * @param array $writes applyWrites entries.
	 * @return array Threadgate entries only.
	 */
	private function threadgate_writes_in( array $writes ): array {
		return \array_values(
			\array_filter(
				$writes,
				static fn( $w ) => 'app.bsky.feed.threadgate' === $w['collection']
			)
		);
	}

	/**
	 * Direct publish calls defensively reject password-protected posts.
	 */
	public function test_publish_rejects_password_protected_post() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_status'   => 'publish',
				'post_password' => 'secret',
			)
		);

		$this->register_capture( $post->ID );

		$captured = array();
		\add_action(
			'atmosphere_publish_post_result',
			static function ( $hooked_post, $hooked_result ) use ( &$captured ): void {
				$captured[] = array(
					'post'   => $hooked_post,
					'result' => $hooked_result,
				);
			},
			10,
			2
		);

		$result = Publisher::publish_post( $post );

		\remove_all_actions( 'atmosphere_publish_post_result' );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_post_not_publishable', $result->get_error_code() );
		$this->assertSame( array(), $this->captured_calls, 'Protected publish must not call applyWrites.' );
		$this->assertCount( 1, $captured, 'Rejected publish must still fire the result action.' );
		$this->assertSame( $post->ID, $captured[0]['post']->ID );
		$this->assertSame( $result, $captured[0]['result'] );
	}

	/**
	 * With the companion filter off, publish writes only the document record.
	 *
	 * @group atmosphere
	 * @group publisher
	 */
	public function test_publish_document_only_writes_single_document_record() {
		\add_filter( 'atmosphere_should_publish_bluesky_post', '__return_false' );

		$post = self::factory()->post->create_and_get( array( 'post_status' => 'publish' ) );
		$this->register_capture( $post->ID );

		$result = Publisher::publish_post( $post );

		$this->assertNotWPError( $result );
		$this->assertCount( 1, $this->captured_calls, 'Doc-only publish should make one applyWrites call.' );

		$writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 1, $writes, 'Doc-only publish should write exactly one record.' );
		$this->assertSame( 'com.atproto.repo.applyWrites#create', $writes[0]['$type'] );
		$this->assertSame( 'site.standard.document', $writes[0]['collection'] );
	}

	/**
	 * Doc-only publish marks the document synced and leaves no Bluesky post meta.
	 *
	 * @group atmosphere
	 * @group publisher
	 */
	public function test_publish_document_only_sets_document_meta_not_bsky_meta() {
		\add_filter( 'atmosphere_should_publish_bluesky_post', '__return_false' );

		$post = self::factory()->post->create_and_get( array( 'post_status' => 'publish' ) );
		$this->register_capture( $post->ID );

		Publisher::publish_post( $post );

		$this->assertNotEmpty( \get_post_meta( $post->ID, Document::META_URI, true ), 'Document URI should be stored.' );
		$this->assertEmpty( \get_post_meta( $post->ID, Post::META_URI, true ), 'No Bluesky post URI should be stored.' );
	}

	/**
	 * With the filter at its default (on), publish still writes both records.
	 *
	 * @group atmosphere
	 * @group publisher
	 */
	public function test_publish_writes_both_records_when_filter_enabled() {
		$post = self::factory()->post->create_and_get( array( 'post_status' => 'publish' ) );
		$this->register_capture( $post->ID );

		Publisher::publish_post( $post );

		$writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 2, $writes, 'Default behavior writes the bsky post and the document.' );
		$collections = array( $writes[0]['collection'], $writes[1]['collection'] );
		$this->assertContains( 'app.bsky.feed.post', $collections );
		$this->assertContains( 'site.standard.document', $collections );
	}

	/**
	 * A per-post filter routes each post independently in a single run: a post
	 * flagged "quiet" via post meta is written document-only while an ordinary
	 * post keeps its Bluesky companion. Proves the post reaches the filter and
	 * shapes that post's applyWrites batch.
	 *
	 * @group atmosphere
	 * @group publisher
	 */
	public function test_publish_companion_decided_per_post() {
		\add_filter(
			'atmosphere_should_publish_bluesky_post',
			static function ( $enabled, $post ) {
				return \get_post_meta( $post->ID, 'quiet', true ) ? false : $enabled;
			},
			10,
			2
		);

		$loud  = self::factory()->post->create_and_get( array( 'post_status' => 'publish' ) );
		$quiet = self::factory()->post->create_and_get( array( 'post_status' => 'publish' ) );
		\update_post_meta( $quiet->ID, 'quiet', '1' );

		$this->register_capture( $loud->ID );

		Publisher::publish_post( $loud );
		Publisher::publish_post( $quiet );

		$this->assertCount( 2, $this->captured_calls, 'Each post makes one applyWrites call.' );

		$loud_writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 2, $loud_writes, 'The ordinary post keeps the Bluesky companion.' );
		$loud_collections = \wp_list_pluck( $loud_writes, 'collection' );
		$this->assertContains( 'app.bsky.feed.post', $loud_collections );
		$this->assertContains( 'site.standard.document', $loud_collections );

		$quiet_writes = $this->captured_calls[1]['writes'];
		$this->assertCount( 1, $quiet_writes, 'The quiet post is written document-only.' );
		$this->assertSame( 'site.standard.document', $quiet_writes[0]['collection'] );
	}

	/**
	 * Doc-only update issues a single document #update against the stored TID.
	 *
	 * @group atmosphere
	 * @group publisher
	 */
	public function test_update_document_only_updates_existing_document() {
		\add_filter( 'atmosphere_should_publish_bluesky_post', '__return_false' );

		$post = self::factory()->post->create_and_get( array( 'post_status' => 'publish' ) );

		// Simulate a previously-seeded document-only post: only Document meta.
		\update_post_meta( $post->ID, Document::META_TID, 'doc-tid-abc' );
		\update_post_meta( $post->ID, Document::META_URI, 'at://did:plc:test123/site.standard.document/doc-tid-abc' );

		$this->register_capture( $post->ID );

		$result = Publisher::update_post( $post );

		$this->assertNotWPError( $result );
		$this->assertCount( 1, $this->captured_calls );

		$writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 1, $writes );
		$this->assertSame( 'com.atproto.repo.applyWrites#update', $writes[0]['$type'] );
		$this->assertSame( 'site.standard.document', $writes[0]['collection'] );
		$this->assertSame( 'doc-tid-abc', $writes[0]['rkey'] );
	}

	/**
	 * Doc-only update of a never-synced post is a no-op: it must not mint a
	 * fresh document record on a routine edit (that would retro-sync legacy
	 * content behind the author's back — the backfill command is the deliberate
	 * path for that). Mirrors the dual-record update guard, and fires the same
	 * skip action so subscribers behave identically.
	 *
	 * @group atmosphere
	 * @group publisher
	 */
	public function test_update_document_only_skips_never_synced_post() {
		\add_filter( 'atmosphere_should_publish_bluesky_post', '__return_false' );

		$skipped = array();
		\add_action(
			'atmosphere_update_skipped_unsynced_post',
			static function ( $post ) use ( &$skipped ) {
				$skipped[] = $post->ID;
			}
		);

		$post = self::factory()->post->create_and_get( array( 'post_status' => 'publish' ) );
		$this->register_capture( $post->ID );

		$result = Publisher::update_post( $post );

		$this->assertSame( array(), $result, 'A never-synced post edit should be a no-op.' );
		$this->assertCount( 0, $this->captured_calls, 'No applyWrites call should be made.' );
		$this->assertSame( array( $post->ID ), $skipped, 'The skip action should fire once for the post.' );
		$this->assertEmpty( \get_post_meta( $post->ID, Document::META_URI, true ), 'No document record should be minted.' );
	}

	/**
	 * Doc-only update of a post whose stored URI has no TID is a corrupted
	 * half-synced state: it must error rather than mint a second document that
	 * orphans the existing one — mirroring the dual-record update path.
	 *
	 * @group atmosphere
	 * @group publisher
	 */
	public function test_update_document_only_errors_when_uri_present_but_tid_missing() {
		\add_filter( 'atmosphere_should_publish_bluesky_post', '__return_false' );

		$post = self::factory()->post->create_and_get( array( 'post_status' => 'publish' ) );

		// Corrupted state: a document URI exists but its TID was never stored.
		\update_post_meta( $post->ID, Document::META_URI, 'at://did:plc:test123/site.standard.document/doc-tid-orphan' );

		$this->register_capture( $post->ID );

		$result = Publisher::update_post( $post );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_missing_tid', $result->get_error_code() );
		$this->assertCount( 0, $this->captured_calls, 'No applyWrites call should be made for a corrupted doc-only record.' );
	}

	/**
	 * Doc-only: a now-unpublishable, previously-seeded document-only post
	 * deletes just the document record — one delete op on
	 * site.standard.document and no app.bsky.feed.post delete.
	 *
	 * @group atmosphere
	 * @group publisher
	 */
	public function test_update_document_only_deletes_only_document_when_unpublishable() {
		\add_filter( 'atmosphere_should_publish_bluesky_post', '__return_false' );

		// Password-protected so is_post_publishable() returns false, routing
		// update_post() straight to delete_post().
		$post = self::factory()->post->create_and_get(
			array(
				'post_status'   => 'publish',
				'post_password' => 'secret',
			)
		);

		// Previously-seeded document-only post: only Document meta, no Post
		// meta. META_DID matches the connected DID so delete_post()'s
		// DID-mismatch guard lets the document delete through.
		\update_post_meta( $post->ID, Document::META_TID, 'doc-tid-del' );
		\update_post_meta( $post->ID, Document::META_URI, 'at://did:plc:test123/site.standard.document/doc-tid-del' );
		\update_post_meta( $post->ID, Document::META_DID, 'did:plc:test123' );

		$this->register_capture( $post->ID );

		$result = Publisher::update_post( $post );

		$this->assertNotWPError( $result );
		$this->assertCount( 1, $this->captured_calls, 'Doc-only cleanup should make exactly one applyWrites call.' );

		$writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 1, $writes, 'Doc-only cleanup should emit exactly one write.' );
		$this->assertSame( 'com.atproto.repo.applyWrites#delete', $writes[0]['$type'] );
		$this->assertSame( 'site.standard.document', $writes[0]['collection'] );
		$this->assertSame( 'doc-tid-del', $writes[0]['rkey'] );

		$collections = \array_column( $writes, 'collection' );
		$this->assertNotContains( 'app.bsky.feed.post', $collections, 'No Bluesky post delete should be emitted.' );
	}

	/**
	 * Direct update calls for now-protected posts clean up existing
	 * records instead of writing protected content.
	 */
	public function test_update_password_protected_post_deletes_existing_records() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_status'   => 'publish',
				'post_password' => 'secret',
			)
		);

		\update_post_meta( $post->ID, Post::META_TID, 'bsky-tid-123' );
		\update_post_meta( $post->ID, Post::META_URI, 'at://did:plc:test123/app.bsky.feed.post/bsky-tid-123' );
		\update_post_meta( $post->ID, Document::META_TID, 'doc-tid-456' );

		$this->register_capture( $post->ID );

		$result = Publisher::update_post( $post );

		$this->assertIsArray( $result );
		$this->assertCount( 1, $this->captured_calls );

		$writes = $this->captured_calls[0]['writes'];
		$this->assertSame( 'com.atproto.repo.applyWrites#delete', $writes[0]['$type'] );
		$this->assertSame( 'app.bsky.feed.post', $writes[0]['collection'] );
		$this->assertSame( 'bsky-tid-123', $writes[0]['rkey'] );
		$this->assertSame( 'com.atproto.repo.applyWrites#delete', $writes[1]['$type'] );
		$this->assertSame( 'site.standard.document', $writes[1]['collection'] );
		$this->assertSame( 'doc-tid-456', $writes[1]['rkey'] );
	}

	/**
	 * Visibility cleanup must delete a bsky record even when only the
	 * locally-reserved TID exists.
	 */
	public function test_delete_post_includes_bare_bsky_tid_for_visibility_cleanup() {
		$post = self::factory()->post->create_and_get(
			array( 'post_status' => 'trash' )
		);

		\update_post_meta( $post->ID, Post::META_TID, 'bare-bsky-tid' );
		\update_post_meta( $post->ID, Document::META_TID, 'doc-tid-456' );

		$this->register_capture( $post->ID );

		$result = Publisher::delete_post( $post );

		$this->assertIsArray( $result );
		$this->assertCount( 1, $this->captured_calls );

		$writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 2, $writes );
		$this->assertSame( 'com.atproto.repo.applyWrites#delete', $writes[0]['$type'] );
		$this->assertSame( 'app.bsky.feed.post', $writes[0]['collection'] );
		$this->assertSame( 'bare-bsky-tid', $writes[0]['rkey'] );
		$this->assertSame( 'site.standard.document', $writes[1]['collection'] );
		$this->assertSame( 'doc-tid-456', $writes[1]['rkey'] );
	}

	/**
	 * If a post becomes non-publishable while applyWrites is in flight,
	 * Publisher removes the records it just wrote.
	 */
	public function test_publish_post_reconciles_when_post_protected_mid_publish() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Race window',
				'post_content' => 'This starts public.',
			)
		);

		$captured_calls = array();
		\add_filter(
			'atmosphere_pre_apply_writes',
			static function ( $short, $writes ) use ( $post, &$captured_calls ) {
				$captured_calls[] = $writes;

				if ( 1 === \count( $captured_calls ) ) {
					\wp_update_post(
						array(
							'ID'            => $post->ID,
							'post_password' => 'secret',
						)
					);
				}

				return array(
					'results' => \array_map(
						static fn ( $write ) => array(
							'uri' => 'at://did:plc:test123/' . $write['collection'] . '/' . $write['rkey'],
							'cid' => 'bafy' . $write['rkey'],
						),
						$writes
					),
				);
			},
			10,
			2
		);

		$result = Publisher::publish_post( $post );

		\remove_all_filters( 'atmosphere_pre_apply_writes' );
		\wp_clear_scheduled_hook( 'atmosphere_delete_post', array( $post->ID ) );

		$this->assertIsArray( $result );
		$this->assertCount( 2, $captured_calls, 'Publish must be followed by cleanup.' );
		$this->assertSame( 'com.atproto.repo.applyWrites#create', $captured_calls[0][0]['$type'] );
		$this->assertSame( 'com.atproto.repo.applyWrites#delete', $captured_calls[1][0]['$type'] );
		$this->assertSame( 'com.atproto.repo.applyWrites#delete', $captured_calls[1][1]['$type'] );
		$this->assertSame( '', \get_post_meta( $post->ID, Post::META_URI, true ) );
		$this->assertSame( '', \get_post_meta( $post->ID, Document::META_URI, true ) );
	}

	/**
	 * A document-only publish that races a visibility change runs the same
	 * reconcile race-guard as the dual path: the document record it just wrote
	 * is deleted when the post becomes non-publishable mid-flight.
	 *
	 * @group atmosphere
	 * @group publisher
	 */
	public function test_publish_document_only_reconciles_when_post_protected_mid_publish() {
		\add_filter( 'atmosphere_should_publish_bluesky_post', '__return_false' );

		$post = self::factory()->post->create_and_get(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Race window',
				'post_content' => 'This starts public.',
			)
		);

		$captured_calls = array();
		\add_filter(
			'atmosphere_pre_apply_writes',
			static function ( $short, $writes ) use ( $post, &$captured_calls ) {
				$captured_calls[] = $writes;

				if ( 1 === \count( $captured_calls ) ) {
					\wp_update_post(
						array(
							'ID'            => $post->ID,
							'post_password' => 'secret',
						)
					);
				}

				return array(
					'results' => \array_map(
						static fn ( $write ) => array(
							'uri' => 'at://did:plc:test123/' . $write['collection'] . '/' . $write['rkey'],
							'cid' => 'bafy' . $write['rkey'],
						),
						$writes
					),
				);
			},
			10,
			2
		);

		$result = Publisher::publish_post( $post );

		\wp_clear_scheduled_hook( 'atmosphere_delete_post', array( $post->ID ) );

		$this->assertIsArray( $result );
		$this->assertCount( 2, $captured_calls, 'Document-only publish must be followed by cleanup.' );
		$this->assertSame( 'com.atproto.repo.applyWrites#create', $captured_calls[0][0]['$type'] );
		$this->assertSame( 'site.standard.document', $captured_calls[0][0]['collection'] );
		$this->assertSame( 'com.atproto.repo.applyWrites#delete', $captured_calls[1][0]['$type'] );
		$this->assertSame( 'site.standard.document', $captured_calls[1][0]['collection'] );
		$this->assertSame( '', \get_post_meta( $post->ID, Document::META_URI, true ) );
	}

	/**
	 * Test that delete() returns error when not connected.
	 *
	 * The API layer requires a valid OAuth connection. Without one,
	 * delete() returns a WP_Error and post meta is preserved.
	 */
	public function test_delete_preserves_meta_on_api_error() {
		$post = self::factory()->post->create_and_get(
			array( 'post_status' => 'trash' )
		);

		\update_post_meta( $post->ID, Post::META_TID, 'bsky-tid-123' );
		\update_post_meta( $post->ID, Document::META_TID, 'doc-tid-456' );

		$result = Publisher::delete_post( $post );

		// API call will fail (no valid OAuth), meta should be preserved.
		$this->assertWPError( $result );
		$this->assertSame( 'bsky-tid-123', \get_post_meta( $post->ID, Post::META_TID, true ) );
		$this->assertSame( 'doc-tid-456', \get_post_meta( $post->ID, Document::META_TID, true ) );
	}

	/**
	 * Delete-post includes delete writes for every published comment
	 * reply on the post and clears their meta on success. AT Protocol
	 * has no cascade semantics, so without this the replies would be
	 * orphaned on the PDS after the root goes away.
	 */
	public function test_delete_post_cascades_comment_replies() {
		$post = self::factory()->post->create_and_get(
			array( 'post_status' => 'trash' )
		);
		\update_post_meta( $post->ID, Post::META_TID, 'post-tid' );
		\update_post_meta( $post->ID, Post::META_URI, 'at://did:plc:test123/app.bsky.feed.post/post-tid' );
		\update_post_meta( $post->ID, Document::META_TID, 'doc-tid' );

		// Two published comment replies + one never-published comment.
		$c1 = self::factory()->comment->create( array( 'comment_post_ID' => $post->ID ) );
		\update_comment_meta( $c1, Comment::META_TID, 'reply-tid-1' );
		\update_comment_meta( $c1, Comment::META_URI, 'at://did:plc:test123/app.bsky.feed.post/reply-tid-1' );

		$c2 = self::factory()->comment->create( array( 'comment_post_ID' => $post->ID ) );
		\update_comment_meta( $c2, Comment::META_TID, 'reply-tid-2' );
		\update_comment_meta( $c2, Comment::META_URI, 'at://did:plc:test123/app.bsky.feed.post/reply-tid-2' );

		$c3 = self::factory()->comment->create( array( 'comment_post_ID' => $post->ID ) );
		\update_comment_meta( $c3, Comment::META_TID, 'stale-tid' );
		// No META_URI — previously-failed publish; must not be in the delete batch.

		$captured_bodies = array();
		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$captured_bodies ) {
				if ( false !== \strpos( $url, 'applyWrites' ) ) {
					$captured_bodies[] = \json_decode( $args['body'], true );

					return array(
						'response' => array( 'code' => 200 ),
						'body'     => \wp_json_encode( array( 'results' => array() ) ),
					);
				}
				return $response;
			},
			5,
			3
		);

		Publisher::delete_post( $post );
		\remove_all_filters( 'pre_http_request' );

		if ( empty( $captured_bodies ) ) {
			$this->markTestSkipped( 'API layer rejected request before stub.' );
		}

		/*
		 * The post + document deletes and the comment-reply deletes go out
		 * as two decoupled batches (root first), so cleanup of the post
		 * itself is never entangled with the comment cascade.
		 */
		$this->assertCount( 2, $captured_bodies, 'Root and comment deletes must be separate batches.' );

		$root_rkeys    = \array_column( $captured_bodies[0]['writes'], 'rkey' );
		$comment_rkeys = \array_column( $captured_bodies[1]['writes'], 'rkey' );

		$this->assertContains( 'post-tid', $root_rkeys );
		$this->assertContains( 'doc-tid', $root_rkeys );
		$this->assertNotContains( 'reply-tid-1', $root_rkeys, 'Comment replies must not ride in the root batch.' );

		$this->assertContains( 'reply-tid-1', $comment_rkeys );
		$this->assertContains( 'reply-tid-2', $comment_rkeys );
		$this->assertNotContains( 'stale-tid', $comment_rkeys, 'Stale TID without URI must not be included.' );

		// Meta cleanup on both the post and the published replies.
		$this->assertSame( '', \get_comment_meta( $c1, Comment::META_URI, true ) );
		$this->assertSame( '', \get_comment_meta( $c2, Comment::META_TID, true ) );
		// Stale comment's TID is left alone — we did not touch its record.
		$this->assertSame( 'stale-tid', \get_comment_meta( $c3, Comment::META_TID, true ) );
	}

	/**
	 * Disabling comment publishing leaves published comment replies and
	 * their metadata untouched while post and document cleanup continues.
	 */
	public function test_delete_post_skips_comment_cascade_when_comment_publishing_disabled() {
		$post = self::factory()->post->create_and_get(
			array( 'post_status' => 'trash' )
		);
		\update_post_meta( $post->ID, Post::META_TID, 'post-tid' );
		\update_post_meta( $post->ID, Post::META_URI, 'at://did:plc:test123/app.bsky.feed.post/post-tid' );
		\update_post_meta( $post->ID, Document::META_TID, 'doc-tid' );

		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post->ID ) );
		\update_comment_meta( $comment_id, Comment::META_TID, 'reply-tid' );
		\update_comment_meta( $comment_id, Comment::META_URI, 'at://did:plc:test123/app.bsky.feed.post/reply-tid' );

		\update_option( 'atmosphere_publish_comments', '' );
		$this->register_capture( $post->ID );

		$result = Publisher::delete_post( $post );

		$this->assertIsArray( $result );
		$this->assertCount( 1, $this->captured_calls );
		$this->assertSame(
			array( 'post-tid', 'doc-tid' ),
			\array_column( $this->captured_calls[0]['writes'], 'rkey' )
		);
		$this->assertSame( 'reply-tid', \get_comment_meta( $comment_id, Comment::META_TID, true ) );
		$this->assertNotSame( '', \get_comment_meta( $comment_id, Comment::META_URI, true ) );
		$this->assertSame( '', \get_post_meta( $post->ID, Post::META_TID, true ) );
	}

	/**
	 * Disabling comment publishing while the root delete is in flight must
	 * prevent the prebuilt comment batch and preserve its local metadata.
	 */
	public function test_delete_post_rechecks_comment_publishing_before_comment_batch() {
		$post = self::factory()->post->create_and_get(
			array( 'post_status' => 'trash' )
		);
		\update_post_meta( $post->ID, Post::META_TID, 'post-tid' );
		\update_post_meta( $post->ID, Post::META_URI, 'at://did:plc:test123/app.bsky.feed.post/post-tid' );
		\update_post_meta( $post->ID, Document::META_TID, 'doc-tid' );

		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post->ID ) );
		\update_comment_meta( $comment_id, Comment::META_TID, 'reply-tid' );
		\update_comment_meta( $comment_id, Comment::META_URI, 'at://did:plc:test123/app.bsky.feed.post/reply-tid' );

		\add_filter(
			'atmosphere_pre_apply_writes',
			static function ( $short_circuit ) {
				\update_option( 'atmosphere_publish_comments', '' );
				return $short_circuit;
			},
			5
		);
		$this->register_capture( $post->ID );

		$result = Publisher::delete_post( $post );

		$this->assertIsArray( $result );
		$this->assertCount( 1, $this->captured_calls );
		$this->assertSame(
			array( 'post-tid', 'doc-tid' ),
			\array_column( $this->captured_calls[0]['writes'], 'rkey' )
		);
		$this->assertSame( '', \get_post_meta( $post->ID, Post::META_TID, true ) );
		$this->assertSame( 'reply-tid', \get_comment_meta( $comment_id, Comment::META_TID, true ) );
		$this->assertNotSame( '', \get_comment_meta( $comment_id, Comment::META_URI, true ) );
	}

	/**
	 * When the comment-reply batch fails, the post + document deletes are
	 * already done, so their meta is cleared regardless — the decoupling
	 * guarantee. The comment meta is left intact so a re-trash retries
	 * just the replies. Without decoupling, a failing comment cascade
	 * would strand the post in a published-looking state.
	 */
	public function test_delete_post_clears_root_meta_when_comment_batch_fails() {
		$post = self::factory()->post->create_and_get(
			array( 'post_status' => 'trash' )
		);
		\update_post_meta( $post->ID, Post::META_TID, 'post-tid' );
		\update_post_meta( $post->ID, Post::META_URI, 'at://did:plc:test123/app.bsky.feed.post/post-tid' );
		\update_post_meta( $post->ID, Post::META_CID, 'bafyreibpost' );
		\update_post_meta( $post->ID, Document::META_TID, 'doc-tid' );
		\update_post_meta( $post->ID, Document::META_URI, 'at://did:plc:test123/site.standard.document/doc-tid' );

		$c1 = self::factory()->comment->create( array( 'comment_post_ID' => $post->ID ) );
		\update_comment_meta( $c1, Comment::META_TID, 'reply-tid-1' );
		\update_comment_meta( $c1, Comment::META_URI, 'at://did:plc:test123/app.bsky.feed.post/reply-tid-1' );

		// Call 1 is the root batch (succeeds); call 2 is the comment batch (fails).
		$this->fail_call_indexes = array(
			2 => new \WP_Error( 'atmosphere_pds_500', 'PDS rejected comment batch.' ),
		);
		$this->register_capture( $post->ID );

		$result = Publisher::delete_post( $post );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_pds_500', $result->get_error_code() );

		// Two batches were attempted, root first.
		$this->assertCount( 2, $this->captured_calls );

		// Root batch succeeded → the full post + document meta surface is cleared.
		$this->assertSame( '', \get_post_meta( $post->ID, Post::META_TID, true ) );
		$this->assertSame( '', \get_post_meta( $post->ID, Post::META_URI, true ) );
		$this->assertSame( '', \get_post_meta( $post->ID, Post::META_CID, true ) );
		$this->assertSame( '', \get_post_meta( $post->ID, Document::META_TID, true ) );
		$this->assertSame( '', \get_post_meta( $post->ID, Document::META_URI, true ) );

		// Comment batch failed → its meta is retained for a retry.
		$this->assertSame( 'reply-tid-1', \get_comment_meta( $c1, Comment::META_TID, true ) );
		$this->assertSame(
			'at://did:plc:test123/app.bsky.feed.post/reply-tid-1',
			\get_comment_meta( $c1, Comment::META_URI, true )
		);
	}

	/**
	 * When the root (post + document) batch fails, nothing was removed
	 * remotely: all meta stays intact and the comment-reply batch is not
	 * even attempted, so a retry re-runs the whole cascade cleanly.
	 */
	public function test_delete_post_root_batch_failure_leaves_all_meta_intact() {
		$post = self::factory()->post->create_and_get(
			array( 'post_status' => 'trash' )
		);
		\update_post_meta( $post->ID, Post::META_TID, 'post-tid' );
		\update_post_meta( $post->ID, Post::META_URI, 'at://did:plc:test123/app.bsky.feed.post/post-tid' );
		\update_post_meta( $post->ID, Document::META_TID, 'doc-tid' );

		$c1 = self::factory()->comment->create( array( 'comment_post_ID' => $post->ID ) );
		\update_comment_meta( $c1, Comment::META_TID, 'reply-tid-1' );
		\update_comment_meta( $c1, Comment::META_URI, 'at://did:plc:test123/app.bsky.feed.post/reply-tid-1' );

		// Fail the root batch (call 1). The comment batch must not be attempted.
		$this->fail_call_indexes = array(
			1 => new \WP_Error( 'atmosphere_pds_500', 'PDS rejected root batch.' ),
		);
		$this->register_capture( $post->ID );

		$result = Publisher::delete_post( $post );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_pds_500', $result->get_error_code() );

		// Only the root batch was attempted; the comment batch was skipped.
		$this->assertCount( 1, $this->captured_calls );

		// Nothing removed remotely → every meta value intact.
		$this->assertSame( 'post-tid', \get_post_meta( $post->ID, Post::META_TID, true ) );
		$this->assertSame( 'doc-tid', \get_post_meta( $post->ID, Document::META_TID, true ) );
		$this->assertSame( 'reply-tid-1', \get_comment_meta( $c1, Comment::META_TID, true ) );
	}

	/**
	 * Test that delete() returns error when no TIDs exist.
	 */
	public function test_delete_errors_without_tids() {
		$post = self::factory()->post->create_and_get(
			array( 'post_status' => 'trash' )
		);

		$result = Publisher::delete_post( $post );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_not_published', $result->get_error_code() );
	}

	/**
	 * Seed a published post for comment tests to reply against.
	 *
	 * @return int Post ID with bsky meta populated.
	 */
	private function seed_root_post(): int {
		$post_id = self::factory()->post->create();
		\update_post_meta( $post_id, Post::META_URI, 'at://did:plc:test123/app.bsky.feed.post/root' );
		\update_post_meta( $post_id, Post::META_CID, 'bafyroot' );

		return $post_id;
	}

	/**
	 * Capture the body of the first applyWrites call and stub a successful
	 * response.
	 *
	 * @param string $uri Response URI.
	 * @param string $cid Response CID.
	 * @return \Closure Returns the captured body, or null if the filter never fired.
	 */
	private function stub_apply_writes( string $uri, string $cid ): \Closure {
		$captured       = new \stdClass();
		$captured->body = null;

		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( $captured, $uri, $cid ) {
				if ( false !== \strpos( $url, 'applyWrites' ) ) {
					$captured->body = \json_decode( $args['body'], true );

					return array(
						'response' => array( 'code' => 200 ),
						'body'     => \wp_json_encode(
							array(
								'results' => array(
									array(
										'uri' => $uri,
										'cid' => $cid,
									),
								),
							)
						),
					);
				}

				return $response;
			},
			5,
			3
		);

		return static fn() => $captured->body;
	}

	/**
	 * Publish a comment stores URI+CID+TID and the Reaction_Sync dedup key.
	 */
	public function test_publish_comment_stores_meta_and_dedup_key() {
		$post_id    = $this->seed_root_post();
		$user_id    = self::factory()->user->create();
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_content'  => 'Published comment.',
				'comment_approved' => '1',
				'user_id'          => $user_id,
			)
		);

		$get_body = $this->stub_apply_writes(
			'at://did:plc:test123/app.bsky.feed.post/newtid',
			'bafynew'
		);

		$result = Publisher::publish_comment( \get_comment( $comment_id ) );
		\remove_all_filters( 'pre_http_request' );

		if ( \is_wp_error( $result ) ) {
			$this->markTestSkipped( 'API layer rejected request before stub: ' . $result->get_error_message() );
		}

		$body = $get_body();
		$this->assertNotNull( $body, 'applyWrites body was not captured.' );
		$this->assertSame( 'com.atproto.repo.applyWrites#create', $body['writes'][0]['$type'] );
		$this->assertSame( 'app.bsky.feed.post', $body['writes'][0]['collection'] );

		$this->assertSame( 'at://did:plc:test123/app.bsky.feed.post/newtid', \get_comment_meta( $comment_id, Comment::META_URI, true ) );
		$this->assertSame( 'bafynew', \get_comment_meta( $comment_id, Comment::META_CID, true ) );
		$this->assertSame(
			'at://did:plc:test123/app.bsky.feed.post/newtid',
			\get_comment_meta( $comment_id, Reaction_Sync::META_SOURCE_ID, true )
		);
		$this->assertNotEmpty( \get_comment_meta( $comment_id, Comment::META_TID, true ) );
	}

	/**
	 * Update comment falls back to publish when there is no URI yet.
	 *
	 * A TID may be present (Comment::get_rkey persists it locally) but
	 * the URI is only set after a successful API call; its absence
	 * means the record was never created on the PDS.
	 */
	public function test_update_comment_falls_back_to_publish_without_uri() {
		$post_id    = $this->seed_root_post();
		$user_id    = self::factory()->user->create();
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_approved' => '1',
				'user_id'          => $user_id,
			)
		);

		$get_body = $this->stub_apply_writes(
			'at://did:plc:test123/app.bsky.feed.post/newtid',
			'bafynew'
		);

		$result = Publisher::update_comment( \get_comment( $comment_id ) );
		\remove_all_filters( 'pre_http_request' );

		if ( \is_wp_error( $result ) ) {
			$this->markTestSkipped( 'API layer rejected request: ' . $result->get_error_message() );
		}

		$body = $get_body();
		$this->assertSame( 'com.atproto.repo.applyWrites#create', $body['writes'][0]['$type'] );
	}

	/**
	 * Update comment issues an update when URI and TID are already stored.
	 */
	public function test_update_comment_updates_existing_record() {
		$post_id    = $this->seed_root_post();
		$user_id    = self::factory()->user->create();
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_approved' => '1',
				'user_id'          => $user_id,
			)
		);
		\update_comment_meta( $comment_id, Comment::META_TID, 'existingtid' );
		\update_comment_meta( $comment_id, Comment::META_URI, 'at://did:plc:test123/app.bsky.feed.post/existingtid' );

		$get_body = $this->stub_apply_writes(
			'at://did:plc:test123/app.bsky.feed.post/existingtid',
			'bafyupdated'
		);

		$result = Publisher::update_comment( \get_comment( $comment_id ) );
		\remove_all_filters( 'pre_http_request' );

		if ( \is_wp_error( $result ) ) {
			$this->markTestSkipped( 'API layer rejected request: ' . $result->get_error_message() );
		}

		$body = $get_body();
		$this->assertSame( 'com.atproto.repo.applyWrites#update', $body['writes'][0]['$type'] );
		$this->assertSame( 'existingtid', $body['writes'][0]['rkey'] );
	}

	/**
	 * Update comment still falls back to publish when a stale TID
	 * exists from a previous failed API call but no URI.
	 *
	 * This is the regression guard: keying off TID would infinite-loop
	 * an #update request for a record that never existed.
	 */
	public function test_update_comment_retries_create_when_tid_persisted_but_no_uri() {
		$post_id    = $this->seed_root_post();
		$user_id    = self::factory()->user->create();
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_approved' => '1',
				'user_id'          => $user_id,
			)
		);
		// Simulate a previous publish failure: TID persisted, URI absent.
		\update_comment_meta( $comment_id, Comment::META_TID, 'staletid' );

		$get_body = $this->stub_apply_writes(
			'at://did:plc:test123/app.bsky.feed.post/staletid',
			'bafyretry'
		);

		$result = Publisher::update_comment( \get_comment( $comment_id ) );
		\remove_all_filters( 'pre_http_request' );

		if ( \is_wp_error( $result ) ) {
			$this->markTestSkipped( 'API layer rejected request: ' . $result->get_error_message() );
		}

		$body = $get_body();
		$this->assertSame( 'com.atproto.repo.applyWrites#create', $body['writes'][0]['$type'] );
	}

	/**
	 * Delete comment errors when the comment was never published (no URI).
	 */
	public function test_delete_comment_errors_without_uri() {
		$post_id    = $this->seed_root_post();
		$user_id    = self::factory()->user->create();
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'user_id'         => $user_id,
			)
		);
		// Even with a stale TID, absent URI means nothing to delete.
		\update_comment_meta( $comment_id, Comment::META_TID, 'staletid' );

		$result = Publisher::delete_comment( \get_comment( $comment_id ) );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_not_published', $result->get_error_code() );
	}

	/**
	 * Delete-by-tid issues a delete write for a known TID.
	 */
	public function test_delete_comment_by_tid_issues_delete() {
		$get_body = $this->stub_apply_writes( '', '' );

		$result = Publisher::delete_comment_by_tid( 'goner' );
		\remove_all_filters( 'pre_http_request' );

		if ( \is_wp_error( $result ) ) {
			$this->markTestSkipped( 'API layer rejected request: ' . $result->get_error_message() );
		}

		$body = $get_body();
		$this->assertSame( 'com.atproto.repo.applyWrites#delete', $body['writes'][0]['$type'] );
		$this->assertSame( 'goner', $body['writes'][0]['rkey'] );
	}

	/**
	 * Delete-by-tid rejects an empty TID.
	 */
	public function test_delete_comment_by_tid_rejects_empty() {
		$result = Publisher::delete_comment_by_tid( '' );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_not_published', $result->get_error_code() );
	}

	/**
	 * Refuses to delete a reply minted under a different connected account,
	 * issues no write, and preserves the meta so a reconnect to the
	 * original account can still clean up.
	 */
	public function test_delete_comment_bails_on_did_mismatch() {
		$post_id    = $this->seed_root_post();
		$user_id    = self::factory()->user->create();
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_approved' => '1',
				'user_id'          => $user_id,
			)
		);
		\update_comment_meta( $comment_id, Comment::META_TID, 'reply-tid' );
		\update_comment_meta( $comment_id, Comment::META_URI, 'at://did:plc:old/app.bsky.feed.post/reply-tid' );
		\update_comment_meta( $comment_id, Comment::META_DID, 'did:plc:old' );

		$get_body = $this->stub_apply_writes( '', '' );
		$result   = Publisher::delete_comment( \get_comment( $comment_id ) );
		\remove_all_filters( 'pre_http_request' );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_did_mismatch', $result->get_error_code() );
		$this->assertNull( $get_body(), 'No applyWrites should be issued for a foreign-DID reply.' );
		$this->assertSame( 'reply-tid', \get_comment_meta( $comment_id, Comment::META_TID, true ) );
	}

	/**
	 * The TID-only delete path refuses a foreign origin DID and issues no write.
	 */
	public function test_delete_comment_by_tid_bails_on_did_mismatch() {
		$get_body = $this->stub_apply_writes( '', '' );
		$result   = Publisher::delete_comment_by_tid( 'goner', 'did:plc:old' );
		\remove_all_filters( 'pre_http_request' );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_did_mismatch', $result->get_error_code() );
		$this->assertNull( $get_body(), 'No applyWrites should be issued for a foreign-DID reply.' );
	}

	/**
	 * An origin DID matching the connected account does not block the delete.
	 */
	public function test_delete_comment_by_tid_proceeds_when_origin_matches() {
		$get_body = $this->stub_apply_writes( '', '' );
		$result   = Publisher::delete_comment_by_tid( 'goner', 'did:plc:test123' );
		\remove_all_filters( 'pre_http_request' );

		if ( \is_wp_error( $result ) ) {
			$this->markTestSkipped( 'API layer rejected request: ' . $result->get_error_message() );
		}

		$body = $get_body();
		$this->assertSame( 'goner', $body['writes'][0]['rkey'] );
	}

	/**
	 * Direct Publisher callers cannot bypass the global comment-publishing
	 * setting for create, update, or delete operations.
	 */
	public function test_comment_publisher_methods_return_disabled_error_without_writing() {
		$post_id    = self::factory()->post->create();
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		$comment    = \get_comment( $comment_id );

		\update_comment_meta( $comment_id, Comment::META_TID, 'reply-tid' );
		\update_comment_meta( $comment_id, Comment::META_URI, 'at://did:plc:test123/app.bsky.feed.post/reply-tid' );
		\update_option( 'atmosphere_publish_comments', '' );
		$this->register_capture( $post_id );

		$results = array(
			Publisher::publish_comment( $comment ),
			Publisher::update_comment( $comment ),
			Publisher::delete_comment( $comment ),
			Publisher::delete_comment_by_tid( 'reply-tid' ),
		);

		foreach ( $results as $result ) {
			$this->assertWPError( $result );
			$this->assertSame( 'atmosphere_comment_publishing_disabled', $result->get_error_code() );
		}

		$this->assertCount( 0, $this->captured_calls );
		$this->assertSame( 'reply-tid', \get_comment_meta( $comment_id, Comment::META_TID, true ) );
	}

	/**
	 * Publish-comment on API error writes no comment meta. A failed
	 * API call must not leave synthesized URI/CID/SOURCE_ID behind,
	 * because later update/delete/dedup paths key off those values.
	 */
	public function test_publish_comment_writes_no_meta_on_api_error() {
		$post_id    = $this->seed_root_post();
		$user_id    = self::factory()->user->create();
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_approved' => '1',
				'user_id'          => $user_id,
			)
		);

		// No stub — the bootstrap's auth layer returns WP_Error.
		$result = Publisher::publish_comment( \get_comment( $comment_id ) );

		$this->assertWPError( $result );
		$this->assertSame( '', \get_comment_meta( $comment_id, Comment::META_URI, true ) );
		$this->assertSame( '', \get_comment_meta( $comment_id, Comment::META_CID, true ) );
		$this->assertSame( '', \get_comment_meta( $comment_id, Reaction_Sync::META_SOURCE_ID, true ) );
	}

	/**
	 * Publish-comment on a 2xx response that omits results[0].uri
	 * returns atmosphere_missing_uri and does not write meta, rather
	 * than silently mirroring a locally-synthesized URI into the
	 * dedup key.
	 */
	public function test_publish_comment_errors_on_response_without_uri() {
		$post_id    = $this->seed_root_post();
		$user_id    = self::factory()->user->create();
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_approved' => '1',
				'user_id'          => $user_id,
			)
		);

		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) {
				if ( false !== \strpos( $url, 'applyWrites' ) ) {
					return array(
						'response' => array( 'code' => 200 ),
						'body'     => \wp_json_encode( array( 'results' => array( array() ) ) ),
					);
				}
				return $response;
			},
			5,
			3
		);

		$result = Publisher::publish_comment( \get_comment( $comment_id ) );
		\remove_all_filters( 'pre_http_request' );

		if ( \is_wp_error( $result ) && 'atmosphere_missing_uri' !== $result->get_error_code() ) {
			// Auth layer blocked before the stub — the assertion we
			// care about cannot run.
			$this->markTestSkipped( 'API layer rejected request before stub: ' . $result->get_error_code() );
		}

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_missing_uri', $result->get_error_code() );
		$this->assertSame( '', \get_comment_meta( $comment_id, Comment::META_URI, true ) );
		$this->assertSame( '', \get_comment_meta( $comment_id, Reaction_Sync::META_SOURCE_ID, true ) );
	}

	/**
	 * Update-comment on API error preserves the previously-stored
	 * URI/CID meta so subsequent retries see the record still exists.
	 */
	public function test_update_comment_preserves_meta_on_api_error() {
		$post_id    = $this->seed_root_post();
		$user_id    = self::factory()->user->create();
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_approved' => '1',
				'user_id'          => $user_id,
			)
		);
		\update_comment_meta( $comment_id, Comment::META_TID, 'existingtid' );
		\update_comment_meta( $comment_id, Comment::META_URI, 'at://did:plc:test123/app.bsky.feed.post/existingtid' );
		\update_comment_meta( $comment_id, Comment::META_CID, 'bafyexisting' );

		$result = Publisher::update_comment( \get_comment( $comment_id ) );

		$this->assertWPError( $result );
		$this->assertSame( 'existingtid', \get_comment_meta( $comment_id, Comment::META_TID, true ) );
		$this->assertSame( 'at://did:plc:test123/app.bsky.feed.post/existingtid', \get_comment_meta( $comment_id, Comment::META_URI, true ) );
		$this->assertSame( 'bafyexisting', \get_comment_meta( $comment_id, Comment::META_CID, true ) );
	}

	/**
	 * Delete-comment on API error preserves the meta so a later retry
	 * still targets the existing record instead of silently giving up.
	 */
	public function test_delete_comment_preserves_meta_on_api_error() {
		$post_id    = $this->seed_root_post();
		$user_id    = self::factory()->user->create();
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'user_id'         => $user_id,
			)
		);
		\update_comment_meta( $comment_id, Comment::META_TID, 'doomed' );
		\update_comment_meta( $comment_id, Comment::META_URI, 'at://did:plc:test123/app.bsky.feed.post/doomed' );
		\update_comment_meta( $comment_id, Comment::META_CID, 'bafydoomed' );

		$result = Publisher::delete_comment( \get_comment( $comment_id ) );

		$this->assertWPError( $result );
		$this->assertSame( 'doomed', \get_comment_meta( $comment_id, Comment::META_TID, true ) );
		$this->assertSame( 'at://did:plc:test123/app.bsky.feed.post/doomed', \get_comment_meta( $comment_id, Comment::META_URI, true ) );
		$this->assertSame( 'bafydoomed', \get_comment_meta( $comment_id, Comment::META_CID, true ) );
	}

	/**
	 * Generic Publisher::publish dispatches to publish_post for WP_Post.
	 */
	public function test_generic_publish_dispatches_post() {
		$post = self::factory()->post->create_and_get( array( 'post_status' => 'publish' ) );

		$captured_collections = array();
		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$captured_collections ) {
				if ( false !== \strpos( $url, 'applyWrites' ) ) {
					$body                 = \json_decode( $args['body'], true );
					$captured_collections = \array_column( $body['writes'] ?? array(), 'collection' );
				}
				return $response;
			},
			5,
			3
		);

		Publisher::publish( $post );
		\remove_all_filters( 'pre_http_request' );

		if ( empty( $captured_collections ) ) {
			$this->markTestSkipped( 'API layer rejected request before stub.' );
		}

		$this->assertContains( 'app.bsky.feed.post', $captured_collections );
		$this->assertContains( 'site.standard.document', $captured_collections );
	}

	/**
	 * Generic Publisher::publish dispatches to publish_comment for WP_Comment.
	 */
	public function test_generic_publish_dispatches_comment() {
		$post_id    = $this->seed_root_post();
		$user_id    = self::factory()->user->create();
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_approved' => '1',
				'user_id'          => $user_id,
			)
		);

		$captured_writes = null;
		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$captured_writes ) {
				if ( false !== \strpos( $url, 'applyWrites' ) ) {
					$body            = \json_decode( $args['body'], true );
					$captured_writes = $body['writes'] ?? array();
				}
				return $response;
			},
			5,
			3
		);

		Publisher::publish( \get_comment( $comment_id ) );
		\remove_all_filters( 'pre_http_request' );

		if ( null === $captured_writes ) {
			$this->markTestSkipped( 'API layer rejected request before stub.' );
		}

		// Comment publish produces a single app.bsky.feed.post create write.
		$this->assertCount( 1, $captured_writes );
		$this->assertSame( 'app.bsky.feed.post', $captured_writes[0]['collection'] );
	}

	/*
	 * -----------------------------------------------------------------
	 * Thread publish/update/delete flows (via atmosphere_pre_apply_writes).
	 * -----------------------------------------------------------------
	 */

	/**
	 * Default long-form path (link-card) issues exactly one applyWrites
	 * call with 2 creates, and `META_THREAD_RECORDS` is populated as a
	 * 1-entry array mirroring the root.
	 */
	public function test_publish_link_card_writes_single_atomic_applywrites() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_title'   => 'A Long-Form Post',
				'post_content' => 'Body.',
				'post_excerpt' => 'Teaser excerpt.',
			)
		);

		$this->fail_call_indexes = array();
		$this->register_capture( $post->ID );

		$result = Publisher::publish( $post );

		$this->assertIsArray( $result );
		$this->assertCount( 1, $this->captured_calls, 'link-card publish uses one applyWrites call.' );

		$writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 2, $writes );
		$this->assertSame( 'com.atproto.repo.applyWrites#create', $writes[0]['$type'] );
		$this->assertSame( 'app.bsky.feed.post', $writes[0]['collection'] );
		$this->assertSame( 'com.atproto.repo.applyWrites#create', $writes[1]['$type'] );
		$this->assertSame( 'site.standard.document', $writes[1]['collection'] );
		$this->assertArrayNotHasKey( 'bskyPostRef', $writes[1]['value'] );

		$doc_cid = CID::from_record( $writes[1]['value'] );
		$this->assertNotWPError( $doc_cid );

		$refs    = $writes[0]['value']['embed']['external']['associatedRefs'] ?? array();
		$doc_ref = null;
		foreach ( $refs as $ref ) {
			if ( false !== \strpos( $ref['uri'] ?? '', '/site.standard.document/' ) ) {
				$doc_ref = $ref;
				break;
			}
		}

		$this->assertIsArray( $doc_ref );
		$this->assertSame( $doc_cid, $doc_ref['cid'] );

		$thread_records = \get_post_meta( $post->ID, Post::META_THREAD_RECORDS, true );
		$this->assertIsArray( $thread_records );
		$this->assertCount( 1, $thread_records );
		$this->assertNotEmpty( $thread_records[0]['uri'] );
		$this->assertNotEmpty( $thread_records[0]['cid'] );
		$this->assertNotEmpty( $thread_records[0]['tid'] );

		$this->assertSame( $thread_records[0]['uri'], \get_post_meta( $post->ID, Post::META_URI, true ) );
		$this->assertSame( $thread_records[0]['tid'], \get_post_meta( $post->ID, Post::META_TID, true ) );
	}

	/**
	 * Teaser-thread writes root + doc atomically first, then the CTA
	 * reply as its own applyWrites call, with reply refs pointing at
	 * the root.
	 */
	public function test_publish_teaser_thread_writes_root_first_then_reply_sequentially() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_title'   => 'A Long-Form Post',
				'post_content' => 'Hi.',
				// Excerpt becomes the hook + body too short to form a
				// chunk → 2-entry `[ excerpt, CTA ]` default. Excerpt
				// is non-empty so the redundant-CTA collapse in
				// `build_long_form_records()` does not fire and the
				// publisher protocol assertions below stay at 2 records.
				'post_excerpt' => 'A curated standalone excerpt for the test fixture.',
			)
		);

		\add_filter( 'atmosphere_long_form_composition', fn() => 'teaser-thread' );

		$this->fail_call_indexes = array();
		$this->register_capture( $post->ID );

		$result = Publisher::publish( $post );

		$this->assertIsArray( $result );
		$this->assertCount( 2, $this->captured_calls );

		// Call 1: root + doc creates, no reply refs.
		$first_writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 2, $first_writes );
		$this->assertSame( 'com.atproto.repo.applyWrites#create', $first_writes[0]['$type'] );
		$this->assertSame( 'app.bsky.feed.post', $first_writes[0]['collection'] );
		$this->assertSame( 'site.standard.document', $first_writes[1]['collection'] );
		$this->assertArrayNotHasKey( 'reply', $first_writes[0]['value'] );
		$this->assertNotEmpty( $first_writes[0]['value']['createdAt'] );

		// Call 2: single reply create with reply refs pointing at root.
		$second_writes = $this->captured_calls[1]['writes'];
		$this->assertCount( 1, $second_writes );
		$this->assertSame( 'com.atproto.repo.applyWrites#create', $second_writes[0]['$type'] );
		$this->assertSame( 'app.bsky.feed.post', $second_writes[0]['collection'] );

		$reply = $second_writes[0]['value'];
		$this->assertArrayHasKey( 'reply', $reply );

		$root_response_uri = $this->captured_calls[0]['response']['results'][0]['uri'];
		$root_response_cid = $this->captured_calls[0]['response']['results'][0]['cid'];

		$this->assertSame( $root_response_uri, $reply['reply']['root']['uri'] );
		$this->assertSame( $root_response_cid, $reply['reply']['root']['cid'] );
		// 2-post thread: parent is the root.
		$this->assertSame( $root_response_uri, $reply['reply']['parent']['uri'] );
		$this->assertSame( $root_response_cid, $reply['reply']['parent']['cid'] );
	}

	/**
	 * After the root write succeeds but before the reply write runs,
	 * `META_THREAD_RECORDS` should be a 1-entry array — a crash-recovery
	 * anchor pointing at the already-written root.
	 */
	public function test_publish_teaser_thread_partial_meta_written_after_root() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_title'   => 'A Long-Form Post',
				'post_content' => 'Hi.',
				// Excerpt becomes the hook + body too short to form a
				// chunk → 2-entry `[ excerpt, CTA ]` default. Excerpt
				// is non-empty so the redundant-CTA collapse in
				// `build_long_form_records()` does not fire and the
				// publisher protocol assertions below stay at 2 records.
				'post_excerpt' => 'A curated standalone excerpt for the test fixture.',
			)
		);

		\add_filter( 'atmosphere_long_form_composition', fn() => 'teaser-thread' );

		$this->fail_call_indexes = array();
		$this->register_capture( $post->ID );

		Publisher::publish( $post );

		// Call 1 snapshot: taken before root write, meta should be empty / unset.
		$this->assertTrue( empty( $this->captured_calls[0]['meta_snapshot'] ) );

		// Call 2 snapshot: taken just before the reply write, root should
		// be already persisted.
		$call2_snapshot = $this->captured_calls[1]['meta_snapshot'];
		$this->assertIsArray( $call2_snapshot );
		$this->assertCount( 1, $call2_snapshot );
		$this->assertNotEmpty( $call2_snapshot[0]['uri'] );
	}

	/**
	 * On happy-path thread publish, META_THREAD_RECORDS is an ordered
	 * 2-entry array (root, reply) and the legacy single-record meta
	 * mirrors the root.
	 */
	public function test_publish_teaser_thread_final_meta_has_ordered_triples() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_title'   => 'A Long-Form Post',
				'post_content' => 'Hi.',
				// Excerpt becomes the hook + body too short to form a
				// chunk → 2-entry `[ excerpt, CTA ]` default. Excerpt
				// is non-empty so the redundant-CTA collapse in
				// `build_long_form_records()` does not fire and the
				// publisher protocol assertions below stay at 2 records.
				'post_excerpt' => 'A curated standalone excerpt for the test fixture.',
			)
		);

		\add_filter( 'atmosphere_long_form_composition', fn() => 'teaser-thread' );

		$this->fail_call_indexes = array();
		$this->register_capture( $post->ID );

		Publisher::publish( $post );

		$thread_records = \get_post_meta( $post->ID, Post::META_THREAD_RECORDS, true );
		$this->assertIsArray( $thread_records );
		$this->assertCount( 2, $thread_records );

		foreach ( $thread_records as $record ) {
			$this->assertNotEmpty( $record['uri'] );
			$this->assertNotEmpty( $record['cid'] );
			$this->assertNotEmpty( $record['tid'] );
		}

		// Single-record meta mirrors the root.
		$this->assertSame( $thread_records[0]['uri'], \get_post_meta( $post->ID, Post::META_URI, true ) );
		$this->assertSame( $thread_records[0]['tid'], \get_post_meta( $post->ID, Post::META_TID, true ) );
		$this->assertSame( $thread_records[0]['cid'], \get_post_meta( $post->ID, Post::META_CID, true ) );

		// Flat URI index carries every record URI so reaction sync
		// can resolve reply URIs back to this post.
		$indexed = \get_post_meta( $post->ID, Post::META_URI_INDEX, false );
		$this->assertIsArray( $indexed );
		$this->assertCount( 2, $indexed );
		$this->assertContains( $thread_records[0]['uri'], $indexed );
		$this->assertContains( $thread_records[1]['uri'], $indexed );
	}

	/**
	 * A successful publish clears the legacy `META_DOC_REF_PENDING`
	 * marker left by versions that tried to update the document after
	 * publishing the Bluesky record.
	 */
	public function test_publish_clears_legacy_doc_ref_pending_marker() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_title'   => 'A Long-Form Post',
				'post_content' => 'Body.',
				'post_excerpt' => 'Teaser excerpt.',
			)
		);

		// Pretend a previous publish persisted a pending marker.
		\update_post_meta(
			$post->ID,
			Post::META_DOC_REF_PENDING,
			array(
				'stamp'   => '2026-04-28T00:00:00.000Z',
				'code'    => 'atmosphere_doc_ref_failed',
				'message' => 'previous failure',
			)
		);

		$this->fail_call_indexes = array();
		$this->register_capture( $post->ID );

		$result = Publisher::publish( $post );

		$this->assertIsArray( $result );
		$this->assertSame( '', \get_post_meta( $post->ID, Post::META_DOC_REF_PENDING, true ) );
	}

	/**
	 * When the reply write fails, issue compensating deletes for the
	 * (possibly committed) reply, the root, and the doc, clear every
	 * meta key, and return the original WP_Error.
	 *
	 * The reply rkey is generated locally before the create, so even
	 * when the WP_Error is genuinely "never committed" the delete still
	 * has the correct rkey to target — and when the failure is actually
	 * an ambiguous "PDS committed but response failed", that rkey is
	 * the only handle on the live record. Including it in rollback
	 * closes the gap where rollback used to leave a live reply
	 * untracked in META_THREAD_RECORDS.
	 */
	public function test_publish_teaser_thread_rollback_on_second_write_failure() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_title'   => 'A Long-Form Post',
				'post_content' => 'Hi.',
				// Excerpt becomes the hook + body too short to form a
				// chunk → 2-entry `[ excerpt, CTA ]` default. Excerpt
				// is non-empty so the redundant-CTA collapse in
				// `build_long_form_records()` does not fire and the
				// publisher protocol assertions below stay at 2 records.
				'post_excerpt' => 'A curated standalone excerpt for the test fixture.',
			)
		);

		\add_filter( 'atmosphere_long_form_composition', fn() => 'teaser-thread' );

		// Fail call #2 (the reply create). Rollback call #3 succeeds.
		$this->fail_call_indexes = array(
			2 => new \WP_Error( 'atmosphere_reply_failed', 'Reply write failed.' ),
		);
		$this->register_capture( $post->ID );

		// Capture the reply rkey from the (failed) create write so we can
		// assert it appears in the rollback batch.
		$result = Publisher::publish( $post );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_reply_failed', $result->get_error_code() );

		// 3 calls total: root+doc create, reply create (fail), rollback deletes.
		$this->assertCount( 3, $this->captured_calls );

		$failed_reply_rkey = $this->captured_calls[1]['writes'][0]['rkey'];
		$this->assertNotEmpty( $failed_reply_rkey );

		$rollback_writes = $this->captured_calls[2]['writes'];

		// Rollback deletes the (ambiguous) reply first, then the root,
		// then the doc — tail-first traversal over thread_records with
		// the failed-reply triple appended.
		$this->assertCount( 3, $rollback_writes );
		$this->assertSame( 'com.atproto.repo.applyWrites#delete', $rollback_writes[0]['$type'] );
		$this->assertSame( 'app.bsky.feed.post', $rollback_writes[0]['collection'] );
		$this->assertSame( $failed_reply_rkey, $rollback_writes[0]['rkey'] );
		$this->assertSame( 'com.atproto.repo.applyWrites#delete', $rollback_writes[1]['$type'] );
		$this->assertSame( 'app.bsky.feed.post', $rollback_writes[1]['collection'] );
		$this->assertSame( 'com.atproto.repo.applyWrites#delete', $rollback_writes[2]['$type'] );
		$this->assertSame( 'site.standard.document', $rollback_writes[2]['collection'] );

		// Root TID is the second delete (after the ambiguous reply).
		$root_rkey = $rollback_writes[1]['rkey'];
		$this->assertNotEmpty( $root_rkey );

		// Meta fully cleared.
		$this->assertSame( '', \get_post_meta( $post->ID, Post::META_THREAD_RECORDS, true ) );
		$this->assertSame( '', \get_post_meta( $post->ID, Post::META_URI, true ) );
		$this->assertSame( '', \get_post_meta( $post->ID, Post::META_TID, true ) );
		$this->assertSame( '', \get_post_meta( $post->ID, Post::META_CID, true ) );
	}

	/**
	 * A gated thread that fails mid-publish must delete its threadgate too.
	 *
	 * The threadgate rides in the root batch and shares the root rkey, so a
	 * rollback that removes the root but leaves the threadgate would strand a
	 * live record on the PDS pointing at a deleted post.
	 */
	public function test_publish_teaser_thread_rollback_deletes_threadgate() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_title'   => 'A Long-Form Post',
				'post_content' => 'Hi.',
				'post_excerpt' => 'A curated standalone excerpt for the test fixture.',
			)
		);
		\update_post_meta(
			$post->ID,
			Threadgate::META_RESTRICTION,
			array( Threadgate::AUDIENCE_FOLLOWING )
		);
		$this->stub_threadgate_read( $this->threadgate_absent() );

		\add_filter( 'atmosphere_long_form_composition', fn() => 'teaser-thread' );

		// Fail the reply create; rollback succeeds.
		$this->fail_call_indexes = array(
			2 => new \WP_Error( 'atmosphere_reply_failed', 'Reply write failed.' ),
		);
		$this->register_capture( $post->ID );

		$result = Publisher::publish( $post );
		$this->assertWPError( $result );

		// The root batch carried post + doc + threadgate.
		$root_writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 3, $root_writes );
		$this->assertSame( 'app.bsky.feed.threadgate', $root_writes[2]['collection'] );
		$root_rkey = $root_writes[0]['rkey'];

		// Rollback deletes the reply, root, doc, AND the threadgate — at the
		// shared root rkey.
		$rollback_writes    = $this->captured_calls[2]['writes'];
		$threadgate_deletes = \array_values(
			\array_filter(
				$rollback_writes,
				static fn( $w ) => 'app.bsky.feed.threadgate' === $w['collection']
			)
		);
		$this->assertCount( 1, $threadgate_deletes, 'Rollback must delete the threadgate.' );
		$this->assertSame( 'com.atproto.repo.applyWrites#delete', $threadgate_deletes[0]['$type'] );
		$this->assertSame( $root_rkey, $threadgate_deletes[0]['rkey'] );
	}

	/**
	 * When both the reply write AND the rollback fail, the returned
	 * WP_Error wraps both errors and carries `partial_records` data for
	 * manual cleanup.
	 */
	public function test_publish_teaser_thread_rollback_failing_surfaces_partial_state() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_title'   => 'A Long-Form Post',
				'post_content' => 'Hi.',
				// Excerpt becomes the hook + body too short to form a
				// chunk → 2-entry `[ excerpt, CTA ]` default. Excerpt
				// is non-empty so the redundant-CTA collapse in
				// `build_long_form_records()` does not fire and the
				// publisher protocol assertions below stay at 2 records.
				'post_excerpt' => 'A curated standalone excerpt for the test fixture.',
			)
		);

		\add_filter( 'atmosphere_long_form_composition', fn() => 'teaser-thread' );

		$this->fail_call_indexes = array(
			2 => new \WP_Error( 'atmosphere_reply_failed', 'Reply write failed.' ),
			3 => new \WP_Error( 'atmosphere_rollback_pds', 'Rollback PDS error.' ),
		);
		$this->register_capture( $post->ID );

		$result = Publisher::publish( $post );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_thread_rollback_failed', $result->get_error_code() );

		$data = $result->get_error_data();
		$this->assertIsArray( $data );
		$this->assertArrayHasKey( 'partial_records', $data );
		$this->assertIsArray( $data['partial_records'] );
		// Root + ambiguous failed-reply (rkey known, commit state unknown).
		$this->assertCount( 2, $data['partial_records'] );
		$this->assertArrayHasKey( 'original_error', $data );
		$this->assertArrayHasKey( 'rollback_error', $data );

		// Orphan manifest is persisted to post meta so it outlives the cron closure.
		$orphans = \get_post_meta( $post->ID, Post::META_ORPHAN_RECORDS, true );
		$this->assertIsArray( $orphans );
		$this->assertCount( 1, $orphans );
		$this->assertSame( $data['partial_records'], $orphans[0]['bsky_records'] );
		$this->assertArrayHasKey( 'stamp', $orphans[0] );
		$this->assertNotEmpty( $orphans[0]['doc_rkey'] );
		$this->assertSame( 'Reply write failed.', $orphans[0]['original_error'] );
		$this->assertSame( 'Rollback PDS error.', $orphans[0]['rollback_error'] );
	}

	/**
	 * Update with stored single-record + single-record composition uses
	 * applyWrites#update in place rather than delete + republish.
	 */
	public function test_update_link_card_unchanged_single_post_uses_in_place_applywrites_update() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_title'   => 'A Long-Form Post',
				'post_content' => 'Body.',
				'post_excerpt' => 'Teaser excerpt.',
			)
		);

		// Seed META_THREAD_RECORDS with a 1-entry stored root + legacy mirrors.
		$root_uri = 'at://did:plc:test123/app.bsky.feed.post/stored-rkey-1';
		\update_post_meta(
			$post->ID,
			Post::META_THREAD_RECORDS,
			array(
				array(
					'uri' => $root_uri,
					'cid' => 'bafyreibstored',
					'tid' => 'stored-rkey-1',
				),
			)
		);
		\update_post_meta( $post->ID, Post::META_URI, $root_uri );
		\update_post_meta( $post->ID, Post::META_TID, 'stored-rkey-1' );
		\update_post_meta( $post->ID, Post::META_CID, 'bafyreibstored' );
		\update_post_meta( $post->ID, Document::META_URI, 'at://did:plc:test123/site.standard.document/doc-rkey-1' );
		\update_post_meta( $post->ID, Document::META_TID, 'doc-rkey-1' );
		\update_post_meta( $post->ID, Document::META_CID, 'bafyreibstaledoc' );

		$this->fail_call_indexes = array();
		$this->register_capture( $post->ID );

		$result = Publisher::update( $post );

		$this->assertIsArray( $result );
		$this->assertCount( 1, $this->captured_calls, 'single-record update uses one applyWrites.' );

		$writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 2, $writes );
		$this->assertSame( 'com.atproto.repo.applyWrites#update', $writes[0]['$type'] );
		$this->assertSame( 'stored-rkey-1', $writes[0]['rkey'] );
		$this->assertSame( 'com.atproto.repo.applyWrites#update', $writes[1]['$type'] );
		$this->assertSame( 'doc-rkey-1', $writes[1]['rkey'] );
		$this->assertArrayNotHasKey( 'bskyPostRef', $writes[1]['value'] );

		$doc_cid = CID::from_record( $writes[1]['value'] );
		$this->assertNotWPError( $doc_cid );

		$refs    = $writes[0]['value']['embed']['external']['associatedRefs'] ?? array();
		$doc_ref = null;
		foreach ( $refs as $ref ) {
			if ( false !== \strpos( $ref['uri'] ?? '', '/site.standard.document/' ) ) {
				$doc_ref = $ref;
				break;
			}
		}

		$this->assertIsArray( $doc_ref );
		$this->assertSame( $doc_cid, $doc_ref['cid'] );
		$this->assertNotSame( 'bafyreibstaledoc', $doc_ref['cid'] );
	}

	/**
	 * If the current document payload cannot be locally encoded, update
	 * must not fall back to advertising the previous document CID.
	 */
	public function test_update_suppresses_document_ref_when_doc_cid_precompute_fails() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_title'   => 'A Long-Form Post',
				'post_content' => 'Body.',
				'post_excerpt' => 'Teaser excerpt.',
			)
		);

		$root_uri = 'at://did:plc:test123/app.bsky.feed.post/stored-rkey-1';
		\update_post_meta(
			$post->ID,
			Post::META_THREAD_RECORDS,
			array(
				array(
					'uri' => $root_uri,
					'cid' => 'bafyreibstored',
					'tid' => 'stored-rkey-1',
				),
			)
		);
		\update_post_meta( $post->ID, Post::META_URI, $root_uri );
		\update_post_meta( $post->ID, Post::META_TID, 'stored-rkey-1' );
		\update_post_meta( $post->ID, Post::META_CID, 'bafyreibstored' );
		\update_post_meta( $post->ID, Document::META_URI, 'at://did:plc:test123/site.standard.document/doc-rkey-1' );
		\update_post_meta( $post->ID, Document::META_TID, 'doc-rkey-1' );
		\update_post_meta( $post->ID, Document::META_CID, 'bafyreibstaledoc' );

		\add_filter(
			'atmosphere_transform_document',
			static function ( array $record ): array {
				$record['unsupported'] = new \stdClass();
				return $record;
			}
		);

		$this->fail_call_indexes = array();
		$this->register_capture( $post->ID );

		$result = Publisher::update( $post );

		$this->assertIsArray( $result );

		$writes = $this->captured_calls[0]['writes'];
		$this->assertArrayHasKey( 'unsupported', $writes[1]['value'] );
		$this->assertArrayNotHasKey( 'associatedRefs', $writes[0]['value']['embed']['external'] );
	}

	/**
	 * Update of a 2-post thread → 2-post thread uses in-place
	 * applyWrites#update for every record, preserving TIDs and URIs,
	 * and refreshes META_THREAD_RECORDS with the response CIDs.
	 */
	public function test_update_thread_in_place_when_record_counts_match() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_title'   => 'A Long-Form Post',
				'post_content' => 'Hi.',
				// Excerpt becomes the hook + body too short to form a
				// chunk → 2-entry `[ excerpt, CTA ]` default. Excerpt
				// is non-empty so the redundant-CTA collapse in
				// `build_long_form_records()` does not fire and the
				// new record count matches the stored 2-entry meta
				// below for an in-place update.
				'post_excerpt' => 'A curated standalone excerpt for the test fixture.',
			)
		);

		$stored = array(
			array(
				'uri' => 'at://did:plc:test123/app.bsky.feed.post/t-root',
				'cid' => 'bafyreibroot-old',
				'tid' => 't-root',
			),
			array(
				'uri' => 'at://did:plc:test123/app.bsky.feed.post/t-reply',
				'cid' => 'bafyreibreply-old',
				'tid' => 't-reply',
			),
		);
		\update_post_meta( $post->ID, Post::META_THREAD_RECORDS, $stored );
		\update_post_meta( $post->ID, Post::META_URI, $stored[0]['uri'] );
		\update_post_meta( $post->ID, Post::META_TID, 't-root' );
		\update_post_meta( $post->ID, Post::META_CID, 'bafyreibroot-old' );
		\update_post_meta( $post->ID, Document::META_URI, 'at://did:plc:test123/site.standard.document/doc-rkey-1' );
		\update_post_meta( $post->ID, Document::META_TID, 'doc-rkey-1' );

		\add_filter( 'atmosphere_long_form_composition', fn() => 'teaser-thread' );

		$this->fail_call_indexes = array();
		$this->register_capture( $post->ID );

		$result = Publisher::update( $post );

		$this->assertIsArray( $result );
		$this->assertCount( 1, $this->captured_calls, 'in-place thread update uses one applyWrites.' );

		$writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 3, $writes, '2 bsky updates + 1 doc update.' );

		$this->assertSame( 'com.atproto.repo.applyWrites#update', $writes[0]['$type'] );
		$this->assertSame( 'app.bsky.feed.post', $writes[0]['collection'] );
		$this->assertSame( 't-root', $writes[0]['rkey'] );
		$this->assertArrayNotHasKey( 'reply', $writes[0]['value'] );

		$this->assertSame( 'com.atproto.repo.applyWrites#update', $writes[1]['$type'] );
		$this->assertSame( 't-reply', $writes[1]['rkey'] );
		$this->assertArrayHasKey( 'reply', $writes[1]['value'] );
		$this->assertSame( $stored[0]['uri'], $writes[1]['value']['reply']['root']['uri'] );
		$this->assertSame( $stored[0]['cid'], $writes[1]['value']['reply']['root']['cid'] );

		$this->assertSame( 'site.standard.document', $writes[2]['collection'] );
		$this->assertSame( 'doc-rkey-1', $writes[2]['rkey'] );

		// Thread meta was refreshed with the response CIDs; URIs and TIDs preserved.
		$refreshed = \get_post_meta( $post->ID, Post::META_THREAD_RECORDS, true );
		$this->assertIsArray( $refreshed );
		$this->assertCount( 2, $refreshed );
		$this->assertSame( $stored[0]['uri'], $refreshed[0]['uri'] );
		$this->assertSame( 't-root', $refreshed[0]['tid'] );
		$this->assertNotSame( 'bafyreibroot-old', $refreshed[0]['cid'], 'Root CID should refresh to the response cid.' );
		$this->assertSame( $stored[1]['uri'], $refreshed[1]['uri'] );
		$this->assertSame( 't-reply', $refreshed[1]['tid'] );
	}

	/**
	 * Backward-compat at the publisher level: a post that was published
	 * BEFORE the redundant-CTA collapse landed has 2 stored thread
	 * records for content (short body, empty excerpt) that would, on a
	 * fresh publish today, collapse to a single record. Without the
	 * `\count(\$stored)` hint passed from `update_post()` to
	 * `build_long_form_records()`, the new shape would be 1 record vs.
	 * the stored 2, the count mismatch would fall through to
	 * `rewrite_thread()`, the original root URI would be deleted, and
	 * every external Bluesky reply / like / repost would be orphaned.
	 *
	 * This test pins the end-to-end path: short-body fixture + 2 stored
	 * records + teaser-thread strategy → in-place update via a single
	 * `applyWrites` (2 bsky updates + 1 doc update), URIs preserved.
	 */
	public function test_update_thread_short_body_in_place_when_stored_two_records() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_title'   => 'A Long-Form Post',
				// Short body + empty excerpt = exactly the shape that
				// would trip the redundant-CTA collapse on a fresh
				// publish. Backward-compat must keep it at 2 records.
				'post_content' => 'A short note that absorbs into the hook.',
				'post_excerpt' => '',
			)
		);

		$stored = array(
			array(
				'uri' => 'at://did:plc:test123/app.bsky.feed.post/legacy-root',
				'cid' => 'bafyreiblegacy-root',
				'tid' => 'legacy-root',
			),
			array(
				'uri' => 'at://did:plc:test123/app.bsky.feed.post/legacy-cta',
				'cid' => 'bafyreiblegacy-cta',
				'tid' => 'legacy-cta',
			),
		);
		\update_post_meta( $post->ID, Post::META_THREAD_RECORDS, $stored );
		\update_post_meta( $post->ID, Post::META_URI, $stored[0]['uri'] );
		\update_post_meta( $post->ID, Post::META_TID, 'legacy-root' );
		\update_post_meta( $post->ID, Post::META_CID, 'bafyreiblegacy-root' );
		\update_post_meta( $post->ID, Document::META_URI, 'at://did:plc:test123/site.standard.document/legacy-doc' );
		\update_post_meta( $post->ID, Document::META_TID, 'legacy-doc' );

		\add_filter( 'atmosphere_long_form_composition', fn() => 'teaser-thread' );

		$this->fail_call_indexes = array();
		$this->register_capture( $post->ID );

		$result = Publisher::update( $post );

		$this->assertIsArray( $result );
		$this->assertCount(
			1,
			$this->captured_calls,
			'In-place update must be a single atomic applyWrites — not delete + republish.'
		);

		$writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 3, $writes, '2 bsky updates (root + reply) + 1 doc update.' );

		// Each bsky write must be an `update`, not a `delete` or `create`,
		// reusing the legacy TIDs (URIs preserved on the network side).
		$this->assertSame( 'com.atproto.repo.applyWrites#update', $writes[0]['$type'] );
		$this->assertSame( 'legacy-root', $writes[0]['rkey'] );
		$this->assertSame( 'com.atproto.repo.applyWrites#update', $writes[1]['$type'] );
		$this->assertSame( 'legacy-cta', $writes[1]['rkey'] );
		$this->assertSame( 'site.standard.document', $writes[2]['collection'] );

		// Persisted URIs are unchanged — no rewrite would have orphaned
		// the external Bluesky engagement attached to legacy-root.
		$this->assertSame( $stored[0]['uri'], \get_post_meta( $post->ID, Post::META_URI, true ) );
		$this->assertSame( 'legacy-root', \get_post_meta( $post->ID, Post::META_TID, true ) );
	}

	/**
	 * Update with a stored 1-entry link-card but a teaser-thread composition
	 * deletes the old record + doc atomically, then publishes fresh.
	 */
	public function test_update_thread_rewrites_on_strategy_change() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_title'   => 'A Long-Form Post',
				'post_content' => 'Hi.',
				// Excerpt becomes the hook + body too short to form a
				// chunk → 2-entry `[ excerpt, CTA ]` default. Excerpt
				// is non-empty so the redundant-CTA collapse in
				// `build_long_form_records()` does not fire and the
				// post-rewrite assertions below stay at 2 records.
				'post_excerpt' => 'A curated standalone excerpt for the test fixture.',
			)
		);

		$root_uri = 'at://did:plc:test123/app.bsky.feed.post/stored-rkey-1';
		\update_post_meta(
			$post->ID,
			Post::META_THREAD_RECORDS,
			array(
				array(
					'uri' => $root_uri,
					'cid' => 'bafyreibstored',
					'tid' => 'stored-rkey-1',
				),
			)
		);
		\update_post_meta( $post->ID, Post::META_URI, $root_uri );
		\update_post_meta( $post->ID, Post::META_TID, 'stored-rkey-1' );
		\update_post_meta( $post->ID, Post::META_CID, 'bafyreibstored' );
		\update_post_meta( $post->ID, Document::META_URI, 'at://did:plc:test123/site.standard.document/doc-rkey-1' );
		\update_post_meta( $post->ID, Document::META_TID, 'doc-rkey-1' );

		\add_filter( 'atmosphere_long_form_composition', fn() => 'teaser-thread' );

		$this->fail_call_indexes = array();
		$this->register_capture( $post->ID );

		$result = Publisher::update( $post );

		$this->assertIsArray( $result );

		// Call 1: delete old (1 bsky + 1 doc).
		$this->assertCount( 3, $this->captured_calls );
		$delete_writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 2, $delete_writes );
		$this->assertSame( 'com.atproto.repo.applyWrites#delete', $delete_writes[0]['$type'] );
		$this->assertSame( 'stored-rkey-1', $delete_writes[0]['rkey'] );
		$this->assertSame( 'com.atproto.repo.applyWrites#delete', $delete_writes[1]['$type'] );
		$this->assertSame( 'doc-rkey-1', $delete_writes[1]['rkey'] );

		// Call 2: fresh publish — root + doc creates.
		$publish_root_writes = $this->captured_calls[1]['writes'];
		$this->assertCount( 2, $publish_root_writes );
		$this->assertSame( 'com.atproto.repo.applyWrites#create', $publish_root_writes[0]['$type'] );

		// Call 3: reply create.
		$reply_writes = $this->captured_calls[2]['writes'];
		$this->assertCount( 1, $reply_writes );
		$this->assertSame( 'com.atproto.repo.applyWrites#create', $reply_writes[0]['$type'] );

		$thread_records = \get_post_meta( $post->ID, Post::META_THREAD_RECORDS, true );
		$this->assertIsArray( $thread_records );
		$this->assertCount( 2, $thread_records );
	}

	/**
	 * With a teaser-thread composition, an overflowing untitled post that
	 * is stored as one record stays one record when its images are
	 * decorative, and still becomes a thread when it has no images.
	 *
	 * @dataProvider provide_overflowing_posts
	 *
	 * @param bool $decorative Whether the post has a decorative image.
	 */
	public function test_update_keeps_single_post_with_only_decorative_images( bool $decorative ) {
		$attachment_id = self::factory()->attachment->create_object(
			array(
				'file'           => 'ornament.jpg',
				'post_mime_type' => 'image/jpeg',
			)
		);
		$image         = \sprintf(
			'<!-- wp:image {"id":%1$d,"isDecorative":true} --><figure class="wp-block-image"><img src="https://example.com/ornament.jpg" alt="" class="wp-image-%1$d" role="none"/></figure><!-- /wp:image -->',
			$attachment_id
		);
		$post          = self::factory()->post->create_and_get(
			array(
				'post_title'   => '',
				'post_excerpt' => '',
				'post_content' => '<!-- wp:paragraph --><p>' . \str_repeat( 'One more sentence for the caption. ', 30 ) . '</p><!-- /wp:paragraph -->' . ( $decorative ? $image : '' ),
			)
		);

		$root_uri = 'at://did:plc:test123/app.bsky.feed.post/stored-rkey-1';
		\update_post_meta(
			$post->ID,
			Post::META_THREAD_RECORDS,
			array(
				array(
					'uri' => $root_uri,
					'cid' => 'bafyreibstored',
					'tid' => 'stored-rkey-1',
				),
			)
		);
		\update_post_meta( $post->ID, Post::META_URI, $root_uri );
		\update_post_meta( $post->ID, Post::META_TID, 'stored-rkey-1' );
		\update_post_meta( $post->ID, Post::META_CID, 'bafyreibstored' );
		\update_post_meta( $post->ID, Document::META_URI, 'at://did:plc:test123/site.standard.document/doc-rkey-1' );
		\update_post_meta( $post->ID, Document::META_TID, 'doc-rkey-1' );

		\add_filter( 'atmosphere_long_form_composition', fn() => 'teaser-thread' );

		$this->assertGreaterThan( 1, \count( ( new Post( $post ) )->build_long_form_records() ), 'A new post is still published as a thread.' );

		$this->register_capture( $post->ID );
		$this->assertIsArray( Publisher::update( $post ) );

		$writes = $this->captured_calls[0]['writes'];

		if ( ! $decorative ) {
			$this->assertSame( 'com.atproto.repo.applyWrites#delete', $writes[0]['$type'] );
			return;
		}

		$this->assertCount( 1, $this->captured_calls );
		$this->assertSame(
			array( 'com.atproto.repo.applyWrites#update', 'com.atproto.repo.applyWrites#update' ),
			\array_column( $writes, '$type' )
		);
		$this->assertSame( array( 'stored-rkey-1', 'doc-rkey-1' ), \array_column( $writes, 'rkey' ) );
		$this->assertSame( 'app.bsky.embed.external', $writes[0]['value']['embed']['$type'] );
		$this->assertSame( $root_uri, \get_post_meta( $post->ID, Post::META_URI, true ) );
	}

	/**
	 * Overflowing posts with and without a decorative image.
	 *
	 * @return array<string, array{0: bool}>
	 */
	public static function provide_overflowing_posts(): array {
		return array(
			'decorative image' => array( true ),
			'no image'         => array( false ),
		);
	}

	/**
	 * When rewrite_thread deletes the old records successfully but the
	 * subsequent republish fails, the pre-delete manifest is persisted
	 * to META_ORPHAN_RECORDS (phase=rewrite) so operators can audit
	 * what was lost. Meta is cleared so the next retry self-heals via
	 * publish().
	 */
	public function test_rewrite_thread_persists_manifest_on_republish_failure() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_title'   => 'A Long-Form Post',
				'post_content' => 'Body content.',
				'post_excerpt' => 'Teaser excerpt.',
			)
		);

		$root_uri = 'at://did:plc:test123/app.bsky.feed.post/stored-rkey-1';
		\update_post_meta(
			$post->ID,
			Post::META_THREAD_RECORDS,
			array(
				array(
					'uri' => $root_uri,
					'cid' => 'bafyreibstored',
					'tid' => 'stored-rkey-1',
				),
			)
		);
		\update_post_meta( $post->ID, Post::META_URI, $root_uri );
		\update_post_meta( $post->ID, Post::META_TID, 'stored-rkey-1' );
		\update_post_meta( $post->ID, Post::META_CID, 'bafyreibstored' );
		\update_post_meta( $post->ID, Document::META_URI, 'at://did:plc:test123/site.standard.document/doc-rkey-1' );
		\update_post_meta( $post->ID, Document::META_TID, 'doc-rkey-1' );

		// Force a strategy change (1-entry stored → 2-entry new).
		\add_filter( 'atmosphere_long_form_composition', fn() => 'teaser-thread' );

		// Call 1 (the delete batch) succeeds, call 2 (the republish
		// create of root + doc) fails.
		$this->fail_call_indexes = array(
			2 => new \WP_Error( 'atmosphere_republish_failed', 'Republish PDS error.' ),
		);
		$this->register_capture( $post->ID );

		$result = \Atmosphere\Publisher::update( $post );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_republish_failed', $result->get_error_code() );

		// Active-record meta cleared so a retry self-heals. A fresh TID
		// may have been reserved by the failed publish's get_rkey() — that's
		// a harmless ghost; stored_thread_records's legacy fallback ignores
		// bare TIDs without a URI so the retry goes through publish() and
		// reuses the reserved TID.
		$this->assertSame( '', \get_post_meta( $post->ID, Post::META_THREAD_RECORDS, true ) );
		$this->assertSame( '', \get_post_meta( $post->ID, Post::META_URI, true ) );
		$this->assertSame( '', \get_post_meta( $post->ID, Post::META_CID, true ) );

		// Manifest persisted for operator visibility.
		$orphans = \get_post_meta( $post->ID, Post::META_ORPHAN_RECORDS, true );
		$this->assertIsArray( $orphans );
		$this->assertCount( 1, $orphans );
		$this->assertSame( 'rewrite', $orphans[0]['phase'] );
		$this->assertSame( 'doc-rkey-1', $orphans[0]['deleted_doc'] );
		$this->assertSame( 'Republish PDS error.', $orphans[0]['publish_error'] );
		$this->assertCount( 1, $orphans[0]['deleted_bsky'] );
		$this->assertSame( 'stored-rkey-1', $orphans[0]['deleted_bsky'][0]['tid'] );
	}

	/**
	 * When bsky records exist but the document URI is missing (an
	 * anomalous partial state), update() deletes the orphan bsky records
	 * via rewrite_thread with an empty doc_tid before republishing
	 * fresh. Previously this branch called publish() directly, which
	 * reused existing TIDs and triggered "already exists" on the PDS.
	 */
	public function test_update_partial_state_missing_doc_uri_rewrites() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_title'   => 'A Long-Form Post',
				'post_content' => 'Body.',
				'post_excerpt' => 'Teaser excerpt.',
			)
		);

		$root_uri = 'at://did:plc:test123/app.bsky.feed.post/stored-rkey-1';
		\update_post_meta(
			$post->ID,
			Post::META_THREAD_RECORDS,
			array(
				array(
					'uri' => $root_uri,
					'cid' => 'bafyreibstored',
					'tid' => 'stored-rkey-1',
				),
			)
		);
		\update_post_meta( $post->ID, Post::META_URI, $root_uri );
		\update_post_meta( $post->ID, Post::META_TID, 'stored-rkey-1' );
		// Deliberately no Document::META_URI or META_TID.

		$this->fail_call_indexes = array();
		$this->register_capture( $post->ID );

		$result = \Atmosphere\Publisher::update( $post );

		$this->assertIsArray( $result );
		$this->assertGreaterThanOrEqual( 2, \count( $this->captured_calls ) );

		// First batch: delete the orphan bsky record, no doc delete.
		$delete_writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 1, $delete_writes );
		$this->assertSame( 'com.atproto.repo.applyWrites#delete', $delete_writes[0]['$type'] );
		$this->assertSame( 'app.bsky.feed.post', $delete_writes[0]['collection'] );
		$this->assertSame( 'stored-rkey-1', $delete_writes[0]['rkey'] );

		// Second batch: fresh publish with newly-generated TIDs
		// (not the stale stored-rkey-1).
		$publish_writes = $this->captured_calls[1]['writes'];
		$this->assertSame( 'com.atproto.repo.applyWrites#create', $publish_writes[0]['$type'] );
		$this->assertNotSame( 'stored-rkey-1', $publish_writes[0]['rkey'] );
	}

	/**
	 * Deleting a thread-published post issues one atomic applyWrites with
	 * every bsky delete + the doc delete, then clears all meta.
	 */
	public function test_delete_thread_removes_all_records() {
		$post = self::factory()->post->create_and_get();

		$thread = array(
			array(
				'uri' => 'at://did:plc:test123/app.bsky.feed.post/t-root',
				'cid' => 'bafyreibroot',
				'tid' => 't-root',
			),
			array(
				'uri' => 'at://did:plc:test123/app.bsky.feed.post/t-reply',
				'cid' => 'bafyreibrepy',
				'tid' => 't-reply',
			),
		);
		\update_post_meta( $post->ID, Post::META_THREAD_RECORDS, $thread );
		\update_post_meta( $post->ID, Post::META_URI, $thread[0]['uri'] );
		\update_post_meta( $post->ID, Post::META_TID, 't-root' );
		\update_post_meta( $post->ID, Post::META_CID, 'bafyreibroot' );
		\update_post_meta( $post->ID, Document::META_URI, 'at://did:plc:test123/site.standard.document/doc-rkey-1' );
		\update_post_meta( $post->ID, Document::META_TID, 'doc-rkey-1' );

		$this->fail_call_indexes = array();
		$this->register_capture( $post->ID );

		$result = Publisher::delete( $post );

		$this->assertIsArray( $result );
		$this->assertCount( 1, $this->captured_calls );

		$writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 3, $writes ); // 2 bsky deletes + 1 doc delete.
		$this->assertSame( 't-root', $writes[0]['rkey'] );
		$this->assertSame( 't-reply', $writes[1]['rkey'] );
		$this->assertSame( 'site.standard.document', $writes[2]['collection'] );
		$this->assertSame( 'doc-rkey-1', $writes[2]['rkey'] );

		$this->assertSame( '', \get_post_meta( $post->ID, Post::META_THREAD_RECORDS, true ) );
		$this->assertSame( '', \get_post_meta( $post->ID, Post::META_URI, true ) );
		$this->assertSame( '', \get_post_meta( $post->ID, Post::META_TID, true ) );
		$this->assertSame( '', \get_post_meta( $post->ID, Post::META_CID, true ) );
		$this->assertSame( '', \get_post_meta( $post->ID, Document::META_URI, true ) );
		$this->assertSame( '', \get_post_meta( $post->ID, Document::META_TID, true ) );
	}

	/**
	 * Publisher::delete_post_by_tids accepts an array of bsky TIDs and
	 * issues one applyWrites covering every bsky delete + the doc.
	 */
	public function test_delete_by_tids_array_of_bsky_tids() {
		$this->fail_call_indexes = array();
		$this->register_capture( 0 );

		$result = \Atmosphere\Publisher::delete_post_by_tids(
			array( 't-root', 't-r1', 't-r2' ),
			'doc-tid'
		);

		$this->assertIsArray( $result );
		$this->assertCount( 1, $this->captured_calls );

		$writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 4, $writes );
		$this->assertSame( 't-root', $writes[0]['rkey'] );
		$this->assertSame( 't-r1', $writes[1]['rkey'] );
		$this->assertSame( 't-r2', $writes[2]['rkey'] );
		$this->assertSame( 'site.standard.document', $writes[3]['collection'] );
		$this->assertSame( 'doc-tid', $writes[3]['rkey'] );
	}

	/**
	 * Publisher::delete_post_by_tids with a legacy string argument still
	 * produces a single-bsky-delete batch — backwards compatibility for
	 * cron events queued before the signature change.
	 */
	public function test_delete_by_tids_legacy_string_argument() {
		$this->fail_call_indexes = array();
		$this->register_capture( 0 );

		$result = \Atmosphere\Publisher::delete_post_by_tids( 'legacy-tid', 'doc-tid' );

		$this->assertIsArray( $result );
		$this->assertCount( 1, $this->captured_calls );

		$writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 2, $writes );
		$this->assertSame( 'legacy-tid', $writes[0]['rkey'] );
		$this->assertSame( 'doc-tid', $writes[1]['rkey'] );
	}

	/**
	 * Publisher::delete_post_by_tids with empty inputs errors without
	 * making any API call.
	 */
	public function test_delete_by_tids_empty_inputs_error() {
		$this->fail_call_indexes = array();
		$this->register_capture( 0 );

		$result = \Atmosphere\Publisher::delete_post_by_tids( array(), '' );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_not_published', $result->get_error_code() );
		$this->assertCount( 0, $this->captured_calls, 'No API call should be made.' );
	}

	/**
	 * A malformed atmosphere_pre_apply_writes return (scalar, object)
	 * surfaces as a WP_Error instead of fatal-ing on the return type.
	 */
	public function test_pre_apply_writes_malformed_return_surfaces_wp_error() {
		\add_filter( 'atmosphere_pre_apply_writes', fn() => true );

		$result = \Atmosphere\API::apply_writes(
			array(
				array(
					'$type'      => 'com.atproto.repo.applyWrites#delete',
					'collection' => 'x',
					'rkey'       => 'y',
				),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_invalid_pre_apply_writes_return', $result->get_error_code() );
	}

	/**
	 * A malformed atmosphere_pre_apply_writes success array must include
	 * a results list matching the write batch.
	 */
	public function test_pre_apply_writes_malformed_success_array_surfaces_wp_error() {
		\add_filter( 'atmosphere_pre_apply_writes', fn() => array( 'ok' => true ) );

		$result = \Atmosphere\API::apply_writes(
			array(
				array(
					'$type'      => 'com.atproto.repo.applyWrites#delete',
					'collection' => 'x',
					'rkey'       => 'y',
				),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_invalid_pre_apply_writes_response', $result->get_error_code() );
	}

	/**
	 * A create/update short-circuit result must include the URI and CID
	 * shape returned by the PDS.
	 */
	public function test_pre_apply_writes_create_result_without_uri_and_cid_surfaces_wp_error() {
		\add_filter(
			'atmosphere_pre_apply_writes',
			fn() => array(
				'results' => array(
					array(),
				),
			)
		);

		$result = \Atmosphere\API::apply_writes(
			array(
				array(
					'$type'      => 'com.atproto.repo.applyWrites#create',
					'collection' => 'app.bsky.feed.post',
					'rkey'       => 'abc',
					'value'      => array( 'text' => 'Hello' ),
				),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_invalid_pre_apply_writes_response', $result->get_error_code() );
	}

	/**
	 * A post with only legacy single-record meta (no META_THREAD_RECORDS)
	 * still deletes correctly via the fallback path.
	 */
	public function test_delete_legacy_single_post_meta() {
		$post = self::factory()->post->create_and_get();

		\update_post_meta( $post->ID, Post::META_URI, 'at://did:plc:test123/app.bsky.feed.post/legacy-rkey' );
		\update_post_meta( $post->ID, Post::META_TID, 'legacy-rkey' );
		\update_post_meta( $post->ID, Post::META_CID, 'bafyreiblegacy' );
		\update_post_meta( $post->ID, Document::META_URI, 'at://did:plc:test123/site.standard.document/doc-legacy' );
		\update_post_meta( $post->ID, Document::META_TID, 'doc-legacy' );
		// Deliberately no META_THREAD_RECORDS.

		$this->fail_call_indexes = array();
		$this->register_capture( $post->ID );

		$result = Publisher::delete( $post );

		$this->assertIsArray( $result );
		$this->assertCount( 1, $this->captured_calls );

		$writes = $this->captured_calls[0]['writes'];
		$this->assertCount( 2, $writes );
		$this->assertSame( 'com.atproto.repo.applyWrites#delete', $writes[0]['$type'] );
		$this->assertSame( 'legacy-rkey', $writes[0]['rkey'] );
		$this->assertSame( 'doc-legacy', $writes[1]['rkey'] );

		$this->assertSame( '', \get_post_meta( $post->ID, Post::META_URI, true ) );
		$this->assertSame( '', \get_post_meta( $post->ID, Post::META_TID, true ) );
		$this->assertSame( '', \get_post_meta( $post->ID, Post::META_CID, true ) );
	}

	/**
	 * `delete_post_by_tids` chunks oversized batches into multiple
	 * `applyWrites` calls. The lexicon caps a single batch at 200 writes;
	 * a high-traffic post with hundreds of outbound comment replies must
	 * still clean up cleanly rather than failing the whole cascade.
	 *
	 * The root (post + document) deletes are their own batch, so the
	 * 250-reply tail chunks independently of them.
	 */
	public function test_delete_post_by_tids_chunks_oversized_batches() {
		$this->fail_call_indexes = array();
		$this->register_capture( 0 );

		$comment_tids = array();
		for ( $i = 0; $i < 250; $i++ ) {
			$comment_tids[] = 'reply-' . $i;
		}

		$result = Publisher::delete_post_by_tids(
			array( 'root-tid' ),
			'doc-tid',
			$comment_tids
		);

		$this->assertIsArray( $result );
		// Root batch (1 call: root-tid + doc-tid) + 250 replies / 100 (3 calls) = 4 calls.
		$this->assertCount( 4, $this->captured_calls );

		// First call is the decoupled root batch: just the post + document.
		$root_rkeys = \array_column( $this->captured_calls[0]['writes'], 'rkey' );
		$this->assertSame( array( 'root-tid', 'doc-tid' ), $root_rkeys );

		$total_writes = 0;
		foreach ( $this->captured_calls as $call ) {
			$total_writes += \count( $call['writes'] );
			$this->assertLessThanOrEqual( 100, \count( $call['writes'] ) );
		}
		$this->assertSame( 252, $total_writes );
	}

	/**
	 * Chunked deletes report the chunk index and how many chunks
	 * succeeded when one fails partway through, so operators can see
	 * the partial-success state in the error log rather than treating
	 * it as a clean failure.
	 */
	public function test_delete_post_by_tids_chunked_failure_carries_progress_data() {
		/*
		 * Call 1 is the root batch (root-tid + doc-tid); calls 2-4 are the
		 * three comment chunks. Fail the second comment chunk (call 3) so
		 * the progress data is reported relative to the comment batch:
		 * chunk index 1 of 3, with 1 chunk already succeeded.
		 */
		$this->fail_call_indexes = array(
			3 => new \WP_Error( 'atmosphere_pds_500', 'PDS rejected batch.' ),
		);
		$this->register_capture( 0 );

		$comment_tids = array();
		for ( $i = 0; $i < 250; $i++ ) {
			$comment_tids[] = 'reply-' . $i;
		}

		$result = Publisher::delete_post_by_tids(
			array( 'root-tid' ),
			'doc-tid',
			$comment_tids
		);

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_pds_500', $result->get_error_code() );

		$data = $result->get_error_data( 'atmosphere_chunked_apply_writes' );
		$this->assertIsArray( $data );
		$this->assertSame( 1, $data['chunk_index'] );
		$this->assertSame( 3, $data['chunks_total'] );
		$this->assertSame( 1, $data['chunks_succeeded'] );
	}

	/**
	 * Even a small batch is split into a decoupled root batch (post +
	 * document) and a comment batch, so the post's own cleanup never
	 * shares an `applyWrites` call with the comment cascade.
	 */
	public function test_delete_post_by_tids_decouples_root_and_comment_batches() {
		$this->fail_call_indexes = array();
		$this->register_capture( 0 );

		$result = Publisher::delete_post_by_tids(
			array( 'root-tid' ),
			'doc-tid',
			array( 'reply-1', 'reply-2' )
		);

		$this->assertIsArray( $result );
		$this->assertCount( 2, $this->captured_calls );

		$this->assertSame(
			array( 'root-tid', 'doc-tid' ),
			\array_column( $this->captured_calls[0]['writes'], 'rkey' )
		);
		$this->assertSame(
			array( 'reply-1', 'reply-2' ),
			\array_column( $this->captured_calls[1]['writes'], 'rkey' )
		);
	}

	/**
	 * A permanent-post-delete event queued before the switch changed still
	 * removes the post and document, but drops its comment-reply TIDs.
	 */
	public function test_delete_post_by_tids_strips_comments_when_comment_publishing_disabled() {
		\update_option( 'atmosphere_publish_comments', '' );
		$this->register_capture( 0 );

		$result = Publisher::delete_post_by_tids(
			array( 'root-tid' ),
			'doc-tid',
			array( 'reply-1', 'reply-2' )
		);

		$this->assertIsArray( $result );
		$this->assertCount( 1, $this->captured_calls );
		$this->assertSame(
			array( 'root-tid', 'doc-tid' ),
			\array_column( $this->captured_calls[0]['writes'], 'rkey' )
		);
	}

	/**
	 * A queued comment-only cascade whose TIDs were stripped by the disabled
	 * setting is an intentional no-op — it returns an empty success (so the
	 * cron handler logs nothing), while a genuinely empty payload still
	 * surfaces the no-TIDs error.
	 */
	public function test_delete_post_by_tids_comment_only_payload_is_noop_when_disabled() {
		\update_option( 'atmosphere_publish_comments', '' );
		$this->register_capture( 0 );

		$result = Publisher::delete_post_by_tids( array(), '', array( 'reply-1', 'reply-2' ) );

		$this->assertSame( array( 'results' => array() ), $result );
		$this->assertCount( 0, $this->captured_calls, 'A stripped comment-only cascade must not reach the PDS.' );

		$this->assertWPError(
			Publisher::delete_post_by_tids( array(), '', array() ),
			'A genuinely empty payload must still surface the no-TIDs error.'
		);
	}

	/**
	 * If the root batch fails on the permanent-delete path, the comment
	 * batch is not attempted — the failure short-circuits before the
	 * comment cascade, mirroring the trash path.
	 */
	public function test_delete_post_by_tids_skips_comment_batch_when_root_fails() {
		$this->fail_call_indexes = array(
			1 => new \WP_Error( 'atmosphere_pds_500', 'PDS rejected root batch.' ),
		);
		$this->register_capture( 0 );

		$result = Publisher::delete_post_by_tids(
			array( 'root-tid' ),
			'doc-tid',
			array( 'reply-1', 'reply-2' )
		);

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_pds_500', $result->get_error_code() );
		$this->assertCount( 1, $this->captured_calls, 'Comment batch must be skipped when the root batch fails.' );
	}

	/**
	 * A document-only post whose DID meta was moved to the current account
	 * (a failed republish after reconnecting) still lives in the old repo,
	 * as its stored URI says. The delete must be refused, not no-op'd.
	 */
	public function test_delete_post_bails_when_document_uri_names_previous_account() {
		$post = self::factory()->post->create_and_get( array( 'post_status' => 'trash' ) );
		\update_post_meta( $post->ID, Document::META_TID, 'doc-tid' );
		\update_post_meta( $post->ID, Document::META_URI, 'at://did:plc:old/site.standard.document/doc-tid' );
		\update_post_meta( $post->ID, Document::META_DID, 'did:plc:test123' );

		$get_body = $this->stub_apply_writes( '', '' );
		$result   = Publisher::delete_post( $post );
		\remove_all_filters( 'pre_http_request' );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_did_mismatch', $result->get_error_code() );
		$this->assertNull( $get_body(), 'No applyWrites should be issued against the wrong repo.' );
		$this->assertSame( 'doc-tid', \get_post_meta( $post->ID, Document::META_TID, true ) );
	}

	/**
	 * Same for the Bluesky post: its stored URI outranks the DID meta.
	 */
	public function test_delete_post_bails_when_bsky_uri_names_previous_account() {
		$post = self::factory()->post->create_and_get( array( 'post_status' => 'trash' ) );
		\update_post_meta( $post->ID, Post::META_TID, 'post-tid' );
		\update_post_meta( $post->ID, Post::META_URI, 'at://did:plc:old/app.bsky.feed.post/post-tid' );
		\update_post_meta( $post->ID, Post::META_DID, 'did:plc:test123' );

		$get_body = $this->stub_apply_writes( '', '' );
		$result   = Publisher::delete_post( $post );
		\remove_all_filters( 'pre_http_request' );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_did_mismatch', $result->get_error_code() );
		$this->assertNull( $get_body(), 'No applyWrites should be issued against the wrong repo.' );
		$this->assertSame( 'post-tid', \get_post_meta( $post->ID, Post::META_TID, true ) );
	}

	/**
	 * A reply published under a previous account is left out of the trash
	 * cascade and keeps its meta, while the replies in the connected repo
	 * are deleted as usual.
	 */
	public function test_delete_post_skips_comment_replies_from_previous_account() {
		$post = self::factory()->post->create_and_get( array( 'post_status' => 'trash' ) );
		\update_post_meta( $post->ID, Post::META_TID, 'post-tid' );
		\update_post_meta( $post->ID, Post::META_URI, 'at://did:plc:test123/app.bsky.feed.post/post-tid' );

		$current = self::factory()->comment->create( array( 'comment_post_ID' => $post->ID ) );
		\update_comment_meta( $current, Comment::META_TID, 'reply-current' );
		\update_comment_meta( $current, Comment::META_URI, 'at://did:plc:test123/app.bsky.feed.post/reply-current' );

		$foreign = self::factory()->comment->create( array( 'comment_post_ID' => $post->ID ) );
		\update_comment_meta( $foreign, Comment::META_TID, 'reply-foreign' );
		\update_comment_meta( $foreign, Comment::META_URI, 'at://did:plc:old/app.bsky.feed.post/reply-foreign' );
		\update_comment_meta( $foreign, Comment::META_DID, 'did:plc:old' );

		$this->register_capture( $post->ID );
		$result = Publisher::delete_post( $post );

		$this->assertNotWPError( $result );
		$this->assertCount( 2, $this->captured_calls, 'Root and comment deletes must be separate batches.' );
		$this->assertSame( array( 'reply-current' ), \array_column( $this->captured_calls[1]['writes'], 'rkey' ) );
		$this->assertSame( '', \get_comment_meta( $current, Comment::META_TID, true ) );
		$this->assertSame( 'reply-foreign', \get_comment_meta( $foreign, Comment::META_TID, true ), 'The skipped reply keeps its meta.' );
	}

	/**
	 * When the only records left on a post are replies from a previous
	 * account (a comment-only retry after reconnecting), the delete reports
	 * the account mismatch instead of claiming nothing was published.
	 */
	public function test_delete_post_reports_mismatch_when_only_foreign_replies_remain() {
		$post = self::factory()->post->create_and_get( array( 'post_status' => 'trash' ) );

		$foreign = self::factory()->comment->create( array( 'comment_post_ID' => $post->ID ) );
		\update_comment_meta( $foreign, Comment::META_TID, 'reply-foreign' );
		\update_comment_meta( $foreign, Comment::META_URI, 'at://did:plc:old/app.bsky.feed.post/reply-foreign' );

		$this->register_capture( $post->ID );
		$result = Publisher::delete_post( $post );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_did_mismatch', $result->get_error_code() );
		$this->assertCount( 0, $this->captured_calls, 'No applyWrites should be issued against the wrong repo.' );
		$this->assertSame( 'reply-foreign', \get_comment_meta( $foreign, Comment::META_TID, true ) );
	}

	/**
	 * A reply's stored URI outranks its DID meta in the single-comment delete.
	 */
	public function test_delete_comment_bails_when_uri_names_previous_account() {
		$post_id    = $this->seed_root_post();
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		\update_comment_meta( $comment_id, Comment::META_TID, 'reply-tid' );
		\update_comment_meta( $comment_id, Comment::META_URI, 'at://did:plc:old/app.bsky.feed.post/reply-tid' );
		\update_comment_meta( $comment_id, Comment::META_DID, 'did:plc:test123' );

		$get_body = $this->stub_apply_writes( '', '' );
		$result   = Publisher::delete_comment( \get_comment( $comment_id ) );
		\remove_all_filters( 'pre_http_request' );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_did_mismatch', $result->get_error_code() );
		$this->assertNull( $get_body(), 'No applyWrites should be issued against the wrong repo.' );
	}

	/**
	 * The hard-delete path refuses to delete Bluesky records minted under a
	 * different account and issues no write, aborting the whole cascade.
	 */
	public function test_delete_post_by_tids_bails_on_bsky_did_mismatch() {
		$this->register_capture( 0 );

		$result = Publisher::delete_post_by_tids(
			array( 'root-tid' ),
			'doc-tid',
			array( 'reply-1' ),
			'',
			'did:plc:old',
			'did:plc:test123'
		);

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_did_mismatch', $result->get_error_code() );
		$this->assertCount( 0, $this->captured_calls, 'A foreign-DID cascade must issue no writes.' );
	}

	/**
	 * A foreign document origin DID also aborts the cascade.
	 */
	public function test_delete_post_by_tids_bails_on_doc_did_mismatch() {
		$this->register_capture( 0 );

		$result = Publisher::delete_post_by_tids(
			array(),
			'doc-tid',
			array(),
			'',
			'',
			'did:plc:old'
		);

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_did_mismatch', $result->get_error_code() );
		$this->assertCount( 0, $this->captured_calls, 'A foreign-DID document delete must issue no writes.' );
	}

	/**
	 * Origin DIDs matching the connected account (or absent, for records
	 * predating provenance) do not block the delete.
	 */
	public function test_delete_post_by_tids_proceeds_when_origin_matches() {
		$this->register_capture( 0 );

		$result = Publisher::delete_post_by_tids(
			array( 'root-tid' ),
			'doc-tid',
			array(),
			'',
			'did:plc:test123',
			'did:plc:test123'
		);

		$this->assertNotWPError( $result );
		$this->assertCount( 1, $this->captured_calls, 'A matching-DID cascade must issue its delete batch.' );
	}

	/**
	 * `publish_post()` fires `atmosphere_publish_post_result` exactly
	 * once with the post and the final result on the success path.
	 *
	 * Uses `atmosphere_pre_apply_writes` to short-circuit the API call
	 * with a valid two-record response (bsky post + site.standard.document).
	 */
	public function test_publish_post_result_action_fires_on_success() {
		$post = self::factory()->post->create_and_get( array( 'post_status' => 'publish' ) );

		\add_filter(
			'atmosphere_pre_apply_writes',
			static fn ( $short_circuit, $writes ) => array(
				'results' => array_map(
					static fn ( $write ) => array(
						'uri' => 'at://did:plc:test/' . $write['collection'] . '/' . $write['rkey'],
						'cid' => 'bafy-' . $write['rkey'],
					),
					$writes
				),
			),
			10,
			2
		);

		$captured = array();
		\add_action(
			'atmosphere_publish_post_result',
			static function ( $hooked_post, $hooked_result ) use ( &$captured ) {
				$captured[] = array(
					'post'   => $hooked_post,
					'result' => $hooked_result,
				);
			},
			10,
			2
		);

		$result = Publisher::publish_post( $post );

		\remove_all_filters( 'atmosphere_pre_apply_writes' );
		\remove_all_actions( 'atmosphere_publish_post_result' );

		$this->assertCount( 1, $captured, 'action fired exactly once' );
		$this->assertSame( $post->ID, $captured[0]['post']->ID );
		$this->assertIsArray( $captured[0]['result'], 'hook receives the array result on success' );
		$this->assertSame( $result, $captured[0]['result'], 'hook receives the same result returned to the caller' );
	}

	/**
	 * `publish_post()` fires `atmosphere_publish_post_result` exactly
	 * once with the post and the final result — even when the
	 * underlying API call fails.
	 */
	public function test_publish_post_result_action_fires_on_failure() {
		$post = self::factory()->post->create_and_get( array( 'post_status' => 'publish' ) );

		$captured = array();
		\add_action(
			'atmosphere_publish_post_result',
			static function ( $hooked_post, $hooked_result ) use ( &$captured ) {
				$captured[] = array(
					'post'   => $hooked_post,
					'result' => $hooked_result,
				);
			},
			10,
			2
		);

		// No HTTP stub — the bootstrap returns WP_Error from the auth layer.
		$result = Publisher::publish_post( $post );

		\remove_all_actions( 'atmosphere_publish_post_result' );

		$this->assertCount( 1, $captured, 'action fired exactly once' );
		$this->assertSame( $post->ID, $captured[0]['post']->ID );
		$this->assertWPError( $captured[0]['result'] );
		$this->assertSame( $result, $captured[0]['result'], 'hook receives the same result returned to the caller' );
	}

	/**
	 * `publish_comment()` fires `atmosphere_publish_comment_result`
	 * exactly once with the comment and the final result on the success
	 * path.
	 *
	 * Uses `atmosphere_pre_apply_writes` to short-circuit the API call
	 * with a valid single-record response.
	 */
	public function test_publish_comment_result_action_fires_on_success() {
		$post_id    = $this->seed_root_post();
		$user_id    = self::factory()->user->create();
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_approved' => '1',
				'user_id'          => $user_id,
			)
		);

		\add_filter(
			'atmosphere_pre_apply_writes',
			static fn ( $short_circuit, $writes ) => array(
				'results' => array_map(
					static fn ( $write ) => array(
						'uri' => 'at://did:plc:test/' . $write['collection'] . '/' . $write['rkey'],
						'cid' => 'bafy-' . $write['rkey'],
					),
					$writes
				),
			),
			10,
			2
		);

		$captured = array();
		\add_action(
			'atmosphere_publish_comment_result',
			static function ( $hooked_comment, $hooked_result ) use ( &$captured ) {
				$captured[] = array(
					'comment' => $hooked_comment,
					'result'  => $hooked_result,
				);
			},
			10,
			2
		);

		$result = Publisher::publish_comment( \get_comment( $comment_id ) );

		\remove_all_filters( 'atmosphere_pre_apply_writes' );
		\remove_all_actions( 'atmosphere_publish_comment_result' );

		$this->assertCount( 1, $captured, 'action fired exactly once' );
		$this->assertSame( (int) $comment_id, (int) $captured[0]['comment']->comment_ID );
		$this->assertIsArray( $captured[0]['result'], 'hook receives the array result on success' );
		$this->assertSame( $result, $captured[0]['result'], 'hook receives the same result returned to the caller' );
	}

	/**
	 * `publish_comment()` fires `atmosphere_publish_comment_result`
	 * exactly once with the comment and the final result — even when
	 * the underlying API call fails.
	 */
	public function test_publish_comment_result_action_fires_on_failure() {
		$post_id    = $this->seed_root_post();
		$user_id    = self::factory()->user->create();
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_approved' => '1',
				'user_id'          => $user_id,
			)
		);

		$captured = array();
		\add_action(
			'atmosphere_publish_comment_result',
			static function ( $hooked_comment, $hooked_result ) use ( &$captured ) {
				$captured[] = array(
					'comment' => $hooked_comment,
					'result'  => $hooked_result,
				);
			},
			10,
			2
		);

		// No HTTP stub — the bootstrap returns WP_Error from the auth layer.
		$result = Publisher::publish_comment( \get_comment( $comment_id ) );

		\remove_all_actions( 'atmosphere_publish_comment_result' );

		$this->assertCount( 1, $captured, 'action fired exactly once' );
		$this->assertSame( (int) $comment_id, (int) $captured[0]['comment']->comment_ID );
		$this->assertWPError( $captured[0]['result'] );
		$this->assertSame( $result, $captured[0]['result'], 'hook receives the same result returned to the caller' );
	}

	/**
	 * `sync_publication()` bails when the plugin is disconnected.
	 *
	 * A cron event queued before `Client::disconnect()` can still fire
	 * after the connection option is cleared. Without the guard,
	 * `putRecord` would be called with an empty `repo`, either
	 * malforming the request or landing on whatever DID the auth
	 * layer happened to cache.
	 */
	public function test_sync_publication_bails_when_disconnected() {
		\delete_option( 'atmosphere_connection' );
		\delete_option( 'atmosphere_did' );
		// `get_did()` resolves through `get_identity()` which reads
		// `atmosphere_identity` — without this delete the option can
		// leak in from earlier tests and skip the guard under test.
		\delete_option( 'atmosphere_identity' );

		$result = Publisher::sync_publication();

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_not_connected', $result->get_error_code() );
	}

	/**
	 * A publication record that has drifted from the current transform
	 * (e.g. after the URL normalization shipped this release, which no
	 * settings hook fires for) is re-synced on the next publish, and the
	 * post's publication strongRef points at the refreshed CID rather
	 * than the stale one.
	 */
	public function test_publish_heals_drifted_publication() {
		\update_option( Publication::OPTION_TID, '3kpub00000000', false );
		\update_option( Publication::OPTION_CID, 'bafyreistalepublication00000000000000000000000000000000000000', false );

		$put_calls  = array();
		$fresh_cid  = 'bafyreifreshpublication00000000000000000000000000000000000000';
		$put_filter = function ( $response, $args, $url ) use ( &$put_calls, $fresh_cid ) {
			if ( false === \strpos( $url, 'com.atproto.repo.putRecord' ) ) {
				return $response;
			}

			$put_calls[] = \json_decode( $args['body'] ?? '{}', true );

			return array(
				'response' => array( 'code' => 200 ),
				'body'     => \wp_json_encode(
					array(
						'uri' => 'at://did:plc:test123/site.standard.publication/3kpub00000000',
						'cid' => $fresh_cid,
					)
				),
			);
		};
		\add_filter( 'pre_http_request', $put_filter, 10, 3 );

		$post = self::factory()->post->create_and_get(
			array(
				'post_title'   => 'A Long-Form Post',
				'post_content' => 'Body content.',
			)
		);

		$this->fail_call_indexes = array();
		$this->register_capture( $post->ID );

		try {
			$result = Publisher::publish( $post );
		} finally {
			\remove_filter( 'pre_http_request', $put_filter, 10 );
		}

		$this->assertIsArray( $result );

		// Exactly one publication putRecord fired (the heal).
		$this->assertCount( 1, $put_calls );
		$this->assertSame( 'site.standard.publication', $put_calls[0]['collection'] );

		// OPTION_CID was refreshed from the sync response.
		$this->assertSame( $fresh_cid, \get_option( Publication::OPTION_CID ) );

		// The post's publication strongRef points at the refreshed CID.
		$writes  = $this->captured_calls[0]['writes'];
		$refs    = $writes[0]['value']['embed']['external']['associatedRefs'] ?? array();
		$pub_ref = null;
		foreach ( $refs as $ref ) {
			if ( false !== \strpos( $ref['uri'] ?? '', '/site.standard.publication/' ) ) {
				$pub_ref = $ref;
				break;
			}
		}

		$this->assertIsArray( $pub_ref );
		$this->assertSame( $fresh_cid, $pub_ref['cid'] );
	}

	/**
	 * When the stored publication CID already matches the current
	 * transform, publishing must not fire a redundant publication
	 * putRecord.
	 */
	public function test_publish_skips_publication_sync_when_in_sync() {
		$current_cid = CID::from_record( ( new Publication( null ) )->transform() );
		$this->assertNotWPError( $current_cid );

		\update_option( Publication::OPTION_TID, '3kpub00000000', false );
		\update_option( Publication::OPTION_CID, $current_cid, false );

		$put_calls  = array();
		$put_filter = function ( $response, $args, $url ) use ( &$put_calls ) {
			if ( false !== \strpos( $url, 'com.atproto.repo.putRecord' ) ) {
				$put_calls[] = $url;
			}
			return $response;
		};
		\add_filter( 'pre_http_request', $put_filter, 10, 3 );

		$post = self::factory()->post->create_and_get(
			array(
				'post_title'   => 'A Long-Form Post',
				'post_content' => 'Body content.',
			)
		);

		$this->fail_call_indexes = array();
		$this->register_capture( $post->ID );

		try {
			$result = Publisher::publish( $post );
		} finally {
			\remove_filter( 'pre_http_request', $put_filter, 10 );
		}

		$this->assertIsArray( $result );
		$this->assertCount( 0, $put_calls );
	}

	/**
	 * Publishing with `$original_time` reserves historical rkeys: both
	 * the bsky post TID and the document TID decode to the post's
	 * original date, not "now".
	 */
	public function test_publish_post_original_time_reserves_historical_rkeys() {
		\add_filter(
			'atmosphere_pre_apply_writes',
			fn( $short_circuit, array $writes ) => $this->mock_response( $writes ),
			10,
			2
		);

		$post_id = self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_title'    => 'Old post',
				'post_content'  => 'Body.',
				'post_date'     => '2019-05-04 09:00:00',
				'post_date_gmt' => '2019-05-04 09:00:00',
			)
		);

		$result = Publisher::publish_post( \get_post( $post_id ), true );
		$this->assertNotWPError( $result );

		$expected = \strtotime( '2019-05-04 09:00:00' ) * 1_000_000 + ( $post_id % 100000 ) * 10;

		$this->assertSame( $expected, TID::decode( \get_post_meta( $post_id, Post::META_TID, true ) ) );
		$this->assertSame( $expected, TID::decode( \get_post_meta( $post_id, Document::META_TID, true ) ) );
	}

	/**
	 * The default (no flag) still mints live rkeys.
	 */
	public function test_publish_post_defaults_to_live_rkeys() {
		\add_filter(
			'atmosphere_pre_apply_writes',
			fn( $short_circuit, array $writes ) => $this->mock_response( $writes ),
			10,
			2
		);

		$post_id = self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_content'  => 'Body.',
				'post_date'     => '2019-05-04 09:00:00',
				'post_date_gmt' => '2019-05-04 09:00:00',
			)
		);

		Publisher::publish_post( \get_post( $post_id ) );

		$historic = \strtotime( '2019-05-04 09:00:00' ) * 1_000_000;
		$this->assertGreaterThan( $historic, TID::decode( \get_post_meta( $post_id, Post::META_TID, true ) ) );
	}

	/**
	 * Document-only publishing (#211) still honours --original-time: the
	 * document rkey is reserved from the post's original date, and no
	 * Bluesky post rkey is minted. Regression: the trunk merge routed the
	 * document-only path without threading the original-time flag.
	 */
	public function test_publish_document_only_honors_original_time() {
		\add_filter( 'atmosphere_should_publish_bluesky_post', '__return_false' );
		\add_filter(
			'atmosphere_pre_apply_writes',
			fn( $short_circuit, array $writes ) => $this->mock_response( $writes ),
			10,
			2
		);

		$post_id = self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_content'  => 'Body.',
				'post_date'     => '2017-08-09 10:11:00',
				'post_date_gmt' => '2017-08-09 10:11:00',
			)
		);

		Publisher::publish_post( \get_post( $post_id ), true );

		$expected = \strtotime( '2017-08-09 10:11:00' ) * 1_000_000 + ( $post_id % 100000 ) * 10;

		$this->assertSame( $expected, TID::decode( \get_post_meta( $post_id, Document::META_TID, true ) ) );
		$this->assertEmpty( \get_post_meta( $post_id, Post::META_TID, true ) );
	}
}
