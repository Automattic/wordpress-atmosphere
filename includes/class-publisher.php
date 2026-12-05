<?php
/**
 * Orchestrates publishing WordPress content to the AT Protocol.
 *
 * A WordPress post corresponds to:
 * - One or more `app.bsky.feed.post` records (a thread, for the
 *   long-form `teaser-thread` strategy).
 * - Exactly one `site.standard.document` record.
 * Outbound WordPress comments publish as separate bsky reply records.
 *
 * Single-record post publishes (short-form, link-card, truncate-link)
 * use one atomic `applyWrites` call with the bsky post + doc. Threads
 * write the root + doc atomically, then each reply as its own
 * `applyWrites` call so reply refs can carry the parent's CID (the
 * PDS only returns CIDs in the response, so we can't assemble a
 * single atomic batch for the full thread).
 *
 * Thread publishes persist partial meta after each successful write,
 * so an interrupted thread can be surfaced for retry. A mid-thread
 * failure issues compensating `applyWrites#delete` calls in reverse
 * order to roll back to a "nothing published" state.
 *
 * The generic publish/update/delete entry points dispatch by object
 * type so callers can stay polymorphic across posts and comments.
 *
 * @package Atmosphere
 */

namespace Atmosphere;

\defined( 'ABSPATH' ) || exit;

use Atmosphere\Transformer\Comment;
use Atmosphere\Transformer\Document;
use Atmosphere\Transformer\Post;
use Atmosphere\Transformer\Publication;
use Atmosphere\Transformer\Threadgate;

/**
 * Publisher class.
 */
class Publisher {

	/**
	 * Dispatch a publish by object type.
	 *
	 * @param \WP_Post|\WP_Comment $object WordPress post or comment.
	 * @return array|\WP_Error
	 */
	public static function publish( \WP_Post|\WP_Comment $object ): array|\WP_Error { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames
		if ( $object instanceof \WP_Comment ) {
			return self::publish_comment( $object );
		}

		return self::publish_post( $object );
	}

	/**
	 * Dispatch an update by object type.
	 *
	 * @param \WP_Post|\WP_Comment $object WordPress post or comment.
	 * @return array|\WP_Error
	 */
	public static function update( \WP_Post|\WP_Comment $object ): array|\WP_Error { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames
		if ( $object instanceof \WP_Comment ) {
			return self::update_comment( $object );
		}

		return self::update_post( $object );
	}

	/**
	 * Dispatch a delete by object type.
	 *
	 * @param \WP_Post|\WP_Comment $object WordPress post or comment.
	 * @return array|\WP_Error
	 */
	public static function delete( \WP_Post|\WP_Comment $object ): array|\WP_Error { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames
		if ( $object instanceof \WP_Comment ) {
			return self::delete_comment( $object );
		}

		return self::delete_post( $object );
	}

	/**
	 * Publish a post to AT Protocol (bsky record(s) + document).
	 *
	 * Fires `atmosphere_publish_post_result` once with the final outcome
	 * regardless of which internal path (short-form, long-form single,
	 * long-form thread) produced it.
	 *
	 * @param \WP_Post $post          WordPress post.
	 * @param bool     $original_time Reserve rkeys from the post's original publish date rather than "now". Default false.
	 * @return array|\WP_Error applyWrites response(s) or error.
	 */
	public static function publish_post( \WP_Post $post, bool $original_time = false ): array|\WP_Error {
		if ( ! is_post_publishable( $post ) ) {
			$result = new \WP_Error(
				'atmosphere_post_not_publishable',
				\__( 'This post cannot be shared to the ATmosphere.', 'atmosphere' )
			);

			\do_action( 'atmosphere_publish_post_result', $post, $result );

			return $result;
		}

		/*
		 * Document-only mode: the operator has disabled the Bluesky
		 * companion post site-wide. Write just the site.standard.document
		 * record and skip the bsky post, strongRef precompute, and thread
		 * machinery entirely. Still run the shared post-write tail — the
		 * reconcile race-guard (so a document that raced a visibility change
		 * is cleaned up) and the result action (so metrics/notice subscribers
		 * behave the same as any other publish).
		 */
		if ( ! is_bluesky_post_enabled( $post ) ) {
			$result = self::publish_document_only( $post, $original_time );
			$result = self::reconcile_post_after_write( $post, $result );

			\do_action( 'atmosphere_publish_post_result', $post, $result );

			return $result;
		}

		// Heal a drifted publication record before composing the post,
		// so the embedded publication strongRef points at the current CID.
		self::maybe_heal_publication();

		$result = self::attempt_publish_post( $post, $original_time );

		/*
		 * Self-heal a stale image blob ref. Blob CIDs are cached in
		 * postmeta and reused across publishes, but a blob is only
		 * retrievable from the PDS it was uploaded to and only while a
		 * committed record references it. When the active account/PDS
		 * changes, or the reference PDS garbage-collects an orphaned blob,
		 * `applyWrites` rejects the cached CID with "Could not find blob".
		 * Drop the stale refs for every image the post embeds — featured
		 * image and in-body images alike — so the next transform
		 * re-uploads against the current PDS, then attempt the publish once
		 * more. This automates the manual "clear the cache and re-publish"
		 * recovery.
		 */
		if ( self::is_blob_missing_error( $result ) ) {
			debug_log(
				\sprintf(
					'post %d: PDS rejected a cached image blob (%s) — re-uploading the post images and retrying the publish',
					$post->ID,
					$result->get_error_message()
				)
			);

			/*
			 * Retry once with the blob cache bypassed, so every image the
			 * publish re-uploads against the current PDS. Bounded to a single
			 * re-attempt: a blob still missing after a fresh upload surfaces
			 * the error instead of retrying forever.
			 *
			 * If the re-upload itself fails, the image is dropped and the
			 * publish still succeeds — the same "un-uploadable image, publish
			 * without it" policy every other publish follows. Returning a
			 * WP_Error here would be worse: the records committed by this
			 * attempt are live, and the publish worker's retry would
			 * `applyWrites#create` the same rkeys again and collide.
			 */
			Post::set_force_blob_reupload( true );
			$result = self::attempt_publish_post( $post, $original_time );
			Post::set_force_blob_reupload( false );
		}

		$result = self::reconcile_post_after_write( $post, $result );

		/**
		 * Fires after a post publish attempt completes, with the final result.
		 *
		 * Subscribers can use this to react to success or failure — for
		 * example, to instrument metrics, surface notifications, or schedule
		 * follow-up jobs. Fires exactly once per `publish_post()` invocation
		 * regardless of which internal path produced the result.
		 *
		 * @param \WP_Post        $post   The post that was published.
		 * @param array|\WP_Error $result `applyWrites` response on success, `WP_Error` on failure.
		 */
		\do_action( 'atmosphere_publish_post_result', $post, $result );

		return $result;
	}

	/**
	 * Build the record batch for a post and write it once.
	 *
	 * Extracted from {@see self::publish_post()} so the publish can be
	 * retried after a stale blob ref is dropped. Each call builds fresh
	 * transformers, so a retry re-runs the blob upload that the first
	 * attempt short-circuited from the cache.
	 *
	 * @param \WP_Post $post          WordPress post.
	 * @param bool     $original_time Reserve rkeys from the post's original publish date rather than "now".
	 * @return array|\WP_Error `applyWrites` response on success, `WP_Error` on failure.
	 */
	private static function attempt_publish_post( \WP_Post $post, bool $original_time = false ): array|\WP_Error {
		$bsky_transformer = new Post( $post );
		$doc_transformer  = new Document( $post );

		if ( $original_time ) {
			// Reserve rkeys from the post's original publish date so a
			// backfilled record sorts chronologically rather than at the
			// backfill-run time. Must run before the document-CID
			// precompute below (the first get_rkey() call).
			$bsky_transformer->use_original_time();
			$doc_transformer->use_original_time();
		}

		/*
		 * Pre-compute the document's CID locally and inject the
		 * resulting strongRef into the post transformer BEFORE the
		 * post record is built. The document and post are written
		 * atomically in a single applyWrites batch, so without
		 * client-side CID computation the post's
		 * `embed.external.associatedRefs` cannot carry the document
		 * ref at initial-create time — and Bluesky's AppView only
		 * resolves `source` / `associatedProfiles` / document
		 * `readingTime` enrichment from the initial-create payload
		 * (subsequent `applyWrites#update` to add the ref doesn't
		 * trigger re-indexing).
		 *
		 * The transform result is captured into `$doc_record` once
		 * and threaded through to `publish_single()` /
		 * `publish_thread()` so the document is transformed exactly
		 * once per publish. Without that reuse, the CID computed here
		 * and the record actually written by the publish call would
		 * diverge whenever `atmosphere_transform_document` is
		 * non-deterministic (timestamps, UUIDs, retried blob uploads),
		 * and the document strongRef in `associatedRefs` would point
		 * at a CID that no record at that URI matches.
		 *
		 * Short-form posts use `app.bsky.embed.images` rather than
		 * `app.bsky.embed.external`, so the document strongRef has no
		 * place to land. Skip the precompute on that path — the
		 * downstream call falls back to a single transform itself
		 * when `$doc_record` is null.
		 */
		$doc_record = null;
		if ( ! $bsky_transformer->is_short_form_post() ) {
			$doc_record = $doc_transformer->transform();
			$doc_cid    = CID::from_record( $doc_record );

			if ( ! \is_wp_error( $doc_cid ) ) {
				$bsky_transformer->set_document_strong_ref(
					array(
						'uri' => build_at_uri( get_did(), 'site.standard.document', $doc_transformer->get_rkey() ),
						'cid' => $doc_cid,
					)
				);
			} else {
				$bsky_transformer->set_document_strong_ref( null );

				/*
				 * Encoder hit a record shape it could not handle.
				 * Surfacing the post error here would abort an
				 * otherwise-fine publish; instead, log a breadcrumb
				 * and let the publish proceed with publication-ref-only
				 * (or no associatedRefs at all). The post still
				 * reaches Bluesky — just without the AppView's rich
				 * `source` / `associatedProfiles` enrichment for this
				 * one record.
				 */
				debug_log(
					\sprintf(
						'post %d: document CID precompute failed (%s) — publishing without document associatedRef',
						$post->ID,
						$doc_cid->get_error_code()
					)
				);
			}
		}

		if ( $bsky_transformer->is_short_form_post() ) {
			// Short-form path: single record via today's transform().
			$result = self::publish_single(
				$post,
				$bsky_transformer->transform(),
				$bsky_transformer,
				$doc_transformer,
				$doc_record
			);
		} else {
			$records = $bsky_transformer->build_long_form_records();

			if ( 1 === \count( $records ) ) {
				$result = self::publish_single( $post, $records[0], $bsky_transformer, $doc_transformer, $doc_record );
			} else {
				$result = self::publish_thread( $post, $records, $bsky_transformer, $doc_transformer, $doc_record );
			}
		}

		return $result;
	}

	/**
	 * Whether an `applyWrites` result failed because a referenced blob is
	 * absent from the active PDS.
	 *
	 * The reference PDS rejects a write that references an unknown blob CID
	 * with HTTP 400 and a "Could not find blob: <cid>" message — surfaced
	 * by {@see API::apply_writes()} as an `atmosphere_pds` error. Matching
	 * the message is the only signal available; the PDS does not use a
	 * distinct error code for it.
	 *
	 * @param array|\WP_Error $result Publisher result.
	 * @return bool
	 */
	private static function is_blob_missing_error( array|\WP_Error $result ): bool {
		if ( ! \is_wp_error( $result ) ) {
			return false;
		}

		if ( 'atmosphere_pds' !== $result->get_error_code() ) {
			return false;
		}

		$data = $result->get_error_data();
		if ( ! \is_array( $data ) || 400 !== ( $data['status'] ?? 0 ) ) {
			return false;
		}

		/*
		 * Match "blob" plus a not-found signal rather than one exact PDS
		 * sentence, so "blob not found" is caught as well as "could not
		 * find blob". Best-effort: the PDS gives no distinct error code.
		 */
		$message = $result->get_error_message();

		return false !== \stripos( $message, 'blob' )
			&& ( false !== \stripos( $message, 'not find' )
				|| false !== \stripos( $message, 'not found' ) );
	}

