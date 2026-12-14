<?php
/**
 * Tests for rich-text facet extraction.
 *
 * @package Atmosphere
 */

namespace Atmosphere\Tests\Transformer;

use WP_UnitTestCase;
use Atmosphere\Transformer\Facet;

/**
 * Facet tests.
 */
class Test_Facet extends WP_UnitTestCase {

	/**
	 * Reset the request-scoped resolution memo between tests.
	 *
	 * `Facet::$resolution_cache` is static, so a DID resolved (or a miss
	 * cached) in one test would otherwise leak into the next.
	 */
	public function tear_down() {
		// Drop any handle-resolution HTTP stub a test registered.
		\remove_all_filters( 'pre_http_request' );

		$cache = new \ReflectionProperty( Facet::class, 'resolution_cache' );
		$cache->setValue( null, array() );

		parent::tear_down();
	}

	/**
	 * Stub AT Protocol handle resolution over the HTTPS well-known
	 * endpoint so mention tests stay offline and deterministic.
	 *
	 * Handles resolve via `_atproto.<handle>` DNS first (empty for these
	 * fixtures) and then `https://<handle>/.well-known/atproto-did`, which
	 * is the request this short-circuits. A handle absent from the map (or
	 * mapped to an empty string) is left unresolved.
	 *
	 * @param array<string,string> $map Handle => DID to return.
	 */
	private function mock_handle_resolution( array $map ) {
		\add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( $map ) {
				foreach ( $map as $handle => $did ) {
					if ( 'https://' . $handle . '/.well-known/atproto-did' === $url ) {
						return array(
							'body'     => $did,
							'response' => array(
								'code'    => '' === $did ? 404 : 200,
								'message' => '' === $did ? 'Not Found' : 'OK',
							),
						);
					}
				}
				return $pre;
			},
			10,
			3
		);
	}

	/**
	 * Test extracting a URL link facet.
	 */
	public function test_extract_links() {
		$text   = 'Check out https://example.com for more.';
		$facets = Facet::extract( $text );

		$this->assertCount( 1, $facets );
		$this->assertSame( 'app.bsky.richtext.facet#link', $facets[0]['features'][0]['$type'] );
		$this->assertSame( 'https://example.com', $facets[0]['features'][0]['uri'] );
	}

	/**
	 * Test extracting a hashtag facet.
	 */
	public function test_extract_hashtags() {
		$text   = 'Hello #WordPress world';
		$facets = Facet::extract( $text );

		$this->assertCount( 1, $facets );
		$this->assertSame( 'app.bsky.richtext.facet#tag', $facets[0]['features'][0]['$type'] );
		$this->assertSame( 'WordPress', $facets[0]['features'][0]['tag'] );
	}

	/**
	 * Hashtags follow the rules of Bluesky's own client: any script, digits
	 * up front, but at least one character that is not a digit, only at the
	 * start or after whitespace, without trailing punctuation.
	 *
	 * @dataProvider data_hashtags
	 *
	 * @param string   $text Plain text.
	 * @param string[] $tags Expected tags, each with its `#` text in `$text`.
	 */
	public function test_extract_hashtags_follow_bluesky_rules( string $text, array $tags ) {
		$found = array();
		foreach ( Facet::extract( $text, false ) as $facet ) {
			if ( 'app.bsky.richtext.facet#tag' !== $facet['features'][0]['$type'] ) {
				continue;
			}

			$found[] = $facet['features'][0]['tag'];

			// The byte range covers the `#` and the tag, nothing more.
			$this->assertMatchesRegularExpression(
				'/^[#＃]' . \preg_quote( $facet['features'][0]['tag'], '/' ) . '$/u',
				\substr( $text, $facet['index']['byteStart'], $facet['index']['byteEnd'] - $facet['index']['byteStart'] )
			);
		}

		$this->assertSame( $tags, $found );
	}

	/**
	 * Data provider for test_extract_hashtags_follow_bluesky_rules().
	 *
	 * @return array<string,array{string,string[]}>
	 */
	public function data_hashtags(): array {
		return array(
			'ascii'                      => array( 'Hello #WordPress world', array( 'WordPress' ) ),
			'umlauts'                    => array( 'Viele #Grüße aus Köln', array( 'Grüße' ) ),
			'other script'               => array( 'Hallo #東京 und #Москва', array( '東京', 'Москва' ) ),
			'leading digits'             => array( 'Day one of #100DaysOfCode', array( '100DaysOfCode' ) ),
			'digits only'                => array( 'Happy #2026 everyone', array() ),
			'trailing punctuation'       => array( 'I love #WordPress! And #php.', array( 'WordPress', 'php' ) ),
			'inner punctuation'          => array( 'See #open-web today', array( 'open-web' ) ),
			'start of text'              => array( '#first post', array( 'first' ) ),
			'glued to a word'            => array( 'foo#bar and C#', array() ),
			'url fragment'               => array( 'see https://example.com/page#Section', array() ),
			'fullwidth hash'             => array( 'Hallo ＃東京', array( '東京' ) ),
			'after a line break'         => array( "Line\n#tag", array( 'tag' ) ),
			'64 graphemes'               => array( '#' . \str_repeat( 'a', 64 ), array( \str_repeat( 'a', 64 ) ) ),
			'over 64 graphemes, skipped' => array( '#' . \str_repeat( 'a', 65 ), array() ),
		);
	}

	/**
	 * A URL with a fragment gets a link facet only, no tag on the same range.
	 */
	public function test_extract_url_fragment_is_link_only() {
		$facets = Facet::extract( 'see https://example.com/page#Section', false );

		$this->assertCount( 1, $facets );
		$this->assertSame( 'app.bsky.richtext.facet#link', $facets[0]['features'][0]['$type'] );
	}

	/**
	 * Test extracting a mention facet.
	 */
	public function test_extract_mentions() {
		$this->mock_handle_resolution( array( 'alice.bsky.social' => 'did:plc:alice' ) );

		$text   = 'Hello @alice.bsky.social!';
		$facets = Facet::extract( $text );

		$this->assertCount( 1, $facets );
		$this->assertSame( 'app.bsky.richtext.facet#mention', $facets[0]['features'][0]['$type'] );
		$this->assertSame( 'did:plc:alice', $facets[0]['features'][0]['did'] );
	}

	/**
	 * A handle that resolves only over the HTTPS well-known endpoint (as
	 * every `*.bsky.social` handle does — they have no `_atproto` DNS TXT
	 * record) must use the real DID it returns, never a fabricated
	 * `did:web:<handle>`. Regression test for the broken mention facet that
	 * pointed at `did:web:pevohr.bsky.social` (a dead profile) instead of
	 * the account's actual `did:plc:…`, which suppressed Bluesky's
	 * publication preview card on the companion post.
	 */
	public function test_mention_uses_resolved_did_not_didweb() {
		$this->mock_handle_resolution( array( 'pevohr.bsky.social' => 'did:plc:sl5e4dhceock5r7f7ahnq4jm' ) );

		$facets = Facet::extract( 'Thanks @pevohr.bsky.social!' );

		$this->assertCount( 1, $facets );
		$this->assertSame( 'app.bsky.richtext.facet#mention', $facets[0]['features'][0]['$type'] );
		$this->assertSame( 'did:plc:sl5e4dhceock5r7f7ahnq4jm', $facets[0]['features'][0]['did'] );
		$this->assertStringStartsNotWith( 'did:web:', $facets[0]['features'][0]['did'] );
	}

	/**
	 * A handle that resolves via neither DNS nor the well-known endpoint
	 * must NOT produce a mention facet — leaving the `@handle` as plain
	 * text is correct, and far better than emitting a `did:web:<handle>`
	 * the network can't resolve.
	 */
	public function test_unresolvable_mention_produces_no_facet() {
		$this->mock_handle_resolution( array( 'ghost.example' => '' ) );

		$facets = Facet::extract( 'Hi @ghost.example are you there?' );

		$mention_facets = \array_filter(
			$facets,
			static fn( $facet ) => 'app.bsky.richtext.facet#mention' === ( $facet['features'][0]['$type'] ?? '' )
		);

		$this->assertCount( 0, $mention_facets );
	}

	/**
	 * A `@bareword` with no dot is not a valid AT Protocol handle
	 * and must not produce a mention facet. The regex in
	 * `Facet::mentions()` already requires ≥2 labels; this test
	 * pins that user-visible behaviour so a future loosening of
	 * the regex doesn't accidentally start emitting mention facets
	 * with empty DIDs (or trigger DNS lookups on bareword handles).
	 */
	public function test_single_label_mention_produces_no_facet() {
		$text   = 'Hello @notadomain over there';
		$facets = Facet::extract( $text );

		$mention_facets = \array_filter(
			$facets,
			static fn( $facet ) => 'app.bsky.richtext.facet#mention' === ( $facet['features'][0]['$type'] ?? '' )
		);

		$this->assertCount( 0, $mention_facets );
	}

	/**
	 * The domain half of an email address or an ActivityPub `@user@domain`
	 * handle is not a mention, so it neither resolves nor produces a facet —
	 * and never triggers a resolution lookup. Pins the boundary guard on
	 * `MENTION_PATTERN`.
	 */
	public function test_email_and_webfinger_domain_halves_are_not_mentions() {
		// A tripwire on pre_http_request: any lookup here is a failure.
		\add_filter(
			'pre_http_request',
			static function () {
				throw new \RuntimeException( 'Unexpected handle resolution lookup.' );
			},
			1
		);

		$mention_facets = static fn( string $text ) => \array_filter(
			Facet::extract( $text ),
			static fn( $facet ) => 'app.bsky.richtext.facet#mention' === ( $facet['features'][0]['$type'] ?? '' )
		);

		$this->assertCount( 0, $mention_facets( 'Mail me at bob@example.com today' ) );
		$this->assertCount( 0, $mention_facets( 'Hi @pfefferle@notiz.blog there' ) );
		// A WebFinger handle whose user half is domain-shaped: the leading
		// `@notiz.blog` must not be read as a standalone Bluesky handle.
		$this->assertCount( 0, $mention_facets( 'Follow @notiz.blog@notiz.blog please' ) );
		$this->assertSame( array(), Facet::resolve_handles( 'bob@example.com and @pfefferle@notiz.blog' ) );
		$this->assertSame( array(), Facet::resolve_handles( 'Follow @notiz.blog@notiz.blog please' ) );
	}

	/**
	 * The resolve_handles() method returns resolvable body mentions as handle => DID.
	 */
	public function test_resolve_handles_returns_resolvable_mentions() {
		$this->mock_handle_resolution(
			array(
				'alice.bsky.social' => 'did:plc:alice',
				'bob.example.com'   => 'did:plc:bob',
			)
		);

		$handles = Facet::resolve_handles( 'Hi @alice.bsky.social and @bob.example.com!' );

		$this->assertArrayHasKey( 'alice.bsky.social', $handles );
		$this->assertArrayHasKey( 'bob.example.com', $handles );
		$this->assertSame( 'did:plc:alice', $handles['alice.bsky.social'] );
	}

	/**
	 * A single-label `@bareword` is not a handle and is not returned.
	 */
	public function test_resolve_handles_skips_single_label() {
		$handles = Facet::resolve_handles( 'Hey @notadomain over there' );

		$this->assertArrayNotHasKey( 'notadomain', $handles );
	}

	/**
	 * The same handle mentioned twice appears once.
	 */
	public function test_resolve_handles_deduplicates() {
		$this->mock_handle_resolution( array( 'alice.bsky.social' => 'did:plc:alice' ) );

		$handles = Facet::resolve_handles( '@alice.bsky.social then @alice.bsky.social again' );

		$count = 0;
		foreach ( \array_keys( $handles ) as $key ) {
			if ( 'alice.bsky.social' === \strtolower( $key ) ) {
				++$count;
			}
		}
		$this->assertSame( 1, $count );
	}

	/**
	 * The distinct-handle cap keeps resolve_handles() from fanning out into
	 * unbounded DNS/HTTP lookups when a body is stuffed with mentions.
	 */
	public function test_resolve_handles_caps_distinct_lookups() {
		$attempted = array();

		// Resolve every well-formed handle, recording each lookup.
		\add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$attempted ) {
				if ( \preg_match( '#^https://([^/]+)/\.well-known/atproto-did$#', $url, $m ) ) {
					$attempted[] = $m[1];
					return array(
						'body'     => 'did:plc:' . \md5( $m[1] ),
						'response' => array(
							'code'    => 200,
							'message' => 'OK',
						),
					);
				}
				return $pre;
			},
			10,
			3
		);

		// 30 distinct handles; the cap is 20.
		$text = '';
		for ( $i = 0; $i < 30; $i++ ) {
			$text .= " @handle{$i}.example.com";
		}

		$handles = Facet::resolve_handles( $text );

		$this->assertCount( 20, $handles, 'resolve_handles must stop at the distinct-handle cap.' );
		$this->assertCount( 20, \array_unique( $attempted ), 'no lookups should fire past the cap.' );
	}

	/**
	 * The handles_in() helper returns the distinct handles present, keyed
	 * lowercase, and performs no network resolution.
	 */
	public function test_handles_in_collects_without_resolving() {
		// Tripwire: handles_in() must never hit the network.
		\add_filter(
			'pre_http_request',
			static function () {
				throw new \RuntimeException( 'handles_in() must not resolve handles.' );
			},
			1
		);

		$set = Facet::handles_in( 'Hi @Alice.BSky.Social and @alice.bsky.social and @bob.example.com' );

		$this->assertSame(
			array( 'alice.bsky.social', 'bob.example.com' ),
			\array_keys( $set ),
			'handles are deduplicated case-insensitively and lowercased.'
		);
		// A domain-shaped WebFinger user half is not a standalone handle.
		$this->assertSame( array(), Facet::handles_in( 'Follow @notiz.blog@notiz.blog please' ) );
	}

	/**
	 * Gating mentions off (the `false` flag to extract) still emits link/hashtag
	 * facets but resolves no mentions — the gate the comment path relies on.
	 */
	public function test_extract_without_mentions_skips_resolution() {
		// Tripwire: no handle resolution may fire when mentions are gated off.
		\add_filter(
			'pre_http_request',
			static function () {
				throw new \RuntimeException( 'Mentions must not resolve when gated off.' );
			},
			1
		);

		$facets = Facet::extract( 'See https://example.com and #news from @alice.bsky.social', false );

		$types = \array_map(
			static fn( $facet ) => $facet['features'][0]['$type'] ?? '',
			$facets
		);

		$this->assertContains( 'app.bsky.richtext.facet#link', $types );
		$this->assertContains( 'app.bsky.richtext.facet#tag', $types );
		$this->assertNotContains( 'app.bsky.richtext.facet#mention', $types );
	}

	/**
	 * A handle in the deny-set never mints a `#mention` facet even when it
	 * occurs in the text — the seam the post path uses to keep a code-buried
	 * handle out of the record while the front end leaves it as plain text.
	 */
	public function test_extract_blocks_denied_handles() {
		// Tripwire: a blocked handle must not even be resolved.
		$this->mock_handle_resolution(
			array(
				'alice.bsky.social'  => 'did:plc:alice',
				'buried.example.com' => 'did:plc:buried',
			)
		);

		$facets = Facet::extract(
			'Hi @alice.bsky.social and @buried.example.com',
			true,
			array( 'buried.example.com' => true )
		);

		$dids = \array_map(
			static fn( $facet ) => $facet['features'][0]['did'] ?? '',
			\array_filter(
				$facets,
				static fn( $facet ) => 'app.bsky.richtext.facet#mention' === ( $facet['features'][0]['$type'] ?? '' )
			)
		);

		$this->assertContains( 'did:plc:alice', $dids );
		$this->assertNotContains( 'did:plc:buried', $dids, 'A denied handle must not mint a mention facet.' );
	}

	/**
	 * A mention directly after a period (the Twitter-style dot-mention idiom)
	 * still resolves and mints a facet.
	 */
	public function test_extract_dot_mention() {
		$this->mock_handle_resolution( array( 'alice.bsky.social' => 'did:plc:alice' ) );

		$facets = Facet::extract( '.@alice.bsky.social check this out' );

		$mentions = \array_filter(
			$facets,
			static fn( $facet ) => 'app.bsky.richtext.facet#mention' === ( $facet['features'][0]['$type'] ?? '' )
		);

		$this->assertCount( 1, $mentions );
	}

	/**
	 * `extract()` caps distinct handle resolution the same way the body scan
	 * does, so a record stuffed with unresolvable tokens can't fan out into an
	 * unbounded run of blocking DNS/HTTP lookups.
	 */
	public function test_extract_caps_mention_resolution() {
		$attempted = array();

		\add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$attempted ) {
				if ( \preg_match( '#^https://([^/]+)/\.well-known/atproto-did$#', $url, $m ) ) {
					$attempted[] = $m[1];
					// Every handle is a miss (404), the worst case for egress.
					return array(
						'body'     => '',
						'response' => array(
							'code'    => 404,
							'message' => 'Not Found',
						),
					);
				}
				return $pre;
			},
			10,
			3
		);

		$text = '';
		for ( $i = 0; $i < 30; $i++ ) {
			$text .= " @handle{$i}.example.com";
		}

		Facet::extract( $text );

		$this->assertCount(
			20,
			\array_unique( $attempted ),
			'extract() must stop resolving new handles at the distinct-handle cap.'
		);
	}

	/**
	 * An unresolvable handle mints no facet by default (no fabricated
	 * `did:web:`), but the `atmosphere_mention_didweb_fallback` filter can
	 * restore the fallback for a site that hosts `did:web` accounts.
	 */
	public function test_didweb_fallback_is_filterable() {
		// No resolution stub: every lookup fails, so the handle is unresolvable.
		$this->assertSame( array(), Facet::extract( 'Hi @example.com there' ), 'No facet without the fallback.' );

		$filter = static fn() => true;
		\add_filter( 'atmosphere_mention_didweb_fallback', $filter );

		$facets = Facet::extract( 'Hi @example.com there' );

		\remove_filter( 'atmosphere_mention_didweb_fallback', $filter );

		$mentions = \array_filter(
			$facets,
			static fn( $facet ) => 'app.bsky.richtext.facet#mention' === ( $facet['features'][0]['$type'] ?? '' )
		);
		$this->assertCount( 1, $mentions );
		$this->assertSame( 'did:web:example.com', \reset( $mentions )['features'][0]['did'] );
	}

	/**
	 * Test that trailing punctuation is stripped from URLs.
	 */
	public function test_link_strips_trailing_punctuation() {
		$text   = 'Visit https://example.com.';
		$facets = Facet::extract( $text );

		$this->assertSame( 'https://example.com', $facets[0]['features'][0]['uri'] );
	}

	/**
	 * Test for_urls creates facets for specific URLs.
	 */
	public function test_for_urls() {
		$text   = 'Read more at https://example.com/post today.';
		$facets = Facet::for_urls( $text, array( 'https://example.com/post' ) );

		$this->assertCount( 1, $facets );
		$this->assertSame( 'https://example.com/post', $facets[0]['features'][0]['uri'] );
	}

	/**
	 * Test empty text returns no facets.
	 */
	public function test_extract_empty_text() {
		$this->assertSame( array(), Facet::extract( '' ) );
	}

	/**
	 * Test facets are sorted by byte offset.
	 */
	public function test_facets_sorted_by_position() {
		$text   = '#first https://example.com #last';
		$facets = Facet::extract( $text );

		$facet_count = \count( $facets );
		$this->assertGreaterThanOrEqual( 2, $facet_count );

		for ( $i = 1; $i < $facet_count; $i++ ) {
			$this->assertGreaterThanOrEqual(
				$facets[ $i - 1 ]['index']['byteStart'],
				$facets[ $i ]['index']['byteStart']
			);
		}
	}

	/**
	 * Applying a link facet must resolve Bluesky's truncated display
	 * string back to the real URL. This is the exact record reported in
	 * issue #132: the post `text` stores `bsky.app/profile/jere...` and
	 * the full URL lives only in the facet's `uri`.
	 */
	public function test_apply_resolves_truncated_link() {
		$text   = "And to put the new editor to the test, here is an exact copy of my post, just copied / pasted into SkyPress :)\n\nbsky.app/profile/jere...";
		$facets = array(
			array(
				'index'    => array(
					'byteStart' => 112,
					'byteEnd'   => 136,
				),
				'features' => array(
					array(
						'$type' => 'app.bsky.richtext.facet#link',
						'uri'   => 'https://bsky.app/profile/jeremy.herve.bzh/post/3mnzu7nvcss2e',
					),
				),
			),
		);

		$result = Facet::apply( $text, $facets );

		$this->assertStringContainsString(
			'<a href="https://bsky.app/profile/jeremy.herve.bzh/post/3mnzu7nvcss2e">bsky.app/profile/jere...</a>',
			$result
		);
		// Surrounding plain text is preserved verbatim.
		$this->assertStringContainsString( 'just copied / pasted into SkyPress :)', $result );
	}

	/**
	 * Plain text with no facets comes back unchanged.
	 */
	public function test_apply_without_facets_leaves_plain_text_alone() {
		$text = 'Plain reply, no links here.';
		$this->assertSame( $text, Facet::apply( $text, array() ) );
	}

	/**
	 * A record's `text` is plain text per the Lexicon, so markup in it is
	 * content, not markup. The facet-less path has to escape it: the result
	 * is only gated by `wp_kses_post()` downstream, which is the *post*
	 * allowlist and passes `style` and `<img src>` straight through.
	 */
	public function test_apply_without_facets_escapes_markup() {
		$text = '<span style="position:fixed">DEFACED</span><img src="https://tracker.example/p.gif">';

		$result = Facet::apply( $text, array() );

		$this->assertStringNotContainsString( '<span', $result );
		$this->assertStringNotContainsString( '<img', $result );
		$this->assertStringContainsString( '&lt;span style=', $result );
		$this->assertSame( $text, \html_entity_decode( $result, \ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * The slices *between* facets need the same escaping the facet-covered
	 * slice already gets, while the generated anchor survives intact.
	 */
	public function test_apply_escapes_text_between_facets() {
		$text   = '<b>bad</b> https://example.com tail<i>';
		$facets = array(
			array(
				'index'    => array(
					'byteStart' => 11,
					'byteEnd'   => 30,
				),
				'features' => array(
					array(
						'$type' => 'app.bsky.richtext.facet#link',
						'uri'   => 'https://example.com',
					),
				),
			),
		);

		$result = Facet::apply( $text, $facets );

		// Leading slice, before the facet.
		$this->assertStringContainsString( '&lt;b&gt;bad&lt;/b&gt;', $result );
		// Trailing slice, after the facet.
		$this->assertStringContainsString( 'tail&lt;i&gt;', $result );
		// No raw markup anywhere from the record text.
		$this->assertStringNotContainsString( '<b>', $result );
		$this->assertStringNotContainsString( '<i>', $result );
		// The anchor we generate is still there.
		$this->assertStringContainsString( 'href="https://example.com"', $result );
	}

	/**
	 * Facet offsets are the reply author's to choose, and nothing says they
	 * have to line up with the text's character boundaries. A range that cuts
	 * a multi-byte character in half hands `esc_html()` a slice that isn't
	 * valid UTF-8, and `wp_check_invalid_utf8()` answers that with an empty
	 * string — so the neighbouring text would vanish on import while the
	 * reply still reads in full on Bluesky. Drop the facet, keep the text.
	 *
	 * @dataProvider data_apply_character_splitting_facets
	 *
	 * @param int $byte_start Start offset of the malformed facet.
	 * @param int $byte_end   End offset of the malformed facet.
	 */
	public function test_apply_skips_facet_splitting_a_character( int $byte_start, int $byte_end ) {
		// The `é` occupies bytes 1 and 2; the URL runs from byte 7 to byte 26.
		$text = 'héllo https://example.com';

		$facets = array(
			array(
				'index'    => array(
					'byteStart' => $byte_start,
					'byteEnd'   => $byte_end,
				),
				'features' => array(
					array(
						'$type' => 'app.bsky.richtext.facet#link',
						'uri'   => 'https://malicious.example',
					),
				),
			),
			array(
				'index'    => array(
					'byteStart' => 7,
					'byteEnd'   => 26,
				),
				'features' => array(
					array(
						'$type' => 'app.bsky.richtext.facet#link',
						'uri'   => 'https://example.com',
					),
				),
			),
		);

		$this->assertSame(
			'héllo <a href="https://example.com">https://example.com</a>',
			Facet::apply( $text, $facets ),
			'A facet range splitting a character must be dropped without taking any of the text with it.'
		);
	}

	/**
	 * Facet ranges that split the `é` in `héllo`, at either end.
	 *
	 * @return array<string,array{int,int}>
	 */
	public function data_apply_character_splitting_facets(): array {
		return array(
			'byteStart mid-character' => array( 2, 3 ),
			'byteEnd mid-character'   => array( 0, 2 ),
		);
	}

	/**
	 * Mention facets link to the author's profile by DID.
	 */
	public function test_apply_links_mention() {
		$text   = 'Hi @alice.bsky.social!';
		$facets = array(
			array(
				'index'    => array(
					'byteStart' => 3,
					'byteEnd'   => 21,
				),
				'features' => array(
					array(
						'$type' => 'app.bsky.richtext.facet#mention',
						'did'   => 'did:plc:abc123',
					),
				),
			),
		);

		$result = Facet::apply( $text, $facets );

		$this->assertStringContainsString(
			'<a href="https://bsky.app/profile/did:plc:abc123">@alice.bsky.social</a>',
			$result
		);
	}

	/**
	 * Facet indexes are UTF-8 byte ranges. A multibyte character before
	 * the facet must not shift the splice — reassembly is byte-based.
	 */
	public function test_apply_respects_byte_offsets_with_multibyte() {
		// "héllo " is 7 bytes (é is 2 bytes); the link starts at byte 7.
		$text = 'héllo https://example.com end';
		$url  = 'https://example.com';

		$facets = array(
			array(
				'index'    => array(
					'byteStart' => 7,
					'byteEnd'   => 7 + \strlen( $url ),
				),
				'features' => array(
					array(
						'$type' => 'app.bsky.richtext.facet#link',
						'uri'   => $url,
					),
				),
			),
		);

		$result = Facet::apply( $text, $facets );

		$this->assertStringContainsString( '<a href="https://example.com">https://example.com</a>', $result );
		$this->assertStringContainsString( 'héllo ', $result );
		$this->assertStringContainsString( ' end', $result );
	}

	/**
	 * Display text comes from the remote record, so HTML-significant
	 * characters in it must be escaped — otherwise a crafted `text` could
	 * break out of the anchor or inject markup before KSES runs.
	 */
	public function test_apply_escapes_anchor_display_text() {
		$text   = 'evil</a><script>alert(1)</script>';
		$facets = array(
			array(
				'index'    => array(
					'byteStart' => 0,
					'byteEnd'   => \strlen( $text ),
				),
				'features' => array(
					array(
						'$type' => 'app.bsky.richtext.facet#link',
						'uri'   => 'https://example.com',
					),
				),
			),
		);

		$result = Facet::apply( $text, $facets );

		// The raw closing tag and script must not survive verbatim.
		$this->assertStringNotContainsString( '</a><script>', $result );
		$this->assertStringContainsString( '&lt;/a&gt;&lt;script&gt;', $result );
		// Exactly one real anchor, opened and closed by us.
		$this->assertSame( 1, \substr_count( $result, '<a href=' ) );
		$this->assertSame( 1, \substr_count( $result, '</a>' ) );
	}

	/**
	 * Malformed or out-of-bounds facet ranges are skipped without
	 * corrupting the surrounding text.
	 */
	public function test_apply_skips_invalid_ranges() {
		$text   = 'Short text';
		$facets = array(
			// byteEnd past the end of the string.
			array(
				'index'    => array(
					'byteStart' => 6,
					'byteEnd'   => 999,
				),
				'features' => array(
					array(
						'$type' => 'app.bsky.richtext.facet#link',
						'uri'   => 'https://example.com',
					),
				),
			),
		);

		$this->assertSame( $text, Facet::apply( $text, $facets ) );
	}

	/**
	 * Tag facets link to the Bluesky hashtag-search page.
	 */
	public function test_apply_links_hashtag() {
		$text   = 'Love #WordPress here';
		$facets = array(
			array(
				'index'    => array(
					'byteStart' => 5,
					'byteEnd'   => 15,
				),
				'features' => array(
					array(
						'$type' => 'app.bsky.richtext.facet#tag',
						'tag'   => 'WordPress',
					),
				),
			),
		);

		$result = Facet::apply( $text, $facets );

		$this->assertStringContainsString(
			'<a href="https://bsky.app/hashtag/WordPress">#WordPress</a>',
			$result
		);
	}

	/**
	 * Two facets that touch (the second starts exactly where the first
	 * ends) must both render — the boundary is inclusive on neither side.
	 */
	public function test_apply_handles_adjacent_facets() {
		$text   = 'ab';
		$facets = array(
			array(
				'index'    => array(
					'byteStart' => 0,
					'byteEnd'   => 1,
				),
				'features' => array(
					array(
						'$type' => 'app.bsky.richtext.facet#link',
						'uri'   => 'https://a.example',
					),
				),
			),
			array(
				'index'    => array(
					'byteStart' => 1,
					'byteEnd'   => 2,
				),
				'features' => array(
					array(
						'$type' => 'app.bsky.richtext.facet#link',
						'uri'   => 'https://b.example',
					),
				),
			),
		);

		$result = Facet::apply( $text, $facets );

		$this->assertSame( 2, \substr_count( $result, '<a href=' ) );
		$this->assertStringContainsString( '<a href="https://a.example">a</a>', $result );
		$this->assertStringContainsString( '<a href="https://b.example">b</a>', $result );
	}

	/**
	 * An unrecognised feature type keeps its display text rather than
	 * dropping the bytes it annotated.
	 */
	public function test_apply_unknown_feature_type_keeps_text() {
		$text   = 'hello world';
		$facets = array(
			array(
				'index'    => array(
					'byteStart' => 0,
					'byteEnd'   => 5,
				),
				'features' => array(
					array(
						'$type' => 'app.bsky.richtext.facet#unknownFuture',
					),
				),
			),
		);

		$result = Facet::apply( $text, $facets );

		$this->assertSame( 'hello world', $result );
		$this->assertStringNotContainsString( '<a', $result );
	}

	/**
	 * A link whose scheme `esc_url()` strips (e.g. `javascript:`) must fall
	 * back to bare display text, never an empty `href` to the current page.
	 */
	public function test_apply_unsafe_scheme_falls_back_to_text() {
		$text   = 'click me';
		$facets = array(
			array(
				'index'    => array(
					'byteStart' => 0,
					'byteEnd'   => 8,
				),
				'features' => array(
					array(
						'$type' => 'app.bsky.richtext.facet#link',
						'uri'   => 'javascript:alert(1)',
					),
				),
			),
		);

		$result = Facet::apply( $text, $facets );

		$this->assertStringNotContainsString( '<a', $result );
		$this->assertStringNotContainsString( 'href=""', $result );
		$this->assertStringContainsString( 'click me', $result );
	}

	/**
	 * Facets are untrusted PDS JSON. A facet entry that is a scalar rather
	 * than an array must be skipped, not fatal with a TypeError.
	 */
	public function test_apply_tolerates_non_array_facet_entry() {
		$text   = 'plain text';
		$facets = array( 'not-an-array' );

		$this->assertSame( $text, Facet::apply( $text, $facets ) );
	}

	/**
	 * A present-but-non-array `features` value must not reach the
	 * array-typed renderer — the facet is rendered as plain display text.
	 * Regression test for the TypeError flagged on PR #134.
	 */
	public function test_apply_tolerates_non_array_features() {
		$text   = 'hello world';
		$facets = array(
			array(
				'index'    => array(
					'byteStart' => 0,
					'byteEnd'   => 5,
				),
				'features' => 'oops-a-string',
			),
		);

		$result = Facet::apply( $text, $facets );

		$this->assertSame( 'hello world', $result );
		$this->assertStringNotContainsString( '<a', $result );
	}

	/**
	 * A non-array `index` value must be skipped rather than fataling on
	 * array access during the sort or the splice.
	 */
	public function test_apply_tolerates_non_array_index() {
		$text   = 'hello world';
		$facets = array(
			array(
				'index'    => 'oops',
				'features' => array(
					array(
						'$type' => 'app.bsky.richtext.facet#link',
						'uri'   => 'https://example.com',
					),
				),
			),
		);

		$this->assertSame( $text, Facet::apply( $text, $facets ) );
	}

	/**
	 * The atmosphere_appview_host filter changes rendered facet links.
	 */
	public function test_apply_honours_appview_host_filter() {
		$callback = static function () {
			return 'deer.social';
		};
		\add_filter( 'atmosphere_appview_host', $callback );

		$text   = 'Love #WordPress here';
		$facets = array(
			array(
				'index'    => array(
					'byteStart' => 5,
					'byteEnd'   => 15,
				),
				'features' => array(
					array(
						'$type' => 'app.bsky.richtext.facet#tag',
						'tag'   => 'WordPress',
					),
				),
			),
		);

		$result = Facet::apply( $text, $facets );

		\remove_filter( 'atmosphere_appview_host', $callback );

		$this->assertStringContainsString( 'https://deer.social/hashtag/WordPress', $result );
		$this->assertStringNotContainsString( 'bsky.app', $result );
	}
}
