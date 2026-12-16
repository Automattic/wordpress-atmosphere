<?php
/**
 * Tests for ATmosphere helper functions.
 *
 * @package Atmosphere
 */

namespace Atmosphere\Tests;

use Atmosphere\OAuth\Client;
use function Atmosphere\reconnect_url;
use function Atmosphere\share_status;
use function Atmosphere\reauth_reason_lead;
use function Atmosphere\parse_at_uri;
use function Atmosphere\record_origin_did;
use function Atmosphere\post_web_url;
use function Atmosphere\build_at_uri;
use function Atmosphere\appview_url;
use function Atmosphere\get_identity;
use function Atmosphere\set_identity;
use function Atmosphere\sanitize_text;
use function Atmosphere\truncate_text;
use function Atmosphere\truncate_graphemes;
use function Atmosphere\grapheme_length;
use function Atmosphere\to_iso8601;
use function Atmosphere\is_post_publishable;
use function Atmosphere\get_publishable_content;
use function Atmosphere\flush_publishable_content_cache;
use function Atmosphere\is_sharing_enabled;
use function Atmosphere\is_connection_only_mode;
use function Atmosphere\is_auto_publish_enabled;
use function Atmosphere\is_reaction_sync_enabled;
use function Atmosphere\is_reply_sync_enabled;
use function Atmosphere\get_connection;
use function Atmosphere\debug_log;
use function Atmosphere\is_comment_publishing_enabled;
use function Atmosphere\is_bluesky_post_enabled;
use function Atmosphere\reauth_lead_for_current_user;
use function Atmosphere\rendered_html_contains_image;
use function Atmosphere\image_alts_from_rendered_html;
use function Atmosphere\first_image_alt;
use function Atmosphere\render_publishable_content;

/**
 * Function tests.
 */
class Test_Functions extends \WP_UnitTestCase {

	/**
	 * Test parsing a valid AT-URI.
	 */
	public function test_parse_at_uri_valid() {
		$result = parse_at_uri( 'at://did:plc:abc123/app.bsky.feed.post/3k2la7b2zoq2s' );

		$this->assertIsArray( $result );
		$this->assertSame( 'did:plc:abc123', $result['did'] );
		$this->assertSame( 'app.bsky.feed.post', $result['collection'] );
		$this->assertSame( '3k2la7b2zoq2s', $result['rkey'] );
	}

	/**
	 * The origin DID comes from the stored AT-URI, which names the repo the
	 * last successful write landed in, even when the DID meta says otherwise.
	 */
	public function test_record_origin_did_prefers_the_uri() {
		$this->assertSame(
			'did:plc:old',
			record_origin_did( 'at://did:plc:old/site.standard.document/3k2la7', 'did:plc:new' )
		);
	}

	/**
	 * Without a usable URI the stored DID meta is the only source left.
	 */
	public function test_record_origin_did_falls_back_to_the_stored_did() {
		$this->assertSame( 'did:plc:old', record_origin_did( '', 'did:plc:old' ) );
		$this->assertSame( 'did:plc:old', record_origin_did( 'not-an-at-uri', 'did:plc:old' ) );
		$this->assertSame( 'did:plc:old', record_origin_did( 'at://alice.bsky.social/app.bsky.feed.post/3k2la7', 'did:plc:old' ) );
	}

	/**
	 * Nothing to go on means an unknown origin.
	 */
	public function test_record_origin_did_is_empty_without_provenance() {
		$this->assertSame( '', record_origin_did( '', '' ) );
	}

	/**
	 * A well-formed post URI becomes a profile/post link.
	 */
	public function test_post_web_url_builds_the_appview_link() {
		$this->assertSame(
			'https://bsky.app/profile/did:plc:abc123/post/3k2la7',
			post_web_url( 'at://did:plc:abc123/app.bsky.feed.post/3k2la7' )
		);
	}

	/**
	 * Anything that is not exactly one of our post URIs yields no link at
	 * all, never a half-built one. `parse_at_uri()` alone would accept an
	 * empty rkey and ignore a trailing segment.
	 *
	 * @dataProvider malformed_post_uris
	 *
	 * @param string $uri The URI to reject.
	 */
	public function test_post_web_url_rejects_malformed_uris( string $uri ) {
		$this->assertSame( '', post_web_url( $uri ) );
	}

	/**
	 * URIs that must not produce a link.
	 *
	 * @return array<string, array{string}>
	 */
	public function malformed_post_uris(): array {
		return array(
			'empty rkey (trailing slash)' => array( 'at://did:plc:abc123/app.bsky.feed.post/' ),
			'empty did'                   => array( 'at:///app.bsky.feed.post/3k2la7' ),
			'extra trailing segment'      => array( 'at://did:plc:abc123/app.bsky.feed.post/3k2la7/extra' ),
			'document collection'         => array( 'at://did:plc:abc123/site.standard.document/3k2la7' ),
			'not an at uri'               => array( 'https://bsky.app/profile/did:plc:abc123/post/3k2la7' ),
			'empty string'                => array( '' ),
		);
	}

	/**
	 * Test parsing an invalid AT-URI returns false.
	 */
	public function test_parse_at_uri_invalid() {
		$this->assertFalse( parse_at_uri( 'https://example.com' ) );
		$this->assertFalse( parse_at_uri( 'at://did:plc:abc123' ) );
		$this->assertFalse( parse_at_uri( '' ) );
	}

	/**
	 * Test building an AT-URI.
	 */
	public function test_build_at_uri() {
		$uri = build_at_uri( 'did:plc:abc123', 'app.bsky.feed.post', 'rkey123' );

		$this->assertSame( 'at://did:plc:abc123/app.bsky.feed.post/rkey123', $uri );
	}

	/**
	 * Test sanitize_text strips HTML and normalises whitespace.
	 */
	public function test_sanitize_text() {
		$this->assertSame( 'Hello World', sanitize_text( '<p>Hello   World</p>' ) );
		$this->assertSame( 'a & b', sanitize_text( 'a &amp; b' ) );
	}

	/**
	 * Line breaks, horizontal rules and table cell boundaries become a space,
	 * so the words on either side (or a hashtag after them) are not glued
	 * together.
	 */
	public function test_sanitize_text_separates_line_breaks_rules_and_cells() {
		$this->assertSame( 'Line one #tag', sanitize_text( 'Line one<br>#tag' ) );
		$this->assertSame( 'Line one two three', sanitize_text( 'Line one<br/>two<BR class="x" />three' ) );
		$this->assertSame( 'One #WordPress two', sanitize_text( '<table><tr><td>One</td><td>#WordPress</td><th>two</th></tr></table>' ) );
		$this->assertSame( 'Line one', sanitize_text( "Line one<br>\n" ) );
		$this->assertSame( 'Part one part two #tag', sanitize_text( 'Part one<hr>part two<HR class="wp-block-separator" />#tag' ) );
		$this->assertSame( 'onetwo', sanitize_text( 'one<html>two' ), 'Only a real `<hr>` is a separator.' );
		$this->assertSame( 'onetwo', sanitize_text( 'one<brave>two</brave>' ), 'Only a real `<br>` is a separator.' );
	}

	/**
	 * Entity-encoded markup must not survive as live tags. WordPress stores
	 * values like the site title HTML-entity encoded, so `<b>` arrives as
	 * `&lt;b&gt;`. sanitize_text() decodes before stripping, so the decoded
	 * tag is removed rather than re-materialising as live markup in the
	 * record.
	 */
	public function test_sanitize_text_removes_entity_encoded_markup() {
		$this->assertSame( 'Bad', sanitize_text( '&lt;b&gt;Bad&lt;/b&gt;' ) );
		$this->assertSame( '', sanitize_text( '&lt;script&gt;alert(1)&lt;/script&gt;' ) );
		$this->assertStringNotContainsString( '<', sanitize_text( '&lt;img src=x onerror=alert(1)&gt;' ) );
	}

	/**
	 * Unicode whitespace (NBSP, ideographic space) collapses and trims
	 * just like ASCII whitespace. Without the `/u` regex flag a NBSP-only
	 * string would survive both the collapse and the trim and leak
	 * downstream as fake "prose."
	 */
	public function test_sanitize_text_normalises_unicode_whitespace() {
		$this->assertSame( 'A B', sanitize_text( "A\xC2\xA0\xC2\xA0B" ) );
		$this->assertSame( 'A B', sanitize_text( "A\xE3\x80\x80B" ) );
		$this->assertSame( '', sanitize_text( "\xC2\xA0\xC2\xA0" ) );
		$this->assertSame( '', sanitize_text( "\xE3\x80\x80\xE3\x80\x80" ) );
	}

