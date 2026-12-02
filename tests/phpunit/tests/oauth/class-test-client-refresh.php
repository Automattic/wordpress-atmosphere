<?php
/**
 * Tests for OAuth token refresh resilience.
 *
 * Verifies that the connection is only deleted for permanent OAuth
 * errors and preserved for transient failures.
 *
 * @package Atmosphere
 * @group atmosphere
 * @group oauth
 */

namespace Atmosphere\Tests\OAuth;

use WP_UnitTestCase;
use Atmosphere\Atmosphere;
use Atmosphere\OAuth\Client;
use Atmosphere\OAuth\Client_Authentication;
use Atmosphere\OAuth\DPoP;
use Atmosphere\OAuth\Encryption;
use Atmosphere\Tests\JWT_Claims;
use function Atmosphere\has_identity;
use function Atmosphere\is_connected;
use function Atmosphere\needs_reauth;

/**
 * Client refresh tests.
 */
class Test_Client_Refresh extends WP_UnitTestCase {

	use JWT_Claims;

	/**
	 * Token endpoint URL used in tests.
	 *
	 * @var string
	 */
	private const TOKEN_ENDPOINT = 'https://auth.example.com/oauth/token';

	/**
	 * Set up a valid encrypted connection before each test.
	 */
	public function set_up(): void {
		parent::set_up();

		$dpop_jwk = DPoP::generate_key();

		\update_option(
			'atmosphere_connection',
			array(
				'access_token'   => Encryption::encrypt( 'old-access-token' ),
				'refresh_token'  => Encryption::encrypt( 'test-refresh-token' ),
				'dpop_jwk'       => Encryption::encrypt( \wp_json_encode( $dpop_jwk ) ),
				'did'            => 'did:plc:test123',
				'handle'         => 'test.example.com',
				'pds_endpoint'   => 'https://pds.example.com',
				'token_endpoint' => self::TOKEN_ENDPOINT,
				'expires_at'     => \time() + 3600,
				'needs_reauth'   => false,
			),
			false // Not autoloaded, as the plugin stores it.
		);

		\update_option(
			'atmosphere_identity',
			array(
				'did'          => 'did:plc:test123',
				'handle'       => 'test.example.com',
				'pds_endpoint' => 'https://pds.example.com',
			)
		);
	}

	/**
	 * Tear down each test.
	 */
	public function tear_down(): void {
		// The time-limit tests change it; PHPUnit runs without one.
		\set_time_limit( 0 );

		\delete_option( 'atmosphere_connection' );
		\delete_option( 'atmosphere_identity' );
		\delete_option( Client::REFRESH_LOCK_OPTION );
		\delete_option( Client::DISCONNECTED_OPTION );
		\delete_option( Client::REFRESH_STATUS_OPTION );
		\delete_option( Client_Authentication::KEY_OPTION );
		\delete_transient( Client::REFRESH_HOLD_TRANSIENT );
		\remove_all_filters( 'pre_http_request' );
		\remove_all_actions( 'atmosphere_reauth_required' );

		parent::tear_down();
	}