	/**
	 * Remove records that became ineligible while applyWrites was in flight.
	 *
	 * @param \WP_Post        $post   Post just written.
	 * @param array|\WP_Error $result Publisher result.
	 * @return array|\WP_Error
	 */
	private static function reconcile_post_after_write( \WP_Post $post, array|\WP_Error $result ): array|\WP_Error {
		if ( \is_wp_error( $result ) ) {
			return $result;
		}

		/*
		 * `get_post()` returns the in-process `WP_Object_Cache` copy on
		 * installs without a persistent object cache drop-in (the
		 * WordPress default). A concurrent web request that just
		 * password-protected the post calls `clean_post_cache()` only
		 * in its own process, so without an explicit invalidation here
		 * the worker would still see the pre-protect snapshot and
		 * `is_post_publishable( $fresh )` would return true — letting
		 * the just-committed records sit live on the PDS.
		 */
		\clean_post_cache( $post->ID );
		$fresh = \get_post( $post->ID );

		if ( $fresh instanceof \WP_Post && is_post_publishable( $fresh ) ) {
			return $result;
		}

		if ( ! $fresh instanceof \WP_Post ) {
			return $result;
		}

		Atmosphere::mark_visibility_cleanup( $fresh );

		$cleanup = self::delete_post( $fresh );

		if ( \is_wp_error( $cleanup ) ) {
			/*
			 * The publish itself succeeded — records are live and meta
			 * references them. The cleanup-delete failed transiently
			 * (PDS 429 / network blip / expired refresh token). Surface
			 * the cleanup failure on its own op label so monitors don't
			 * mislabel it as a publish failure, but return the original
			 * publish `$result` so `atmosphere_publish_post_result`
			 * fires with the publish outcome the caller expects.
			 * `mark_visibility_cleanup` above leaves the marker in
			 * place so the next status transition or the historical
			 * migration revisits the record.
			 */
			Atmosphere::log_reconcile_cleanup_error( $fresh->ID, $cleanup );
			return $result;
		}

		return $cleanup;
	}

	/**
	 * Publish only the `site.standard.document` record for a post.
	 *
	 * Used when {@see \Atmosphere\is_bluesky_post_enabled()} is false — the
	 * site runs as a standard.site publication with no Bluesky companion post.
	 * Writes a single `applyWrites#create` for the document and persists only
	 * the `Document::*` meta; no `Post::*` meta is written, so downstream
	 * bsky-oriented paths (reaction/reply sync, in-place thread updates) stay
	 * inert for this post.
	 *
	 * @since 2.2.0
	 *
	 * @param \WP_Post $post          WordPress post.
	 * @param bool     $original_time Reserve the document rkey from the post's original publish date rather than "now".
	 * @return array|\WP_Error applyWrites response or error.
	 */
	private static function publish_document_only( \WP_Post $post, bool $original_time = false ): array|\WP_Error {
		$doc_transformer = new Document( $post );

		if ( $original_time ) {
			// Document-only backfills honour --original-time too: reserve the
			// document rkey from the post's original publish date so it sorts
			// chronologically in standard.site readers.
			$doc_transformer->use_original_time();
		}

		return self::write_document_only( $post, 'create', $doc_transformer->get_rkey() );
	}

	/**
	 * Write a single `site.standard.document` record and persist its meta.
	 *
	 * Shared writer for {@see self::publish_document_only()} (create) and
	 * {@see self::update_document_only()} (update): the two differ only in the
	 * applyWrites op and the rkey source, so the batch shape, error handling,
	 * and document-meta persistence live here in one place. Persists only the
	 * `Document::*` meta — no `Post::*` meta — so downstream bsky-oriented paths
	 * (reaction/reply sync, in-place thread updates) stay inert for this post.
	 *
	 * @since 2.2.0
	 *
	 * @param \WP_Post $post WordPress post.
	 * @param string   $op   applyWrites op — `create` or `update`.
	 * @param string   $rkey Record key for the write.
	 * @return array|\WP_Error applyWrites response or error.
	 */
	private static function write_document_only( \WP_Post $post, string $op, string $rkey ): array|\WP_Error {
		self::maybe_heal_publication();

		$doc_transformer = new Document( $post );

		$writes = array(
			array(
				'$type'      => "com.atproto.repo.applyWrites#{$op}",
				'collection' => 'site.standard.document',
				'rkey'       => $rkey,
				'value'      => $doc_transformer->transform(),
			),
		);

		$result = API::apply_writes( $writes );

		if ( \is_wp_error( $result ) ) {
			return $result;
		}

		self::store_document_meta( $post->ID, $result, $doc_transformer, 0 );

		return $result;
	}

	/**
	 * Reconcile the PDS threadgate with the post's current reply restriction.
	 *
	 * The threadgate is a shared record: Bluesky writes native moderation
	 * state (`hiddenReplies`) into the same record this setting manages. So
	 * the reconcile reads the live record first and preserves every field it
	 * does not own, touching only `allow`:
	 *
	 *  - gated + record absent    → create;
	 *  - gated + record present   → update the record, overwriting the fields
	 *                               this setting owns (`allow`/`post`/`$type`)
	 *                               and keeping the rest (hiddenReplies + unknown);
	 *  - everybody + hiddenReplies → update, dropping only `allow`;
	 *  - everybody + nothing else  → delete;
	 *  - everybody + never gated   → nothing (an externally-created gate we
	 *                               never touched is left alone).
	 *
	 * A read failure is non-fatal: the gate is left untouched and the marker
	 * unmoved (`written => null`), so a transient error can neither clobber
	 * moderation state nor desync the marker.
	 *
	 * @since 2.2.0
	 *
	 * @param \WP_Post $post      WordPress post.
	 * @param string   $rkey      The post's root rkey, shared by the threadgate.
	 * @param bool     $reconcile Whether to read the live record and reconcile
	 *                            against it. False on initial publish, where the
	 *                            rkey is fresh and the gate is simply created.
	 * @return array{writes: array, written: bool|null} The applyWrites entries
	 *               (zero or one) and the marker state to persist, or null to
	 *               leave the marker unchanged.
	 */
	private static function threadgate_sync_writes( \WP_Post $post, string $rkey, bool $reconcile = true ): array {
		/*
		 * The gate rides in the same atomic batch as the post, so a write
		 * the server will refuse for lack of scope would fail the post
		 * too. Leave the gate out and let the post through; the stored
		 * restriction is picked up by the first update after a reconnect.
		 * The marker is left alone: nothing was written or removed.
		 */
		if ( threadgate_needs_reconnect() ) {
			return array(
				'writes'  => array(),
				'written' => null,
			);
		}

		$desired = Threadgate::is_restricted( $post );

		// Initial publish mints a fresh rkey, so no gate can exist there yet
		// (a colliding record would fail the post create in the same batch).
		// Create directly without a read — sparing a round-trip whose transient
		// failure would otherwise silently drop a brand-new gate.
		if ( ! $reconcile ) {
			return $desired
				? array(
					'writes'  => array( self::threadgate_write_entry( 'create', $rkey, self::merge_threadgate_value( null, $post ) ) ),
					'written' => true,
				)
				: array(
					'writes'  => array(),
					'written' => false,
				);
		}

		$written = Threadgate::is_written( $post->ID );

		// Nothing wanted and nothing of ours live: no read, no write, and a
		// gate created directly on Bluesky stays untouched.
		if ( ! $desired && ! $written ) {
			return array(
				'writes'  => array(),
				'written' => false,
			);
		}

		$current = self::read_threadgate( $rkey );

		if ( false === $current ) {
			// Unknown remote state: leave the gate and the marker untouched so a
			// transient error can't clobber moderation state. Log it so the
			// interim window (until the next post save re-reconciles) is visible.
			debug_log(
				\sprintf( 'threadgate reconcile skipped for post %d: could not read the current gate.', $post->ID )
			);
			return array(
				'writes'  => array(),
				'written' => null,
			);
		}

		$exists = \is_array( $current );

		if ( $desired ) {
			return array(
				'writes'  => array(
					self::threadgate_write_entry(
						$exists ? 'update' : 'create',
						$rkey,
						self::merge_threadgate_value( $exists ? $current : null, $post )
					),
				),
				'written' => true,
			);
		}

		// Everybody: drop our restriction. Keep a record that still carries
		// external moderation state; delete only one that would be left empty.
		if ( ! $exists ) {
			return array(
				'writes'  => array(),
				'written' => false,
			);
		}

		if ( ! empty( $current['hiddenReplies'] ) ) {
			// The record outlives our restriction. Strip only our `allow` (if
			// present) and keep `written` true: we created this record, so the
			// post's own delete must still clean it up.
			if ( ! isset( $current['allow'] ) ) {
				return array(
					'writes'  => array(),
					'written' => true,
				);
			}

			unset( $current['allow'] );
			return array(
				'writes'  => array( self::threadgate_write_entry( 'update', $rkey, $current ) ),
				'written' => true,
			);
		}

		return array(
			'writes'  => array( self::threadgate_delete_write( $rkey ) ),
			'written' => false,
		);
	}

	/**
	 * Read the live threadgate record for merging.
	 *
	 * @since 2.2.0
	 *
	 * @param string $rkey Root rkey shared by the threadgate.
	 * @return array|null|false The record `value` when present, null when the
	 *               record is genuinely absent (`RecordNotFound`), or false when
	 *               the remote state is unknown (transport/auth error).
	 */
	private static function read_threadgate( string $rkey ): array|null|false {
		$result = API::get_record( 'app.bsky.feed.threadgate', $rkey );

		if ( \is_array( $result ) ) {
			return \is_array( $result['value'] ?? null ) ? $result['value'] : array();
		}

		$data = $result->get_error_data();
		if ( \is_array( $data ) && 'RecordNotFound' === ( $data['error'] ?? '' ) ) {
			return null;
		}

		return false;
	}

	/**
	 * Build the threadgate record to write, merged over the live one.
	 *
	 * Layers the transformer's output (this setting's `allow`/`post`/`$type`
	 * plus anything an `atmosphere_transform_threadgate` filter adds) on top of
	 * the record already on the PDS, so fields this setting does not own —
	 * `hiddenReplies` and any field a newer lexicon adds — survive the write.
	 * The record's original `createdAt` is kept when it already has one.
	 *
	 * @since 2.2.0
	 *
	 * @param array|null $current The live record value, or null to build fresh.
	 * @param \WP_Post   $post    WordPress post.
	 * @return array The record value to write.
	 */
	private static function merge_threadgate_value( ?array $current, \WP_Post $post ): array {
		$ours    = ( new Threadgate( $post ) )->transform();
		$current = null === $current ? array() : $current;

		// Our fields win; the record's other fields (hiddenReplies, unknown)
		// carry through.
		$value = \array_merge( $current, $ours );

		// Preserve the record's original creation time rather than restamping.
		if ( ! empty( $current['createdAt'] ) ) {
			$value['createdAt'] = $current['createdAt'];
		}

		return $value;
	}

	/**
	 * Build an `applyWrites` create/update entry for a threadgate.
	 *
	 * @since 2.2.0
	 *
	 * @param string $op    applyWrites op — `create` or `update`.
	 * @param string $rkey  Root rkey shared by the threadgate.
	 * @param array  $value Record value.
	 * @return array applyWrites entry.
	 */
	private static function threadgate_write_entry( string $op, string $rkey, array $value ): array {
		return array(
			'$type'      => "com.atproto.repo.applyWrites#{$op}",
			'collection' => 'app.bsky.feed.threadgate',
			'rkey'       => $rkey,
			'value'      => $value,
		);
	}

	/**
	 * Build the `applyWrites#delete` entry for a threadgate at `$rkey`.
	 *
	 * @since 2.2.0
	 *
	 * @param string $rkey The post's root rkey, shared by the threadgate.
	 * @return array applyWrites#delete entry.
	 */
	private static function threadgate_delete_write( string $rkey ): array {
		return array(
			'$type'      => 'com.atproto.repo.applyWrites#delete',
			'collection' => 'app.bsky.feed.threadgate',
			'rkey'       => $rkey,
		);
	}

	/**
	 * Delete-side counterpart to {@see self::threadgate_sync_writes()}.
	 *
	 * A live gate shares the root rkey (`$stored[0]`), so it is removed with
	 * the records it gated. Returns nothing when no gate is live or the root
	 * rkey is unknown.
	 *
	 * @since 2.2.0
	 *
	 * @param \WP_Post $post   WordPress post.
	 * @param array[]  $stored Stored bsky records (root first).
	 * @return array applyWrites#delete entries (zero or one).
	 */
	private static function threadgate_delete_writes( \WP_Post $post, array $stored ): array {
		if ( ! Threadgate::is_written( $post->ID ) || empty( $stored[0]['tid'] ) ) {
			return array();
		}

		return array( self::threadgate_delete_write( $stored[0]['tid'] ) );
	}

	/**
	 * Record the remote threadgate state that a batch just submitted.
	 *
	 * Takes the outcome captured at batch-build time rather than re-reading
	 * the restriction meta, so a restriction change racing in behind an
	 * in-flight write cannot desync the marker from what was actually sent
	 * (see the in-flight-state rule in the code-style docs).
	 *
	 * @since 2.2.0
	 *
	 * @param int  $post_id WordPress post ID.
	 * @param bool $written Whether the submitted batch leaves a gate live.
	 */
	private static function persist_threadgate_state( int $post_id, bool $written ): void {
		if ( $written ) {
			\update_post_meta( $post_id, Threadgate::META_WRITTEN, '1' );
		} else {
			\delete_post_meta( $post_id, Threadgate::META_WRITTEN );
		}
	}