	/**
	 * `/u`-mode preg_replace returns null on malformed UTF-8; the
	 * function must not TypeError when that happens. Locks in the
	 * defensive `is_string` fallback.
	 */
	public function test_sanitize_text_handles_invalid_utf8_without_fataling() {
		// 0xC3 0x28 is a malformed UTF-8 sequence (continuation byte missing).
		$result = sanitize_text( "ok \xC3\x28 still here" );
		$this->assertIsString( $result );
		$this->assertNotSame( '', $result );
	}

	/**
	 * Test truncate_text respects limit.
	 */
	public function test_truncate_text_short() {
		$this->assertSame( 'Hello', truncate_text( 'Hello', 300 ) );
	}

	/**
	 * Returns text unchanged when it already fits the grapheme budget.
	 */
	public function test_truncate_graphemes_returns_short_text_unchanged() {
		$this->assertSame( 'Hello', truncate_graphemes( 'Hello', 500 ) );
	}

	/**
	 * Hard-clamps plain ASCII text at the grapheme limit and does NOT
	 * append an ellipsis — canonical fields like publication `name`
	 * must not have their grapheme budget burned by a marker.
	 */
	public function test_truncate_graphemes_hard_clamps_without_marker() {
		$text   = \str_repeat( 'a', 600 );
		$result = truncate_graphemes( $text, 500 );

		$this->assertSame( 500, \mb_strlen( $result ) );
		$this->assertStringEndsNotWith( '…', $result );
		$this->assertStringEndsNotWith( '...', $result );
	}

	/**
	 * Empty input is returned unchanged regardless of the limit.
	 */
	public function test_truncate_graphemes_returns_empty_string_unchanged() {
		$this->assertSame( '', truncate_graphemes( '', 500 ) );
		$this->assertSame( '', truncate_graphemes( '', 0 ) );
	}

	/**
	 * Text exactly at the limit (`length === max_graphemes`) is returned
	 * unchanged — the comparison is inclusive.
	 */
	public function test_truncate_graphemes_returns_text_at_exact_limit_unchanged() {
		$text = \str_repeat( 'x', 500 );
		$this->assertSame( $text, truncate_graphemes( $text, 500 ) );
	}

	/**
	 * A negative limit clamps to an empty string. Without the guard,
	 * `grapheme_substr( 'hello', 0, -1 )` returns `'hell'` — the
	 * substring API interprets negative length as "drop N from the
	 * end", which is the opposite of a clamp.
	 */
	public function test_truncate_graphemes_returns_empty_for_negative_limit() {
		$this->assertSame( '', truncate_graphemes( 'hello', -1 ) );
		$this->assertSame( '', truncate_graphemes( 'hello', -500 ) );
	}

	/**
	 * Multi-codepoint grapheme clusters (a ZWJ emoji family) count as
	 * one grapheme each under `intl`. A string of 5 family emoji
	 * survives a 500-grapheme clamp intact even though it's many
	 * code points.
	 *
	 * Requires the `intl` extension.
	 */
	public function test_truncate_graphemes_counts_zwj_emoji_as_single_graphemes() {
		if ( ! \function_exists( 'grapheme_strlen' ) ) {
			$this->markTestSkipped( 'intl extension required for grapheme counting.' );
		}

		// "Family: man, woman, girl" — one grapheme, five code points.
		$family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";
		$text   = \str_repeat( $family, 5 );

		$result = truncate_graphemes( $text, 500 );

		$this->assertSame( $text, $result );
		$this->assertSame( 5, \grapheme_strlen( $result ) );
	}

	/**
	 * Clamping in the middle of a grapheme cluster must keep the
	 * cluster intact — never produce a broken final emoji. The clamp
	 * lands at the boundary, dropping the partial cluster entirely.
	 */
	public function test_truncate_graphemes_preserves_cluster_boundaries() {
		if ( ! \function_exists( 'grapheme_strlen' ) ) {
			$this->markTestSkipped( 'intl extension required for grapheme counting.' );
		}

		$family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";
		// 10 families, ~50 code points, but exactly 10 graphemes.
		$text = \str_repeat( $family, 10 );

		// Clamp to 3 graphemes: result must be exactly 3 family glyphs.
		$result = truncate_graphemes( $text, 3 );

		$this->assertSame( 3, \grapheme_strlen( $result ) );
		$this->assertSame( \str_repeat( $family, 3 ), $result );
	}

	/**
	 * Test truncate_text truncates long text.
	 */
	public function test_truncate_text_long() {
		$text   = \str_repeat( 'word ', 100 );
		$result = truncate_text( $text, 50 );

		$this->assertLessThanOrEqual( 50, \mb_strlen( $result ) );
		$this->assertStringEndsWith( '...', $result );
	}

	/**
	 * Emoji-heavy text within the grapheme budget is returned untouched,
	 * even when its code-point count exceeds the limit. Bluesky measures
	 * the 300-cap in graphemes, so a family emoji (five code points) must
	 * count as one against the limit — not five.
	 */
	public function test_truncate_text_counts_emoji_as_graphemes() {
		if ( ! \function_exists( 'grapheme_strlen' ) ) {
			$this->markTestSkipped( 'intl extension required for grapheme counting.' );
		}

		// 50 family emoji: 50 graphemes, but 250 code points.
		$family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";
		$text   = \str_repeat( $family, 50 );

		$this->assertGreaterThan( 100, \mb_strlen( $text ) );
		$this->assertSame( $text, truncate_text( $text, 100 ) );
	}

	/**
	 * When emoji text does exceed the grapheme budget, the cut lands on a
	 * cluster boundary — never splitting a family emoji into mojibake — and
	 * the result, marker included, stays within the grapheme limit.
	 */
	public function test_truncate_text_truncates_on_grapheme_boundary() {
		if ( ! \function_exists( 'grapheme_strlen' ) ) {
			$this->markTestSkipped( 'intl extension required for grapheme counting.' );
		}

		$family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";
		$text   = \str_repeat( $family, 200 ); // 200 graphemes.

		$result = truncate_text( $text, 100 );

		$this->assertLessThanOrEqual( 100, \grapheme_strlen( $result ) );
		$this->assertStringEndsWith( '...', $result );

		// The emoji body (marker stripped) is whole families, never a
		// half-cluster: stripping '...' leaves a clean run of families.
		$body = \substr( $result, 0, -3 );
		$this->assertSame( \str_repeat( $family, \grapheme_strlen( $body ) ), $body );
	}

	/**
	 * A budget too small to hold the marker hard-clamps to the limit
	 * without one, rather than letting a negative cut length return nearly
	 * the whole string and overshoot the limit.
	 */
	public function test_truncate_text_budget_smaller_than_marker() {
		$this->assertSame( '', truncate_text( 'Hello world', 0 ) );
		$this->assertSame( 'H', truncate_text( 'Hello world', 1 ) );
		$this->assertSame( 'He', truncate_text( 'Hello world', 2 ) );
	}

	/**
	 * The grapheme_length() helper counts a ZWJ family emoji as one, where
	 * mb_strlen would report its five code points.
	 */
	public function test_grapheme_length_counts_emoji_as_one() {
		if ( ! \function_exists( 'grapheme_strlen' ) ) {
			$this->markTestSkipped( 'intl extension required for grapheme counting.' );
		}

		$family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";

		$this->assertSame( 1, grapheme_length( $family ) );
		$this->assertSame( 3, grapheme_length( 'abc' ) );

		// Other multi-code-point clusters Bluesky also counts as one.
		$this->assertSame( 1, grapheme_length( "\u{1F44D}\u{1F3FB}" ) ); // Thumbs-up + skin tone.
		$this->assertSame( 1, grapheme_length( "\u{1F1FA}\u{1F1F8}" ) ); // Flag: US.
	}

	/**
	 * Test ISO 8601 conversion.
	 */
	public function test_to_iso8601() {
		$result = to_iso8601( '2024-01-15 12:30:00' );

		$this->assertSame( '2024-01-15T12:30:00.000Z', $result );
	}