	/**
	 * Mock the token endpoint response.
	 *
	 * @param int    $status HTTP status code.
	 * @param array  $body   Response body.
	 * @param string $nonce  Optional DPoP nonce header.
	 */
	private function mock_token_response( int $status, array $body, string $nonce = '' ): void {
		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( $status, $body, $nonce ) {
				if ( false !== \strpos( $url, 'oauth/token' ) ) {
					$headers = array();
					if ( $nonce ) {
						$headers['dpop-nonce'] = $nonce;
					}

					return array(
						'response' => array( 'code' => $status ),
						'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( $headers ),
						'body'     => \wp_json_encode( $body ),
					);
				}

				return $response;
			},
			1,
			3
		);
	}

	/**
	 * Test that a successful refresh updates the connection.
	 */
	public function test_successful_refresh_updates_connection() {
		$this->mock_token_response(
			200,
			array(
				'access_token'  => 'new-access-token',
				'sub'           => 'did:plc:test123',
				'refresh_token' => 'new-refresh-token',
				'expires_in'    => 3600,
			)
		);

		$result = Client::refresh();

		$this->assertTrue( $result );

		$conn = \get_option( 'atmosphere_connection' );
		$this->assertNotEmpty( $conn['access_token'] );
		$this->assertNotEmpty( $conn['refresh_token'] );

		// Verify the new token can be decrypted.
		$decrypted = Encryption::decrypt( $conn['access_token'] );
		$this->assertSame( 'new-access-token', $decrypted );
	}

	/**
	 * Refreshed tokens for another account are not stored, and the site
	 * needs a reconnect.
	 */
	public function test_refresh_rejects_tokens_for_another_account() {
		$conn                        = \get_option( 'atmosphere_connection' );
		$conn['revocation_endpoint'] = 'https://auth.example.com/oauth/revoke';
		$conn['auth_server']         = 'https://auth.example.com';
		\update_option( 'atmosphere_connection', $conn );

		$this->mock_token_response(
			200,
			array(
				'access_token'  => 'foreign-access-token',
				'sub'           => 'did:plc:someone-else',
				'refresh_token' => 'foreign-refresh-token',
				'expires_in'    => 3600,
			)
		);

		$result = Client::refresh();

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_needs_reauth', $result->get_error_code() );

		$conn = \get_option( 'atmosphere_connection' );
		$this->assertNotSame( 'foreign-access-token', Encryption::decrypt( (string) $conn['access_token'] ), 'The foreign access token must not be stored.' );
		$this->assertNotSame( 'foreign-refresh-token', Encryption::decrypt( (string) $conn['refresh_token'] ), 'The foreign refresh token must not be stored.' );
		$this->assertTrue( $conn['needs_reauth'] );
		$this->assertSame( Client::REAUTH_REASON_ACCOUNT_MISMATCH, \Atmosphere\get_reauth_reason() );

		$queued = null;
		foreach ( \_get_cron_array() as $events ) {
			foreach ( $events['atmosphere_revoke_refresh_token'] ?? array() as $event ) {
				$queued = $event['args'];
			}
		}

		$this->assertIsArray( $queued, 'The refresh token of the other account must be revoked.' );
		$this->assertSame( 'foreign-refresh-token', Encryption::decrypt( $queued[0] ) );
	}

	/**
	 * A refresh response without `sub` is stored and keeps the site connected.
	 */
	public function test_refresh_accepts_tokens_without_sub() {
		$this->mock_token_response(
			200,
			array(
				'access_token'  => 'new-access-token',
				'refresh_token' => 'new-refresh-token',
				'expires_in'    => 3600,
			)
		);

		$result = Client::refresh();

		$this->assertTrue( $result );

		$conn = \get_option( 'atmosphere_connection' );
		$this->assertSame( 'new-access-token', Encryption::decrypt( (string) $conn['access_token'] ) );
		$this->assertSame( 'new-refresh-token', Encryption::decrypt( (string) $conn['refresh_token'] ) );
		$this->assertEmpty( $conn['needs_reauth'] ?? false );
	}

	/**
	 * Refresh requests must not follow redirects.
	 */
	public function test_refresh_request_disables_redirection() {
		$captured_args = null;

		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$captured_args ) {
				if ( false !== \strpos( $url, 'oauth/token' ) ) {
					$captured_args = $args;
					return array(
						'response' => array( 'code' => 200 ),
						'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ),
						'body'     => (string) \wp_json_encode(
							array(
								'access_token'  => 'new-access-token',
								'sub'           => 'did:plc:test123',
								'refresh_token' => 'new-refresh-token',
								'expires_in'    => 3600,
							)
						),
					);
				}

				return $response;
			},
			10,
			3
		);

		$result = Client::refresh();

		$this->assertTrue( $result );
		$this->assertSame( 0, $captured_args['redirection'] ?? null );
	}

	/**
	 * A refresh request waits long enough for a slow auth server to answer.
	 *
	 * The auth server rotates the refresh token as soon as it handles the
	 * request. Giving up on a slow answer loses the new token, and sending
	 * the old one again makes the server end the whole session.
	 */
	public function test_refresh_request_waits_for_a_slow_auth_server() {
		$captured_args = null;

		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$captured_args ) {
				if ( false !== \strpos( $url, 'oauth/token' ) ) {
					$captured_args = $args;
					return array(
						'response' => array( 'code' => 200 ),
						'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ),
						'body'     => (string) \wp_json_encode(
							array(
								'access_token'  => 'new-access-token',
								'sub'           => 'did:plc:test123',
								'refresh_token' => 'new-refresh-token',
								'expires_in'    => 3600,
							)
						),
					);
				}

				return $response;
			},
			10,
			3
		);

		$this->assertTrue( Client::refresh() );
		$this->assertSame( 30, $captured_args['timeout'] ?? null );
	}

	/**
	 * A refresh must not lower an unlimited PHP execution time.
	 */
	public function test_refresh_keeps_an_unlimited_execution_time() {
		\set_time_limit( 0 );

		$this->mock_token_response(
			200,
			array(
				'access_token'  => 'new-access-token',
				'sub'           => 'did:plc:test123',
				'refresh_token' => 'new-refresh-token',
				'expires_in'    => 3600,
			)
		);

		$this->assertTrue( Client::refresh() );
		$this->assertSame( '0', \ini_get( 'max_execution_time' ) );
	}

	/**
	 * A refresh raises a short PHP time limit and keeps a longer one.
	 *
	 * @dataProvider time_limit_provider
	 *
	 * @param int $limit    Configured limit.
	 * @param int $expected Limit while the refresh runs.
	 */
	public function test_refresh_raises_a_short_execution_time( int $limit, int $expected ) {
		\set_time_limit( $limit );

		$this->mock_token_response(
			200,
			array(
				'access_token'  => 'new-access-token',
				'sub'           => 'did:plc:test123',
				'refresh_token' => 'new-refresh-token',
				'expires_in'    => 3600,
			)
		);

		$this->assertTrue( Client::refresh() );
		$this->assertSame( (string) $expected, \ini_get( 'max_execution_time' ) );
	}

	/**
	 * Configured limits and the limit a refresh leaves in place.
	 *
	 * @return array
	 */
	public function time_limit_provider(): array {
		return array(
			'short limit is raised' => array( 30, 90 ),
			'longer limit is kept'  => array( 300, 300 ),
		);
	}

	/**
	 * Refresh-token revocation requests must not follow redirects.
	 */
	public function test_revoke_refresh_token_request_disables_redirection() {
		$captured_args = null;
		$dpop_jwk      = DPoP::generate_key();

		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$captured_args ) {
				if ( false !== \strpos( $url, 'oauth/revoke' ) ) {
					$captured_args = $args;
					return array(
						'response' => array( 'code' => 200 ),
						'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ),
						'body'     => '{}',
					);
				}

				return $response;
			},
			10,
			3
		);

		Client::revoke_refresh_token(
			Encryption::encrypt( 'refresh-token' ),
			Encryption::encrypt( (string) \wp_json_encode( $dpop_jwk ) ),
			'https://auth.example.com/oauth/revoke',
			'https://auth.example.com'
		);

		$this->assertSame( 0, $captured_args['redirection'] ?? null );
	}

	/**
	 * A confidential session revokes as its own client, with an assertion
	 * addressed to the authorization server, on the first attempt and on
	 * the DPoP nonce retry alike.
	 */
	public function test_revoke_refresh_token_authenticates_a_confidential_session() {
		$bodies   = array();
		$dpop_jwk = DPoP::generate_key();

		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$bodies ) {
				if ( false !== \strpos( $url, 'oauth/revoke' ) ) {
					$bodies[] = (array) $args['body'];

					if ( 1 === \count( $bodies ) ) {
						return array(
							'response' => array( 'code' => 401 ),
							'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array( 'dpop-nonce' => 'server-nonce' ) ),
							'body'     => '{"error":"use_dpop_nonce"}',
						);
					}

					return array(
						'response' => array( 'code' => 200 ),
						'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ),
						'body'     => '{}',
					);
				}

				return $response;
			},
			10,
			3
		);

		Client::revoke_refresh_token(
			Encryption::encrypt( 'refresh-token' ),
			Encryption::encrypt( (string) \wp_json_encode( $dpop_jwk ) ),
			'https://auth.example.com/oauth/revoke',
			'https://auth.example.com',
			Client::client_id()
		);

		$this->assertCount( 2, $bodies, 'The nonce retry must be sent.' );

		$assertions = array();
		foreach ( $bodies as $body ) {
			$this->assertSame( Client::client_id(), $body['client_id'] );
			$this->assertSame( Client_Authentication::ASSERTION_TYPE, $body['client_assertion_type'] );

			$claims = $this->jwt_payload( $body['client_assertion'] );
			$this->assertSame( 'https://auth.example.com', $claims['aud'] );
			$this->assertSame( Client::client_id(), $claims['iss'] );
			$assertions[] = $body['client_assertion'];
		}

		$this->assertNotSame( $assertions[0], $assertions[1], 'The retry must carry a fresh assertion.' );
	}

	/**
	 * A legacy session, and any revocation queued before the client_id
	 * argument existed, revokes as the public client without an assertion.
	 */
	public function test_revoke_refresh_token_uses_the_legacy_client_by_default() {
		$captured_body = null;
		$dpop_jwk      = DPoP::generate_key();

		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$captured_body ) {
				if ( false !== \strpos( $url, 'oauth/revoke' ) ) {
					$captured_body = (array) $args['body'];
					return array(
						'response' => array( 'code' => 200 ),
						'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ),
						'body'     => '{}',
					);
				}

				return $response;
			},
			10,
			3
		);

		Client::revoke_refresh_token(
			Encryption::encrypt( 'refresh-token' ),
			Encryption::encrypt( (string) \wp_json_encode( $dpop_jwk ) ),
			'https://auth.example.com/oauth/revoke',
			'https://auth.example.com'
		);

		$this->assertSame( Client::legacy_client_id(), $captured_body['client_id'] );
		$this->assertArrayNotHasKey( 'client_assertion', $captured_body );
		$this->assertArrayNotHasKey( 'client_assertion_type', $captured_body );
	}

	/**
	 * Disconnect hands the session's client_id to the revocation worker.
	 *
	 * @dataProvider provide_session_client_ids
	 *
	 * @param string|null $stored   client_id stored on the connection, or null for a legacy row.
	 * @param string      $expected client_id the queued event must carry.
	 */
	public function test_disconnect_queues_revocation_with_the_session_client_id( ?string $stored, string $expected ) {
		$conn                        = \get_option( 'atmosphere_connection' );
		$conn['revocation_endpoint'] = 'https://auth.example.com/oauth/revoke';
		$conn['auth_server']         = 'https://auth.example.com';
		if ( null !== $stored ) {
			$conn['client_id'] = $stored;
		}
		\update_option( 'atmosphere_connection', $conn );

		Client::disconnect();

		$queued = null;
		foreach ( \_get_cron_array() as $events ) {
			foreach ( $events['atmosphere_revoke_refresh_token'] ?? array() as $event ) {
				$queued = $event['args'];
			}
		}

		$this->assertIsArray( $queued, 'A revocation must be queued.' );
		$this->assertSame( 'https://auth.example.com', $queued[3] );
		$this->assertSame( $expected, $queued[4] );
	}

	/**
	 * Stored client_id and the value the worker must receive.
	 *
	 * @return array<string, array{0: string|null, 1: string}>
	 */
	public function provide_session_client_ids(): array {
		return array(
			'confidential session' => array( 'https://example.com/wp-json/atmosphere/v2/client-metadata', 'https://example.com/wp-json/atmosphere/v2/client-metadata' ),
			'legacy session'       => array( null, '' ),
		);
	}

	/**
	 * Test that invalid_grant marks the connection for reauth without
	 * deleting it, and preserves the identity option for the public
	 * verification headers.
	 */
	public function test_invalid_grant_marks_needs_reauth() {
		$this->mock_token_response(
			400,
			array(
				'error'             => 'invalid_grant',
				'error_description' => 'Refresh token expired.',
			)
		);

		$result = Client::refresh();

		$this->assertWPError( $result );

		$conn = \get_option( 'atmosphere_connection' );
		$this->assertNotFalse( $conn );
		$this->assertTrue( ! empty( $conn['needs_reauth'] ) );
		$this->assertEmpty( $conn['access_token'] );

		$identity = \get_option( 'atmosphere_identity' );
		$this->assertNotFalse( $identity );
		$this->assertSame( 'did:plc:test123', $identity['did'] );
		$this->assertSame( 'test.example.com', $identity['handle'] );

		// A permanent refresh failure is NOT an operator-initiated
		// disconnect; the marker exists to distinguish those two states
		// for the admin notice. If a refactor ever stamped the marker
		// here, the notice would mislabel an expired session as a user
		// disconnect.
		$this->assertFalse(
			\get_option( Client::DISCONNECTED_OPTION ),
			'Refresh failures must not set the operator-initiated disconnect marker.'
		);
	}

	/**
	 * A permanent refresh failure fires `atmosphere_reauth_required` once, with
	 * the affected DID and the machine-readable reason, so a host plugin can
	 * surface its own reconnect prompt without polling.
	 */
	public function test_permanent_failure_fires_reauth_required_action() {
		$this->mock_token_response(
			400,
			array(
				'error'             => 'invalid_grant',
				'error_description' => 'Refresh token expired.',
			)
		);

		$fired = array();
		\add_action(
			'atmosphere_reauth_required',
			static function ( $did, $reason ) use ( &$fired ) {
				$fired[] = array( $did, $reason );
			},
			10,
			2
		);

		Client::refresh();

		$this->assertCount( 1, $fired, 'atmosphere_reauth_required should fire exactly once per transition.' );
		// The invalid_grant refresh path leaves the reason unspecified; the DID
		// identifies the affected account.
		$this->assertSame( array( 'did:plc:test123', '' ), $fired[0] );
	}

	/**
	 * A legacy (public-client) session reconnects on invalid_client:
	 * reconnecting moves it to the confidential client, which is the fix
	 * whatever the server objected to.
	 */
	public function test_invalid_client_marks_a_legacy_session_for_reauth() {
		$this->mock_token_response(
			401,
			array(
				'error'             => 'invalid_client',
				'error_description' => 'Client authentication failed.',
			)
		);

		$result = Client::refresh();

		$this->assertWPError( $result );

		$conn = \get_option( 'atmosphere_connection' );
		$this->assertNotFalse( $conn );
		$this->assertTrue( ! empty( $conn['needs_reauth'] ) );
		$this->assertSame( 'atmosphere_needs_reauth', $result->get_error_code() );
		$this->assertNotFalse( \get_option( 'atmosphere_identity' ) );
		$this->assertFalse(
			\get_option( Client::DISCONNECTED_OPTION ),
			'Refresh failures must not set the operator-initiated disconnect marker.'
		);
	}

	/**
	 * A confidential session whose stored client_id no longer matches the
	 * site's current one cannot be repaired by keeping it: the metadata
	 * document the server wants is gone, so a reconnect is required.
	 *
	 * @dataProvider provide_client_configuration_rejections
	 *
	 * @param int    $status HTTP status the auth server answers with.
	 * @param string $error  OAuth error code in the body.
	 */
	public function test_invalid_client_marks_reauth_when_the_client_id_moved( int $status, string $error ) {
		$conn                = \get_option( 'atmosphere_connection' );
		$conn['client_id']   = 'https://old.example/wp-json/atmosphere/v2/client-metadata';
		$conn['auth_server'] = 'https://auth.example.com';
		\update_option( 'atmosphere_connection', $conn );

		$this->mock_token_response( $status, array( 'error' => $error ) );

		$result = Client::refresh();

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_needs_reauth', $result->get_error_code() );
		$this->assertTrue( ! empty( \get_option( 'atmosphere_connection' )['needs_reauth'] ) );
		$this->assertSame( Client::REAUTH_REASON_CLIENT_ID_CHANGED, \Atmosphere\get_reauth_reason() );
	}

	/**
	 * The codes the reference server uses to reject the client itself: the
	 * assertion (invalid_client), the grant for this client
	 * (unauthorized_client), and the metadata document behind the client_id,
	 * which is what a moved site or a blocked endpoint produces.
	 *
	 * @return array<string, array{0: int, 1: string}>
	 */
	public function provide_client_configuration_rejections(): array {
		return array(
			'invalid_client'          => array( 401, 'invalid_client' ),
			'invalid_client_metadata' => array( 400, 'invalid_client_metadata' ),
			'unauthorized_client'     => array( 403, 'unauthorized_client' ),
		);
	}

	/**
	 * A confidential session under the current client_id keeps its tokens on
	 * invalid_client, like a legacy one: reconnecting the same client would
	 * not change what the server rejected.
	 */
	public function test_invalid_client_preserves_a_confidential_session_under_the_current_client_id() {
		$conn                = \get_option( 'atmosphere_connection' );
		$conn['client_id']   = Client::client_id();
		$conn['auth_server'] = 'https://auth.example.com';
		\update_option( 'atmosphere_connection', $conn );

		$this->mock_token_response( 401, array( 'error' => 'invalid_client' ) );

		$result = Client::refresh();

		$this->assertSame( 'atmosphere_client_configuration', $result->get_error_code() );
		$this->assertEmpty( \get_option( 'atmosphere_connection' )['needs_reauth'] );
	}

	/**
	 * A rejected client registration pauses further refresh attempts, so a
	 * publish burst does not turn into a token request per call.
	 */
	public function test_client_configuration_failure_holds_further_refreshes() {
		$conn                = \get_option( 'atmosphere_connection' );
		$conn['client_id']   = Client::client_id();
		$conn['auth_server'] = 'https://auth.example.com';
		\update_option( 'atmosphere_connection', $conn );

		$requests = 0;
		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$requests ) {
				if ( false !== \strpos( $url, 'oauth/token' ) ) {
					++$requests;
				}
				return $response;
			},
			0,
			3
		);
		$this->mock_token_response( 400, array( 'error' => 'invalid_client_metadata' ) );

		$first  = Client::refresh();
		$second = Client::refresh();

		$this->assertSame( 'atmosphere_client_configuration', $first->get_error_code() );
		$this->assertSame( 'atmosphere_refresh_on_hold', $second->get_error_code(), 'The hold has its own code so the publish ladder retries.' );
		$this->assertSame( 'atmosphere_client_configuration', $second->get_error_data()['cause'] );
		$this->assertSame( 1, $requests, 'The second attempt must not reach the token endpoint.' );

		Client::disconnect();
		$this->assertFalse( \get_transient( Client::REFRESH_HOLD_TRANSIENT ), 'Disconnect must lift the hold.' );
	}

	/**
	 * A hold belongs to the session whose refresh failed. A session that
	 * replaced it in the meantime is not held back.
	 */
	public function test_hold_is_ignored_by_a_replacement_session() {
		\set_transient(
			Client::REFRESH_HOLD_TRANSIENT,
			array(
				'code'    => 'atmosphere_client_configuration',
				'message' => 'stale',
				'session' => \hash( 'sha256', 'a-previous-refresh-token-ciphertext' ),
			),
			5 * MINUTE_IN_SECONDS
		);
		$this->mock_successful_refresh();

		$this->assertTrue( Client::refresh() );
		$this->assertFalse( \get_transient( Client::REFRESH_HOLD_TRANSIENT ) );
	}

	/**
	 * The revocation worker distrusts its client_id argument like the
	 * endpoint: a row restored with a non-HTTPS client_id sends nothing.
	 */
	public function test_revoke_refresh_token_refuses_an_unsafe_client_id() {
		$requests = 0;
		$dpop_jwk = DPoP::generate_key();

		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$requests ) {
				if ( false !== \strpos( $url, 'oauth/revoke' ) ) {
					++$requests;
				}
				return $response;
			},
			0,
			3
		);

		Client::revoke_refresh_token(
			Encryption::encrypt( 'refresh-token' ),
			Encryption::encrypt( (string) \wp_json_encode( $dpop_jwk ) ),
			'https://auth.example.com/oauth/revoke',
			'https://auth.example.com',
			'http://insecure.example/wp-json/atmosphere/v2/client-metadata'
		);

		$this->assertSame( 0, $requests );
	}

	/**
	 * A transport failure stays on the normal retry path; only failures that
	 * cannot clear on their own are held.
	 */
	public function test_server_errors_are_not_held() {
		$requests = 0;
		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$requests ) {
				if ( false !== \strpos( $url, 'oauth/token' ) ) {
					++$requests;
				}
				return $response;
			},
			0,
			3
		);
		$this->mock_token_response( 503, array( 'error' => 'temporarily_unavailable' ) );

		Client::refresh();
		Client::refresh();

		$this->assertSame( 2, $requests );
		$this->assertFalse( \get_transient( Client::REFRESH_HOLD_TRANSIENT ) );
	}

	/**
	 * Same for unauthorized_client on a legacy session.
	 */
	public function test_unauthorized_client_marks_a_legacy_session_for_reauth() {
		$this->mock_token_response(
			403,
			array(
				'error'             => 'unauthorized_client',
				'error_description' => 'Client not authorized.',
			)
		);

		$result = Client::refresh();

		$this->assertWPError( $result );

		$conn = \get_option( 'atmosphere_connection' );
		$this->assertNotFalse( $conn );
		$this->assertTrue( ! empty( $conn['needs_reauth'] ) );
		$this->assertSame( 'atmosphere_needs_reauth', $result->get_error_code() );
		$this->assertNotFalse( \get_option( 'atmosphere_identity' ) );
		$this->assertFalse(
			\get_option( Client::DISCONNECTED_OPTION ),
			'Refresh failures must not set the operator-initiated disconnect marker.'
		);
	}

	/**
	 * Test that a successful refresh clears any prior needs_reauth flag.
	 */
	public function test_successful_refresh_clears_needs_reauth_flag() {
		$conn                 = \get_option( 'atmosphere_connection' );
		$conn['needs_reauth'] = true;
		\update_option( 'atmosphere_connection', $conn );

		$this->mock_token_response(
			200,
			array(
				'access_token'  => 'fresh-token',
				'sub'           => 'did:plc:test123',
				'refresh_token' => 'fresh-refresh',
				'expires_in'    => 3600,
			)
		);

		$result = Client::refresh();

		$this->assertTrue( $result );

		$conn = \get_option( 'atmosphere_connection' );
		$this->assertEmpty( $conn['needs_reauth'] );
	}

	/**
	 * Invariant the whole PR rests on: after a permanent refresh
	 * failure, `is_connected()` flips to false (so publish/comment
	 * paths short-circuit) while `has_identity()` stays true (so
	 * verification headers keep serving) and `needs_reauth()` is true
	 * (so the admin notice and reconnect flow surface).
	 */
	public function test_needs_reauth_decouples_session_from_identity() {
		$this->mock_token_response(
			400,
			array( 'error' => 'invalid_grant' )
		);

		$result = Client::refresh();

		$this->assertWPError( $result );
		$this->assertFalse( is_connected(), 'Publish path should short-circuit while needs_reauth.' );
		$this->assertTrue( has_identity(), 'Verification headers should keep serving while needs_reauth.' );
		$this->assertTrue( needs_reauth(), 'Admin notice gate should fire while needs_reauth.' );
	}

	/**
	 * Simulate another caller holding the cross-process refresh lock.
	 *
	 * For the happy path ({@see $expires_in} > 0) this just calls the
	 * public {@see Client::lock()} API. The stale-lock variant
	 * ({@see $expires_in} <= 0) plants a row directly because the API
	 * intentionally only ever writes a future expiry.
	 *
	 * @param int $expires_in Seconds until the lock expires. Use a
	 *                        negative value to simulate a stuck lock
	 *                        from a crashed prior holder.
	 */
	private function hold_refresh_lock( int $expires_in = 30 ): void {
		if ( $expires_in > 0 ) {
			Client::lock();
			return;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)",
				Client::REFRESH_LOCK_OPTION,
				(string) ( \time() + $expires_in ),
				'no'
			)
		);
	}

	/**
	 * Test that the refresh lock blocks a concurrent caller and that the
	 * blocked caller returns success when the option already shows a
	 * freshly rotated token.
	 */
	public function test_refresh_lock_short_circuits_when_token_already_fresh() {
		$this->hold_refresh_lock();

		// Pretend that caller already wrote a fresh token.
		$conn                 = \get_option( 'atmosphere_connection' );
		$conn['access_token'] = Encryption::encrypt( 'someone-elses-fresh-token' );
		$conn['expires_at']   = \time() + 3600;
		$conn['needs_reauth'] = false;
		\update_option( 'atmosphere_connection', $conn );

		$result = Client::refresh();

		$this->assertTrue( $result );
		$this->assertFalse( \get_option( Client::DISCONNECTED_OPTION ) );
	}

	/**
	 * Test that the refresh lock returns a soft error if a concurrent
	 * caller is mid-refresh and the stored token is not yet fresh.
	 */
	public function test_refresh_lock_returns_soft_error_when_token_still_stale() {
		$this->hold_refresh_lock();

		// Force the stored token to look stale.
		$conn               = \get_option( 'atmosphere_connection' );
		$conn['expires_at'] = \time() - 60;
		\update_option( 'atmosphere_connection', $conn );

		$result = Client::refresh();

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_refresh_locked', $result->get_error_code() );
		$this->assertFalse( \get_option( Client::DISCONNECTED_OPTION ) );

		$this->assertTrue(
			Client::locked(),
			'Lock should still be held by the simulated other caller.'
		);
	}

	/**
	 * Stale lock rows must be stealable so a crashed holder cannot block
	 * subsequent refreshes indefinitely.
	 */
	public function test_refresh_lock_steals_stale_lock() {
		$this->hold_refresh_lock( -60 );

		$this->mock_token_response(
			200,
			array(
				'access_token'  => 'after-steal',
				'sub'           => 'did:plc:test123',
				'refresh_token' => 'after-steal-refresh',
				'expires_in'    => 3600,
			)
		);

		$result = Client::refresh();

		$this->assertTrue( $result );
	}

	/**
	 * A lock taken a minute ago still belongs to a running refresh.
	 *
	 * Taking it over would send the same refresh token twice, and the
	 * auth server ends the session on a replayed refresh token.
	 */
	public function test_refresh_lock_is_not_stolen_from_a_slow_refresh() {
		$before = \time();
		$this->assertTrue( Client::lock() );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$expires_at = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
				Client::REFRESH_LOCK_OPTION
			)
		);

		// Two 30-second requests fit inside the lock with room to spare.
		$this->assertGreaterThanOrEqual( $before + 90, $expires_at );
		$this->assertFalse( Client::lock() );

		Client::unlock();
	}

	/**
	 * `access_token()` must wait for a concurrent refresh to land instead
	 * of propagating `atmosphere_refresh_locked` — those errors get
	 * consumed by single-shot cron events and would silently drop the
	 * publish or comment that triggered them.
	 */
	public function test_access_token_waits_for_concurrent_refresh_to_land() {
		// Lock held by another caller; access token close to expiry to
		// force the refresh path.
		$this->hold_refresh_lock();

		$conn               = \get_option( 'atmosphere_connection' );
		$conn['expires_at'] = \time() + 60;
		\update_option( 'atmosphere_connection', $conn );

		/*
		 * Capture the stale shape once, then flip the option to a
		 * rotated shape on the second read via `pre_option`. The closure
		 * MUST NOT call `get_option('atmosphere_connection')` itself —
		 * that re-enters this filter and recurses without bound.
		 */
		$rotated                 = \get_option( 'atmosphere_connection' );
		$rotated['access_token'] = Encryption::encrypt( 'holder-rotated-token' );
		$rotated['expires_at']   = \time() + 3600;
		$rotated['needs_reauth'] = false;

		$polls = 0;
		\add_filter(
			'pre_option_atmosphere_connection',
			static function ( $value ) use ( &$polls, $rotated ) {
				++$polls;
				if ( $polls < 2 ) {
					return $value;
				}
				return $rotated;
			}
		);

		$token = Client::access_token();

		\remove_all_filters( 'pre_option_atmosphere_connection' );

		$this->assertIsString( $token );
		$this->assertSame( 'holder-rotated-token', $token );
	}

	/**
	 * Test that a 500 server error preserves the connection.
	 */
	public function test_server_error_preserves_connection() {
		$this->mock_token_response(
			500,
			array( 'error' => 'server_error' )
		);

		$result = Client::refresh();

		$this->assertWPError( $result );
		$this->assertNotFalse( \get_option( 'atmosphere_connection' ) );
		$this->assertFalse( \get_option( Client::DISCONNECTED_OPTION ) );
	}

	/**
	 * Test that a 429 rate-limit preserves the connection.
	 */
	public function test_rate_limit_preserves_connection() {
		$this->mock_token_response(
			429,
			array( 'error' => 'too_many_requests' )
		);

		$result = Client::refresh();

		$this->assertWPError( $result );
		$this->assertNotFalse( \get_option( 'atmosphere_connection' ) );
		$this->assertFalse( \get_option( Client::DISCONNECTED_OPTION ) );
	}

	/**
	 * Test that a 503 service unavailable preserves the connection.
	 */
	public function test_service_unavailable_preserves_connection() {
		$this->mock_token_response(
			503,
			array()
		);

		$result = Client::refresh();

		$this->assertWPError( $result );
		$this->assertNotFalse( \get_option( 'atmosphere_connection' ) );
		$this->assertFalse( \get_option( Client::DISCONNECTED_OPTION ) );
	}

	/**
	 * Test that a non-JSON response (e.g., HTML 502 from a load balancer)
	 * preserves the connection.
	 */
	public function test_non_json_response_preserves_connection() {
		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) {
				if ( false !== \strpos( $url, 'oauth/token' ) ) {
					return array(
						'response' => array( 'code' => 502 ),
						'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ),
						'body'     => '<html><body>Bad Gateway</body></html>',
					);
				}

				return $response;
			},
			1,
			3
		);

		$result = Client::refresh();

		$this->assertWPError( $result );
		$this->assertNotFalse( \get_option( 'atmosphere_connection' ) );
		$this->assertFalse( \get_option( Client::DISCONNECTED_OPTION ) );
	}

	/**
	 * Test that missing refresh token returns error without deleting connection.
	 */
	public function test_missing_refresh_token_returns_error() {
		$conn = \get_option( 'atmosphere_connection' );
		unset( $conn['refresh_token'] );
		\update_option( 'atmosphere_connection', $conn );

		$result = Client::refresh();

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_no_refresh', $result->get_error_code() );
		$this->assertNotFalse( \get_option( 'atmosphere_connection' ) );
		$this->assertFalse( \get_option( Client::DISCONNECTED_OPTION ) );
	}

	/**
	 * `wait_for_token_refresh()` with a ciphertext snapshot must not
	 * return success until the stored `access_token` actually differs
	 * from that snapshot — even when `expires_at` is already far in
	 * the future.
	 *
	 * This is the bug the `API::request` 401-recovery path hits when
	 * another worker holds the refresh lock: a 401 `InvalidToken`
	 * means the auth server invalidated our jti server-side, but the
	 * local `expires_at` is still future (we haven't expired
	 * locally). The default-arg branch of the wait would return true
	 * immediately because `expires_at > time() + 300` holds. With a
	 * ciphertext snapshot the wait correctly blocks until rotation.
	 *
	 * Verified against the existing `test_access_token_waits_for_
	 * concurrent_refresh_to_land` pattern: same `pre_option`-driven
	 * mid-call rotation, same lock-held precondition.
	 */
	public function test_wait_for_token_refresh_requires_ciphertext_change_when_snapshot_passed() {
		$this->hold_refresh_lock();

		$conn = \get_option( 'atmosphere_connection' );
		// `expires_at` deliberately far in the future. The default
		// `wait_for_token_refresh()` would return true immediately on
		// the first poll because the only signal it checks is
		// `expires_at > time + 300`. The ciphertext-snapshot variant
		// must NOT return on that signal alone.
		$conn['expires_at'] = \time() + 3600;
		\update_option( 'atmosphere_connection', $conn );

		$snapshot = (string) $conn['access_token'];

		$rotated                 = $conn;
		$rotated['access_token'] = Encryption::encrypt( 'holder-rotated-token' );

		$polls = 0;
		\add_filter(
			'pre_option_atmosphere_connection',
			static function ( $value ) use ( &$polls, $rotated ) {
				++$polls;
				if ( $polls < 2 ) {
					return $value;
				}
				return $rotated;
			}
		);

		$result = Client::wait_for_token_refresh( $snapshot );

		\remove_all_filters( 'pre_option_atmosphere_connection' );

		$this->assertTrue( $result, 'Wait must return true once the ciphertext rotates.' );
		$this->assertGreaterThanOrEqual(
			2,
			$polls,
			'Wait must poll at least twice: first sees the stale snapshot, second sees the rotation.'
		);
	}

	/**
	 * Write the connection row the way another process would: straight
	 * to the database, leaving this request's options cache stale.
	 *
	 * @param array $conn Connection row.
	 */
	private function write_connection_behind_cache( array $conn ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->options,
			array( 'option_value' => \maybe_serialize( $conn ) ),
			array( 'option_name' => 'atmosphere_connection' )
		);
	}

	/**
	 * The waiter must see the token another process saved, not the copy
	 * this request cached on its first read.
	 */
	public function test_wait_for_token_refresh_sees_another_process_write() {
		$this->hold_refresh_lock();

		// Primes the options cache.
		$conn     = \get_option( 'atmosphere_connection' );
		$snapshot = (string) $conn['access_token'];

		$rotated                 = $conn;
		$rotated['access_token'] = Encryption::encrypt( 'holder-rotated-token' );
		$this->write_connection_behind_cache( $rotated );

		$this->assertTrue( Client::wait_for_token_refresh( $snapshot ) );
	}

	/**
	 * The re-read after taking the lock must send the refresh token
	 * another process rotated, not the one this request cached earlier.
	 */
	public function test_refresh_sends_the_refresh_token_another_process_rotated() {
		// Primes the options cache.
		$conn                  = \get_option( 'atmosphere_connection' );
		$conn['refresh_token'] = Encryption::encrypt( 'rotated-refresh-token' );
		$this->write_connection_behind_cache( $conn );

		$sent = null;
		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$sent ) {
				if ( false !== \strpos( $url, 'oauth/token' ) ) {
					$sent = $args['body']['refresh_token'] ?? null;
				}
				return $response;
			},
			0,
			3
		);

		$this->mock_token_response(
			200,
			array(
				'access_token'  => 'new-access-token',
				'sub'           => 'did:plc:test123',
				'refresh_token' => 'new-refresh-token',
				'expires_in'    => 3600,
			)
		);

		$this->assertTrue( Client::refresh() );
		$this->assertSame( 'rotated-refresh-token', $sent );
	}

	/**
	 * The revocation arguments queued for the refresh token hook, if any.
	 *
	 * @return array|null
	 */
	private function queued_revocation(): ?array {
		$queued = null;
		foreach ( \_get_cron_array() as $events ) {
			foreach ( $events['atmosphere_revoke_refresh_token'] ?? array() as $event ) {
				$queued = $event['args'];
			}
		}

		return $queued;
	}

	/**
	 * Add the fields a revocation needs to the stored connection.
	 *
	 * @return array The stored connection.
	 */
	private function make_revocable(): array {
		$conn                        = \get_option( 'atmosphere_connection' );
		$conn['revocation_endpoint'] = 'https://auth.example.com/oauth/revoke';
		$conn['auth_server']         = 'https://auth.example.com';
		\update_option( 'atmosphere_connection', $conn );

		return $conn;
	}

	/**
	 * A reconnect landing while the token request is in flight wins: the
	 * new session stays, and the tokens minted for the old one are revoked
	 * instead of left valid at the auth server.
	 */
	public function test_refresh_revokes_its_tokens_when_a_reconnect_lands_mid_request() {
		$this->make_revocable();

		$reconnected                  = \get_option( 'atmosphere_connection' );
		$reconnected['refresh_token'] = Encryption::encrypt( 'new-session-refresh-token' );

		\add_filter(
			'pre_http_request',
			function ( $response, $args, $url ) use ( $reconnected ) {
				if ( false !== \strpos( $url, 'oauth/token' ) ) {
					$this->write_connection_behind_cache( $reconnected );
				}
				return $response;
			},
			0,
			3
		);

		$this->mock_token_response(
			200,
			array(
				'access_token'  => 'old-session-access-token',
				'sub'           => 'did:plc:test123',
				'refresh_token' => 'old-session-refresh-token',
				'expires_in'    => 3600,
			)
		);

		$result = Client::refresh();

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_disconnected_mid_refresh', $result->get_error_code() );
		$this->assertSame(
			'new-session-refresh-token',
			Encryption::decrypt( \get_option( 'atmosphere_connection' )['refresh_token'] )
		);

		$queued = $this->queued_revocation();
		$this->assertIsArray( $queued, 'The discarded refresh token must be revoked.' );
		$this->assertSame( 'old-session-refresh-token', Encryption::decrypt( $queued[0] ) );
	}

	/**
	 * A write landing between the read and the write of a connection
	 * change is kept, and the change is applied on top of it.
	 */
	public function test_update_connection_reapplies_a_change_on_top_of_a_concurrent_write() {
		$rotated                  = \get_option( 'atmosphere_connection' );
		$rotated['refresh_token'] = Encryption::encrypt( 'rotated-refresh-token' );

		$calls  = 0;
		$before = Client::update_connection(
			function ( array $conn ) use ( &$calls, $rotated ) {
				if ( 0 === $calls++ ) {
					$this->write_connection_behind_cache( $rotated );
				}

				$conn['handle'] = 'example.com';
				return $conn;
			}
		);

		$this->assertSame( 2, $calls );
		$this->assertSame( $rotated['refresh_token'], $before['refresh_token'] );

		$stored = \get_option( 'atmosphere_connection' );
		$this->assertSame( 'example.com', $stored['handle'] );
		$this->assertSame( 'rotated-refresh-token', Encryption::decrypt( $stored['refresh_token'] ) );
	}

	/**
	 * A connection row still autoloaded from before autoload was switched
	 * off is read fresh too, and the first write stops autoloading it.
	 */
	public function test_autoloaded_row_is_read_fresh_and_flipped_on_write() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( $wpdb->options, array( 'autoload' => 'yes' ), array( 'option_name' => 'atmosphere_connection' ) );
		\wp_cache_delete( 'alloptions', 'options' );
		\wp_cache_delete( 'atmosphere_connection', 'options' );
		$this->assertArrayHasKey( 'atmosphere_connection', \wp_load_alloptions() );

		$this->hold_refresh_lock();

		$conn                    = \get_option( 'atmosphere_connection' );
		$snapshot                = (string) $conn['access_token'];
		$rotated                 = $conn;
		$rotated['access_token'] = Encryption::encrypt( 'holder-rotated-token' );
		$this->write_connection_behind_cache( $rotated );

		$this->assertTrue( Client::wait_for_token_refresh( $snapshot ) );

		Client::update_connection(
			static function ( array $current ): array {
				$current['handle'] = 'example.com';
				return $current;
			}
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$autoload = $wpdb->get_var( "SELECT autoload FROM {$wpdb->options} WHERE option_name = 'atmosphere_connection'" );
		$this->assertSame( 'off', $autoload );
		$this->assertSame( 'example.com', \get_option( 'atmosphere_connection' )['handle'] );
	}

	/**
	 * Disconnect revokes the token stored when the row was deleted, not a
	 * copy this request cached before a concurrent rotation.
	 */
	public function test_disconnect_revokes_the_token_stored_at_deletion() {
		$conn                  = $this->make_revocable();
		$conn['refresh_token'] = Encryption::encrypt( 'rotated-refresh-token' );
		$this->write_connection_behind_cache( $conn );

		Client::disconnect();

		$this->assertFalse( \get_option( 'atmosphere_connection' ) );
		$this->assertSame( 'rotated-refresh-token', Encryption::decrypt( $this->queued_revocation()[0] ) );
	}

	/**
	 * A holder that overran its lock must not release the lock a
	 * successor took over from it.
	 */
	public function test_unlock_leaves_a_successor_lock_in_place() {
		global $wpdb;

		$this->assertTrue( Client::lock() );

		$successor = (string) ( \time() + 200 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( $wpdb->options, array( 'option_value' => $successor ), array( 'option_name' => Client::REFRESH_LOCK_OPTION ) );

		Client::unlock();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$stored = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Client::REFRESH_LOCK_OPTION ) );
		$this->assertSame( $successor, $stored );
	}

	/**
	 * The nonce retry is not sent when it could still be running after the
	 * lock expires, because a successor would then send the same token.
	 */
	public function test_refresh_does_not_send_a_request_that_could_outlive_the_lock() {
		$requests = 0;
		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$requests ) {
				if ( false === \strpos( $url, 'oauth/token' ) ) {
					return $response;
				}

				++$requests;

				// The first request ate most of the lock.
				global $wpdb;
				$expires_at = \time() + 10;
				$expires    = new \ReflectionProperty( Client::class, 'lock_expires_at' );
				$expires->setValue( null, $expires_at );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update( $wpdb->options, array( 'option_value' => (string) $expires_at ), array( 'option_name' => Client::REFRESH_LOCK_OPTION ) );

				return array(
					'response' => array( 'code' => 400 ),
					'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array( 'dpop-nonce' => 'nonce-1' ) ),
					'body'     => \wp_json_encode( array( 'error' => 'use_dpop_nonce' ) ),
				);
			},
			10,
			3
		);

		$result = Client::refresh();

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_refresh_lock_expiring', $result->get_error_code() );
		$this->assertSame( 1, $requests );
		$this->assertFalse( Client::locked(), 'The holder still releases its own lock.' );
	}

	/**
	 * A successful refresh stamps the renewal timestamp, so a support
	 * report can tell "renewing fine" apart from "worker never ran".
	 */
	public function test_successful_refresh_records_timestamp() {
		$this->mock_token_response(
			200,
			array(
				'access_token'  => 'new-access-token',
				'sub'           => 'did:plc:test123',
				'refresh_token' => 'new-refresh-token',
				'expires_in'    => 3600,
			)
		);

		$this->assertTrue( Client::refresh() );

		$status = \get_option( Client::REFRESH_STATUS_OPTION );

		$this->assertIsArray( $status );
		$this->assertArrayHasKey( 'last_success', $status );
		$this->assertEqualsWithDelta( \time(), $status['last_success'], 5 );
		$this->assertArrayNotHasKey( 'last_failure', $status );
	}

	/**
	 * A rejected refresh records the auth server's own error code, which is
	 * what distinguishes a consumed token from an unrecognised client.
	 */
	public function test_rejected_refresh_records_server_error() {
		$this->mock_token_response( 400, array( 'error' => 'invalid_grant' ) );

		$this->assertWPError( Client::refresh() );

		$status = \get_option( Client::REFRESH_STATUS_OPTION );

		$this->assertSame( 'invalid_grant', $status['last_error'] );
		$this->assertEqualsWithDelta( \time(), $status['last_failure'], 5 );
	}

	/**
	 * A failure without an `error` member still records something usable,
	 * rather than an empty string nobody can act on.
	 */
	public function test_rejected_refresh_without_error_member_records_status() {
		$this->mock_token_response( 503, array() );

		$this->assertWPError( Client::refresh() );

		$this->assertSame( 'http_503', \get_option( Client::REFRESH_STATUS_OPTION )['last_error'] );
	}

	/**
	 * An unreachable auth server is recorded too: a run of these is what a
	 * firewalled or offline site looks like, and it must not be mistaken
	 * for a worker that never ran.
	 */
	public function test_unreachable_auth_server_is_recorded() {
		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) {
				if ( false !== \strpos( $url, 'oauth/token' ) ) {
					return new \WP_Error( 'http_request_failed', 'Connection timed out.' );
				}

				return $response;
			},
			1,
			3
		);

		$this->assertWPError( Client::refresh() );

		$this->assertSame( 'http_request_failed: Connection timed out.', \get_option( Client::REFRESH_STATUS_OPTION )['last_error'] );
	}

	/**
	 * The transport message is bounded too, the code before it stays intact.
	 */
	public function test_unreachable_auth_server_message_is_bounded() {
		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) {
				if ( false !== \strpos( $url, 'oauth/token' ) ) {
					return new \WP_Error( 'http_request_failed', '<b>cURL error 28:</b> ' . \str_repeat( 'x', 300 ) );
				}

				return $response;
			},
			1,
			3
		);

		$this->assertWPError( Client::refresh() );

		$recorded = \get_option( Client::REFRESH_STATUS_OPTION )['last_error'];

		$this->assertStringStartsWith( 'http_request_failed: cURL error 28: x', $recorded );
		$this->assertSame( \strlen( 'http_request_failed: ' ) + 200, \strlen( $recorded ) );
	}

	/**
	 * The earlier success stays on record after a later failure: recovering
	 * from one rejection reads differently from never having worked.
	 */
	public function test_failure_keeps_the_previous_success_stamp() {
		$this->mock_token_response(
			200,
			array(
				'access_token'  => 'new-access-token',
				'sub'           => 'did:plc:test123',
				'refresh_token' => 'new-refresh-token',
				'expires_in'    => 3600,
			)
		);
		$this->assertTrue( Client::refresh() );
		$succeeded_at = \get_option( Client::REFRESH_STATUS_OPTION )['last_success'];

		\remove_all_filters( 'pre_http_request' );
		\delete_option( Client::REFRESH_LOCK_OPTION );
		$this->mock_token_response( 400, array( 'error' => 'invalid_grant' ) );
		$this->assertWPError( Client::refresh() );

		$status = \get_option( Client::REFRESH_STATUS_OPTION );

		$this->assertSame( $succeeded_at, $status['last_success'] );
		$this->assertSame( 'invalid_grant', $status['last_error'] );
	}

	/**
	 * Disconnecting drops the history, so a reconnected account is not
	 * date-stamped with the previous session's failure.
	 */
	public function test_disconnect_clears_the_refresh_history() {
		\update_option( Client::REFRESH_STATUS_OPTION, array( 'last_success' => \time() ) );

		Client::disconnect();

		$this->assertFalse( \get_option( Client::REFRESH_STATUS_OPTION ) );
	}

	/**
	 * A non-string `error` member from an untrusted auth server must not
	 * reach the string-typed recorder, where it would fatal the cron run
	 * instead of failing gracefully.
	 */
	public function test_non_string_error_member_does_not_fatal() {
		$this->mock_token_response( 400, array( 'error' => array( 'code' => 'invalid_grant' ) ) );

		$this->assertWPError( Client::refresh() );

		$this->assertSame( 'http_400', \get_option( Client::REFRESH_STATUS_OPTION )['last_error'] );
	}

	/**
	 * A key rotation fails every run before a request is built. Recording it
	 * keeps the panel from reading as "the renewal never ran", which would
	 * send the operator after WP-Cron instead of their keys.
	 */
	public function test_undecryptable_credentials_are_recorded() {
		$conn                  = \get_option( 'atmosphere_connection' );
		$conn['refresh_token'] = 'not-decryptable';
		\update_option( 'atmosphere_connection', $conn );

		$this->assertWPError( Client::refresh() );

		$status = \get_option( Client::REFRESH_STATUS_OPTION );

		$this->assertNotEmpty( $status['last_error'] );
	}

	/**
	 * A connection row without a refresh token is fixed by reconnecting, not
	 * by looking at cron, so it must not report as a renewal that never ran.
	 */
	public function test_missing_refresh_token_is_recorded() {
		$conn                  = \get_option( 'atmosphere_connection' );
		$conn['refresh_token'] = '';
		\update_option( 'atmosphere_connection', $conn );

		$this->assertWPError( Client::refresh() );

		$this->assertSame( 'atmosphere_no_refresh', \get_option( Client::REFRESH_STATUS_OPTION )['last_error'] );
	}

	/**
	 * A failure belonging to a session that ended mid-flight is dropped, so a
	 * freshly reconnected account is not stamped with the old one's error.
	 */
	public function test_failure_from_a_replaced_session_is_dropped() {
		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) {
				if ( false !== \strpos( $url, 'oauth/token' ) ) {
					/*
					 * Stand in for the operator reconnecting while this
					 * request was in flight: the row now holds another
					 * account's credentials.
					 */
					$conn                  = \get_option( 'atmosphere_connection' );
					$conn['refresh_token'] = Encryption::encrypt( 'a-different-accounts-token' );
					\update_option( 'atmosphere_connection', $conn );

					return array(
						'response' => array( 'code' => 400 ),
						'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ),
						'body'     => \wp_json_encode( array( 'error' => 'invalid_grant' ) ),
					);
				}

				return $response;
			},
			1,
			3
		);

		$this->assertWPError( Client::refresh() );

		$this->assertFalse( \get_option( Client::REFRESH_STATUS_OPTION ) );
	}

	/**
	 * The stored code is bounded and stripped: it comes from a remote server
	 * and ends up in a panel people paste into public threads.
	 */
	public function test_recorded_error_is_sanitized_and_bounded() {
		$this->mock_token_response( 400, array( 'error' => '<b>bad</b>' . \str_repeat( 'x', 200 ) ) );

		$this->assertWPError( Client::refresh() );

		$recorded = \get_option( Client::REFRESH_STATUS_OPTION )['last_error'];

		$this->assertLessThanOrEqual( 64, \strlen( $recorded ) );
		$this->assertStringNotContainsString( '<b>', $recorded );
	}

	/**
	 * A corrupted row must degrade member by member: non-numeric or
	 * non-positive timestamps and a non-string error are dropped so no
	 * reader can fatal or render a 1970 delta, while intact members
	 * survive.
	 */
	public function test_refresh_status_drops_corrupted_members() {
		\update_option(
			Client::REFRESH_STATUS_OPTION,
			array(
				'last_success' => '-1',
				'last_failure' => \time(),
				'last_error'   => array( 'nested' ),
			)
		);

		$status = Client::refresh_status();

		$this->assertArrayNotHasKey( 'last_success', $status );
		$this->assertArrayNotHasKey( 'last_error', $status );
		$this->assertArrayHasKey( 'last_failure', $status );
	}

	/**
	 * A permanent refresh failure must surface a reconnect-class error code.
	 *
	 * `mark_needs_reauth()` runs on this branch, so the connection is already
	 * flagged; the returned code has to agree. Everything downstream keys off
	 * {@see Client::is_reconnect_error()} — the retry ladder to skip a failure
	 * no retry can fix, and the editor and posts-list surfaces to offer the
	 * reconnect prompt instead of an opaque auth-server string.
	 */
	public function test_permanent_failure_returns_reconnect_class_error() {
		$this->mock_token_response(
			400,
			array(
				'error'             => 'invalid_grant',
				'error_description' => 'Refresh token expired.',
			)
		);

		$result = Client::refresh();

		$this->assertWPError( $result );
		$this->assertTrue(
			Client::is_reconnect_error( $result->get_error_code() ),
			'A refresh failure that flags needs_reauth must return a reconnect-class code.'
		);
	}

	/**
	 * A transient refresh failure must NOT be reconnect-class.
	 *
	 * The auth server can fail for reasons that leave the refresh token
	 * intact (5xx, rate limiting), and `mark_needs_reauth()` deliberately
	 * does not run on that branch. Classifying it as reconnect-class would
	 * take it out of the retry ladder and silently drop the post, so the two
	 * branches must keep distinct codes.
	 */
	public function test_transient_failure_is_not_reconnect_class() {
		$this->mock_token_response( 503, array( 'error' => 'server_error' ) );

		$result = Client::refresh();

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_refresh', $result->get_error_code() );
		$this->assertFalse(
			Client::is_reconnect_error( $result->get_error_code() ),
			'A transient refresh failure must stay retryable.'
		);

		$conn = \get_option( 'atmosphere_connection' );
		$this->assertEmpty( $conn['needs_reauth'], 'A transient failure must not flag the connection.' );
	}

	/**
	 * End-to-end: a revoked refresh token must leave the post carrying a
	 * reconnect prompt, not an auth-server string.
	 *
	 * The two tests above pin `refresh()`'s returned code, which is the
	 * source of truth, but the behaviour authors actually see depends on a
	 * chain: `access_token()` sees a stale `expires_at` and refreshes, the
	 * auth server rejects the token, the publish worker records the failure,
	 * and `get_publish_error()` classifies it for the editor panel and the
	 * posts-list column. Nothing else pins that chain, so a refactor that
	 * dropped any link in it would leave the unit tests green and the bug
	 * back in place.
	 */
	public function test_permanent_refresh_failure_surfaces_reconnect_on_the_post() {
		// Send the next publish through `refresh()` rather than straight to the PDS.
		$conn               = \get_option( 'atmosphere_connection' );
		$conn['expires_at'] = \time() - 1;
		\update_option( 'atmosphere_connection', $conn );

		$this->mock_token_response(
			400,
			array(
				'error'             => 'invalid_grant',
				'error_description' => 'Refresh token expired.',
			)
		);

		$post = self::factory()->post->create_and_get( array( 'post_status' => 'publish' ) );

		/*
		 * WP-Cron unschedules an event before running its callback; mirror
		 * that so the creation-time event doesn't mask this run.
		 */
		\wp_clear_scheduled_hook( 'atmosphere_publish_post', array( $post->ID ) );

		\do_action( 'atmosphere_publish_post', $post->ID );

		$error = Atmosphere::get_publish_error( $post->ID );

		$this->assertIsArray( $error, 'The failed share must be recorded on the post.' );
		$this->assertTrue(
			$error['needs_reconnect'],
			'A revoked refresh token must raise needs_reconnect so the surfaces offer a reconnect link.'
		);
		$this->assertStringNotContainsString(
			'invalid_grant',
			$error['message'],
			'The auth server\'s raw error must not reach the author.'
		);
	}

	/**
	 * A connection made with the confidential client authenticates its
	 * refresh with an assertion addressed to the authorization server.
	 */
	public function test_confidential_refresh_sends_assertion_for_issuer() {
		$conn                = \get_option( 'atmosphere_connection' );
		$conn['client_id']   = Client::client_id();
		$conn['auth_server'] = 'https://auth.example.com';
		\update_option( 'atmosphere_connection', $conn );

		$body = array();
		$this->capture_token_request_body( $body );
		$this->mock_successful_refresh();

		$this->assertTrue( Client::refresh() );

		$this->assertSame( Client::client_id(), $body['client_id'] ?? null );
		$this->assertSame( 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer', $body['client_assertion_type'] ?? null );

		$claims = $this->jwt_payload( (string) ( $body['client_assertion'] ?? '' ) );
		$this->assertSame( 'https://auth.example.com', $claims['aud'], 'Refresh assertion audience must be the issuer, not the token endpoint.' );
		$this->assertSame( Client::client_id(), $claims['iss'] );
	}

	/**
	 * A connection from before confidential authentication keeps refreshing
	 * as the public client, with no assertion.
	 */
	public function test_legacy_refresh_sends_no_assertion() {
		$body = array();
		$this->capture_token_request_body( $body );
		$this->mock_successful_refresh();

		$this->assertTrue( Client::refresh() );

		$this->assertSame( Client::legacy_client_id(), $body['client_id'] ?? null );
		$this->assertArrayNotHasKey( 'client_assertion_type', $body );
		$this->assertArrayNotHasKey( 'client_assertion', $body );
	}

	/**
	 * Mock a token endpoint that issues a fresh token pair.
	 */
	private function mock_successful_refresh(): void {
		$this->mock_token_response(
			200,
			array(
				'access_token'  => 'new-access-token',
				'sub'           => 'did:plc:test123',
				'refresh_token' => 'new-refresh-token',
				'expires_in'    => 3600,
			)
		);
	}

	/**
	 * Record the body of the next token-endpoint request without answering it.
	 *
	 * @param array $captured Filled with the request body when the request fires.
	 */
	private function capture_token_request_body( array &$captured ): void {
		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$captured ) {
				if ( false !== \strpos( $url, 'oauth/token' ) ) {
					$captured = (array) ( $args['body'] ?? array() );
				}

				return $response;
			},
			0,
			3
		);
	}
}