	/**
	 * Write a single bsky post + document atomically.
	 *
	 * Used for short-form (via `transform()`'s output) and for the
	 * `link-card` / `truncate-link` long-form strategies (via
	 * `build_long_form_records()`'s single-element output).
	 *
	 * `createdAt` defaults to the post's `post_date_gmt` when the record
	 * doesn't already carry one, so the Bluesky timeline mirrors the
	 * WordPress publish date (critical for backfill — otherwise every
	 * re-synced post would stamp with the backfill-run time and
	 * collapse chronological order). `transform()` and the long-form
	 * record builders normally set it already; Publisher only backfills
	 * here when a record arrives without `createdAt` (for example, if a
	 * filter stripped it).
	 *
	 * @param \WP_Post   $post             WordPress post.
	 * @param array      $bsky_record      Pre-composed bsky post record.
	 * @param Post       $bsky_transformer Bsky transformer instance.
	 * @param Document   $doc_transformer  Document transformer instance.
	 * @param array|null $doc_record       Pre-computed document record from
	 *                                     `publish_post()`. Reused as the write
	 *                                     payload so the document is transformed
	 *                                     exactly once per publish — same array
	 *                                     the long-form CID precompute was
	 *                                     derived from, guaranteeing the
	 *                                     embedded document strongRef points at
	 *                                     a CID that actually matches the
	 *                                     record being written even when
	 *                                     `atmosphere_transform_document` is
	 *                                     non-deterministic. Null on the
	 *                                     short-form path (no associatedRefs,
	 *                                     no precompute) — falls back to a
	 *                                     single transform here.
	 * @return array|\WP_Error
	 */
	private static function publish_single(
		\WP_Post $post,
		array $bsky_record,
		Post $bsky_transformer,
		Document $doc_transformer,
		?array $doc_record = null
	): array|\WP_Error {
		if ( empty( $bsky_record['createdAt'] ) ) {
			$bsky_record['createdAt'] = to_iso8601( $post->post_date_gmt );
		}

		if ( null === $doc_record ) {
			$doc_record = $doc_transformer->transform();
		}

		$writes = array(
			array(
				'$type'      => 'com.atproto.repo.applyWrites#create',
				'collection' => 'app.bsky.feed.post',
				'rkey'       => $bsky_transformer->get_rkey(),
				'value'      => $bsky_record,
			),
			array(
				'$type'      => 'com.atproto.repo.applyWrites#create',
				'collection' => 'site.standard.document',
				'rkey'       => $doc_transformer->get_rkey(),
				'value'      => $doc_record,
			),
		);

		$gate   = self::threadgate_sync_writes( $post, $bsky_transformer->get_rkey(), false );
		$writes = \array_merge( $writes, $gate['writes'] );

		$result = API::apply_writes( $writes );

		if ( \is_wp_error( $result ) ) {
			return $result;
		}

		self::store_document_meta( $post->ID, $result, $doc_transformer );
		self::mirror_thread_records_meta(
			$post->ID,
			array(
				self::build_triple_from_result(
					$result,
					0,
					$bsky_transformer->get_uri(),
					$bsky_transformer->get_rkey()
				),
			)
		);

		\delete_post_meta( $post->ID, Post::META_DOC_REF_PENDING );
		if ( null !== $gate['written'] ) {
			self::persist_threadgate_state( $post->ID, $gate['written'] );
		}

		return $result;
	}

	/**
	 * Sequential-writes-with-rollback for thread-strategy publishes.
	 *
	 * Step 1 writes root + doc atomically. Partial meta is persisted
	 * immediately so crash recovery has a pointer to the root record.
	 * Step 2..N writes each reply on its own, with reply refs derived
	 * from the already-persisted thread records. Meta is updated after
	 * each successful create so an interrupted thread is visible.
	 *
	 * On any reply failure, compensating deletes run in reverse order
	 * (tail-first), all meta is cleared, and the original failing
	 * WP_Error is returned. If rollback also fails, the return wraps
	 * both errors and includes the partial thread state.
	 *
	 * @param \WP_Post   $post             WordPress post.
	 * @param array[]    $records          Records from build_long_form_records().
	 * @param Post       $bsky_transformer Bsky transformer instance.
	 * @param Document   $doc_transformer  Document transformer instance.
	 * @param array|null $doc_record       Pre-computed document record from
	 *                                     `publish_post()`. See
	 *                                     {@see self::publish_single()} for
	 *                                     why the document must be
	 *                                     transformed exactly once per
	 *                                     publish.
	 * @return array|\WP_Error
	 */
	private static function publish_thread(
		\WP_Post $post,
		array $records,
		Post $bsky_transformer,
		Document $doc_transformer,
		?array $doc_record = null
	): array|\WP_Error {
		$root_record = $records[0];
		if ( empty( $root_record['createdAt'] ) ) {
			$root_record['createdAt'] = to_iso8601( $post->post_date_gmt );
		}
		$root_rkey = $bsky_transformer->get_rkey();

		if ( null === $doc_record ) {
			$doc_record = $doc_transformer->transform();
		}

		$root_writes = array(
			array(
				'$type'      => 'com.atproto.repo.applyWrites#create',
				'collection' => 'app.bsky.feed.post',
				'rkey'       => $root_rkey,
				'value'      => $root_record,
			),
			array(
				'$type'      => 'com.atproto.repo.applyWrites#create',
				'collection' => 'site.standard.document',
				'rkey'       => $doc_transformer->get_rkey(),
				'value'      => $doc_record,
			),
		);

		$gate        = self::threadgate_sync_writes( $post, $root_rkey, false );
		$root_writes = \array_merge( $root_writes, $gate['writes'] );

		// Only a gate we CREATED in this batch should be undone on rollback;
		// a merge-update of a pre-existing (externally-created) gate must not
		// be deleted. Captured now so a concurrent restriction change can't
		// flip the decision.
		$threadgate_created = ! empty( $gate['writes'] )
			&& 'com.atproto.repo.applyWrites#create' === ( $gate['writes'][0]['$type'] ?? '' );

		$root_result = API::apply_writes( $root_writes );

		if ( \is_wp_error( $root_result ) ) {
			return $root_result;
		}

		$root_triple = self::build_triple_from_result(
			$root_result,
			0,
			$bsky_transformer->get_uri(),
			$root_rkey
		);

		if ( empty( $root_triple['cid'] ) ) {
			// Root + doc were written, but without a CID we can't chain
			// replies. Roll back so a retry starts from a clean slate
			// instead of hitting "record already exists" on the same TID.
			return self::rollback_thread(
				$post,
				array( $root_triple ),
				$doc_transformer,
				new \WP_Error(
					'atmosphere_missing_cid',
					\__( 'Root post created but PDS response lacked a CID; rolling back thread.', 'atmosphere' )
				),
				$threadgate_created
			);
		}

		$thread_records = array( $root_triple );
		$created_at     = to_iso8601( $post->post_date_gmt );

		self::store_document_meta( $post->ID, $root_result, $doc_transformer );
		self::mirror_thread_records_meta( $post->ID, $thread_records );

		// The gate rode in the root batch that just succeeded, so record its
		// state now — not after the reply loop — so a worker interruption
		// mid-thread can't leave a live gate without its marker.
		if ( null !== $gate['written'] ) {
			self::persist_threadgate_state( $post->ID, $gate['written'] );
		}

		\delete_post_meta( $post->ID, Post::META_DOC_REF_PENDING );

		$aggregated_results = $root_result['results'] ?? array();

		$count = \count( $records );
		for ( $i = 1; $i < $count; $i++ ) {
			$reply_rkey   = $bsky_transformer->mint_reply_rkey( $i );
			$reply_record = $records[ $i ];

			if ( empty( $reply_record['createdAt'] ) ) {
				$reply_record['createdAt'] = $created_at;
			}
			$reply_record['reply'] = array(
				'root'   => array(
					'uri' => $thread_records[0]['uri'],
					'cid' => $thread_records[0]['cid'],
				),
				'parent' => array(
					'uri' => $thread_records[ $i - 1 ]['uri'],
					'cid' => $thread_records[ $i - 1 ]['cid'],
				),
			);

			$reply_result = API::apply_writes(
				array(
					array(
						'$type'      => 'com.atproto.repo.applyWrites#create',
						'collection' => 'app.bsky.feed.post',
						'rkey'       => $reply_rkey,
						'value'      => $reply_record,
					),
				)
			);

			if ( \is_wp_error( $reply_result ) ) {
				// `apply_writes` errors are ambiguous: the PDS may have
				// committed the create even when WP got a transport-level
				// failure back (server-side commit + response timeout /
				// connection drop). The rkey is generated locally and is
				// known regardless of commit state, so include a synthetic
				// triple in the rollback list. If the record was never
				// committed, the compensating delete is a no-op (or
				// surfaces in the orphan manifest if the PDS rejects it).
				// If it was committed, rollback cleans it up. Either way
				// we don't leave a live reply that META_THREAD_RECORDS
				// can't see.
				$ambiguous_triple = array(
					'uri' => build_at_uri( get_did(), 'app.bsky.feed.post', $reply_rkey ),
					'cid' => '',
					'tid' => $reply_rkey,
				);
				return self::rollback_thread(
					$post,
					\array_merge( $thread_records, array( $ambiguous_triple ) ),
					$doc_transformer,
					$reply_result,
					$threadgate_created
				);
			}

			$reply_triple = self::build_triple_from_result(
				$reply_result,
				0,
				build_at_uri( get_did(), 'app.bsky.feed.post', $reply_rkey ),
				$reply_rkey
			);

			if ( empty( $reply_triple['cid'] ) ) {
				return self::rollback_thread(
					$post,
					\array_merge( $thread_records, array( $reply_triple ) ),
					$doc_transformer,
					new \WP_Error(
						'atmosphere_missing_cid',
						\__( 'Reply created but PDS response lacked a CID; rolling back thread.', 'atmosphere' )
					),
					$threadgate_created
				);
			}

			$thread_records[] = $reply_triple;
			self::mirror_thread_records_meta( $post->ID, $thread_records );

			$aggregated_results = \array_merge( $aggregated_results, $reply_result['results'] ?? array() );
		}

		return array( 'results' => $aggregated_results );
	}

	/**
	 * Error-data key carrying the failure that triggered a rollback.
	 *
	 * @since 2.2.0
	 *
	 * @var string
	 */
	private const ERROR_KEY_ORIGINAL = 'original_error';

	/**
	 * Error-data key carrying the failure the rollback itself hit.
	 *
	 * @since 2.2.0
	 *
	 * @var string
	 */
	private const ERROR_KEY_ROLLBACK = 'rollback_error';

	/**
	 * Unwrap the failures a Publisher error was built from.
	 *
	 * `atmosphere_thread_rollback_failed` is the one error the Publisher
	 * nests inside another (see {@see Publisher::rollback_thread()}),
	 * and a caller that classifies failures has to be able to see
	 * through it: a rate limit that lands on a thread reply reaches the
	 * caller wrapped in a rollback failure rather than as itself. The
	 * keys live here, next to the method that writes them, so a rename
	 * cannot silently break a consumer.
	 *
	 * An ordinary unwrapped failure returns an empty array, so a caller
	 * can classify the error itself and then walk this without
	 * special-casing the shape.
	 *
	 * @since 2.2.0
	 *
	 * @param \WP_Error $error Failure returned by the Publisher.
	 * @return \WP_Error[] The nested failures, in declaration order.
	 */
	public static function underlying_errors( \WP_Error $error ): array {
		$data = $error->get_error_data();

		if ( ! \is_array( $data ) ) {
			return array();
		}

		$nested = array();

		foreach ( array( self::ERROR_KEY_ORIGINAL, self::ERROR_KEY_ROLLBACK ) as $key ) {
			if ( ( $data[ $key ] ?? null ) instanceof \WP_Error ) {
				$nested[] = $data[ $key ];
			}
		}

		return $nested;
	}