	/**
	 * Publishable posts must be public, supported, and not password-protected.
	 */
	public function test_is_post_publishable_requires_public_supported_unprotected_post() {
		$public = self::factory()->post->create_and_get(
			array(
				'post_status' => 'publish',
				'post_type'   => 'post',
			)
		);

		$draft = self::factory()->post->create_and_get(
			array(
				'post_status' => 'draft',
				'post_type'   => 'post',
			)
		);

		$protected = self::factory()->post->create_and_get(
			array(
				'post_status'   => 'publish',
				'post_type'     => 'post',
				'post_password' => 'secret',
			)
		);

		$zero_string_password = self::factory()->post->create_and_get(
			array(
				'post_status'   => 'publish',
				'post_type'     => 'post',
				'post_password' => '0',
			)
		);

		$page = self::factory()->post->create_and_get(
			array(
				'post_status' => 'publish',
				'post_type'   => 'page',
			)
		);

		$this->assertTrue( is_post_publishable( $public ) );
		$this->assertFalse( is_post_publishable( $draft ) );
		$this->assertFalse( is_post_publishable( $protected ) );
		$this->assertFalse( is_post_publishable( $zero_string_password ) );
		$this->assertFalse( is_post_publishable( $page ) );
	}

	/**
	 * Sharing is opt-out: enabled by default, and switching it off makes
	 * the post non-publishable so it is not shared (and an already-shared
	 * post routes through the cleanup path).
	 */
	public function test_per_post_disable_gates_publishing() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_status' => 'publish',
				'post_type'   => 'post',
			)
		);

		// Default: sharing on, post publishable.
		$this->assertTrue( is_sharing_enabled( $post ) );
		$this->assertTrue( is_post_publishable( $post ) );

		// Author switches sharing off for this post.
		\update_post_meta( $post->ID, ATMOSPHERE_META_DISABLED, '1' );

		$this->assertFalse( is_sharing_enabled( $post ) );
		$this->assertFalse( is_post_publishable( $post ) );
	}

	/**
	 * With no membership integration, publishable content is the raw body.
	 */
	public function test_get_publishable_content_defaults_to_raw_body() {
		$post = self::factory()->post->create_and_get(
			array( 'post_content' => 'The whole body.' )
		);

		$this->assertSame( 'The whole body.', get_publishable_content( $post ) );
	}

	/**
	 * An integration can narrow publishable content through the filter.
	 */
	public function test_get_publishable_content_honours_filter() {
		$post = self::factory()->post->create_and_get(
			array( 'post_content' => 'Public. Secret.' )
		);

		\add_filter(
			'atmosphere_publishable_content',
			static fn() => 'Public.',
			10
		);

		try {
			$this->assertSame( 'Public.', get_publishable_content( $post ) );
		} finally {
			\remove_all_filters( 'atmosphere_publishable_content' );
		}
	}

	/**
	 * The result is memoized per request, and `flush_publishable_content_cache()`
	 * clears that memo so the next read recomputes.
	 */
	public function test_flush_publishable_content_cache_forces_recompute() {
		$post = self::factory()->post->create_and_get(
			array( 'post_content' => 'Body.' )
		);

		$calls = 0;
		\add_filter(
			'atmosphere_publishable_content',
			static function ( $content ) use ( &$calls ) {
				++$calls;
				return $content;
			},
			10
		);

		try {
			get_publishable_content( $post );
			get_publishable_content( $post );
			$this->assertSame( 1, $calls, 'the second read is served from the memo' );

			flush_publishable_content_cache();
			get_publishable_content( $post );
			$this->assertSame( 2, $calls, 'a read after the flush recomputes' );
		} finally {
			\remove_all_filters( 'atmosphere_publishable_content' );
			flush_publishable_content_cache();
		}
	}

	/**
	 * `get_connection()` returns the option array on a healthy install.
	 */
	public function test_get_connection_returns_array_for_healthy_option() {
		\update_option(
			'atmosphere_connection',
			array(
				'did'    => 'did:plc:test',
				'handle' => 'example.com',
			),
			false
		);

		$conn = get_connection();

		$this->assertIsArray( $conn );
		$this->assertSame( 'did:plc:test', $conn['did'] );

		\delete_option( 'atmosphere_connection' );
	}

	/**
	 * `get_connection()` normalises a corrupted non-array option value
	 * to an empty array. Without the coercion, the `: array` return-type
	 * declaration would raise a TypeError mid-render of `admin_notices`
	 * (Admin::maybe_render_reauth_notice composes get_connection() with
	 * the disconnect-marker gate), whitescreening the admin until the
	 * row is repaired. Repair paths (wp-cli, the Disconnect button)
	 * live in that same admin, so a crash here would be self-trapping.
	 */
	public function test_get_connection_normalises_corrupted_non_array_option() {
		\update_option( 'atmosphere_connection', 'corrupted-scalar-string', false );

		$conn = get_connection();

		$this->assertIsArray( $conn );
		$this->assertSame( array(), $conn );

		\delete_option( 'atmosphere_connection' );
	}

	/**
	 * Comment publishing retains the historical enabled default until an
	 * administrator explicitly turns them off.
	 */
	public function test_comment_publishing_option_controls_effective_state() {
		\delete_option( 'atmosphere_publish_comments' );
		$this->assertTrue( is_comment_publishing_enabled() );

		\update_option( 'atmosphere_publish_comments', '' );
		$this->assertFalse( is_comment_publishing_enabled() );

		\update_option( 'atmosphere_publish_comments', '0' );
		$this->assertFalse( is_comment_publishing_enabled() );

		\update_option( 'atmosphere_publish_comments', '1' );
		$this->assertTrue( is_comment_publishing_enabled() );

		\delete_option( 'atmosphere_publish_comments' );
	}

	/**
	 * Capture everything `debug_log()` writes to the PHP error log while
	 * running `$callback`, returning the raw log contents.
	 *
	 * @param callable $callback Code to run with the error log redirected.
	 * @return string Captured error-log contents.
	 */
	private function capture_debug_log( callable $callback ): string {
		$tmp  = \tempnam( \sys_get_temp_dir(), 'atmosphere-log' );
		$orig = \ini_get( 'error_log' );
		// Redirect error_log() to a temp file so the write is observable; restored below.
		\ini_set( 'error_log', $tmp ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		try {
			$callback();
		} finally {
			\ini_set( 'error_log', false === $orig ? '' : $orig ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$contents = (string) \file_get_contents( $tmp );
		\unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink

		return $contents;
	}

	/**
	 * `debug_log()` writes a prefixed line when logging is enabled.
	 */
	public function test_debug_log_writes_when_enabled() {
		$contents = $this->capture_debug_log(
			function () {
				\add_filter( 'atmosphere_debug_log', '__return_true' );
				debug_log( 'something happened' );
				\remove_filter( 'atmosphere_debug_log', '__return_true' );
			}
		);

		$this->assertStringContainsString( '[atmosphere] something happened', $contents );
	}

	/**
	 * `debug_log()` is a no-op when logging is disabled, regardless of the
	 * server's `log_errors` / `error_log` directives.
	 */
	public function test_debug_log_noop_when_disabled() {
		$contents = $this->capture_debug_log(
			function () {
				\add_filter( 'atmosphere_debug_log', '__return_false' );
				debug_log( 'should not be logged' );
				\remove_filter( 'atmosphere_debug_log', '__return_false' );
			}
		);

		$this->assertStringNotContainsString( 'should not be logged', $contents );
	}

	/**
	 * The `atmosphere_debug_log` filter receives the WP_DEBUG default and the
	 * unprefixed message, and its return value controls whether logging runs.
	 */
	public function test_debug_log_filter_receives_default_and_message() {
		$received = array();

		$capture = function ( $enabled, $message ) use ( &$received ) {
			$received['enabled'] = $enabled;
			$received['message'] = $message;
			return false;
		};

		// The bootstrap silences logging; drop that so the default reaches $capture.
		\remove_filter( 'atmosphere_debug_log', '__return_false' );

		$this->capture_debug_log(
			function () use ( $capture ) {
				\add_filter( 'atmosphere_debug_log', $capture, 10, 2 );
				debug_log( 'filter payload' );
				\remove_filter( 'atmosphere_debug_log', $capture, 10 );
			}
		);

		$this->assertArrayHasKey( 'enabled', $received );
		$this->assertSame( \defined( 'WP_DEBUG' ) && \WP_DEBUG, $received['enabled'] );
		$this->assertSame( 'filter payload', $received['message'] );
	}

	/**
	 * `debug_log()` collapses CRLF so a single message cannot forge extra
	 * log lines (PDS-supplied error strings can carry attacker-controlled
	 * newlines and fake `[atmosphere]` prefixes).
	 */
	public function test_debug_log_collapses_newlines() {
		$contents = $this->capture_debug_log(
			function () {
				\add_filter( 'atmosphere_debug_log', '__return_true' );
				debug_log( "first line\r\n[atmosphere] forged second line" );
				\remove_filter( 'atmosphere_debug_log', '__return_true' );
			}
		);

		// Exactly one logged line carries the prefix; the forged one is folded in.
		$this->assertSame( 1, \substr_count( $contents, '[atmosphere] first line' ) );
		$this->assertStringNotContainsString( "first line\n", $contents );
		$this->assertStringNotContainsString( "first line\r", $contents );
	}

	/**
	 * Default host yields a bsky.app URL.
	 */
	public function test_appview_url_default_host() {
		$this->assertSame(
			'https://bsky.app/profile/did:plc:abc123',
			appview_url( 'profile/did:plc:abc123' )
		);
	}

	/**
	 * A filter can override the appview host.
	 */
	public function test_appview_url_filter_overrides_host() {
		$callback = static function () {
			return 'deer.social';
		};
		\add_filter( 'atmosphere_appview_host', $callback );

		$this->assertSame(
			'https://deer.social/profile/did:plc:abc123',
			appview_url( 'profile/did:plc:abc123' )
		);

		\remove_filter( 'atmosphere_appview_host', $callback );
	}

	/**
	 * The filter receives the path and context arguments.
	 */
	public function test_appview_url_filter_receives_path_and_context() {
		$seen     = array();
		$callback = static function ( $host, $path, $context ) use ( &$seen ) {
			$seen = array(
				'host'    => $host,
				'path'    => $path,
				'context' => $context,
			);
			return $host;
		};
		\add_filter( 'atmosphere_appview_host', $callback, 10, 3 );

		appview_url(
			'profile/did:plc:abc123/post/3kabc',
			array(
				'type' => 'post',
				'did'  => 'did:plc:abc123',
				'rkey' => '3kabc',
			)
		);

		\remove_filter( 'atmosphere_appview_host', $callback, 10 );

		$this->assertSame( 'bsky.app', $seen['host'] );
		$this->assertSame( 'profile/did:plc:abc123/post/3kabc', $seen['path'] );
		$this->assertSame( 'post', $seen['context']['type'] );
		$this->assertSame( 'did:plc:abc123', $seen['context']['did'] );
		$this->assertSame( '3kabc', $seen['context']['rkey'] );
	}

	/**
	 * A callback can vary the host by context type.
	 */
	public function test_appview_url_host_varies_by_context_type() {
		$callback = static function ( $host, $path, $context ) {
			return 'hashtag' === ( $context['type'] ?? '' ) ? 'bsky.app' : 'deer.social';
		};
		\add_filter( 'atmosphere_appview_host', $callback, 10, 3 );

		$profile = appview_url( 'profile/did:plc:abc123', array( 'type' => 'profile' ) );
		$hashtag = appview_url( 'hashtag/WordPress', array( 'type' => 'hashtag' ) );

		\remove_filter( 'atmosphere_appview_host', $callback, 10 );

		$this->assertSame( 'https://deer.social/profile/did:plc:abc123', $profile );
		$this->assertSame( 'https://bsky.app/hashtag/WordPress', $hashtag );
	}

	/**
	 * The helper returns an unescaped URL (callers own escaping).
	 */
	public function test_appview_url_returns_unescaped() {
		// An ampersand in the path is returned verbatim, not entity-encoded.
		$this->assertSame(
			'https://bsky.app/profile/a&b',
			appview_url( 'profile/a&b' )
		);
	}

	/**
	 * A filtered host can include a path prefix (appview on a subpath).
	 */
	public function test_appview_url_host_with_path_prefix() {
		$callback = static function () {
			return 'something.social/atblue';
		};
		\add_filter( 'atmosphere_appview_host', $callback );

		$this->assertSame(
			'https://something.social/atblue/profile/did:plc:abc123',
			appview_url( 'profile/did:plc:abc123' )
		);

		\remove_filter( 'atmosphere_appview_host', $callback );
	}

	/**
	 * A filtered host is normalized: a scheme and trailing slash are cleaned
	 * up so the join never produces doubled or empty segments.
	 */
	public function test_appview_url_host_is_normalized() {
		$callback = static function () {
			return 'https://sub.deer.social/atblue/';
		};
		\add_filter( 'atmosphere_appview_host', $callback );

		$this->assertSame(
			'https://sub.deer.social/atblue/hashtag/WordPress',
			appview_url( 'hashtag/WordPress' )
		);

		\remove_filter( 'atmosphere_appview_host', $callback );
	}

	/**
	 * A bare host with a trailing slash does not produce a double slash.
	 */
	public function test_appview_url_host_trailing_slash() {
		$callback = static function () {
			return 'deer.social/';
		};
		\add_filter( 'atmosphere_appview_host', $callback );

		$this->assertSame(
			'https://deer.social/profile/did:plc:abc123',
			appview_url( 'profile/did:plc:abc123' )
		);

		\remove_filter( 'atmosphere_appview_host', $callback );
	}

	/**
	 * An http scheme and port are preserved (e.g. for local testing).
	 */
	public function test_appview_url_preserves_http_and_port() {
		$callback = static function () {
			return 'http://localhost:3000';
		};
		\add_filter( 'atmosphere_appview_host', $callback );

		$this->assertSame(
			'http://localhost:3000/profile/did:plc:abc123',
			appview_url( 'profile/did:plc:abc123' )
		);

		\remove_filter( 'atmosphere_appview_host', $callback );
	}

	/**
	 * A non-http(s) scheme is clamped to https — including a javascript:
	 * scheme, which must never survive into the link host.
	 */
	public function test_appview_url_clamps_unsupported_scheme() {
		$ftp = static function () {
			return 'ftp://example.test';
		};
		\add_filter( 'atmosphere_appview_host', $ftp );
		$this->assertSame(
			'https://example.test/profile/did:plc:abc123',
			appview_url( 'profile/did:plc:abc123' )
		);
		\remove_filter( 'atmosphere_appview_host', $ftp );

		$js = static function () {
			return 'javascript://evil.test';
		};
		\add_filter( 'atmosphere_appview_host', $js );
		$url = appview_url( 'profile/did:plc:abc123' );
		\remove_filter( 'atmosphere_appview_host', $js );

		$this->assertSame( 'https://evil.test/profile/did:plc:abc123', $url );
		$this->assertStringNotContainsString( 'javascript', $url );
	}

	/**
	 * The host is lower-cased so a mixed-case filter return is normalized.
	 */
	public function test_appview_url_lowercases_host() {
		$callback = static function () {
			return 'Deer.Social/AtBlue';
		};
		\add_filter( 'atmosphere_appview_host', $callback );

		$this->assertSame(
			'https://deer.social/AtBlue/profile/did:plc:abc123',
			appview_url( 'profile/did:plc:abc123' )
		);

		\remove_filter( 'atmosphere_appview_host', $callback );
	}

	/**
	 * An empty filtered value falls back to the default appview silently
	 * (no _doing_it_wrong — an empty return just means "use the default").
	 */
	public function test_appview_url_falls_back_on_empty_host() {
		foreach ( array( '   ', '' ) as $empty ) {
			$callback = static function () use ( $empty ) {
				return $empty;
			};
			\add_filter( 'atmosphere_appview_host', $callback );

			$this->assertSame(
				'https://bsky.app/profile/did:plc:abc123',
				appview_url( 'profile/did:plc:abc123' )
			);

			\remove_filter( 'atmosphere_appview_host', $callback );
		}
	}

	/**
	 * A non-empty but unparseable filtered value falls back to the default
	 * appview and flags _doing_it_wrong (the callback returned garbage).
	 */
	public function test_appview_url_warns_on_malformed_host() {
		$this->setExpectedIncorrectUsage( 'Atmosphere\appview_base_url' );

		$callback = static function () {
			return 'https://:80';
		};
		\add_filter( 'atmosphere_appview_host', $callback );

		$this->assertSame(
			'https://bsky.app/profile/did:plc:abc123',
			appview_url( 'profile/did:plc:abc123' )
		);

		\remove_filter( 'atmosphere_appview_host', $callback );
	}

	/**
	 * The atmosphere_appview_url filter can rewrite the whole URL, including
	 * the route, from the context (e.g. /account/ instead of /profile/).
	 */
	public function test_appview_url_full_url_filter_rewrites_route() {
		$callback = static function ( $url, $path, $context ) {
			if ( 'mention' === ( $context['type'] ?? '' ) ) {
				return 'https://bsky.app/account/' . $context['did'];
			}
			return $url;
		};
		\add_filter( 'atmosphere_appview_url', $callback, 10, 3 );

		$this->assertSame(
			'https://bsky.app/account/did:plc:abc123',
			appview_url(
				'profile/did:plc:abc123',
				array(
					'type' => 'mention',
					'did'  => 'did:plc:abc123',
				)
			)
		);

		\remove_filter( 'atmosphere_appview_url', $callback, 10 );
	}

	/**
	 * The atmosphere_appview_url filter receives the assembled URL, the path,
	 * and the context.
	 */
	public function test_appview_url_full_url_filter_receives_args() {
		$seen     = array();
		$callback = static function ( $url, $path, $context ) use ( &$seen ) {
			$seen = array(
				'url'     => $url,
				'path'    => $path,
				'context' => $context,
			);
			return $url;
		};
		\add_filter( 'atmosphere_appview_url', $callback, 10, 3 );

		appview_url(
			'hashtag/WordPress',
			array(
				'type' => 'hashtag',
				'tag'  => 'WordPress',
			)
		);

		\remove_filter( 'atmosphere_appview_url', $callback, 10 );

		$this->assertSame( 'https://bsky.app/hashtag/WordPress', $seen['url'] );
		$this->assertSame( 'hashtag/WordPress', $seen['path'] );
		$this->assertSame( 'hashtag', $seen['context']['type'] );
		$this->assertSame( 'WordPress', $seen['context']['tag'] );
	}

	/**
	 * Disconnect cleanup must remove queued events regardless of their
	 * args — per-post publish events carry a post ID, and a leftover
	 * event firing after a reconnect would issue applyWrites against
	 * a different repo.
	 */
	public function test_clear_scheduled_hooks_removes_events_with_args() {
		\wp_schedule_single_event( \time() + 60, 'atmosphere_publish_post', array( 123 ) );
		\wp_schedule_single_event( \time() + 60, 'atmosphere_update_post', array( 456 ) );
		\wp_schedule_single_event( \time() + 60, 'atmosphere_sync_publication' );

		\Atmosphere\clear_scheduled_hooks();

		$this->assertFalse(
			\wp_next_scheduled( 'atmosphere_publish_post', array( 123 ) ),
			'A queued per-post publish event must be cleared on disconnect.'
		);
		$this->assertFalse(
			\wp_next_scheduled( 'atmosphere_update_post', array( 456 ) ),
			'A queued per-post update event must be cleared on disconnect.'
		);
		$this->assertFalse(
			\wp_next_scheduled( 'atmosphere_sync_publication' ),
			'An argless event must still be cleared.'
		);
	}

	/**
	 * Deactivation/uninstall cleanup must also remove the queued revoke
	 * event, which always carries args (the encrypted token payload).
	 */
	public function test_clear_scheduled_hooks_all_removes_revoke_event_with_args() {
		\wp_schedule_single_event(
			\time() + 60,
			'atmosphere_revoke_refresh_token',
			array( 'ciphertext', 'https://auth.example.com/revoke' )
		);

		\Atmosphere\clear_scheduled_hooks_all();

		$this->assertFalse(
			\wp_next_scheduled(
				'atmosphere_revoke_refresh_token',
				array( 'ciphertext', 'https://auth.example.com/revoke' )
			),
			'The queued revoke event must be cleared at deactivation/uninstall.'
		);
	}

	/**
	 * The typeahead resolver defaults to Bluesky's official public appview
	 * searchActorsTypeahead endpoint.
	 */
	public function test_handle_typeahead_url_default() {
		$url = \Atmosphere\handle_typeahead_url();

		$this->assertStringContainsString( 'public.api.bsky.app', $url );
		$this->assertStringContainsString( 'searchActorsTypeahead', $url );
	}

	/**
	 * A site can repoint the endpoint through the filter.
	 */
	public function test_handle_typeahead_url_is_filterable() {
		\add_filter(
			'atmosphere_handle_typeahead_url',
			static fn () => 'https://example.test/xrpc/app.bsky.actor.searchActorsTypeahead'
		);

		$this->assertStringStartsWith( 'https://example.test/', \Atmosphere\handle_typeahead_url() );

		\remove_all_filters( 'atmosphere_handle_typeahead_url' );
	}

	/**
	 * Filtering to an empty string disables typeahead entirely.
	 */
	public function test_handle_typeahead_url_can_be_disabled() {
		\add_filter( 'atmosphere_handle_typeahead_url', '__return_empty_string' );

		$this->assertSame( '', \Atmosphere\handle_typeahead_url() );

		\remove_all_filters( 'atmosphere_handle_typeahead_url' );
	}

	/**
	 * Clean up the connection-only-mode filters after each relevant test so a
	 * lingering callback can't bleed into an unrelated test.
	 */
	public function tear_down(): void {
		\remove_all_filters( 'atmosphere_connection_only_mode' );
		\remove_all_filters( 'atmosphere_should_auto_publish' );
		\remove_all_filters( 'atmosphere_should_sync_reactions' );
		\remove_all_filters( 'atmosphere_should_sync_replies' );
		\remove_all_filters( 'atmosphere_should_publish_comments' );
		\wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Connection-only mode is off unless a plugin opts in.
	 */
	public function test_connection_only_mode_off_by_default() {
		$this->assertFalse( is_connection_only_mode() );
	}

	/**
	 * A host plugin flips connection-only mode on through the filter.
	 */
	public function test_connection_only_mode_is_filterable() {
		\add_filter( 'atmosphere_connection_only_mode', '__return_true' );

		$this->assertTrue( is_connection_only_mode() );
	}

	/**
	 * Auto-publish is opt-out: on for a never-configured install.
	 */
	public function test_auto_publish_enabled_by_default() {
		$this->assertTrue( is_auto_publish_enabled() );
	}

	/**
	 * A saved "off" (any non-'1' value) turns auto-publish off.
	 */
	public function test_auto_publish_disabled_when_option_off() {
		\update_option( 'atmosphere_auto_publish', '0' );

		$this->assertFalse( is_auto_publish_enabled() );
	}

	/**
	 * Regression: an option stored programmatically as the integer 1 (rather than
	 * the string '1') must still read as enabled. The gates compare against '1',
	 * so they cast to string first — otherwise `'1' === 1` is false and a genuinely
	 * enabled feature would be mis-read as disabled. Covers all three sync gates.
	 */
	public function test_feature_gates_treat_integer_one_as_enabled() {
		\update_option( 'atmosphere_auto_publish', 1 );
		\update_option( 'atmosphere_sync_reactions', 1 );
		\update_option( 'atmosphere_sync_replies', 1 );

		$this->assertTrue( is_auto_publish_enabled() );
		$this->assertTrue( is_reaction_sync_enabled() );
		$this->assertTrue( is_reply_sync_enabled() );
	}

	/**
	 * Connection-only mode forces auto-publish off even when the stored option
	 * says on — the override is on effective behaviour, not just the default.
	 */
	public function test_auto_publish_forced_off_in_connection_only_mode() {
		\update_option( 'atmosphere_auto_publish', '1' );
		\add_filter( 'atmosphere_connection_only_mode', '__return_true' );

		$this->assertFalse( is_auto_publish_enabled() );
	}

	/**
	 * The per-feature filter is evaluated last, so a host can keep cross-posting
	 * on while otherwise running in connection-only mode.
	 */
	public function test_auto_publish_filter_can_reenable_in_connection_only_mode() {
		\add_filter( 'atmosphere_connection_only_mode', '__return_true' );
		\add_filter( 'atmosphere_should_auto_publish', '__return_true' );

		$this->assertTrue( is_auto_publish_enabled() );
	}

	/**
	 * Reaction import is opt-out and forced off in connection-only mode.
	 */
	public function test_reaction_sync_forced_off_in_connection_only_mode() {
		$this->assertTrue( is_reaction_sync_enabled() );

		\add_filter( 'atmosphere_connection_only_mode', '__return_true' );

		$this->assertFalse( is_reaction_sync_enabled() );
	}

	/**
	 * The reaction filter has the final say over connection-only mode.
	 */
	public function test_reaction_sync_filter_can_reenable_in_connection_only_mode() {
		\add_filter( 'atmosphere_connection_only_mode', '__return_true' );
		\add_filter( 'atmosphere_should_sync_reactions', '__return_true' );

		$this->assertTrue( is_reaction_sync_enabled() );
	}

	/**
	 * Reply import is opt-out and forced off in connection-only mode.
	 */
	public function test_reply_sync_forced_off_in_connection_only_mode() {
		$this->assertTrue( is_reply_sync_enabled() );

		\add_filter( 'atmosphere_connection_only_mode', '__return_true' );

		$this->assertFalse( is_reply_sync_enabled() );
	}

	/**
	 * The reply filter has the final say over connection-only mode.
	 */
	public function test_reply_sync_filter_can_reenable_in_connection_only_mode() {
		\add_filter( 'atmosphere_connection_only_mode', '__return_true' );
		\add_filter( 'atmosphere_should_sync_replies', '__return_true' );

		$this->assertTrue( is_reply_sync_enabled() );
	}

	/**
	 * Comment publishing (WordPress comments → Bluesky replies) is opt-out and
	 * forced off in connection-only mode, closing the outgoing lane too.
	 */
	public function test_comment_publishing_forced_off_in_connection_only_mode() {
		$this->assertTrue( is_comment_publishing_enabled() );

		\add_filter( 'atmosphere_connection_only_mode', '__return_true' );

		$this->assertFalse( is_comment_publishing_enabled() );
	}

	/**
	 * The comment-publishing filter has the final say over connection-only mode.
	 */
	public function test_comment_publishing_filter_can_reenable_in_connection_only_mode() {
		\add_filter( 'atmosphere_connection_only_mode', '__return_true' );
		\add_filter( 'atmosphere_should_publish_comments', '__return_true' );

		$this->assertTrue( is_comment_publishing_enabled() );
	}

	/**
	 * The Bluesky-companion lane defaults to enabled.
	 *
	 * @group atmosphere
	 */
	public function test_is_bluesky_post_enabled_defaults_true() {
		$post = self::factory()->post->create_and_get();
		$this->assertTrue( is_bluesky_post_enabled( $post ) );
	}

	/**
	 * A site-wide (one-argument) callback still disables the companion post —
	 * the added post parameter must not break callbacks that ignore it.
	 *
	 * @group atmosphere
	 */
	public function test_is_bluesky_post_enabled_filter_can_disable() {
		$post = self::factory()->post->create_and_get();

		\add_filter( 'atmosphere_should_publish_bluesky_post', '__return_false' );
		$this->assertFalse( is_bluesky_post_enabled( $post ) );
		\remove_filter( 'atmosphere_should_publish_bluesky_post', '__return_false' );
	}

	/**
	 * `set_identity()` persists the canonical shape so `get_identity()`
	 * reads it back, keeping the option's structure in one place.
	 *
	 * @group atmosphere
	 */
	public function test_set_identity_round_trips() {
		\delete_option( 'atmosphere_identity' );

		$this->assertTrue(
			set_identity(
				array(
					'did'          => 'did:plc:abc123',
					'handle'       => 'me.example.com',
					'pds_endpoint' => 'https://pds.example.com',
					'extra'        => 'dropped',
				)
			)
		);

		$this->assertSame(
			array(
				'did'          => 'did:plc:abc123',
				'handle'       => 'me.example.com',
				'pds_endpoint' => 'https://pds.example.com',
			),
			get_identity(),
			'Only the three canonical fields are stored, and get_identity() reads them back.'
		);

		\delete_option( 'atmosphere_identity' );
	}

	/**
	 * A non-scalar value must not become the literal "Array", which
	 * `has_identity()` would treat as a live identity and the well-known
	 * endpoint would then serve.
	 */
	public function test_set_identity_drops_non_scalar_values() {
		set_identity(
			array(
				'did'          => array( 'nested' => 'value' ),
				'handle'       => 'example.com',
				'pds_endpoint' => 'https://pds.example.com',
			)
		);

		$stored = \get_option( 'atmosphere_identity' );

		$this->assertSame( '', $stored['did'] );
		$this->assertStringNotContainsString( 'Array', (string) $stored['did'] );
	}

	/**
	 * The helper replaces rather than merges. Pinned because the failure is
	 * silent and expensive: a partial call clears the DID, which takes
	 * `has_identity()` false and stops the well-known endpoint answering.
	 */
	public function test_set_identity_replaces_rather_than_merges() {
		set_identity(
			array(
				'did'          => 'did:plc:test123',
				'handle'       => 'old.example.com',
				'pds_endpoint' => 'https://pds.example.com',
			)
		);

		set_identity( array( 'handle' => 'new.example.com' ) );

		$stored = \get_option( 'atmosphere_identity' );

		$this->assertSame( 'new.example.com', $stored['handle'] );
		$this->assertSame( '', $stored['did'] );
	}

	/**
	 * The filter receives the post being published, so a callback can answer
	 * per post — here, gating on the post type.
	 *
	 * @group atmosphere
	 */
	public function test_is_bluesky_post_enabled_filter_receives_post() {
		$article = self::factory()->post->create_and_get( array( 'post_type' => 'post' ) );
		$page    = self::factory()->post->create_and_get( array( 'post_type' => 'page' ) );

		\add_filter(
			'atmosphere_should_publish_bluesky_post',
			static function ( $enabled, $post ) {
				return 'page' === $post->post_type ? false : $enabled;
			},
			10,
			2
		);

		$this->assertTrue( is_bluesky_post_enabled( $article ), 'Posts keep the Bluesky companion.' );
		$this->assertFalse( is_bluesky_post_enabled( $page ), 'Pages are routed document-only.' );

		\remove_all_filters( 'atmosphere_should_publish_bluesky_post' );
	}

	/**
	 * A never-connected site (or one that doesn't need a reconnect) has
	 * nothing to say.
	 */
	public function test_reauth_lead_for_current_user_empty_when_not_needed() {
		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( '', reauth_lead_for_current_user() );

		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( '', reauth_lead_for_current_user() );
	}

	/**
	 * A user without `manage_options` gets a generic lead: the recorded
	 * causes (rotated security keys, site migrations) are meaningless to
	 * someone who cannot act on them.
	 */
	public function test_reauth_lead_for_current_user_generic_for_non_admin() {
		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		\update_option( 'atmosphere_identity', array( 'did' => 'did:plc:test123' ) );
		\update_option(
			'atmosphere_connection',
			array(
				'did'          => 'did:plc:test123',
				'access_token' => 'test-token',
				'needs_reauth' => true,
			)
		);

		$this->assertSame(
			'Your site’s ATmosphere connection needs attention.',
			reauth_lead_for_current_user()
		);

		\delete_option( 'atmosphere_connection' );
		\delete_option( 'atmosphere_identity' );
	}

	/**
	 * An administrator gets the recorded cause via `reauth_reason_lead()`.
	 */
	public function test_reauth_lead_for_current_user_reason_for_admin() {
		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		\update_option( 'atmosphere_identity', array( 'did' => 'did:plc:test123' ) );
		\update_option(
			'atmosphere_connection',
			array(
				'did'          => 'did:plc:test123',
				'access_token' => 'test-token',
				'needs_reauth' => true,
			)
		);

		$this->assertSame(
			'Your ATmosphere session has expired.',
			reauth_lead_for_current_user()
		);

		\delete_option( 'atmosphere_connection' );
		\delete_option( 'atmosphere_identity' );
	}

	/**
	 * An operator-initiated disconnect must not claim a session expired, even
	 * for an administrator.
	 */
	public function test_reauth_lead_for_current_user_operator_disconnected() {
		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		\update_option( 'atmosphere_identity', array( 'did' => 'did:plc:test123' ) );
		\delete_option( 'atmosphere_connection' );
		\update_option( Client::DISCONNECTED_OPTION, true );

		$this->assertSame(
			'Your site is disconnected from the ATmosphere.',
			reauth_lead_for_current_user()
		);

		\delete_option( 'atmosphere_identity' );
		\delete_option( Client::DISCONNECTED_OPTION );
	}

	/**
	 * An operator-initiated disconnect is a state the administrator chose, not
	 * a problem for every author to worry about: a non-admin gets no lead at
	 * all for it (not even the generic "needs attention" sentence), matching
	 * the suppression `Block_Editor::script_data()` relies on for the document
	 * panel — without this, the pre-publish panel would still nag a
	 * non-admin about a disconnect the administrator deliberately chose.
	 */
	public function test_reauth_lead_for_current_user_empty_for_non_admin_on_operator_disconnect() {
		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		\update_option( 'atmosphere_identity', array( 'did' => 'did:plc:test123' ) );
		\delete_option( 'atmosphere_connection' );
		\update_option( Client::DISCONNECTED_OPTION, true );

		$this->assertSame( '', reauth_lead_for_current_user() );

		\delete_option( 'atmosphere_identity' );
		\delete_option( Client::DISCONNECTED_OPTION );
	}

	/**
	 * A host plugin driving the connection itself can point every reconnect
	 * prompt at its own screen, which is the whole reason the four surfaces
	 * resolve through one helper.
	 */
	public function test_reconnect_url_is_filterable() {
		\add_filter(
			'atmosphere_reconnect_url',
			static function () {
				return 'https://example.com/host-plugin-connect';
			}
		);

		$this->assertSame( 'https://example.com/host-plugin-connect', reconnect_url() );

		\remove_all_filters( 'atmosphere_reconnect_url' );
	}

	/**
	 * Returning an empty string drops the link and leaves the prompts as
	 * plain text, the same as having no screen to link to.
	 */
	public function test_reconnect_url_filter_can_drop_the_link() {
		\add_filter( 'atmosphere_reconnect_url', '__return_empty_string' );

		$this->assertSame( '', reconnect_url() );

		\remove_all_filters( 'atmosphere_reconnect_url' );
	}

	/**
	 * The key-rotation cause is two sentences with no dashes: it renders in a
	 * narrow sidebar column and in an admin notice.
	 */
	public function test_key_changed_cause_avoids_dashes() {
		\update_option( 'atmosphere_identity', array( 'did' => 'did:plc:test123' ) );
		\update_option(
			'atmosphere_connection',
			array(
				'did'           => 'did:plc:test123',
				'access_token'  => 'token',
				'needs_reauth'  => true,
				'reauth_reason' => Client::REAUTH_REASON_KEY_CHANGED,
			)
		);

		$lead = reauth_reason_lead();

		$this->assertStringContainsString( 'security keys have changed', $lead );
		$this->assertStringNotContainsString( "\u{2014}", $lead );
		$this->assertStringNotContainsString( "\u{2013}", $lead );
	}

	/**
	 * The filter's return value reaches React as a raw `href`, because
	 * `Block_Editor::script_data()` localizes it without escaping and
	 * react-dom only warns about a `javascript:` scheme in development.
	 * Sanitizing at the source covers every consumer at once.
	 */
	public function test_reconnect_url_filter_cannot_inject_a_script_scheme() {
		\add_filter(
			'atmosphere_reconnect_url',
			static function () {
				return 'javascript:alert(1)'; // phpcs:ignore WordPress.WP.EnqueuedResources
			}
		);

		$this->assertSame( '', reconnect_url() );

		\remove_all_filters( 'atmosphere_reconnect_url' );
	}

	/**
	 * Sanitizing must not damage the ordinary case: an admin URL with a
	 * query string survives intact.
	 */
	public function test_reconnect_url_filter_keeps_a_normal_admin_url() {
		\add_filter(
			'atmosphere_reconnect_url',
			static function () {
				return 'https://example.com/wp-admin/options-general.php?page=atmosphere&reconnect=1';
			}
		);

		$this->assertSame(
			'https://example.com/wp-admin/options-general.php?page=atmosphere&reconnect=1',
			reconnect_url()
		);

		\remove_all_filters( 'atmosphere_reconnect_url' );
	}

	/**
	 * `share_status()` decides the notice level and whether a reconnect link
	 * renders on both editor surfaces, so `state`, `severity` and `action`
	 * are load-bearing and were never asserted anywhere.
	 */
	public function test_share_status_is_quiet_and_shareable_when_healthy() {
		$this->connect_site();

		$status = share_status();

		$this->assertSame( 'ok', $status['state'] );
		$this->assertSame( '', $status['message'] );
		$this->assertSame( 'info', $status['severity'] );
		$this->assertFalse( $status['action'] );
		$this->assertTrue( $status['can_share'] );
		$this->assertTrue( $status['sharing_enabled'] );
	}

	/**
	 * Sharing switched off by the site owner: the panel says so and points
	 * at the setting, but there is nothing to reconnect.
	 */
	public function test_share_status_reports_sharing_off_without_an_action() {
		$this->connect_site();
		\update_option( 'atmosphere_auto_publish', '0' );

		$status = share_status();

		$this->assertSame( 'sharing_off', $status['state'] );
		$this->assertNotSame( '', $status['message'] );
		$this->assertFalse( $status['action'] );
		$this->assertFalse( $status['can_share'] );
		$this->assertFalse( $status['sharing_enabled'] );
	}

	/**
	 * Sharing forced off from outside: `reason` still answers the direct
	 * question the pre-publish panel asks, while `message` stays empty so
	 * the ambient document panel keeps quiet.
	 */
	public function test_share_status_stays_silent_when_forced_off_externally() {
		$this->connect_site();
		\add_filter( 'atmosphere_should_auto_publish', '__return_false' );

		$status = share_status();

		$this->assertSame( 'sharing_off_external', $status['state'] );
		$this->assertSame( '', $status['message'] );
		$this->assertNotSame( '', $status['reason'] );
		$this->assertFalse( $status['sharing_enabled'] );

		\remove_all_filters( 'atmosphere_should_auto_publish' );
	}

	/**
	 * A dead connection is a warning with a call to action, and it leaves
	 * `sharing_enabled` true: site policy still says cross-post, so the
	 * per-post toggle keeps recording a preference for when it recovers.
	 */
	public function test_share_status_asks_for_a_reconnect_without_disabling_sharing() {
		$this->connect_site();
		\update_option(
			'atmosphere_connection',
			array(
				'did'          => 'did:plc:test123',
				'access_token' => 'token',
				'needs_reauth' => true,
			)
		);

		$status = share_status();

		$this->assertSame( 'needs_reconnect', $status['state'] );
		$this->assertSame( 'warning', $status['severity'] );
		$this->assertTrue( $status['action'] );
		$this->assertFalse( $status['can_share'] );
		$this->assertTrue( $status['sharing_enabled'] );
	}

	/**
	 * An image ID only matches its own `wp-image-` class, not a longer ID
	 * that starts with the same digits.
	 */
	public function test_rendered_html_contains_image_matches_whole_id() {
		$html = '<img src="https://example.com/a.jpg" class="wp-image-123"/>';

		$this->assertTrue( rendered_html_contains_image( $html, 123 ) );
		$this->assertFalse( rendered_html_contains_image( $html, 12 ) );
	}

	/**
	 * An image without the `wp-image-` class matches by its attachment URL.
	 */
	public function test_rendered_html_contains_image_matches_url() {
		$image_id = self::factory()->attachment->create_object(
			array(
				'file'           => 'visible.jpg',
				'post_mime_type' => 'image/jpeg',
			)
		);
		$url      = \wp_get_attachment_url( $image_id );

		$this->assertTrue( rendered_html_contains_image( '<img src="' . $url . '" alt=""/>', $image_id ) );
		$this->assertFalse( rendered_html_contains_image( '<img src="https://example.com/other.jpg" alt=""/>', $image_id ) );
	}

	/**
	 * Content and excerpt both render as a logged-out visitor, and the
	 * current user is restored afterwards.
	 *
	 * @dataProvider data_render_modes
	 *
	 * @param bool $excerpt Render the excerpt.
	 */
	public function test_render_publishable_content_renders_as_logged_out_visitor( bool $excerpt ) {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		\wp_set_current_user( $user_id );

		$post = self::factory()->post->create_and_get( array( 'post_content' => 'Public part.' ) );

		$filter = static fn( $content ) => \is_user_logged_in() ? $content . ' Members only.' : $content;
		\add_filter( 'the_content', $filter );

		$html = render_publishable_content( $post, $excerpt );

		\remove_filter( 'the_content', $filter );

		$this->assertStringContainsString( 'Public part.', $html );
		$this->assertStringNotContainsString( 'Members only.', $html );
		$this->assertSame( $user_id, \get_current_user_id() );
	}

	/**
	 * The render actions fire once each, in order, and the global post is
	 * restored, for content and excerpt alike.
	 *
	 * @dataProvider data_render_modes
	 *
	 * @param bool $excerpt Render the excerpt.
	 */
	public function test_render_publishable_content_fires_actions_and_restores_global_post( bool $excerpt ) {
		$previous        = self::factory()->post->create_and_get();
		$GLOBALS['post'] = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test setup.

		$post   = self::factory()->post->create_and_get( array( 'post_content' => 'Body.' ) );
		$events = array();
		$pre    = static function ( $p ) use ( &$events ) {
			$events[] = array( 'pre', $p->ID, $GLOBALS['post']->ID );
		};
		$after  = static function ( $p ) use ( &$events ) {
			$events[] = array( 'post', $p->ID, $GLOBALS['post']->ID );
		};
		\add_action( 'atmosphere_pre_render_publishable_content', $pre );
		\add_action( 'atmosphere_post_render_publishable_content', $after );

		render_publishable_content( $post, $excerpt );

		\remove_action( 'atmosphere_pre_render_publishable_content', $pre );
		\remove_action( 'atmosphere_post_render_publishable_content', $after );

		$this->assertSame(
			array(
				array( 'pre', $post->ID, $post->ID ),
				array( 'post', $post->ID, $post->ID ),
			),
			$events
		);
		$this->assertSame( $previous, $GLOBALS['post'] );
	}

	/**
	 * Render modes: content and excerpt.
	 *
	 * @return array[]
	 */
	public function data_render_modes(): array {
		return array(
			'content' => array( false ),
			'excerpt' => array( true ),
		);
	}

	/**
	 * The excerpt stops at the more tag, in every form of the tag, both in a
	 * cron-like context and on the post's own permalink (the preview).
	 *
	 * @dataProvider data_more_tags
	 *
	 * @param string $content      Post content.
	 * @param bool   $on_permalink Render on the post's permalink.
	 */
	public function test_render_publishable_content_excerpt_stops_at_more_tag( string $content, bool $on_permalink ) {
		$post = self::factory()->post->create_and_get( array( 'post_content' => $content ) );

		if ( $on_permalink ) {
			$this->go_to( \get_permalink( $post ) );
		}

		$excerpt = render_publishable_content( $post, true );

		$this->assertStringContainsString( 'Teaser text.', $excerpt );
		$this->assertStringNotContainsString( 'Hidden text.', $excerpt );
		$this->assertStringNotContainsString( 'Read on', $excerpt );
	}

	/**
	 * More tag variants, each off and on the permalink.
	 *
	 * @return array[]
	 */
	public function data_more_tags(): array {
		$variants = array(
			'classic'     => 'Teaser text.<!--more-->Hidden text.',
			'custom text' => 'Teaser text.<!--more Read on-->Hidden text.',
			'noteaser'    => 'Teaser text.<!--more--><!--noteaser-->Hidden text.',
			'block'       => "<!-- wp:paragraph --><p>Teaser text.</p><!-- /wp:paragraph -->\n<!-- wp:more --><!--more--><!-- /wp:more -->\n<!-- wp:paragraph --><p>Hidden text.</p><!-- /wp:paragraph -->",
		);

		$data = array();
		foreach ( $variants as $name => $content ) {
			$data[ $name ]                   = array( $content, false );
			$data[ $name . ' on permalink' ] = array( $content, true );
		}

		return $data;
	}

	/**
	 * The full content still renders past the more tag.
	 */
	public function test_render_publishable_content_keeps_text_after_more_tag() {
		$post = self::factory()->post->create_and_get( array( 'post_content' => 'Teaser text.<!--more-->Hidden text.' ) );

		$this->assertStringContainsString( 'Hidden text.', render_publishable_content( $post ) );
	}

	/**
	 * The excerpt drops shortcodes and dynamic blocks, like WordPress does on
	 * archive pages, while the full content keeps them.
	 */
	public function test_render_publishable_content_excerpt_drops_shortcodes_and_dynamic_blocks() {
		\add_shortcode( 'atmosphere_test', static fn() => 'Shortcode output.' );
		\register_block_type( 'atmosphere-test/dynamic', array( 'render_callback' => static fn() => '<p>Dynamic output.</p>' ) );

		$post = self::factory()->post->create_and_get(
			array(
				'post_content' => "<!-- wp:paragraph --><p>Body text. [atmosphere_test]</p><!-- /wp:paragraph -->\n<!-- wp:atmosphere-test/dynamic /-->",
			)
		);

		$excerpt = render_publishable_content( $post, true );
		$content = render_publishable_content( $post );

		\remove_shortcode( 'atmosphere_test' );
		\unregister_block_type( 'atmosphere-test/dynamic' );

		$this->assertStringContainsString( 'Body text.', $excerpt );
		$this->assertStringNotContainsString( 'Shortcode output.', $excerpt );
		$this->assertStringNotContainsString( 'Dynamic output.', $excerpt );
		$this->assertStringContainsString( 'Shortcode output.', $content );
		$this->assertStringContainsString( 'Dynamic output.', $content );
	}

	/**
	 * The excerpt is built from the content, even when the post has a manual
	 * excerpt, and from the narrowed content only.
	 */
	public function test_render_publishable_content_excerpt_uses_narrowed_content() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_content' => 'Public part. Members only part.',
				'post_excerpt' => 'Manual excerpt.',
			)
		);

		$narrow = static fn() => 'Public part.';
		\add_filter( 'atmosphere_publishable_content', $narrow );

		$excerpt = render_publishable_content( $post, true );

		\remove_filter( 'atmosphere_publishable_content', $narrow );
		flush_publishable_content_cache();

		$this->assertSame( 'Public part.', \trim( $excerpt ) );
	}

	/**
	 * Rendering the excerpt does not change the post object it gets.
	 */
	public function test_render_publishable_content_excerpt_keeps_post_unchanged() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_content' => 'Teaser text.<!--more-->Hidden text.',
				'post_excerpt' => 'Manual excerpt.',
			)
		);

		render_publishable_content( $post, true );

		$this->assertSame( 'Teaser text.<!--more-->Hidden text.', $post->post_content );
		$this->assertSame( 'Manual excerpt.', $post->post_excerpt );
	}

	/**
	 * A fully gated post has an empty excerpt, and filters that add to every
	 * render do not fill it.
	 */
	public function test_render_publishable_content_excerpt_empty_for_gated_post() {
		$post = self::factory()->post->create_and_get( array( 'post_content' => 'Secret body.' ) );

		$gate     = static fn() => '';
		$appender = static fn( $content ) => $content . 'Share this: Facebook X';
		\add_filter( 'atmosphere_publishable_content', $gate );
		\add_filter( 'the_content', $appender );
		\add_filter( 'get_the_excerpt', $appender );

		$excerpt = render_publishable_content( $post, true );

		\remove_filter( 'atmosphere_publishable_content', $gate );
		\remove_filter( 'the_content', $appender );
		\remove_filter( 'get_the_excerpt', $appender );
		flush_publishable_content_cache();

		$this->assertSame( '', $excerpt );
	}

	/**
	 * Put the site in a connected, sharing-enabled state.
	 */
	private function connect_site(): void {
		\update_option( 'atmosphere_identity', array( 'did' => 'did:plc:test123' ) );
		\update_option(
			'atmosphere_connection',
			array(
				'did'          => 'did:plc:test123',
				'access_token' => 'token',
			)
		);
	}

	/**
	 * Image alts are keyed by attachment, first non-empty alt wins, and
	 * unwanted IDs, missing alts and blank alts are skipped.
	 *
	 * @covers \Atmosphere\image_alts_from_rendered_html
	 */
	public function test_image_alts_from_rendered_html() {
		$html = '<img class="wp-image-1" alt="   ">'
			. '<img class="size-large wp-image-1" alt="First  real&nbsp;alt">'
			. '<img class="wp-image-1" alt="Later alt">'
			. '<img class="wp-image-2">'
			. '<img class="wp-image-3" alt="Not wanted">'
			. '<img class="wp-image-4" alt="x&lt;y and y&gt;z">';

		$this->assertSame(
			array(
				1 => 'First real alt',
				4 => 'x<y and y>z',
			),
			image_alts_from_rendered_html( $html, array( 1, 2, 4 ) )
		);
		$this->assertSame( array(), image_alts_from_rendered_html( '', array( 1 ) ) );
		$this->assertSame( array(), image_alts_from_rendered_html( $html, array() ) );
	}

	/**
	 * The first `<img>` alt in a fragment is decoded once and cleaned.
	 *
	 * @covers \Atmosphere\first_image_alt
	 */
	public function test_first_image_alt() {
		$this->assertSame( 'Use &lt;tag&gt;', first_image_alt( '<figure><img alt=" Use &amp;lt;tag&amp;gt; "><img alt="Second"></figure>' ) );
		$this->assertSame( '', first_image_alt( '<figure><img src="x.jpg"><img alt="Second"></figure>' ) );
		$this->assertSame( '', first_image_alt( '<p>No image</p>' ) );
	}
}
