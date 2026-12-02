<?php
/**
 * Akismet integration.
 *
 * Replies, likes and reposts imported from Bluesky go through
 * `preprocess_comment`, where Akismet makes its spam verdict. An import has
 * no browser-issued Akismet nonce, so without this every import would count
 * as a failed nonce check, and Akismet's discarding of obvious spam would
 * end the sync with `die()`. Akismet also describes the sender with the IP,
 * user agent and headers of the current request, which for an import is the
 * site's own cron.
 *
 * @package Atmosphere
 */

namespace Atmosphere\Integrations;

use Atmosphere\Reaction_Sync;

\defined( 'ABSPATH' ) || exit;

/**
 * Adjusts Akismet's nonce check, discarding and request details while a reaction is imported.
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
	 * - The request details are the comment's own: Akismet sends the IP, user
	 *   agent, referrer and headers of the current request, and for an import
	 *   that is the site's own cron or WP-CLI. Akismet scored those imports as
	 *   spam, and the same comments as not spam on its own recheck.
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
			\add_filter( 'akismet_request_args', array( self::class, 'as_recheck' ), 10, 2 );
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
		\remove_filter( 'akismet_request_args', array( self::class, 'as_recheck' ), 10 );

		return $comment_data;
	}

	/**
	 * Check an import the way Akismet rechecks a stored comment.
	 *
	 * The current request is the cron or WP-CLI run that imports the reaction,
	 * not the person who wrote it on Bluesky. Like `Akismet::check_db_comment()`,
	 * the check sends the comment's own IP and agent, no referrer, and none of
	 * the current request's headers.
	 *
	 * @param array  $request  Request data Akismet sends.
	 * @param string $endpoint Akismet API endpoint.
	 * @return array Request data with the comment's own details.
	 */
	public static function as_recheck( $request, $endpoint ) {
		if ( 'comment-check' !== $endpoint || ! \is_array( $request ) ) {
			return $request;
		}

		$request['user_ip']    = (string) ( $request['comment_author_IP'] ?? '' );
		$request['user_agent'] = (string) ( $request['comment_agent'] ?? '' );
		$request['referrer']   = '';

		foreach ( \array_keys( $request ) as $key ) {
			if ( \preg_match( '/^(HTTP_|REMOTE_ADDR|REQUEST_URI|DOCUMENT_URI|POST_)/', (string) $key ) ) {
				unset( $request[ $key ] );
			}
		}

		return $request;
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