	/**
	 * Delete every already-written record in a partially-published thread.
	 *
	 * Posts are deleted tail-first so the root survives until last —
	 * replies pointing at the (still-live) root remain valid until their
	 * own delete lands. The document record is deleted last.
	 *
	 * Active-record meta is always cleared so the local state stays
	 * consistent with "no published thread." When rollback itself fails,
	 * the partial thread is *also* persisted to `Post::META_ORPHAN_RECORDS`
	 * (and error-logged) so an operator or recovery worker can issue
	 * manual deletes later — the orphan manifest in the returned
	 * `WP_Error` data otherwise disappears the moment the cron closure
	 * returns.
	 *
	 * @param \WP_Post  $post               WordPress post.
	 * @param array[]   $thread_records     Already-written thread records (uri/cid/tid each).
	 * @param Document  $doc_transformer    Document transformer instance.
	 * @param \WP_Error $original_error     The failure that triggered rollback.
	 * @param bool      $threadgate_created Whether this batch created a new threadgate to undo.
	 * @return \WP_Error
	 */
	private static function rollback_thread(
		\WP_Post $post,
		array $thread_records,
		Document $doc_transformer,
		\WP_Error $original_error,
		bool $threadgate_created = false
	): \WP_Error {
		$doc_rkey = $doc_transformer->get_rkey();

		$rollback_writes = array();

		for ( $i = \count( $thread_records ) - 1; $i >= 0; $i-- ) {
			$rollback_writes[] = array(
				'$type'      => 'com.atproto.repo.applyWrites#delete',
				'collection' => 'app.bsky.feed.post',
				'rkey'       => $thread_records[ $i ]['tid'],
			);
		}
		$rollback_writes[] = array(
			'$type'      => 'com.atproto.repo.applyWrites#delete',
			'collection' => 'site.standard.document',
			'rkey'       => $doc_rkey,
		);

		/*
		 * A gated post's threadgate rides in the root batch and shares the
		 * root rkey (thread_records[0] is always the root), so the same
		 * rollback that removes the root post must remove the threadgate —
		 * otherwise it dangles on the PDS pointing at a deleted post. The
		 * flag is captured at batch-build time so a concurrent restriction
		 * change can't make this skip a gate that was actually written.
		 */
		if ( $threadgate_created && ! empty( $thread_records ) ) {
			$rollback_writes[] = self::threadgate_delete_write( $thread_records[0]['tid'] );
		}

		$rollback_result = API::apply_writes( $rollback_writes );

		self::clear_all_record_meta( $post->ID );

		if ( \is_wp_error( $rollback_result ) ) {
			self::persist_orphan_records(
				$post->ID,
				$thread_records,
				$doc_rkey,
				$original_error,
				$rollback_result
			);

			return new \WP_Error(
				'atmosphere_thread_rollback_failed',
				\sprintf(
					/* translators: %s: the original error message. */
					\__( 'Thread publish failed and rollback also failed: %s', 'atmosphere' ),
					$original_error->get_error_message()
				),
				array(
					self::ERROR_KEY_ORIGINAL => $original_error,
					self::ERROR_KEY_ROLLBACK => $rollback_result,
					'partial_records'        => $thread_records,
				)
			);
		}

		return $original_error;
	}

	/**
	 * Record the partial thread state left on the PDS after a failed
	 * rollback so a human (or a future recovery worker) can find it.
	 *
	 * Writes `Post::META_ORPHAN_RECORDS` and error-logs a
	 * machine-parseable summary. The post meta is the source of truth —
	 * the log line is a convenience for ops grepping a filesystem tail.
	 *
	 * TODO: surface the manifest in admin / Site Health / WP-CLI so
	 * orphans don't require a manual `get_post_meta()` to discover.
	 * Tracked in issue 44.
	 *
	 * @param int       $post_id         WordPress post ID.
	 * @param array[]   $thread_records  Thread records that survived rollback.
	 * @param string    $doc_rkey        Document rkey that survived rollback.
	 * @param \WP_Error $original_error  Publish-time error that triggered rollback.
	 * @param \WP_Error $rollback_error  Rollback-time error.
	 */
	private static function persist_orphan_records(
		int $post_id,
		array $thread_records,
		string $doc_rkey,
		\WP_Error $original_error,
		\WP_Error $rollback_error
	): void {
		$entry = array(
			'stamp'          => \gmdate( 'Y-m-d\TH:i:s.000\Z' ),
			'bsky_records'   => $thread_records,
			'doc_rkey'       => $doc_rkey,
			'original_error' => $original_error->get_error_message(),
			'rollback_error' => $rollback_error->get_error_message(),
		);

		$existing = \get_post_meta( $post_id, Post::META_ORPHAN_RECORDS, true );
		if ( ! \is_array( $existing ) ) {
			$existing = array();
		}

		$existing[] = $entry;

		// Cap the manifest so a crash-looping cron can't grow the meta row
		// past MySQL's max_allowed_packet. Most-recent entries win.
		if ( \count( $existing ) > 10 ) {
			$existing = \array_slice( $existing, -10 );
		}

		\update_post_meta( $post_id, Post::META_ORPHAN_RECORDS, $existing );

		debug_log(
			\sprintf(
				'thread rollback failed for post %d; orphans persisted to %s: %s',
				$post_id,
				Post::META_ORPHAN_RECORDS,
				\wp_json_encode( $entry )
			)
		);
	}

	/**
	 * Update the bsky + doc records for an existing post.
	 *
	 * - Stored record count == new record count: in-place update via
	 *   `applyWrites#update` on every bsky record + doc in one atomic
	 *   batch. Preserves TIDs, URIs, and external replies; each record
	 *   just gets a new CID from the PDS. Reply refs are rewired to
	 *   the pre-update CIDs so each record's `reply.parent.cid` still
	 *   resolves — clients treat the mismatch as "parent was edited."
	 * - Record counts differ (strategy change: link-card ↔ teaser-thread,
	 *   or 2-post thread ↔ 3-post thread): delete every existing record
	 *   and republish with the fresh composition. Thread updates via
	 *   this path arrive to followers as a fresh publish (new
	 *   `createdAt`) and any replies other Bluesky users posted become
	 *   orphaned.
	 *
	 * @param \WP_Post $post WordPress post.
	 * @return array|\WP_Error
	 */
	public static function update_post( \WP_Post $post ): array|\WP_Error {
		if ( ! is_post_publishable( $post ) ) {
			return self::delete_post( $post );
		}

		/*
		 * Document-only mode: mirror publish_post()'s gate. Route edits to
		 * a document-only update so a post with no bsky records is not
		 * mistaken for the "half-synced" skip case below. The not-publishable
		 * branch above already delegates deletion to delete_post(), which is
		 * meta-driven and removes only the document when no bsky meta exists.
		 * Run the same reconcile race-guard the dual update paths end with, so
		 * a document edit that races a visibility change is still cleaned up.
		 */
		if ( ! is_bluesky_post_enabled( $post ) ) {
			return self::reconcile_post_after_write( $post, self::update_document_only( $post ) );
		}

		$stored = self::stored_thread_records( $post->ID );

		if ( empty( $stored ) ) {
			/*
			 * Two cases reach this branch:
			 *
			 *   1. Pristine post — `Post::META_TID` is also unset. The
			 *      post was published in WordPress before Atmosphere was
			 *      ever connected (or before its post type became
			 *      supported) and `publish_post()` has never run for it.
			 *      Auto-publishing now would silently turn routine edits
			 *      of legacy content into fresh Bluesky records, which
			 *      consistently surprises users. The deliberate path for
			 *      retro-syncing existing posts is the
			 *      `wp atmosphere backfill` command.
			 *
			 *   2. Failed prior publish — `Post::META_TID` is set (the
			 *      rkey was reserved by `Transformer::get_rkey()` during
			 *      a previous attempt) but `META_URI` is empty so
			 *      `stored_thread_records()` returns empty. The reserved
			 *      TID must be reused on the next attempt, so retry as a
			 *      fresh publish.
			 *
			 * The `META_TID` check is the marker between the two: it is
			 * only ever written by `get_rkey()` once `publish_post()` (or
			 * `rewrite_thread()`) has started running.
			 */
			$had_publish_attempt = (bool) \get_post_meta( $post->ID, Post::META_TID, true );

			if ( ! $had_publish_attempt ) {
				/**
				 * Fires when `update_post()` skips a post that has no
				 * Atmosphere publication history.
				 *
				 * Subscribers can use this to surface the skip (e.g. an
				 * admin notice nudging the user toward Backfill) or to
				 * instrument metrics. Fires exactly once per skipped
				 * update.
				 *
				 * @param \WP_Post $post The post whose update was skipped.
				 */
				\do_action( 'atmosphere_update_skipped_unsynced_post', $post );

				return array();
			}

			return self::publish_post( $post );
		}

		// In-place update path: heal a drifted publication record before
		// composing the post so the embedded publication strongRef points
		// at the current CID. The fresh-publish branch above already heals
		// through its own `publish_post()` call.
		self::maybe_heal_publication();

		foreach ( $stored as $entry ) {
			if ( empty( $entry['tid'] ) ) {
				return new \WP_Error(
					'atmosphere_missing_tid',
					\__( 'Record URIs exist but TIDs are missing.', 'atmosphere' )
				);
			}
		}

		$doc_uri = \get_post_meta( $post->ID, Document::META_URI, true );
		$doc_tid = \get_post_meta( $post->ID, Document::META_TID, true );

		if ( ! $doc_uri ) {
			// Partial state: bsky exists but the document never did.
			// Calling publish() directly here would reuse the existing
			// bsky TID via get_rkey() and the PDS would reject the
			// create as already-existing. Route through rewrite_thread
			// with an empty doc_tid so the existing bsky records are
			// deleted before we republish with fresh TIDs.
			return self::rewrite_thread( $post, $stored, '' );
		}

		if ( ! $doc_tid ) {
			return new \WP_Error(
				'atmosphere_missing_tid',
				\__( 'Record URIs exist but TIDs are missing.', 'atmosphere' )
			);
		}

		$bsky_transformer = new Post( $post );
		$doc_transformer  = new Document( $post );
		$is_short         = $bsky_transformer->is_short_form_post();
		$doc_record       = null;

		/*
		 * Updates have the same strong-ref requirement as initial
		 * publishes: build the document record once, compute the CID from
		 * that exact payload, inject it before composing the Bluesky record,
		 * then write the same document payload in the applyWrites batch.
		 * Reading Document::META_CID here would use the previous document
		 * version, and the updated document write would immediately make the
		 * Bluesky associatedRef stale.
		 */
		if ( ! $is_short ) {
			$doc_record = $doc_transformer->transform();
			$doc_cid    = CID::from_record( $doc_record );

			if ( ! \is_wp_error( $doc_cid ) ) {
				$bsky_transformer->set_document_strong_ref(
					array(
						'uri' => build_at_uri( get_did(), 'site.standard.document', $doc_transformer->get_rkey() ),
						'cid' => $doc_cid,
					)
				);
			} else {
				$bsky_transformer->set_document_strong_ref( null );

				debug_log(
					\sprintf(
						'post %d: document CID precompute failed during update (%s) — updating without document associatedRef',
						$post->ID,
						$doc_cid->get_error_code()
					)
				);
			}
		}

		// Pass the stored count to `build_long_form_records()` so the
		// transformer can preserve the existing thread shape on update
		// instead of triggering a destructive `rewrite_thread()` for
		// shape-shrinking optimisations like the redundant-CTA collapse
		// — that path would re-mint the root URI and orphan external
		// engagement on the original. New posts (no stored records) get
		// the optimised shape; live posts keep theirs forever.
		$new_records = $is_short
			? array( $bsky_transformer->transform() )
			: $bsky_transformer->build_long_form_records( \count( $stored ) );

		// In-place update: matching record counts. Strategy is not
		// compared — a `truncate-link` (count=1) post that switches to
		// a `teaser-thread` whose empty-body guard downgrades to
		// `link-card` (count=1) takes this path. Output is structurally
		// correct because both end up as a single-record post; URIs and
		// TIDs are reused on the bsky side.
		if ( \count( $stored ) === \count( $new_records ) ) {
			if ( 1 === \count( $stored ) ) {
				return self::update_single(
					$post,
					$stored[0],
					$new_records[0],
					$bsky_transformer,
					$doc_transformer,
					$doc_tid,
					$doc_record
				);
			}

			return self::update_thread_in_place(
				$post,
				$stored,
				$new_records,
				$doc_transformer,
				$doc_tid,
				$doc_record
			);
		}

		// Strategy or shape change — delete everything and republish.
		return self::rewrite_thread( $post, $stored, $doc_tid );
	}

	/**
	 * Update only the `site.standard.document` record for a post.
	 *
	 * The document-only counterpart to {@see self::update_single()}, used when
	 * {@see \Atmosphere\is_bluesky_post_enabled()} is false. Reached only for
	 * publishable posts (the not-publishable case is handled by
	 * {@see self::delete_post()} at the top of {@see self::update_post()}).
	 *
	 * When no document has ever been successfully published for the post (no
	 * stored URI), this is a no-op that fires `atmosphere_update_skipped_unsynced_post`
	 * and returns — mirroring the dual-record {@see self::update_post()} guard.
	 * A routine edit must not retro-sync legacy content: turning edits of old
	 * posts into fresh records consistently surprises users, and the deliberate
	 * path for seeding an existing catalogue is the `wp atmosphere backfill`
	 * command. (Document::META_TID is not a reliable "was published" marker here
	 * the way Post::META_TID is on the dual path: {@see Atmosphere::output_document_link()}
	 * speculatively mints it on a front-end pageview, so it cannot distinguish a
	 * legacy post from a failed create — only a stored URI proves a real publish.
	 * Genuine new publishes seed through {@see self::publish_post()}, and failed
	 * creates retry through the publish ladder, so nothing is lost by skipping.)
	 *
	 * A stored URI with a missing TID is a corrupted half-synced state, not an
	 * unseeded one: creating fresh would mint a second document record and orphan
	 * the one the stored URI already points at, so it surfaces an
	 * `atmosphere_missing_tid` error instead — again mirroring {@see self::update_post()}.
	 *
	 * @since 2.2.0
	 *
	 * @param \WP_Post $post WordPress post.
	 * @return array|\WP_Error applyWrites response or error.
	 */
	private static function update_document_only( \WP_Post $post ): array|\WP_Error {
		$doc_uri = \get_post_meta( $post->ID, Document::META_URI, true );
		$doc_tid = \get_post_meta( $post->ID, Document::META_TID, true );

		if ( ! $doc_uri ) {
			/*
			 * No document has ever been successfully published for this post,
			 * so treat this edit as the dual-record path treats an edit of a
			 * never-synced post: skip rather than mint a fresh record. This
			 * keeps routine edits of legacy content from retro-syncing behind
			 * the author's back — that is what the backfill command is for.
			 * Fire the same skip action the dual path fires so subscribers
			 * (admin notices, metrics) behave identically.
			 */
			\do_action( 'atmosphere_update_skipped_unsynced_post', $post );

			return array();
		}

		if ( ! $doc_tid ) {
			/*
			 * A stored URI with no TID is a corrupted record: falling back to a
			 * fresh create would mint a second document and orphan the existing
			 * one. Surface the same error the dual-record update_post() raises.
			 */
			return new \WP_Error(
				'atmosphere_missing_tid',
				\__( 'Record URIs exist but TIDs are missing.', 'atmosphere' )
			);
		}

		return self::write_document_only( $post, 'update', (string) $doc_tid );
	}

