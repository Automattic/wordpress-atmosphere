<?php
/**
 * Tests for the PDS API client.
 *
 * Covers the recovery branches in {@see API::request()} — the
 * `use_dpop_nonce` retry is exercised in other suites; here we focus
 * on the proactive token-refresh retry that recovers from a 401
 * `InvalidToken` / `ExpiredToken` / `AuthenticationRequired` server
 * response.
 *
 * @package Atmosphere
 * @group atmosphere
 * @group oauth
 */

namespace Atmosphere\Tests;

use Atmosphere\API;
use Atmosphere\OAuth\Client;
use Atmosphere\OAuth\DPoP;
use Atmosphere\OAuth\Encryption;

/**
 * API request tests.
 */
class Test_API extends \WP_UnitTestCase {

	/**
	 * Token endpoint URL used in tests.
	 *
	 * @var string
	 */
	private const TOKEN_ENDPOINT = 'https://auth.example.com/oauth/token';

	/**
	 * PDS endpoint URL used in tests.
	 *
	 * @var string
	 */
	private const PDS_ENDPOINT = 'https://pds.example.com';

	/**
	 * Seed a valid encrypted connection before each test so
	 * `Client::access_token()` succeeds without triggering a refresh
	 * on the first request — the test stubs assert behaviour from the
	 * 401-recovery branch specifically.
	 */
	public function set_up(): void {
		parent::set_up();

		$dpop_jwk = DPoP::generate_key();

		\update_option(
			'atmosphere_connection',
			array(
				'access_token'   => Encryption::encrypt( 'stale-access-token' ),
				'refresh_token'  => Encryption::encrypt( 'test-refresh-token' ),
				'dpop_jwk'       => Encryption::encrypt( (string) \wp_json_encode( $dpop_jwk ) ),
				'did'            => 'did:plc:test123',
				'handle'         => 'test.example.com',
				'pds_endpoint'   => self::PDS_ENDPOINT,
				'token_endpoint' => self::TOKEN_ENDPOINT,
				'expires_at'     => \time() + 3600,
				'needs_reauth'   => false,
			)
		);

		\update_option(
			'atmosphere_identity',
			array(
				'did'          => 'did:plc:test123',
				'handle'       => 'test.example.com',
				'pds_endpoint' => self::PDS_ENDPOINT,
			)
		);
	}

	/**
	 * Tear down test state.
	 */
	public function tear_down(): void {
		\delete_option( 'atmosphere_connection' );
		\delete_option( 'atmosphere_identity' );
		\delete_option( Client::REFRESH_LOCK_OPTION );
		\remove_all_filters( 'pre_http_request' );

		parent::tear_down();
	}

