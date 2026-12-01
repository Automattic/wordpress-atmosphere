<?php
/**
 * Akismet integration.
 *
 * Replies, likes and reposts imported from Bluesky go through
 * `preprocess_comment`, where Akismet makes its spam verdict. An import has
 * no browser-issued Akismet nonce, so without this every import would count
 * as a failed nonce check.
 *
 * @package Atmosphere
 */

namespace Atmosphere\Integrations;

use Atmosphere\Reaction_Sync;

\defined( 'ABSPATH' ) || exit;

/**
 * Switches off Akismet's nonce check while a reaction is imported.
 */
class Akismet {

	/**
	 * Register hooks around Akismet's own `preprocess_comment` callback (priority 1).
	 */
	public static function init(): void {
		\add_filter( 'preprocess_comment', array( self::class, 'disable_nonce_check' ), 0 );
		\add_filter( 'preprocess_comment', array( self::class, 'restore_nonce_check' ), PHP_INT_MAX );
	}

	/**
	 * Switch Akismet's nonce check off when the comment is an import.
	 *
	 * `Reaction_Sync` passes the protocol meta in `comment_meta`. Not the
	 * agent: a commenter sets that through the User-Agent header, while no
	 * comment form, REST or XML-RPC request can set `comment_meta`.
	 *
	 * @param array $comment_data Comment data, slashed.
	 * @return array Unchanged comment data.
	 */
	public static function disable_nonce_check( $comment_data ) {
		if ( \is_array( $comment_data ) && 'atproto' === ( $comment_data['comment_meta'][ Reaction_Sync::META_PROTOCOL ] ?? '' ) ) {
			\add_filter( 'akismet_comment_nonce', array( self::class, 'nonce_inactive' ) );
		}

		return $comment_data;
	}

	/**
	 * Switch Akismet's nonce check back on.
	 *
	 * @param array $comment_data Comment data, slashed.
	 * @return array Unchanged comment data.
	 */
	public static function restore_nonce_check( $comment_data ) {
		\remove_filter( 'akismet_comment_nonce', array( self::class, 'nonce_inactive' ) );

		return $comment_data;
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