	/**
	 * In-place `applyWrites#update` for both bsky + doc, mirroring today's
	 * update path. Extended only to refresh `META_THREAD_RECORDS` with the
	 * post-update CID.
	 *
	 * @param \WP_Post   $post             WordPress post.
	 * @param array      $stored_root      The single stored {uri, cid, tid} triple.
	 * @param array      $new_bsky_record  Freshly composed bsky record.
	 * @param Post       $bsky_transformer Bsky transformer instance.
	 * @param Document   $doc_transformer  Document transformer instance.
	 * @param string     $doc_tid          Document record TID.
	 * @param array|null $doc_record     Pre-computed document record from
	 *                                   `update_post()`. Reused as the write
	 *                                   payload so the injected document
	 *                                   strongRef points at the updated
	 *                                   document record's CID.
	 * @return array|\WP_Error
	 */
	private static function update_single(
		\WP_Post $post,
		array $stored_root,
		array $new_bsky_record,
		Post $bsky_transformer,
		Document $doc_transformer,
		string $doc_tid,
		?array $doc_record = null
	): array|\WP_Error {
		if ( empty( $new_bsky_record['createdAt'] ) ) {
			$new_bsky_record['createdAt'] = to_iso8601( $post->post_date_gmt );
		}

		if ( null === $doc_record ) {
			$doc_record = $doc_transformer->transform();
		}

		$writes = array(
			array(
				'$type'      => 'com.atproto.repo.applyWrites#update',
				'collection' => 'app.bsky.feed.post',
				'rkey'       => $stored_root['tid'],
				'value'      => $new_bsky_record,
			),
			array(
				'$type'      => 'com.atproto.repo.applyWrites#update',
				'collection' => 'site.standard.document',
				'rkey'       => $doc_tid,
				'value'      => $doc_record,
			),
		);

		// Reconcile the gate: create it if the post became gated, merge-update
		// it if the restriction changed, strip/delete it for everybody.
		$gate   = self::threadgate_sync_writes( $post, $stored_root['tid'] );
		$writes = \array_merge( $writes, $gate['writes'] );

		$result = API::apply_writes( $writes );

		if ( \is_wp_error( $result ) ) {
			return $result;
		}

		self::store_document_meta( $post->ID, $result, $doc_transformer );
		self::mirror_thread_records_meta(
			$post->ID,
			array(
				self::build_triple_from_result(
					$result,
					0,
					$stored_root['uri'],
					$stored_root['tid']
				),
			)
		);

		\delete_post_meta( $post->ID, Post::META_DOC_REF_PENDING );
		if ( null !== $gate['written'] ) {
			self::persist_threadgate_state( $post->ID, $gate['written'] );
		}

		return self::reconcile_post_after_write( $post, $result );
	}

	/**
	 * In-place `applyWrites#update` for every record in a thread +
	 * the document, in one atomic batch.
	 *
	 * Preserves URIs/TIDs/external reply integrity; each record's CID
	 * changes (since CID is a content hash). Reply refs are built from
	 * the *pre-update* CIDs stored in `META_THREAD_RECORDS` —
	 * structurally self-consistent at write time, and clients treat any
	 * post-update CID mismatch as "parent was edited" rather than
	 * broken.
	 *
	 * After the write, `META_THREAD_RECORDS` is refreshed with the new
	 * CIDs from the response so future updates chain from current CIDs.
	 *
	 * @param \WP_Post   $post            WordPress post.
	 * @param array[]    $stored          Current {uri, cid, tid} triples in order.
	 * @param array[]    $new_records     Freshly composed bsky records, same count.
	 * @param Document   $doc_transformer Document transformer.
	 * @param string     $doc_tid         Document record TID.
	 * @param array|null $doc_record    Pre-computed document record from
	 *                                  `update_post()`. Reused as the write
	 *                                  payload so the injected document
	 *                                  strongRef points at the updated
	 *                                  document record's CID.
	 * @return array|\WP_Error
	 */
	private static function update_thread_in_place(
		\WP_Post $post,
		array $stored,
		array $new_records,
		Document $doc_transformer,
		string $doc_tid,
		?array $doc_record = null
	): array|\WP_Error {
		$root       = $stored[0];
		$created_at = to_iso8601( $post->post_date_gmt );
		$writes     = array();
		$bsky_count = \count( $new_records );

		if ( null === $doc_record ) {
			$doc_record = $doc_transformer->transform();
		}

		foreach ( $new_records as $i => $record ) {
			if ( empty( $record['createdAt'] ) ) {
				$record['createdAt'] = $created_at;
			}

			if ( $i > 0 ) {
				$record['reply'] = array(
					'root'   => array(
						'uri' => $root['uri'],
						'cid' => $root['cid'],
					),
					'parent' => array(
						'uri' => $stored[ $i - 1 ]['uri'],
						'cid' => $stored[ $i - 1 ]['cid'],
					),
				);
			}

			$writes[] = array(
				'$type'      => 'com.atproto.repo.applyWrites#update',
				'collection' => 'app.bsky.feed.post',
				'rkey'       => $stored[ $i ]['tid'],
				'value'      => $record,
			);
		}

		$writes[] = array(
			'$type'      => 'com.atproto.repo.applyWrites#update',
			'collection' => 'site.standard.document',
			'rkey'       => $doc_tid,
			'value'      => $doc_record,
		);

		// Reconcile the gate against the thread root's rkey.
		$gate   = self::threadgate_sync_writes( $post, $root['tid'] );
		$writes = \array_merge( $writes, $gate['writes'] );

		$result = API::apply_writes( $writes );

		if ( \is_wp_error( $result ) ) {
			return $result;
		}

		$results   = $result['results'] ?? array();
		$refreshed = array();
		foreach ( $stored as $i => $old ) {
			$entry       = $results[ $i ] ?? array();
			$refreshed[] = array(
				'uri' => $old['uri'],
				'cid' => (string) ( $entry['cid'] ?? $old['cid'] ),
				'tid' => $old['tid'],
			);
		}

		self::mirror_thread_records_meta( $post->ID, $refreshed );

		$doc_entry = $results[ $bsky_count ] ?? array();
		if ( ! empty( $doc_entry['uri'] ) ) {
			\update_post_meta( $post->ID, Document::META_URI, $doc_entry['uri'] );
		}
		if ( ! empty( $doc_entry['cid'] ) ) {
			\update_post_meta( $post->ID, Document::META_CID, $doc_entry['cid'] );
		}

		\delete_post_meta( $post->ID, Post::META_DOC_REF_PENDING );
		if ( null !== $gate['written'] ) {
			self::persist_threadgate_state( $post->ID, $gate['written'] );
		}

		return self::reconcile_post_after_write( $post, $result );
	}

	/**
	 * Delete every stored bsky record + the doc atomically, then publish
	 * fresh. Used when the composition strategy changes (single ↔ thread)
	 * or when a thread updates to a thread with a different record count.
	 *
	 * The local meta is cleared between delete and publish so `publish()`
	 * sees a clean slate. If the republish step fails after the delete
	 * succeeded, the pre-rewrite manifest is persisted to
	 * `Post::META_ORPHAN_RECORDS` (marked `phase: rewrite`) so operators
	 * can see what was lost — a subsequent retry of `update()` sees
	 * empty stored records and goes straight to `publish()`, which
	 * self-heals with fresh TIDs.
	 *
	 * @param \WP_Post $post    WordPress post.
	 * @param array[]  $stored  Stored thread records (may be 1-entry).
	 * @param string   $doc_tid Document record TID (may be empty when
	 *                          recovering from a partial state where the
	 *                          bsky records exist but the doc never did).
	 * @return array|\WP_Error
	 */
	private static function rewrite_thread( \WP_Post $post, array $stored, string $doc_tid ): array|\WP_Error {
		$delete_writes = array();
		foreach ( $stored as $record ) {
			if ( empty( $record['tid'] ) ) {
				continue;
			}
			$delete_writes[] = array(
				'$type'      => 'com.atproto.repo.applyWrites#delete',
				'collection' => 'app.bsky.feed.post',
				'rkey'       => $record['tid'],
			);
		}
		if ( '' !== $doc_tid ) {
			$delete_writes[] = array(
				'$type'      => 'com.atproto.repo.applyWrites#delete',
				'collection' => 'site.standard.document',
				'rkey'       => $doc_tid,
			);
		}

		// A gate written at the old root rkey must go with the records it
		// gated; the republish below mints a fresh gate at the new rkey.
		$delete_writes = \array_merge( $delete_writes, self::threadgate_delete_writes( $post, $stored ) );

		if ( ! empty( $delete_writes ) ) {
			$delete_result = API::apply_writes( $delete_writes );

			if ( \is_wp_error( $delete_result ) ) {
				return $delete_result;
			}
		}

		self::clear_all_record_meta( $post->ID );

		$publish_result = self::publish( $post );

		if ( \is_wp_error( $publish_result ) ) {
			self::persist_rewrite_failure( $post->ID, $stored, $doc_tid, $publish_result );
		}

		return $publish_result;
	}

	/**
	 * Record a rewrite-thread failure in the orphan manifest so
	 * operators can trace what was deleted before the republish
	 * step failed. The deleted records are genuinely gone from the
	 * PDS (no recovery is possible), but the manifest gives a
	 * durable trail for audit / user communication.
	 *
	 * @param int       $post_id         Post ID.
	 * @param array[]   $pre_delete      The thread records as they existed before delete.
	 * @param string    $doc_tid         Document TID that was deleted (may be empty).
	 * @param \WP_Error $publish_error   The republish-step failure.
	 */
	private static function persist_rewrite_failure(
		int $post_id,
		array $pre_delete,
		string $doc_tid,
		\WP_Error $publish_error
	): void {
		$entry = array(
			'phase'         => 'rewrite',
			'stamp'         => \gmdate( 'Y-m-d\TH:i:s.000\Z' ),
			'deleted_bsky'  => $pre_delete,
			'deleted_doc'   => $doc_tid,
			'publish_error' => $publish_error->get_error_message(),
		);

		$existing = \get_post_meta( $post_id, Post::META_ORPHAN_RECORDS, true );
		if ( ! \is_array( $existing ) ) {
			$existing = array();
		}

		$existing[] = $entry;

		if ( \count( $existing ) > 10 ) {
			$existing = \array_slice( $existing, -10 );
		}

		\update_post_meta( $post_id, Post::META_ORPHAN_RECORDS, $existing );

		debug_log(
			\sprintf(
				'rewrite_thread republish failed for post %d; deleted records logged to %s: %s',
				$post_id,
				Post::META_ORPHAN_RECORDS,
				$publish_error->get_error_message()
			)
		);
	}

	/**
	 * Maximum writes per `applyWrites` call.
	 *
	 * The AT Protocol `com.atproto.repo.applyWrites` lexicon caps the
	 * `writes` array at 200. We chunk well under that to leave headroom
	 * and keep request bodies small.
	 */
	private const APPLY_WRITES_CHUNK_SIZE = 100;