	/**
	 * Stub `pre_http_request` to route token-endpoint and PDS calls
	 * to per-URL callables. Any unmatched URL falls through to the
	 * bootstrap's `http_disable_request` and surfaces as a cancelled
	 * `WP_Error`, which is exactly the signal we want if a test
	 * accidentally makes an unexpected request.
	 *
	 * @param callable $token_handler Returns an array shape suitable for `pre_http_request`.
	 * @param callable $pds_handler   Returns an array shape suitable for `pre_http_request`.
	 */
	private function stub_http( callable $token_handler, callable $pds_handler ): void {
		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( $token_handler, $pds_handler ) {
				if ( false !== \strpos( $url, 'oauth/token' ) ) {
					return $token_handler();
				}

				if ( false !== \strpos( $url, '/xrpc/' ) ) {
					return $pds_handler();
				}

				return $response;
			},
			10,
			3
		);
	}

	/**
	 * Build a synthetic `pre_http_request` response payload.
	 *
	 * @param int   $status  HTTP status code.
	 * @param array $body    Response body to JSON-encode.
	 * @param array $headers Response headers.
	 * @return array
	 */
	private function http_response( int $status, array $body, array $headers = array() ): array {
		return array(
			'response' => array( 'code' => $status ),
			'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( $headers ),
			'body'     => (string) \wp_json_encode( $body ),
		);
	}

	/**
	 * Fail the test if the token endpoint is touched.
	 *
	 * The rate-limit branches must not look like an auth problem, so
	 * none of them may trigger a refresh.
	 *
	 * @param string $reason Failure message, when the default is not
	 *                       specific enough for the caller.
	 * @return callable
	 */
	private function no_token_calls( string $reason = 'Token endpoint should not be called.' ): callable {
		return function () use ( $reason ) {
			$this->fail( $reason );
		};
	}

	/**
	 * Stub a single fixed PDS response, with the token endpoint off
	 * limits.
	 *
	 * @param int   $status  HTTP status code.
	 * @param array $body    Response body to JSON-encode.
	 * @param array $headers Response headers.
	 */
	private function stub_pds( int $status, array $body, array $headers = array() ): void {
		$this->stub_http(
			$this->no_token_calls(),
			fn() => $this->http_response( $status, $body, $headers )
		);
	}

	/**
	 * A 429 gets its own error code rather than the generic
	 * `atmosphere_pds`, and carries the window the PDS reported so a
	 * caller can wait for it instead of guessing at a backoff.
	 */
	public function test_rate_limited_response_returns_dedicated_error() {
		$reset = \time() + 900;

		$this->stub_pds(
			429,
			array(
				'error'   => 'RateLimitExceeded',
				'message' => 'Rate Limit Exceeded',
			),
			array(
				'ratelimit-limit'     => '5000',
				'ratelimit-remaining' => '0',
				'ratelimit-reset'     => (string) $reset,
			)
		);

		$result = API::get( '/xrpc/com.atproto.repo.getRecord' );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_rate_limited', $result->get_error_code() );
		$this->assertSame( 'Rate Limit Exceeded', $result->get_error_message() );

		$data = $result->get_error_data();

		$this->assertSame( 429, $data['status'] );
		$this->assertSame( $reset, $data['reset'] );
		$this->assertSame( 5000, $data['limit'] );
		$this->assertSame( 0, $data['remaining'] );
		$this->assertEqualsWithDelta( 900, $data['retry_after'], 5 );
	}

	/**
	 * A PDS error body whose `message` is not a string falls back to the
	 * plugin's own message instead of failing the string return type.
	 */
	public function test_non_string_error_message_falls_back() {
		$this->stub_pds(
			400,
			array(
				'error'   => array( 'InvalidRequest' ),
				'message' => array( 'nested' => 'value' ),
			)
		);

		$result = API::get( '/xrpc/com.atproto.repo.getRecord' );

		$this->assertWPError( $result );
		$this->assertSame( 'PDS request failed.', $result->get_error_message() );
	}

	/**
	 * Headers are read off every response, not just the 429s, so a long
	 * run can watch its remaining budget before it runs out.
	 */
	public function test_rate_limit_headers_are_captured_on_success() {
		$reset = \time() + 300;

		$this->stub_pds(
			200,
			array( 'ok' => true ),
			array(
				'ratelimit-limit'     => '3000',
				'ratelimit-remaining' => '2999',
				'ratelimit-reset'     => (string) $reset,
			)
		);

		$result = API::get( '/xrpc/com.atproto.repo.getRecord' );

		$this->assertIsArray( $result );

		$snapshot = API::last_rate_limit();

		$this->assertSame( 3000, $snapshot['limit'] );
		$this->assertSame( 2999, $snapshot['remaining'] );
		$this->assertSame( $reset, $snapshot['reset'] );
	}

	/**
	 * Bluesky sends `ratelimit-reset` as an absolute timestamp, but the
	 * IETF draft allows delta-seconds and another PDS may send that.
	 * Small values are read as "seconds from now".
	 */
	public function test_rate_limit_reset_accepts_delta_seconds() {
		$this->stub_pds( 200, array( 'ok' => true ), array( 'ratelimit-reset' => '60' ) );

		API::get( '/xrpc/com.atproto.repo.getRecord' );

		$this->assertEqualsWithDelta( \time() + 60, API::last_rate_limit()['reset'], 5 );
	}

	/**
	 * A 429 with no headers still gets the dedicated code, but must not
	 * borrow a reset time from an earlier request — that would send the
	 * caller back at a moment unrelated to the window it actually hit.
	 */
	public function test_rate_limited_without_headers_reports_no_reset() {
		$calls = 0;

		$this->stub_http(
			$this->no_token_calls(),
			function () use ( &$calls ) {
				++$calls;

				if ( 1 === $calls ) {
					return $this->http_response(
						200,
						array( 'ok' => true ),
						array( 'ratelimit-reset' => (string) ( \time() + HOUR_IN_SECONDS ) )
					);
				}

				return $this->http_response( 429, array( 'error' => 'RateLimitExceeded' ) );
			}
		);

		API::get( '/xrpc/com.atproto.repo.getRecord' );
		$result = API::get( '/xrpc/com.atproto.repo.getRecord' );

		$this->assertSame( 'atmosphere_rate_limited', $result->get_error_code() );

		$data = $result->get_error_data();

		$this->assertNull( $data['reset'] );
		$this->assertNull( $data['retry_after'] );

		// The earlier reading survives for anything that still wants it.
		$this->assertNotNull( API::last_rate_limit()['reset'] );
	}

	/**
	 * PDS API requests must not follow redirects.
	 */
	public function test_request_disables_redirection() {
		$captured_args = null;

		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$captured_args ) {
				if ( false !== \strpos( $url, '/xrpc/' ) ) {
					$captured_args = $args;
					return array(
						'response' => array( 'code' => 200 ),
						'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ),
						'body'     => (string) \wp_json_encode( array( 'ok' => true ) ),
					);
				}

				return $response;
			},
			10,
			3
		);

		$result = API::get( '/xrpc/com.atproto.repo.getRecord' );

		$this->assertIsArray( $result );
		$this->assertSame( 0, $captured_args['redirection'] ?? null );
	}

	/**
	 * Redirect responses are surfaced as failed PDS requests.
	 */
	public function test_request_rejects_redirect_response() {
		$this->stub_http(
			$this->no_token_calls( 'Token endpoint should not be called for a PDS redirect response.' ),
			function () {
				return $this->http_response( 307, array() );
			}
		);

		$result = API::get( '/xrpc/com.atproto.repo.getRecord' );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_pds', $result->get_error_code() );
		$this->assertSame( 307, $result->get_error_data()['status'] ?? null );
	}

	/**
	 * When the PDS rejects the access token with a 401 `InvalidToken`,
	 * `API::request()` must call `Client::refresh()` exactly once and
	 * replay the request with the rotated token.
	 */
	public function test_request_recovers_from_invalid_token_via_refresh() {
		$pds_calls   = 0;
		$token_calls = 0;

		$this->stub_http(
			function () use ( &$token_calls ) {
				++$token_calls;
				return $this->http_response(
					200,
					array(
						'access_token'  => 'rotated-access-token',
						'sub'           => 'did:plc:test123',
						'refresh_token' => 'rotated-refresh-token',
						'expires_in'    => 3600,
					)
				);
			},
			function () use ( &$pds_calls ) {
				++$pds_calls;

				if ( 1 === $pds_calls ) {
					return $this->http_response(
						401,
						array(
							'error'   => 'InvalidToken',
							'message' => 'Token has been revoked.',
						)
					);
				}

				return $this->http_response( 200, array( 'ok' => true ) );
			}
		);

		$result = API::get( '/xrpc/com.atproto.repo.getRecord' );

		$this->assertIsArray( $result );
		$this->assertTrue( $result['ok'] ?? false, 'Retry should surface the success body.' );
		$this->assertSame( 2, $pds_calls, 'PDS should be called twice: initial + one retry.' );
		$this->assertSame( 1, $token_calls, 'Token endpoint should be called exactly once.' );

		$conn = \get_option( 'atmosphere_connection' );
		$this->assertSame(
			'rotated-access-token',
			Encryption::decrypt( $conn['access_token'] ),
			'Rotated access token must be persisted before the retry.'
		);
	}

	/**
	 * If the retried request also fails with a 401, the `auth_retried`
	 * guard must prevent another refresh-and-retry — the second 401 is
	 * surfaced as a regular `atmosphere_pds` error.
	 */
	public function test_request_does_not_retry_twice_on_persistent_invalid_token() {
		$pds_calls   = 0;
		$token_calls = 0;

		$this->stub_http(
			function () use ( &$token_calls ) {
				++$token_calls;
				return $this->http_response(
					200,
					array(
						'access_token'  => 'rotated-access-token',
						'sub'           => 'did:plc:test123',
						'refresh_token' => 'rotated-refresh-token',
						'expires_in'    => 3600,
					)
				);
			},
			function () use ( &$pds_calls ) {
				++$pds_calls;
				return $this->http_response(
					401,
					array(
						'error'   => 'InvalidToken',
						'message' => 'Token has been revoked.',
					)
				);
			}
		);

		$result = API::get( '/xrpc/com.atproto.repo.getRecord' );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_pds', $result->get_error_code() );
		$this->assertSame( 2, $pds_calls, 'PDS must be called twice maximum (initial + one retry).' );
		$this->assertSame( 1, $token_calls, 'Token endpoint must be called only once across the retry.' );
	}

	/**
	 * If `Client::refresh()` itself fails with a non-locked error
	 * (no refresh token, decrypt failure, transient network blip),
	 * surface that error directly instead of retrying the PDS call
	 * with the same stale token.
	 */
	public function test_request_surfaces_non_locked_refresh_error_without_retry() {
		// Wipe the refresh token so `Client::refresh()` returns
		// `atmosphere_no_refresh` immediately.
		$conn                  = \get_option( 'atmosphere_connection' );
		$conn['refresh_token'] = '';
		\update_option( 'atmosphere_connection', $conn );

		$pds_calls = 0;

		$this->stub_http(
			$this->no_token_calls( 'Token endpoint must not be called when there is no refresh token.' ),
			function () use ( &$pds_calls ) {
				++$pds_calls;
				return $this->http_response(
					401,
					array(
						'error'   => 'ExpiredToken',
						'message' => 'Token has expired.',
					)
				);
			}
		);

		$result = API::get( '/xrpc/com.atproto.repo.getRecord' );

		$this->assertWPError( $result );
		$this->assertSame(
			'atmosphere_no_refresh',
			$result->get_error_code(),
			'Refresh-side errors must propagate instead of being masked by a second PDS error.'
		);
		$this->assertSame( 1, $pds_calls, 'PDS should only be hit once — no retry on non-locked refresh error.' );
	}

	/**
	 * A malformed `atmosphere_pre_upload_blob` return (scalar / object)
	 * is coerced into a WP_Error rather than fataling against the
	 * `array|WP_Error` return type. Mirrors `atmosphere_pre_apply_writes`.
	 */
	public function test_upload_blob_pre_filter_rejects_invalid_return() {
		$invalid = static function () {
			return 'not-an-array';
		};
		\add_filter( 'atmosphere_pre_upload_blob', $invalid, 10, 0 );

		$result = API::upload_blob( \sys_get_temp_dir() . '/whatever.jpg', 'image/jpeg' );

		\remove_filter( 'atmosphere_pre_upload_blob', $invalid, 10 );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_invalid_pre_upload_blob_return', $result->get_error_code() );
	}

	/**
	 * A malformed `atmosphere_pre_get_record` return (scalar / object) is
	 * coerced into a WP_Error rather than fataling against the
	 * `array|WP_Error` return type. Mirrors `atmosphere_pre_apply_writes`.
	 */
	public function test_get_record_pre_filter_rejects_invalid_return() {
		$invalid = static function () {
			return false;
		};
		\add_filter( 'atmosphere_pre_get_record', $invalid, 10, 0 );

		$result = API::get_record( 'app.bsky.feed.threadgate', 'some-rkey' );

		\remove_filter( 'atmosphere_pre_get_record', $invalid, 10 );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_invalid_pre_get_record_return', $result->get_error_code() );
	}

	/**
	 * A well-formed array return from `atmosphere_pre_get_record`
	 * short-circuits the read and is returned verbatim.
	 */
	public function test_get_record_pre_filter_short_circuits_with_array() {
		$record  = array( 'value' => array( '$type' => 'app.bsky.feed.threadgate' ) );
		$shorter = static function () use ( $record ) {
			return $record;
		};
		\add_filter( 'atmosphere_pre_get_record', $shorter, 10, 0 );

		$result = API::get_record( 'app.bsky.feed.threadgate', 'some-rkey' );

		\remove_filter( 'atmosphere_pre_get_record', $shorter, 10 );

		$this->assertSame( $record, $result );
	}

	/**
	 * A well-formed array return from `atmosphere_pre_upload_blob`
	 * short-circuits the upload and is returned verbatim.
	 */
	public function test_upload_blob_pre_filter_short_circuits_with_array() {
		$blob    = array( 'blob' => array( 'cid' => 'bafyshort' ) );
		$shorter = static function () use ( $blob ) {
			return $blob;
		};
		\add_filter( 'atmosphere_pre_upload_blob', $shorter, 10, 0 );

		$result = API::upload_blob( \sys_get_temp_dir() . '/does-not-exist.jpg', 'image/jpeg' );

		\remove_filter( 'atmosphere_pre_upload_blob', $shorter, 10 );

		$this->assertSame( $blob, $result );
	}
}
