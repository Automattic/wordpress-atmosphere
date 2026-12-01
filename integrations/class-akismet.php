<?php
/**
 * Akismet integration.
 *
 * Replies, likes and reposts imported from Bluesky go through
 * `preprocess_comment`, where Akismet makes its spam verdict. An import has
 * no browser-issued Akismet nonce, so without this every import would count
 * as a failed nonce check, and Akismet's discarding of obvious spam would
 * end the sync with `die()`.
 *
 * @package Atmosphere
 */

namespace Atmosphere\Integrations;

use Atmosphere\Reaction_Sync;

\defined( 'ABSPATH' ) || exit;

/**
 * Switches off Akismet's nonce check and discarding while a reaction is imported.
 */
class Akismet {

	/**
	 * Register hooks around Akismet's own `preprocess_comment` callback (priority 1).
	 */
	public static function init(): void {
		\add_filter( 'preprocess_comment', array( self::class, 'adjust_for_import' ), 0 );
		\add_filter( 'preprocess_comment', array( self::class, 'restore' ), PHP_INT_MAX );
	}

	/**
	 * Adjust Akismet's checks when the comment is an import.
	 *
	 * - The nonce check is off: an import has no browser-issued nonce.
	 * - Discarding is off: with "discard the worst spam" on, Akismet ends
	 *   the request with `die()`, before the sync has saved its progress,
	 *   so the next sync hits the same reply and stops again. The reply is
	 *   stored as spam instead.
	 *
	 * `Reaction_Sync` passes the protocol meta in `comment_meta`. Not the
	 * agent: a commenter sets that through the User-Agent header, while no
	 * comment form, REST or XML-RPC request can set `comment_meta`.
	 *
	 * @param array $comment_data Comment data, slashed.
	 * @return array Unchanged comment data.
	 */
	public static function adjust_for_import( $comment_data ) {
		if ( \is_array( $comment_data ) && 'atproto' === ( $comment_data['comment_meta'][ Reaction_Sync::META_PROTOCOL ] ?? '' ) ) {
			\add_filter( 'akismet_comment_nonce', array( self::class, 'nonce_inactive' ) );
			\add_filter( 'pre_option_akismet_strictness', array( self::class, 'no_discard' ) );
		}

		return $comment_data;
	}

	/**
	 * Restore Akismet's checks.
	 *
	 * @param array $comment_data Comment data, slashed.
	 * @return array Unchanged comment data.
	 */
	public static function restore( $comment_data ) {
		\remove_filter( 'akismet_comment_nonce', array( self::class, 'nonce_inactive' ) );
		\remove_filter( 'pre_option_akismet_strictness', array( self::class, 'no_discard' ) );

		return $comment_data;
	}

	/**
	 * The strictness setting with which Akismet never discards.
	 *
	 * @return string
	 */
	public static function no_discard(): string {
		return '0';
	}

	/**
	 * The nonce setting Akismet skips the check for.
	 *
	 * @return string
	 */
	public static function nonce_inactive(): string {
		return 'inactive';
	}
}