	/**
	 * Delete every bsky record (root + thread replies) and the document
	 * for a post, plus outbound comment replies when comment publishing
	 * is enabled.
	 *
	 * Handles thread posts (reads `META_THREAD_RECORDS`) and legacy
	 * single-record posts (falls back to the mirrored `META_URI` /
	 * `META_TID` / `META_CID` keys). Outbound comment replies live in
	 * our own repo keyed by their own TIDs — the AT Protocol has no
	 * cascade semantics, so they have to be enumerated alongside the
	 * post records or they orphan on Bluesky. When comment publishing is
	 * disabled, those replies and their local metadata are preserved.
	 *
	 * The post + document deletes and the outbound comment-reply deletes
	 * are submitted as two independent, individually-chunked `applyWrites`
	 * batches (the lexicon caps a single batch at 200). The root batch
	 * goes first: a long reply tail can neither inflate the root batch
	 * past the cap nor, when it fails, block cleanup of the post itself.
	 *
	 * @param \WP_Post $post WordPress post.
	 * @return array|\WP_Error
	 */
	public static function delete_post( \WP_Post $post ): array|\WP_Error {
		$stored  = self::stored_thread_records( $post->ID, true );
		$doc_tid = \get_post_meta( $post->ID, Document::META_TID, true );

		$foreign_comments = array();
		$comment_tids     = is_comment_publishing_enabled()
			? self::collect_published_comment_tids( $post->ID, $foreign_comments )
			: array();

		if ( empty( $stored ) && ! $doc_tid && empty( $comment_tids ) ) {
			/*
			 * Replies from a previous account are the only records left
			 * (a comment-only retry after reconnecting). Say so, rather
			 * than claiming the post has nothing published.
			 */
			if ( ! empty( $foreign_comments ) ) {
				return self::did_mismatch_error(
					array(
						'post_id'          => $post->ID,
						'current_did'      => get_did(),
						'foreign_comments' => $foreign_comments,
					)
				);
			}

			return new \WP_Error(
				'atmosphere_not_published',
				\__( 'This post has not been shared to the ATmosphere.', 'atmosphere' )
			);
		}

		/*
		 * `applyWrites#delete` always targets the currently-connected
		 * repo. If the post's records were minted under a different
		 * DID (disconnect → reconnect-to-different-account, atproto
		 * account migration), issuing the delete against the current
		 * DID would silently no-op while leaving the original records
		 * orphaned on the previous account's PDS. Bail with an
		 * operator-visible error so the situation is at least logged
		 * rather than masked behind a successful-looking cleanup.
		 */
		$bsky_origin_did = record_origin_did(
			(string) \get_post_meta( $post->ID, Post::META_URI, true ),
			(string) \get_post_meta( $post->ID, Post::META_DID, true )
		);
		$doc_origin_did  = record_origin_did(
			(string) \get_post_meta( $post->ID, Document::META_URI, true ),
			(string) \get_post_meta( $post->ID, Document::META_DID, true )
		);

		$bsky_skip = self::record_is_foreign( $bsky_origin_did );
		$doc_skip  = self::record_is_foreign( $doc_origin_did );

		if ( ( $bsky_skip && ! empty( $stored ) ) || ( $doc_skip && $doc_tid ) ) {
			return self::did_mismatch_error(
				array(
					'post_id'         => $post->ID,
					'current_did'     => get_did(),
					'bsky_origin_did' => $bsky_origin_did,
					'doc_origin_did'  => $doc_origin_did,
				)
			);
		}

		$root_writes = array();
		foreach ( $stored as $record ) {
			if ( empty( $record['tid'] ) ) {
				continue;
			}
			$root_writes[] = array(
				'$type'      => 'com.atproto.repo.applyWrites#delete',
				'collection' => 'app.bsky.feed.post',
				'rkey'       => $record['tid'],
			);
		}
		if ( $doc_tid ) {
			$root_writes[] = array(
				'$type'      => 'com.atproto.repo.applyWrites#delete',
				'collection' => 'site.standard.document',
				'rkey'       => $doc_tid,
			);
		}

		// The threadgate shares the root post's rkey and repo, so it is
		// removed with the records it gated (the DID guard above has already
		// cleared this repo for the bsky deletes).
		$root_writes = \array_merge( $root_writes, self::threadgate_delete_writes( $post, $stored ) );

		$comment_writes = array();
		foreach ( $comment_tids as $comment_tid ) {
			$comment_writes[] = array(
				'$type'      => 'com.atproto.repo.applyWrites#delete',
				'collection' => 'app.bsky.feed.post',
				'rkey'       => $comment_tid['tid'],
			);
		}

		if ( empty( $root_writes ) && empty( $comment_writes ) ) {
			return new \WP_Error(
				'atmosphere_not_published',
				\__( 'This post has not been shared to the ATmosphere.', 'atmosphere' )
			);
		}

		$outcome = self::delete_in_decoupled_batches( $root_writes, $comment_writes );

		if ( \is_wp_error( $outcome['root'] ) ) {
			// Nothing was removed remotely; leave all meta intact so a retry can complete.
			return $outcome['root'];
		}

		/*
		 * The post + document records are gone, so clear their local meta
		 * now — before the comment-reply batch is even evaluated. This is
		 * the decoupling guarantee: a comment cascade that overflows or
		 * fails can no longer strand the post in a published-looking state.
		 *
		 * `$outcome['root']` is null only when there were no root writes —
		 * i.e. a comment-only retry after a prior run already cleared the
		 * post/document meta — so there is nothing left to clear and the
		 * call is skipped.
		 */
		if ( null !== $outcome['root'] ) {
			self::clear_all_record_meta( $post->ID );
		}

		if ( \is_wp_error( $outcome['comments'] ) ) {
			// Comment-reply meta is left intact so a re-trash retries just those records.
			return $outcome['comments'];
		}

		if ( null !== $outcome['comments'] ) {
			// Clean up comment meta for every reply we just deleted.
			foreach ( $comment_tids as $comment_tid ) {
				self::clear_comment_record_meta( $comment_tid['comment_id'] );
			}
		}

		return self::merge_decoupled_results( $outcome );
	}

	/**
	 * Collect { comment_id, tid } pairs for all outbound comment replies
	 * on a post. Only comments that actually reached the PDS (META_URI
	 * present) are returned — stale TIDs from a previously-failed
	 * publish would refer to a non-existent record and the delete would
	 * fail.
	 *
	 * Replies that live in a different account's repo are left out too.
	 * The post cascade deletes against the connected repo, where such a
	 * reply does not exist, so including it would issue a pointless
	 * write and, on the trash path, clear its meta while the record
	 * stays on the old account. Skipping it leaves the meta in place for
	 * a reconnect to that account, and on permanent deletion the reply's
	 * own guarded cleanup event logs the mismatch (see #215). Each skipped
	 * reply is logged here as well, because trashing a post does not
	 * delete its comments and so never reaches that event.
	 *
	 * Public so the permanent-delete path (`on_before_delete`) can
	 * collect the same TIDs while comments still exist, before WP's
	 * natural cascade removes them.
	 *
	 * @param int        $post_id Post ID.
	 * @param array|null $foreign Optional. Receives the skipped replies as
	 *                            { comment_id, origin_did } pairs.
	 * @return array<int, array{comment_id:int, tid:string}>
	 */
	public static function collect_published_comment_tids( int $post_id, ?array &$foreign = null ): array {
		$comments = \get_comments(
			array(
				'post_id'    => $post_id,
				'status'     => 'any',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => Comment::META_URI,
						'compare' => 'EXISTS',
					),
				),
				'fields'     => 'ids',

				/*
				 * Force a deterministic order. `get_comments` defaults
				 * to `comment_date_gmt DESC`, which ties for comments
				 * created in the same second — under MySQL 8 / MariaDB
				 * the tie-break is undefined and varies between PHP
				 * versions on CI. Ordering by ID matches creation
				 * order and pins the test contract.
				 */
				'orderby'    => 'comment_ID',
				'order'      => 'ASC',
			)
		);

		$out     = array();
		$foreign = array();

		foreach ( $comments as $comment_id ) {
			$comment_id = (int) $comment_id;
			$tid        = \get_comment_meta( $comment_id, Comment::META_TID, true );

			if ( empty( $tid ) ) {
				continue;
			}

			$origin_did = record_origin_did(
				(string) \get_comment_meta( $comment_id, Comment::META_URI, true ),
				(string) \get_comment_meta( $comment_id, Comment::META_DID, true )
			);

			if ( self::record_is_foreign( $origin_did ) ) {
				$foreign[] = array(
					'comment_id' => $comment_id,
					'origin_did' => $origin_did,
				);

				debug_log(
					\sprintf(
						'Skipped deleting comment %d with its post: its reply lives in the repo of %s, not the connected %s.',
						$comment_id,
						$origin_did,
						get_did()
					)
				);
				continue;
			}

			$out[] = array(
				'comment_id' => $comment_id,
				'tid'        => (string) $tid,
			);
		}

		return $out;
	}

	/**
	 * Delete AT Protocol records by TID without requiring the post to exist.
	 *
	 * Used when a post is permanently deleted and its meta is no longer
	 * accessible to `delete_post()`. Accepts either a single Bluesky TID
	 * string (legacy single-record posts) or an array of TIDs
	 * (thread-strategy posts), plus an optional list of outbound
	 * comment-reply TIDs when comment publishing is enabled. The post +
	 * document deletes and the
	 * comment-reply deletes are submitted as two independent,
	 * individually-chunked `applyWrites` batches (root first) so a long
	 * reply tail can neither overflow the root batch nor block its
	 * cleanup when it fails. Unlike `delete_post()`, this path has no
	 * local meta to reconcile — the post row is already gone — so meta
	 * cleanup is left entirely to the caller (`on_before_delete`). When
	 * comment publishing is disabled, comment-reply TIDs are ignored.
	 *
	 * The post's meta is already gone by the time this runs, so the origin
	 * DIDs captured at delete time are passed in explicitly to drive the
	 * same wrong-repo-delete guard {@see self::delete_post()} applies. An
	 * empty origin (event queued before the guard shipped, or records
	 * predating DID provenance) disables the guard for that record class.
	 *
	 * @param string|string[] $bsky_tids       Bluesky post TID or array of TIDs (may be empty).
	 * @param string          $doc_tid         Document TID (may be empty).
	 * @param string[]        $comment_tids    Comment reply TIDs to delete in a separate batch.
	 * @param string          $threadgate_tid  Root rkey of a written threadgate (empty when none).
	 * @param string          $bsky_origin_did DID the Bluesky records were minted under (may be empty).
	 * @param string          $doc_origin_did  DID the document record was minted under (may be empty).
	 * @return array|\WP_Error
	 */
	public static function delete_post_by_tids( $bsky_tids, string $doc_tid, array $comment_tids = array(), string $threadgate_tid = '', string $bsky_origin_did = '', string $doc_origin_did = '' ): array|\WP_Error {
		if ( \is_string( $bsky_tids ) ) {
			$bsky_tids = '' === $bsky_tids ? array() : array( $bsky_tids );
		} elseif ( ! \is_array( $bsky_tids ) ) {
			$bsky_tids = array();
		}

		$bsky_tids = \array_values( \array_filter( \array_map( 'strval', $bsky_tids ), 'strlen' ) );

		$comment_tids = \array_values( \array_filter( \array_map( 'strval', $comment_tids ), 'strlen' ) );

		if ( $comment_tids && ! is_comment_publishing_enabled() ) {
			/*
			 * A queued comment-only cascade is an intentional no-op while
			 * comment publishing is disabled, not a failure — return an
			 * empty success so the cron handler does not log it as an error.
			 */
			if ( empty( $bsky_tids ) && ! $doc_tid ) {
				return array( 'results' => array() );
			}

			$comment_tids = array();
		}

		if ( empty( $bsky_tids ) && ! $doc_tid && empty( $comment_tids ) ) {
			return new \WP_Error( 'atmosphere_not_published', \__( 'No TIDs provided.', 'atmosphere' ) );
		}

		/*
		 * Same wrong-repo-delete guard as delete_post(), but driven by the
		 * origin DIDs captured before the post row was removed. Bailing
		 * before any write aborts the whole cascade (root + document +
		 * comment replies), matching delete_post()'s all-or-nothing
		 * behaviour on a foreign account.
		 */
		if ( ( self::record_is_foreign( $bsky_origin_did ) && ! empty( $bsky_tids ) )
			|| ( self::record_is_foreign( $doc_origin_did ) && '' !== $doc_tid ) ) {
			return self::did_mismatch_error(
				array(
					'current_did'     => get_did(),
					'bsky_origin_did' => $bsky_origin_did,
					'doc_origin_did'  => $doc_origin_did,
				)
			);
		}

		$root_writes = array();

		foreach ( $bsky_tids as $bsky_tid ) {
			$root_writes[] = array(
				'$type'      => 'com.atproto.repo.applyWrites#delete',
				'collection' => 'app.bsky.feed.post',
				'rkey'       => $bsky_tid,
			);
		}

		if ( $doc_tid ) {
			$root_writes[] = array(
				'$type'      => 'com.atproto.repo.applyWrites#delete',
				'collection' => 'site.standard.document',
				'rkey'       => $doc_tid,
			);
		}

		// The threadgate shares the root post's rkey; the post row is already
		// gone, so its rkey is carried in from the caller's captured state.
		if ( '' !== $threadgate_tid ) {
			$root_writes[] = self::threadgate_delete_write( $threadgate_tid );
		}

		$comment_writes = array();

		foreach ( $comment_tids as $comment_tid ) {
			$comment_writes[] = array(
				'$type'      => 'com.atproto.repo.applyWrites#delete',
				'collection' => 'app.bsky.feed.post',
				'rkey'       => $comment_tid,
			);
		}

		$outcome = self::delete_in_decoupled_batches( $root_writes, $comment_writes );

		if ( \is_wp_error( $outcome['root'] ) ) {
			return $outcome['root'];
		}

		if ( \is_wp_error( $outcome['comments'] ) ) {
			return $outcome['comments'];
		}

		return self::merge_decoupled_results( $outcome );
	}

	/**
	 * Submit a `writes` batch in lexicon-bounded chunks.
	 *
	 * The PDS rejects an `applyWrites` whose `writes` array exceeds 200
	 * entries (`InvalidRequest`), so a high-traffic post with hundreds of
	 * outbound comment replies would otherwise fail the entire cascade
	 * atomically.
	 *
	 * Chunks are submitted sequentially. The first chunk failure is
	 * returned; the operator-visible error code includes how many chunks
	 * had already succeeded so the partial-success state is visible. The
	 * caller is responsible for keeping local meta intact on error so a
	 * retry can complete the remaining chunks.
	 *
	 * On success, results from each chunk are concatenated into a single
	 * `results` array — preserving the shape callers expect from
	 * `API::apply_writes()`.
	 *
	 * @param array $writes Full write batch.
	 * @return array|\WP_Error
	 */
	private static function apply_writes_chunked( array $writes ): array|\WP_Error {
		if ( \count( $writes ) <= self::APPLY_WRITES_CHUNK_SIZE ) {
			return API::apply_writes( $writes );
		}

		$chunks    = \array_chunk( $writes, self::APPLY_WRITES_CHUNK_SIZE );
		$total     = \count( $chunks );
		$results   = array();
		$succeeded = 0;

		foreach ( $chunks as $index => $chunk ) {
			$response = API::apply_writes( $chunk );

			if ( \is_wp_error( $response ) ) {
				$response->add_data(
					array(
						'chunk_index'      => $index,
						'chunks_total'     => $total,
						'chunks_succeeded' => $succeeded,
					),
					'atmosphere_chunked_apply_writes'
				);
				return $response;
			}

			if ( isset( $response['results'] ) && \is_array( $response['results'] ) ) {
				$results = \array_merge( $results, $response['results'] );
			}

			++$succeeded;
		}

		return array( 'results' => $results );
	}

	/**
	 * Submit record deletes as two decoupled `applyWrites` batches: the
	 * post + document first, the outbound comment replies second.
	 *
	 * The two batches are chunked and submitted independently so a long
	 * comment-reply tail can neither push the root batch past the lexicon
	 * write cap nor, when it fails, block cleanup of the post + document
	 * themselves. The root batch is submitted first; callers key local
	 * record-meta cleanup on its success and comment-meta cleanup on the
	 * comment batch's success.
	 *
	 * The comment batch is not attempted when the root batch fails or
	 * comment publishing is disabled before it starts.
	 *
	 * @param array $root_writes    Post + document delete writes (may be empty).
	 * @param array $comment_writes Outbound comment-reply delete writes (may be empty).
	 * @return array{root: array|\WP_Error|null, comments: array|\WP_Error|null}
	 *               Per-batch outcome; an element is null when that batch
	 *               had no writes. `comments` is also null when the root
	 *               batch failed or comment publishing was disabled and
	 *               the comment batch was skipped.
	 */
	private static function delete_in_decoupled_batches( array $root_writes, array $comment_writes ): array {
		$root_result = empty( $root_writes ) ? null : self::apply_writes_chunked( $root_writes );

		if ( \is_wp_error( $root_result ) ) {
			return array(
				'root'     => $root_result,
				'comments' => null,
			);
		}

		$comment_result = empty( $comment_writes ) || ! is_comment_publishing_enabled()
			? null
			: self::apply_writes_chunked( $comment_writes );

		return array(
			'root'     => $root_result,
			'comments' => $comment_result,
		);
	}

	/**
	 * Flatten a decoupled-delete outcome into the single
	 * `array{results: array}` shape callers expect from a successful
	 * `applyWrites`. Batches that were empty or errored contribute nothing.
	 *
	 * @param array $outcome Result of {@see self::delete_in_decoupled_batches()}.
	 * @return array
	 */
	private static function merge_decoupled_results( array $outcome ): array {
		$results = array();

		foreach ( array( $outcome['root'] ?? null, $outcome['comments'] ?? null ) as $batch ) {
			if ( \is_array( $batch ) && isset( $batch['results'] ) && \is_array( $batch['results'] ) ) {
				$results = \array_merge( $results, $batch['results'] );
			}
		}

		return array( 'results' => $results );
	}

	/**
	 * Publish or update the site.standard.publication record.
	 *
	 * @return array|\WP_Error
	 */
	public static function sync_publication(): array|\WP_Error {
		$did = get_did();

		/*
		 * A cron event queued just before `Client::disconnect()` can
		 * still fire after the connection option is cleared. Calling
		 * `putRecord` with an empty `repo` would either malform the
		 * request or — worse — land on whatever DID the auth layer
		 * happened to cache. Bail before either can happen.
		 */
		if ( '' === $did ) {
			return new \WP_Error(
				'atmosphere_not_connected',
				\__( 'Cannot sync the publication record: no active connection.', 'atmosphere' )
			);
		}

		$pub = new Publication( null );

		/*
		 * Always `putRecord`. AT Protocol's `putRecord` is an upsert:
		 * it creates the record when missing and overwrites when
		 * present. A previous version branched between `createRecord`
		 * and `putRecord` based on a locally-persisted URI option;
		 * after disconnect/reconnect-to-a-different-DID that branch
		 * could pick `createRecord` against a repo that already had
		 * the record (PDS replies "already exists") or `putRecord`
		 * against a repo that did not (which `putRecord` handles
		 * fine, but the inconsistency made the local state hard to
		 * reason about). Using `putRecord` unconditionally collapses
		 * both cases into a single upsert against the CURRENT DID +
		 * locally-persisted TID — the rkey is stable across
		 * reconnects, so the record always lands at the same address
		 * for the active owner.
		 */
		$result = API::post(
			'/xrpc/com.atproto.repo.putRecord',
			array(
				'repo'       => $did,
				'collection' => 'site.standard.publication',
				'rkey'       => $pub->get_rkey(),
				'record'     => $pub->transform(),
			)
		);

		/*
		 * Capture the publication's CID from the PDS response so post
		 * publishes can build the publication strongRef without an
		 * extra `getRecord` round-trip. Overwritten on every
		 * successful sync because the CID changes whenever the
		 * publication's content changes.
		 */
		if ( ! \is_wp_error( $result ) && ! empty( $result['cid'] ) ) {
			\update_option( Publication::OPTION_CID, (string) $result['cid'], false );
		}

		return $result;
	}

	/**
	 * Re-sync the publication record when it has drifted from the
	 * record the current transform would produce.
	 *
	 * `sync_publication()` otherwise only runs on a handful of settings
	 * hooks (site title, tagline, icon, theme — {@see Atmosphere::schedule_publication_sync()}).
	 * A change that doesn't fire one of those never reaches the PDS: a
	 * plugin update that alters the record shape, a newly-registered
	 * `atmosphere_transform_publication` / `atmosphere_publication_*`
	 * filter, or the publication-URL normalisation shipped in this
	 * release. The live publication record — and the publication
	 * strongRef every long-form post embeds in `associatedRefs` — would
	 * stay frozen at the last settings-triggered sync, leaving the
	 * Bluesky post pointing at a stale publication CID and standard.site
	 * unable to verify the document against the publication URL.
	 *
	 * Detect that drift on the publish path and heal it before the
	 * post's `associatedRefs` are built, so the post points at the
	 * refreshed publication CID. Cheap when already in sync: one local
	 * transform plus a DAG-CBOR encode, no network. A putRecord only
	 * fires when the locally-computed CID diverges from the last synced
	 * CID, and the sync's response refreshes `OPTION_CID` so the next
	 * publish sees no drift.
	 */
	private static function maybe_heal_publication(): void {
		if ( '' === get_did() ) {
			return;
		}

		/*
		 * No publication has ever been created for this site — there is
		 * nothing to heal yet. The first write happens through the
		 * connect / settings-save flow, which mints the TID.
		 */
		if ( '' === (string) \get_option( Publication::OPTION_TID, '' ) ) {
			return;
		}

		$current = CID::from_record( ( new Publication( null ) )->transform() );

		if ( \is_wp_error( $current ) ) {
			return;
		}

		if ( (string) \get_option( Publication::OPTION_CID, '' ) === $current ) {
			return;
		}

		self::sync_publication();
	}

	/**
	 * Publish a WordPress comment as an app.bsky.feed.post reply.
	 *
	 * Fires `atmosphere_publish_comment_result` once with the final outcome.
	 *
	 * @param \WP_Comment $comment WordPress comment.
	 * @return array|\WP_Error applyWrites response or error.
	 */
	public static function publish_comment( \WP_Comment $comment ): array|\WP_Error {
		if ( ! is_comment_publishing_enabled() ) {
			$result = self::comment_publishing_disabled_error();
			\do_action( 'atmosphere_publish_comment_result', $comment, $result );
			return $result;
		}

		$transformer = new Comment( $comment );
		$rkey        = $transformer->get_rkey();
		$record      = $transformer->transform();

		$writes = array(
			array(
				'$type'      => 'com.atproto.repo.applyWrites#create',
				'collection' => 'app.bsky.feed.post',
				'rkey'       => $rkey,
				'value'      => $record,
			),
		);

		$result = API::apply_writes( $writes );

		if ( ! \is_wp_error( $result ) ) {
			$stored = self::store_comment_result( (int) $comment->comment_ID, $result );
			if ( \is_wp_error( $stored ) ) {
				$result = $stored;
			}
		}

		/**
		 * Fires after a comment publish attempt completes, with the final result.
		 *
		 * Mirrors `atmosphere_publish_post_result`. Fires exactly once per
		 * `publish_comment()` invocation regardless of whether the underlying
		 * API call or the post-publish bookkeeping was the failure.
		 *
		 * @param \WP_Comment     $comment The comment that was published.
		 * @param array|\WP_Error $result  `applyWrites` response on success, `WP_Error` on failure.
		 */
		\do_action( 'atmosphere_publish_comment_result', $comment, $result );

		return $result;
	}

	/**
	 * Update an existing bsky reply for a WordPress comment.
	 *
	 * Falls through to publish_comment when no URI is stored — the URI
	 * is only written after a successful API call, so an absent URI
	 * means the record was never created on the PDS. Keying off the
	 * TID instead would be unsafe because Comment::get_rkey() persists
	 * the TID before the API call, so a failed publish would leave the
	 * TID present and send every subsequent attempt down the #update
	 * path for a record that does not exist.
	 *
	 * @param \WP_Comment $comment WordPress comment.
	 * @return array|\WP_Error
	 */
	public static function update_comment( \WP_Comment $comment ): array|\WP_Error {
		if ( ! is_comment_publishing_enabled() ) {
			return self::comment_publishing_disabled_error();
		}

		$comment_id = (int) $comment->comment_ID;
		$uri        = \get_comment_meta( $comment_id, Comment::META_URI, true );

		if ( empty( $uri ) ) {
			return self::publish_comment( $comment );
		}

		$tid = \get_comment_meta( $comment_id, Comment::META_TID, true );

		if ( empty( $tid ) ) {
			return new \WP_Error( 'atmosphere_missing_tid', \__( 'Comment URI exists but TID is missing.', 'atmosphere' ) );
		}

		$transformer = new Comment( $comment );

		$writes = array(
			array(
				'$type'      => 'com.atproto.repo.applyWrites#update',
				'collection' => 'app.bsky.feed.post',
				'rkey'       => $tid,
				'value'      => $transformer->transform(),
			),
		);

		$result = API::apply_writes( $writes );

		if ( \is_wp_error( $result ) ) {
			return $result;
		}

		$stored = self::store_comment_result( $comment_id, $result );
		if ( \is_wp_error( $stored ) ) {
			return $stored;
		}

		return $result;
	}

	/**
	 * Delete the bsky reply record for a WordPress comment.
	 *
	 * Keys off META_URI rather than META_TID so a previously-failed
	 * publish (which persisted the TID but never wrote the URI) is
	 * correctly treated as nothing-to-delete.
	 *
	 * @param \WP_Comment $comment WordPress comment.
	 * @return array|\WP_Error
	 */
	public static function delete_comment( \WP_Comment $comment ): array|\WP_Error {
		if ( ! is_comment_publishing_enabled() ) {
			return self::comment_publishing_disabled_error();
		}

		$comment_id = (int) $comment->comment_ID;
		$uri        = \get_comment_meta( $comment_id, Comment::META_URI, true );

		if ( empty( $uri ) ) {
			return new \WP_Error( 'atmosphere_not_published', \__( 'This comment has not been shared to the ATmosphere.', 'atmosphere' ) );
		}

		$tid = \get_comment_meta( $comment_id, Comment::META_TID, true );

		if ( empty( $tid ) ) {
			return new \WP_Error( 'atmosphere_missing_tid', \__( 'Comment URI exists but TID is missing.', 'atmosphere' ) );
		}

		/*
		 * Refuse to delete a reply that was minted under a different
		 * account (disconnect + reconnect-to-a-new-DID). Issuing the
		 * delete against the current repo would no-op remotely while
		 * clearing local meta, orphaning the reply on the old PDS.
		 */
		$origin_did = record_origin_did(
			(string) $uri,
			(string) \get_comment_meta( $comment_id, Comment::META_DID, true )
		);
		if ( self::record_is_foreign( $origin_did ) ) {
			return self::did_mismatch_error(
				array(
					'comment_id'  => $comment_id,
					'current_did' => get_did(),
					'origin_did'  => $origin_did,
				)
			);
		}

		$writes = array(
			array(
				'$type'      => 'com.atproto.repo.applyWrites#delete',
				'collection' => 'app.bsky.feed.post',
				'rkey'       => $tid,
			),
		);

		$result = API::apply_writes( $writes );

		if ( \is_wp_error( $result ) ) {
			return $result;
		}

		self::clear_comment_record_meta( $comment_id );

		return $result;
	}

	/**
	 * Delete a bsky comment reply by TID, without needing the comment row.
	 *
	 * Used when a comment is permanently deleted and its meta is no
	 * longer reachable at the point the cron fires. The origin DID is
	 * captured before the row is removed and passed in explicitly to drive
	 * the wrong-repo-delete guard; an empty origin (event queued before the
	 * guard shipped, or a reply predating DID provenance) disables it.
	 *
	 * @param string $tid        Comment record TID.
	 * @param string $origin_did DID the reply was minted under (may be empty).
	 * @return array|\WP_Error
	 */
	public static function delete_comment_by_tid( string $tid, string $origin_did = '' ): array|\WP_Error {
		if ( ! is_comment_publishing_enabled() ) {
			return self::comment_publishing_disabled_error();
		}

		if ( '' === $tid ) {
			return new \WP_Error( 'atmosphere_not_published', \__( 'No TID provided.', 'atmosphere' ) );
		}

		if ( self::record_is_foreign( $origin_did ) ) {
			return self::did_mismatch_error(
				array(
					'tid'         => $tid,
					'current_did' => get_did(),
					'origin_did'  => $origin_did,
				)
			);
		}

		$writes = array(
			array(
				'$type'      => 'com.atproto.repo.applyWrites#delete',
				'collection' => 'app.bsky.feed.post',
				'rkey'       => $tid,
			),
		);

		return API::apply_writes( $writes );
	}

	/**
	 * Build the standard error for a blocked outbound comment write.
	 *
	 * @return \WP_Error
	 */
	private static function comment_publishing_disabled_error(): \WP_Error {
		return new \WP_Error(
			'atmosphere_comment_publishing_disabled',
			\__( 'Comment publishing to Bluesky is disabled.', 'atmosphere' )
		);
	}

	/**
	 * Whether a stored record's origin DID belongs to a different account
	 * than the one currently connected.
	 *
	 * `applyWrites#delete` always targets the currently-connected repo, so
	 * deleting a record minted under a previous DID (disconnect +
	 * reconnect-to-a-different-account, atproto account migration) would
	 * silently no-op while leaving the original orphaned on the old PDS.
	 * Callers use this to bail with an operator-visible error instead. An
	 * empty origin (records predating DID provenance, or an already-queued
	 * cron event from before this guard shipped) or an empty current DID
	 * (not connected) disables the check so legitimate cleanups are never
	 * blocked on missing information.
	 *
	 * @param string $origin_did DID the record was minted under.
	 * @return bool
	 */
	private static function record_is_foreign( string $origin_did ): bool {
		$current_did = get_did();

		return '' !== $origin_did && '' !== $current_did && $origin_did !== $current_did;
	}

	/**
	 * Build the standard error for a refused wrong-repo delete.
	 *
	 * Shared by every delete path that applies {@see self::record_is_foreign()}
	 * so the error code, translated message, and shape stay identical. The
	 * `$data` payload varies per call site (post/comment identifiers and the
	 * relevant origin DIDs) for the operator breadcrumb.
	 *
	 * @param array $data Context for the error (identifiers, origin/current DIDs).
	 * @return \WP_Error
	 */
	private static function did_mismatch_error( array $data ): \WP_Error {
		return new \WP_Error(
			'atmosphere_did_mismatch',
			\__( 'Cannot delete records that were created under a different connected account.', 'atmosphere' ),
			$data
		);
	}

	/**
	 * Delete every AT Protocol record meta key from a comment.
	 *
	 * Single definition of the comment record-meta key set so a new key
	 * (like `Comment::META_DID`) is added in one place instead of the
	 * several cleanup sites that clear a fully-deleted reply.
	 *
	 * @param int $comment_id Comment ID.
	 */
	public static function clear_comment_record_meta( int $comment_id ): void {
		\delete_comment_meta( $comment_id, Comment::META_TID );
		\delete_comment_meta( $comment_id, Comment::META_URI );
		\delete_comment_meta( $comment_id, Comment::META_CID );
		\delete_comment_meta( $comment_id, Comment::META_DID );
		\delete_comment_meta( $comment_id, Reaction_Sync::META_SOURCE_ID );
	}

	/**
	 * Persist the document record's URI/CID from an applyWrites response.
	 *
	 * The document is written at `$doc_index` (index 1 in dual-record
	 * batches, 0 in document-only batches) of the first applyWrites
	 * batch. Post meta
	 * (`Post::META_URI` / `META_TID` / `META_CID`) is owned by
	 * `mirror_thread_records_meta()` and intentionally not touched here
	 * — single mirroring point keeps the two paths from drifting.
	 *
	 * @param int      $post_id         Post ID.
	 * @param array    $result          applyWrites response.
	 * @param Document $doc_transformer Document transformer.
	 * @param int      $doc_index       Index of the document entry in `results`. Default 1 (dual-record batch); 0 for a document-only batch.
	 */
	private static function store_document_meta( int $post_id, array $result, Document $doc_transformer, int $doc_index = 1 ): void {
		$doc_entry = $result['results'][ $doc_index ] ?? null;

		if ( null === $doc_entry ) {
			return;
		}

		$uri = $doc_entry['uri'] ?? '';
		$cid = $doc_entry['cid'] ?? '';

		\update_post_meta( $post_id, Document::META_URI, $uri ?: $doc_transformer->get_uri() );

		if ( $cid ) {
			\update_post_meta( $post_id, Document::META_CID, $cid );
		}
	}

	/**
	 * Store the applyWrites response for a comment publish/update.
	 *
	 * Mirrors the comment's AT-URI into Reaction_Sync::META_SOURCE_ID so
	 * that when listRecords feeds our own reply back through the inbound
	 * sync, find_comment_by_source_id() matches this row and skips it.
	 *
	 * Treats a 2xx response that omits `results[0].uri` as a failure
	 * and returns a WP_Error. A locally-synthesized URI fallback would
	 * make a malformed server response indistinguishable from a clean
	 * publish, poison the dedup key, and steer later update/delete
	 * calls at a record that may not exist.
	 *
	 * @param int   $comment_id WordPress comment ID.
	 * @param array $result     applyWrites response.
	 * @return true|\WP_Error True on success, WP_Error on missing URI.
	 */
	private static function store_comment_result( int $comment_id, array $result ): true|\WP_Error {
		$first = $result['results'][0] ?? array();
		$uri   = $first['uri'] ?? '';
		$cid   = $first['cid'] ?? '';

		if ( '' === $uri ) {
			return new \WP_Error(
				'atmosphere_missing_uri',
				\__( 'applyWrites response did not include a record URI.', 'atmosphere' )
			);
		}

		\update_comment_meta( $comment_id, Comment::META_URI, $uri );
		\update_comment_meta( $comment_id, Reaction_Sync::META_SOURCE_ID, $uri );

		if ( $cid ) {
			\update_comment_meta( $comment_id, Comment::META_CID, $cid );
		}

		return true;
	}

	/**
	 * Read the ordered thread records for a post.
	 *
	 * Prefers `Post::META_THREAD_RECORDS`. Falls back to legacy single-record
	 * meta so posts published before this key existed still delete/update
	 * correctly.
	 *
	 * @param int  $post_id          Post ID.
	 * @param bool $include_bare_tid Include a reserved TID even when URI is absent.
	 * @return array[] Array of { uri, cid, tid } triples, possibly empty.
	 */
	private static function stored_thread_records( int $post_id, bool $include_bare_tid = false ): array {
		$stored = \get_post_meta( $post_id, Post::META_THREAD_RECORDS, true );
		if ( \is_array( $stored ) && ! empty( $stored ) ) {
			return $stored;
		}

		$uri = \get_post_meta( $post_id, Post::META_URI, true );
		$tid = \get_post_meta( $post_id, Post::META_TID, true );
		$cid = \get_post_meta( $post_id, Post::META_CID, true );

		// A bare TID without a URI means the rkey was reserved via
		// Transformer::get_rkey() but no create ever succeeded on the
		// PDS (e.g. a prior publish failed mid-step, or a rewrite_thread
		// republish failed). Treat that as "nothing published" so the
		// caller falls back to a fresh publish and the reserved TID is
		// reused on the next attempt.
		if ( ! $uri && ( ! $include_bare_tid || ! $tid ) ) {
			return array();
		}

		if ( ! $uri && $tid ) {
			/*
			 * Synthesize the URI from the DID that minted the TID, not
			 * the currently-connected DID. After a disconnect+reconnect
			 * to a different account, `get_did()` would otherwise build
			 * an AT-URI pointing at the new account's repo for a record
			 * that lives (or never landed) under the previous account.
			 */
			$origin_did = (string) \get_post_meta( $post_id, Post::META_DID, true );
			if ( '' === $origin_did ) {
				$origin_did = get_did();
			}
			$uri = build_at_uri( $origin_did, 'app.bsky.feed.post', (string) $tid );
		}

		return array(
			array(
				'uri' => (string) $uri,
				'cid' => (string) $cid,
				'tid' => (string) $tid,
			),
		);
	}

	/**
	 * Persist the thread-records meta, mirror the root into the legacy
	 * single-record meta, and rebuild the flat per-URI index used by
	 * inbound reaction sync to resolve reply URIs back to the post.
	 *
	 * @param int     $post_id        Post ID.
	 * @param array[] $thread_records Ordered thread records.
	 */
	private static function mirror_thread_records_meta( int $post_id, array $thread_records ): void {
		\update_post_meta( $post_id, Post::META_THREAD_RECORDS, $thread_records );

		// Rebuild the flat URI index so reaction sync can resolve replies.
		\delete_post_meta( $post_id, Post::META_URI_INDEX );
		foreach ( $thread_records as $record ) {
			if ( ! empty( $record['uri'] ) ) {
				\add_post_meta( $post_id, Post::META_URI_INDEX, $record['uri'] );
			}
		}

		if ( empty( $thread_records ) ) {
			return;
		}

		$root = $thread_records[0];
		if ( ! empty( $root['uri'] ) ) {
			\update_post_meta( $post_id, Post::META_URI, $root['uri'] );
		}
		if ( ! empty( $root['tid'] ) ) {
			\update_post_meta( $post_id, Post::META_TID, $root['tid'] );
		}
		if ( ! empty( $root['cid'] ) ) {
			\update_post_meta( $post_id, Post::META_CID, $root['cid'] );
		}
	}

	/**
	 * Build a single { uri, cid, tid } triple from an `applyWrites`
	 * result entry. Falls back to the transformer-computed URI when the
	 * PDS response omits one. Callers pass the rkey in because thread
	 * replies are created with a freshly-generated TID that isn't
	 * recoverable from the response URI alone.
	 *
	 * @param array  $result         applyWrites response.
	 * @param int    $index          Zero-based index into `$result['results']`.
	 * @param string $fallback_uri   AT-URI to use if the response omits one.
	 * @param string $tid            Known rkey (generated client-side).
	 * @return array{ uri: string, cid: string, tid: string }
	 */
	private static function build_triple_from_result( array $result, int $index, string $fallback_uri, string $tid ): array {
		$entry = $result['results'][ $index ] ?? array();

		return array(
			'uri' => (string) ( $entry['uri'] ?? $fallback_uri ),
			'cid' => (string) ( $entry['cid'] ?? '' ),
			'tid' => $tid,
		);
	}

	/**
	 * Clear every post-meta key tied to AT Protocol records for the post.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function clear_all_record_meta( int $post_id ): void {
		\delete_post_meta( $post_id, Post::META_THREAD_RECORDS );
		\delete_post_meta( $post_id, Post::META_URI_INDEX );
		\delete_post_meta( $post_id, Post::META_URI );
		\delete_post_meta( $post_id, Post::META_TID );
		\delete_post_meta( $post_id, Post::META_CID );
		\delete_post_meta( $post_id, Post::META_DOC_REF_PENDING );
		\delete_post_meta( $post_id, Document::META_URI );
		\delete_post_meta( $post_id, Document::META_TID );
		\delete_post_meta( $post_id, Document::META_CID );
		\delete_post_meta( $post_id, Threadgate::META_WRITTEN );
	}
}
