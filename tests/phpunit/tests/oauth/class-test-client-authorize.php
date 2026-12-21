<?php
/**
 * Tests for OAuth `authorize()` session-storage hygiene.
 *
 * Specifically: the ES256 private DPoP key must never sit in a
 * plaintext transient where any reader of `wp_options` (or the
 * object cache) can lift it.
 *
 * @package Atmosphere
 * @group atmosphere
 * @group oauth
 */

namespace Atmosphere\Tests\OAuth;

use WP_UnitTestCase;
use Atmosphere\OAuth\Client;
use Atmosphere\OAuth\Client_Authentication;
use Atmosphere\OAuth\DPoP;
use Atmosphere\OAuth\Encryption;
use Atmosphere\Tests\JWT_Claims;

/**
 * Authorize-flow transient encryption tests.
 */
class Test_Client_Authorize extends WP_UnitTestCase {

	use JWT_Claims;

	/**
	 * Tear down transients between tests.
	 */
	public function tear_down(): void {
		\delete_transient( 'atmosphere_oauth_dpop_jwk' );
		\delete_transient( 'atmosphere_oauth_state' );
		\delete_transient( 'atmosphere_oauth_verifier' );
		\delete_transient( 'atmosphere_oauth_resolved' );
		\delete_option( 'atmosphere_connection' );
		\delete_option( 'atmosphere_identity' );
		\delete_option( Client_Authentication::KEY_OPTION );
		\remove_all_filters( 'pre_http_request' );
		\remove_all_filters( 'atmosphere_oauth_scopes' );
		\remove_all_actions( 'atmosphere_connected' );
		\remove_all_actions( 'atmosphere_disconnected' );

		parent::tear_down();
	}

	/**
	 * Stub the next HTTP response with a fixed body for a URL substring.
	 *
	 * @param string $url_match Substring to match against the request URL.
	 * @param int    $status    HTTP status code.
	 * @param mixed  $body      Response body (array → JSON encoded).
	 */
	private function stub_response( string $url_match, int $status, $body ): void {
		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( $url_match, $status, $body ) {
				if ( false !== \strpos( $url, $url_match ) ) {
					return array(
						'response' => array( 'code' => $status ),
						'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ),
						'body'     => \is_array( $body ) ? (string) \wp_json_encode( $body ) : (string) $body,
					);
				}

				return $response;
			},
			10,
			3
		);
	}

	/**
	 * The DPoP JWK transient set during `authorize()` is encrypted
	 * with `Encryption::encrypt()`. Decrypts back to a JWK array
	 * with a private `d` parameter (ES256 key material).
	 *
	 * We don't exercise the full `authorize()` path here — it would
	 * require mocking PAR + the full resolution chain. Instead this
	 * test pins the storage contract: any plaintext JWK in the
	 * transient is a regression of ATM-002.
	 */
	public function test_dpop_jwk_transient_encrypted_round_trips() {
		$jwk = array(
			'kty' => 'EC',
			'crv' => 'P-256',
			'x'   => 'public-x',
			'y'   => 'public-y',
			'd'   => 'private-d',
		);

		$ciphertext = Encryption::encrypt( (string) \wp_json_encode( $jwk ) );

		\set_transient( 'atmosphere_oauth_dpop_jwk', $ciphertext, HOUR_IN_SECONDS );

		$stored = \get_transient( 'atmosphere_oauth_dpop_jwk' );

		$this->assertIsString( $stored, 'Transient should be a string blob, not the raw array.' );
		$this->assertStringNotContainsString(
			'private-d',
			$stored,
			'Private DPoP key material must not appear in the transient ciphertext.'
		);
		$this->assertStringNotContainsString(
			'"d":',
			$stored,
			'JWK JSON markers must not appear unencrypted in the transient.'
		);

		$decrypted = Encryption::decrypt( $stored );
		$this->assertIsString( $decrypted );

		$round_tripped = \json_decode( $decrypted, true );
		$this->assertIsArray( $round_tripped );
		$this->assertSame( $jwk, $round_tripped );
	}

	/**
	 * A user who started the OAuth flow on the pre-encryption version
	 * of the plugin sees a non-string (plain PHP array) in the
	 * `atmosphere_oauth_dpop_jwk` transient when they return after
	 * upgrading. `handle_callback()` MUST treat the session as expired
	 * and surface a clear, recoverable error — never attempt to use
	 * the orphaned key material, never fall through to decryption.
	 */
	public function test_handle_callback_rejects_plaintext_dpop_jwk_from_pre_upgrade_session() {
		\set_transient( 'atmosphere_oauth_state', 'state-abc', HOUR_IN_SECONDS );
		\set_transient( 'atmosphere_oauth_verifier', 'verifier-xyz', HOUR_IN_SECONDS );
		// Plaintext array — what the pre-encryption code wrote.
		\set_transient(
			'atmosphere_oauth_dpop_jwk',
			array(
				'kty' => 'EC',
				'd'   => 'leaked',
			),
			HOUR_IN_SECONDS
		);
		\set_transient(
			'atmosphere_oauth_resolved',
			array(
				'did'          => 'did:plc:test',
				'pds_endpoint' => 'https://pds.example.com',
				'auth_server'  => array(
					'token_endpoint' => 'https://auth.example.com/oauth/token',
					'issuer_url'     => 'https://auth.example.com',
				),
				'handle'       => 'alice.example.com',
			),
			HOUR_IN_SECONDS
		);

		$result = Client::handle_callback( 'code-123', 'state-abc', 'https://auth.example.com' );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_legacy_session', $result->get_error_code() );
	}

	/**
	 * If the DPoP JWK transient holds a string that won't decrypt —
	 * the real-world trigger is AUTH_KEY / AUTH_SALT rotating between
	 * the `authorize()` call and the callback — `handle_callback()`
	 * surfaces `atmosphere_decrypt` rather than fatalling or
	 * masking the failure as expiry.
	 */
	public function test_handle_callback_returns_decrypt_error_on_corrupted_jwk() {
		\set_transient( 'atmosphere_oauth_state', 'state-abc', HOUR_IN_SECONDS );
		\set_transient( 'atmosphere_oauth_verifier', 'verifier-xyz', HOUR_IN_SECONDS );
		// String, passes `is_string`, but isn't a real ciphertext we can decrypt.
		\set_transient( 'atmosphere_oauth_dpop_jwk', 'not-real-ciphertext', HOUR_IN_SECONDS );
		\set_transient(
			'atmosphere_oauth_resolved',
			array(
				'did'          => 'did:plc:test',
				'pds_endpoint' => 'https://pds.example.com',
				'auth_server'  => array(
					'token_endpoint' => 'https://auth.example.com/oauth/token',
					'issuer_url'     => 'https://auth.example.com',
				),
				'handle'       => 'alice.example.com',
			),
			HOUR_IN_SECONDS
		);

		$result = Client::handle_callback( 'code-123', 'state-abc', 'https://auth.example.com' );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_decrypt', $result->get_error_code() );
	}

	/**
	 * `Client::authorize()` writes the DPoP JWK transient encrypted.
	 *
	 * The unit-level round-trip test above doesn't exercise
	 * `authorize()` itself — a refactor that dropped the
	 * `Encryption::encrypt()` wrapper in `authorize()` would leave
	 * that test passing while silently writing plaintext JWKs again.
	 * This end-to-end test stubs the resolution chain and inspects
	 * the actual transient `authorize()` wrote.
	 */
	public function test_authorize_persists_encrypted_jwk_transient() {
		$handle = 'alice.atmosphere-test.io';

		// Resolution chain: handle → DID → DID doc → PDS → auth server.
		$this->stub_response(
			'/.well-known/atproto-did',
			200,
			'did:plc:test'
		);
		$this->stub_response(
			'plc.directory/did:plc:test',
			200,
			array(
				'id'      => 'did:plc:test',
				'service' => array(
					array(
						'id'              => '#atproto_pds',
						'type'            => 'AtprotoPersonalDataServer',
						'serviceEndpoint' => 'https://pds.example.com',
					),
				),
			)
		);
		$this->stub_response(
			'oauth-protected-resource',
			200,
			array( 'authorization_servers' => array( 'https://auth.example.com' ) )
		);
		$this->stub_response(
			'oauth-authorization-server',
			200,
			array(
				// No PAR endpoint — fall through to the plain-auth-URL branch
				// so we don't have to stub PAR's request/response too.
				'issuer'                 => 'https://auth.example.com',
				'token_endpoint'         => 'https://auth.example.com/oauth/token',
				'authorization_endpoint' => 'https://auth.example.com/oauth/authorize',
			)
		);

		$result = Client::authorize( $handle );

		// Hard assertion, not markTestSkipped(): the encrypted-transient storage
		// this test pins (ATM-002) is security-relevant, so a stubbed-chain
		// regression should turn the build red rather than silently skip. The
		// resolver's DNS `_atproto` TXT lookup returns nothing for this fake
		// domain, so resolution falls through to the stubbed well-known.
		$this->assertNotWPError(
			$result,
			'authorize() must return the auth URL for the fully stubbed resolver chain.'
		);

		$query = array();
		\parse_str( (string) \wp_parse_url( $result, \PHP_URL_QUERY ), $query );
		$this->assertSame( Client::scopes(), $query['scope'] );
		$this->assertStringNotContainsString( 'transition:generic', $query['scope'] );
		$this->assertStringContainsString( 'repo:app.bsky.feed.post', $query['scope'] );
		$this->assertStringContainsString(
			'repo:app.bsky.feed.threadgate',
			$query['scope'],
			'Threadgates are their own record, so writing them needs its own scope.'
		);
		$this->assertStringContainsString( 'repo:site.standard.document', $query['scope'] );
		$this->assertStringContainsString( 'repo:site.standard.publication', $query['scope'] );
		$this->assertStringContainsString( 'blob:image/*', $query['scope'] );
		$this->assertStringContainsString(
			'rpc:app.bsky.actor.getProfile?aud=did:web:api.bsky.app%23bsky_appview',
			$query['scope']
		);
		$this->assertStringContainsString(
			'rpc:app.bsky.notification.listNotifications?aud=did:web:api.bsky.app%23bsky_appview',
			$query['scope']
		);
		$this->assertStringContainsString( 'identity:handle', $query['scope'] );
		$this->assertStringContainsString( 'include:site.standard.authFull', $query['scope'] );

		$stored = \get_transient( 'atmosphere_oauth_dpop_jwk' );

		$this->assertIsString( $stored, 'authorize() must write the transient as an encrypted string blob.' );
		$this->assertStringNotContainsString(
			'"d":',
			$stored,
			'Private DPoP `d` parameter must not appear unencrypted in the transient.'
		);
		$this->assertStringNotContainsString(
			'"kty":',
			$stored,
			'JWK markers must not appear unencrypted in the transient.'
		);

		$plaintext = Encryption::decrypt( $stored );
		$this->assertIsString( $plaintext );

		$jwk = \json_decode( $plaintext, true );
		$this->assertIsArray( $jwk );
		$this->assertArrayHasKey( 'd', $jwk );
		$this->assertArrayHasKey( 'kty', $jwk );
	}

	/**
	 * PAR requests must not follow redirects.
	 */
	public function test_authorize_par_request_disables_redirection() {
		$captured_args = null;

		$this->mock_resolution_and_par( $captured_args );

		$result = Client::authorize( 'alice.atmosphere-test.io' );

		$this->assertIsString( $result );
		$this->assertStringStartsWith( 'https://auth.example.com/oauth/authorize?', $result );
		$this->assertSame( 0, $captured_args['redirection'] ?? null );

		$claims = $this->jwt_payload( (string) ( $captured_args['body']['client_assertion'] ?? '' ) );
		$this->assertSame( 'https://auth.example.com', $claims['aud'], 'PAR assertion audience must be the issuer, not the PAR endpoint.' );
		$this->assertSame( Client::client_id(), $claims['iss'] );
		$this->assertSame( Client::client_id(), $claims['sub'] );
	}

	/**
	 * The PAR request asks for the scopes a plugin added.
	 */
	public function test_authorize_par_request_carries_the_extra_scopes() {
		\add_filter( 'atmosphere_oauth_scopes', static fn() => array( 'repo:com.example.record' ) );

		$captured_args = null;

		$this->mock_resolution_and_par( $captured_args );

		$this->assertIsString( Client::authorize( 'alice.atmosphere-test.io' ) );

		$scope = (string) ( $captured_args['body']['scope'] ?? '' );

		$this->assertSame( Client::scopes(), $scope );
		$this->assertContains( 'repo:com.example.record', \explode( ' ', $scope ) );
	}

	/**
	 * Without a PAR endpoint, the authorization URL asks for the scopes a
	 * plugin added.
	 */
	public function test_authorize_url_carries_the_extra_scopes() {
		\add_filter( 'atmosphere_oauth_scopes', static fn() => array( 'repo:com.example.record' ) );

		$this->stub_response( '/.well-known/atproto-did', 200, 'did:plc:test' );
		$this->stub_response(
			'plc.directory/did:plc:test',
			200,
			array(
				'id'      => 'did:plc:test',
				'service' => array(
					array(
						'id'              => '#atproto_pds',
						'type'            => 'AtprotoPersonalDataServer',
						'serviceEndpoint' => 'https://pds.example.com',
					),
				),
			)
		);
		$this->stub_response(
			'oauth-protected-resource',
			200,
			array( 'authorization_servers' => array( 'https://auth.example.com' ) )
		);
		$this->stub_response(
			'oauth-authorization-server',
			200,
			array(
				'issuer'                 => 'https://auth.example.com',
				'token_endpoint'         => 'https://auth.example.com/oauth/token',
				'authorization_endpoint' => 'https://auth.example.com/oauth/authorize',
			)
		);

		$result = Client::authorize( 'alice.atmosphere-test.io' );

		$this->assertNotWPError( $result );

		$query = array();
		\parse_str( (string) \wp_parse_url( $result, \PHP_URL_QUERY ), $query );

		$this->assertSame( Client::scopes(), $query['scope'] );
		$this->assertContains( 'repo:com.example.record', \explode( ' ', $query['scope'] ) );
	}

	/**
	 * A PAR error with a non-string `error_description` falls back to the
	 * plugin's own message, so a hostile server cannot hand a list or an
	 * object to code that prints the message.
	 */
	public function test_authorize_par_error_non_string_description_falls_back() {
		$captured_args = null;
		$this->mock_resolution_and_par( $captured_args );

		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) {
				if ( false !== \strpos( $url, 'oauth/par' ) ) {
					return array(
						'response' => array( 'code' => 400 ),
						'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ),
						'body'     => (string) \wp_json_encode( array( 'error_description' => array( 'nested' => 'value' ) ) ),
					);
				}

				return $response;
			},
			20,
			3
		);

		$result = Client::authorize( 'alice.atmosphere-test.io' );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_par', $result->get_error_code() );
		$this->assertSame( 'PAR request failed.', $result->get_error_message() );
	}

	/**
	 * A token-exchange error with a non-string `error_description` falls
	 * back to the plugin's own message instead of reaching the
	 * string-typed OAuth notice.
	 */
	public function test_handle_callback_token_error_non_string_description_falls_back() {
		$jwk = DPoP::generate_key();

		\set_transient( 'atmosphere_oauth_state', 'state-abc', HOUR_IN_SECONDS );
		\set_transient( 'atmosphere_oauth_verifier', 'verifier-xyz', HOUR_IN_SECONDS );
		\set_transient( 'atmosphere_oauth_dpop_jwk', Encryption::encrypt( (string) \wp_json_encode( $jwk ) ), HOUR_IN_SECONDS );
		\set_transient(
			'atmosphere_oauth_resolved',
			array(
				'did'          => 'did:plc:test',
				'pds_endpoint' => 'https://pds.example.com',
				'auth_server'  => array(
					'token_endpoint' => 'https://auth.example.com/oauth/token',
					'issuer_url'     => 'https://auth.example.com',
				),
				'handle'       => 'alice.example.com',
				'client_id'    => Client::client_id(),
			),
			HOUR_IN_SECONDS
		);

		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) {
				if ( false !== \strpos( $url, 'oauth/token' ) ) {
					return array(
						'response' => array( 'code' => 400 ),
						'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ),
						'body'     => (string) \wp_json_encode( array( 'error_description' => array( 'nested' => 'value' ) ) ),
					);
				}

				return $response;
			},
			10,
			3
		);

		$result = Client::handle_callback( 'code-123', 'state-abc', 'https://auth.example.com' );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_token', $result->get_error_code() );
		$this->assertSame( 'Token exchange failed.', $result->get_error_message() );
	}

	/**
	 * A connect attempt is not a flow that pins the signing key. With an
	 * unreadable key and no live session, connecting replaces the key and
	 * goes through; before, "Disconnect and connect again" looped.
	 */
	public function test_authorize_replaces_an_unreadable_signing_key() {
		\update_option( Client_Authentication::KEY_OPTION, 'not-a-ciphertext', false );
		$captured_args = null;
		$this->mock_resolution_and_par( $captured_args );

		$result = Client::authorize( 'alice.atmosphere-test.io' );

		$this->assertIsString( $result, 'Connecting must succeed with a fresh key.' );
		$this->assertNotSame( 'not-a-ciphertext', \get_option( Client_Authentication::KEY_OPTION ) );

		$claims = $this->jwt_payload( (string) ( $captured_args['body']['client_assertion'] ?? '' ) );
		$this->assertSame( Client::client_id(), $claims['iss'] );
	}

	/**
	 * Authorization-code token exchange requests must not follow redirects.
	 */
	public function test_handle_callback_token_request_disables_redirection() {
		$jwk = DPoP::generate_key();

		\set_transient( 'atmosphere_oauth_state', 'state-abc', HOUR_IN_SECONDS );
		\set_transient( 'atmosphere_oauth_verifier', 'verifier-xyz', HOUR_IN_SECONDS );
		\set_transient( 'atmosphere_oauth_dpop_jwk', Encryption::encrypt( (string) \wp_json_encode( $jwk ) ), HOUR_IN_SECONDS );
		\set_transient(
			'atmosphere_oauth_resolved',
			array(
				'did'          => 'did:plc:test',
				'pds_endpoint' => 'https://pds.example.com',
				'auth_server'  => array(
					'token_endpoint' => 'https://auth.example.com/oauth/token',
					'issuer_url'     => 'https://auth.example.com',
				),
				'handle'       => 'alice.example.com',
				'client_id'    => Client::client_id(),
			),
			HOUR_IN_SECONDS
		);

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
								'access_token'  => 'access-token',
								'sub'           => 'did:plc:test',
								'refresh_token' => 'refresh-token',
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

		$result = Client::handle_callback( 'code-123', 'state-abc', 'https://auth.example.com' );

		$this->assertTrue( $result );
		$this->assertSame( 0, $captured_args['redirection'] ?? null );
		$this->assertSame( Client::client_id(), $captured_args['body']['client_id'] ?? null );
		$this->assertSame(
			'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
			$captured_args['body']['client_assertion_type'] ?? null
		);
		$this->assertNotEmpty( $captured_args['body']['client_assertion'] ?? '' );
		$this->assertSame( Client::client_id(), \get_option( 'atmosphere_connection' )['client_id'] ?? null );

		$claims = $this->jwt_payload( $captured_args['body']['client_assertion'] );
		$this->assertSame( 'https://auth.example.com', $claims['aud'], 'Token assertion audience must be the issuer, not the token endpoint.' );
		$this->assertSame( Client::client_id(), $claims['iss'] );
	}

	/**
	 * A successful callback fires `atmosphere_connected` with the account's
	 * DID and handle, so a host plugin can react without polling.
	 *
	 * @covers \Atmosphere\OAuth\Client::handle_callback
	 */
	public function test_handle_callback_fires_connected_action() {
		$jwk = DPoP::generate_key();

		\set_transient( 'atmosphere_oauth_state', 'state-abc', HOUR_IN_SECONDS );
		\set_transient( 'atmosphere_oauth_verifier', 'verifier-xyz', HOUR_IN_SECONDS );
		\set_transient( 'atmosphere_oauth_dpop_jwk', Encryption::encrypt( (string) \wp_json_encode( $jwk ) ), HOUR_IN_SECONDS );
		\set_transient(
			'atmosphere_oauth_resolved',
			array(
				'did'          => 'did:plc:test',
				'pds_endpoint' => 'https://pds.example.com',
				'auth_server'  => array(
					'token_endpoint' => 'https://auth.example.com/oauth/token',
					'issuer_url'     => 'https://auth.example.com',
				),
				'handle'       => 'alice.example.com',
			),
			HOUR_IN_SECONDS
		);

		$this->stub_response(
			'oauth/token',
			200,
			array(
				'access_token'  => 'access-token',
				'sub'           => 'did:plc:test',
				'refresh_token' => 'refresh-token',
				'expires_in'    => 3600,
			)
		);

		$fired = array();
		\add_action(
			'atmosphere_connected',
			static function ( $did, $handle ) use ( &$fired ) {
				$fired = array( $did, $handle );
			},
			10,
			2
		);

		$this->assertTrue( Client::handle_callback( 'code-123', 'state-abc', 'https://auth.example.com' ) );
		$this->assertSame( array( 'did:plc:test', 'alice.example.com' ), $fired );
	}

	/**
	 * Set up the transients of a pending connect for did:plc:test.
	 */
	private function start_pending_connect(): void {
		\set_transient( 'atmosphere_oauth_state', 'state-abc', HOUR_IN_SECONDS );
		\set_transient( 'atmosphere_oauth_verifier', 'verifier-xyz', HOUR_IN_SECONDS );
		\set_transient( 'atmosphere_oauth_dpop_jwk', Encryption::encrypt( (string) \wp_json_encode( DPoP::generate_key() ) ), HOUR_IN_SECONDS );
		\set_transient(
			'atmosphere_oauth_resolved',
			array(
				'did'          => 'did:plc:test',
				'pds_endpoint' => 'https://pds.example.com',
				'auth_server'  => array(
					'token_endpoint'      => 'https://auth.example.com/oauth/token',
					'issuer_url'          => 'https://auth.example.com',
					'revocation_endpoint' => 'https://auth.example.com/oauth/revoke',
				),
				'handle'       => 'alice.example.com',
			),
			HOUR_IN_SECONDS
		);
	}

	/**
	 * Arguments of the queued refresh token revocation, or null.
	 *
	 * @return array|null
	 */
	private function queued_revocation(): ?array {
		foreach ( \_get_cron_array() as $events ) {
			foreach ( $events['atmosphere_revoke_refresh_token'] ?? array() as $event ) {
				return $event['args'];
			}
		}

		return null;
	}

	/**
	 * Tokens for another account than the one the flow resolved are not
	 * stored, whether `sub` names another DID or is missing.
	 *
	 * @dataProvider provide_foreign_token_subjects
	 * @covers \Atmosphere\OAuth\Client::handle_callback
	 *
	 * @param array $sub Token response fields naming the subject.
	 */
	public function test_handle_callback_rejects_tokens_for_another_account( array $sub ) {
		$this->start_pending_connect();
		$this->stub_response(
			'oauth/token',
			200,
			array(
				'access_token'  => 'access-token',
				'refresh_token' => 'refresh-token',
				'expires_in'    => 3600,
			) + $sub
		);

		$result = Client::handle_callback( 'code-123', 'state-abc', 'https://auth.example.com' );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_account_mismatch', $result->get_error_code() );
		$this->assertFalse( \get_option( 'atmosphere_connection' ) );
		$this->assertFalse( \get_option( 'atmosphere_identity' ) );

		$queued = $this->queued_revocation();
		$this->assertIsArray( $queued, 'The refresh token of the other account must be revoked.' );
		$this->assertSame( 'refresh-token', Encryption::decrypt( $queued[0] ) );
		$this->assertSame( 'https://auth.example.com/oauth/revoke', $queued[2] );
		$this->assertSame( 'https://auth.example.com', $queued[3] );
	}

	/**
	 * Token subjects that are not the resolved DID.
	 *
	 * @return array<string, array{0: array}>
	 */
	public static function provide_foreign_token_subjects(): array {
		return array(
			'another did' => array( array( 'sub' => 'did:plc:someone-else' ) ),
			'missing sub' => array( array() ),
			'non-string'  => array( array( 'sub' => array( 'did:plc:test' ) ) ),
		);
	}

	/**
	 * A callback without the resolved authorization server as `iss` stops
	 * before the code is exchanged.
	 *
	 * @dataProvider provide_wrong_issuers
	 * @covers \Atmosphere\OAuth\Client::handle_callback
	 *
	 * @param string $iss Issuer in the callback.
	 */
	public function test_handle_callback_rejects_a_wrong_issuer( string $iss ) {
		$this->start_pending_connect();

		$token_called = false;
		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$token_called ) {
				if ( false !== \strpos( $url, 'oauth/token' ) ) {
					$token_called = true;
				}

				return $response;
			},
			10,
			3
		);

		$result = Client::handle_callback( 'code-123', 'state-abc', $iss );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_issuer_mismatch', $result->get_error_code() );
		$this->assertFalse( $token_called, 'The code must not be exchanged.' );
		$this->assertFalse( \get_option( 'atmosphere_connection' ) );
	}

	/**
	 * Issuers that are not the resolved authorization server.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function provide_wrong_issuers(): array {
		return array(
			'missing'      => array( '' ),
			'other server' => array( 'https://evil.example.com' ),
		);
	}

	/**
	 * `disconnect()` fires `atmosphere_disconnected` with the DID of the
	 * account that was torn down.
	 *
	 * @covers \Atmosphere\OAuth\Client::disconnect
	 */
	public function test_disconnect_fires_disconnected_action() {
		\update_option(
			'atmosphere_connection',
			array(
				'did'          => 'did:plc:gone',
				'handle'       => 'alice.example.com',
				'access_token' => 'live-token',
			)
		);

		$fired = array();
		\add_action(
			'atmosphere_disconnected',
			static function ( $did ) use ( &$fired ) {
				$fired[] = $did;
			}
		);

		Client::disconnect();

		$this->assertSame( array( 'did:plc:gone' ), $fired );
	}

	/**
	 * If decryption succeeds but the plaintext doesn't JSON-decode to
	 * an array (storage corruption, key/value swap, etc.),
	 * `handle_callback()` surfaces `atmosphere_session_malformed`
	 * rather than falling through to DPoP proof generation with
	 * garbage key material.
	 */
	public function test_handle_callback_returns_malformed_error_on_non_json_plaintext() {
		\set_transient( 'atmosphere_oauth_state', 'state-abc', HOUR_IN_SECONDS );
		\set_transient( 'atmosphere_oauth_verifier', 'verifier-xyz', HOUR_IN_SECONDS );
		// Encrypts cleanly, but the decrypted plaintext isn't valid JSON.
		\set_transient(
			'atmosphere_oauth_dpop_jwk',
			Encryption::encrypt( 'not-json' ),
			HOUR_IN_SECONDS
		);
		\set_transient(
			'atmosphere_oauth_resolved',
			array(
				'did'          => 'did:plc:test',
				'pds_endpoint' => 'https://pds.example.com',
				'auth_server'  => array(
					'token_endpoint' => 'https://auth.example.com/oauth/token',
					'issuer_url'     => 'https://auth.example.com',
				),
				'handle'       => 'alice.example.com',
			),
			HOUR_IN_SECONDS
		);

		$result = Client::handle_callback( 'code-123', 'state-abc', 'https://auth.example.com' );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_session_malformed', $result->get_error_code() );
	}

	/**
	 * A flow started before this version has no client_id in its transient.
	 * Its code was issued to the public client, so the exchange must stay a
	 * public-client request and the session must be stored as legacy.
	 */
	public function test_handle_callback_finishes_a_pre_update_flow_as_the_public_client() {
		$jwk = DPoP::generate_key();

		\set_transient( 'atmosphere_oauth_state', 'state-abc', HOUR_IN_SECONDS );
		\set_transient( 'atmosphere_oauth_verifier', 'verifier-xyz', HOUR_IN_SECONDS );
		\set_transient( 'atmosphere_oauth_dpop_jwk', Encryption::encrypt( (string) \wp_json_encode( $jwk ) ), HOUR_IN_SECONDS );
		\set_transient(
			'atmosphere_oauth_resolved',
			array(
				'did'          => 'did:plc:test',
				'pds_endpoint' => 'https://pds.example.com',
				'auth_server'  => array(
					'token_endpoint' => 'https://auth.example.com/oauth/token',
					'issuer_url'     => 'https://auth.example.com',
				),
				'handle'       => 'alice.example.com',
			),
			HOUR_IN_SECONDS
		);

		$captured_body = null;

		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$captured_body ) {
				if ( false !== \strpos( $url, 'oauth/token' ) ) {
					$captured_body = (array) $args['body'];
					return array(
						'response' => array( 'code' => 200 ),
						'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ),
						'body'     => (string) \wp_json_encode(
							array(
								'access_token'  => 'access-token',
								'sub'           => 'did:plc:test',
								'refresh_token' => 'refresh-token',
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

		$this->assertTrue( Client::handle_callback( 'code-123', 'state-abc', 'https://auth.example.com' ) );
		$this->assertSame( Client::legacy_client_id(), $captured_body['client_id'] );
		$this->assertArrayNotHasKey( 'client_assertion', $captured_body );
		$this->assertArrayNotHasKey( 'client_assertion_type', $captured_body );
		$this->assertArrayNotHasKey( 'client_id', \get_option( 'atmosphere_connection' ) );
	}

	/**
	 * Mock the resolution chain and the PAR endpoint for a connect attempt.
	 *
	 * @param array|null $captured_args Filled with the PAR request arguments.
	 */
	private function mock_resolution_and_par( ?array &$captured_args ): void {
		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$captured_args ) {
				if ( false !== \strpos( $url, '/.well-known/atproto-did' ) ) {
					return array(
						'response' => array( 'code' => 200 ),
						'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ),
						'body'     => 'did:plc:test',
					);
				}

				if ( false !== \strpos( $url, 'plc.directory/did:plc:test' ) ) {
					return array(
						'response' => array( 'code' => 200 ),
						'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ),
						'body'     => (string) \wp_json_encode(
							array(
								'id'      => 'did:plc:test',
								'service' => array(
									array(
										'id'              => '#atproto_pds',
										'type'            => 'AtprotoPersonalDataServer',
										'serviceEndpoint' => 'https://pds.example.com',
									),
								),
							)
						),
					);
				}

				if ( false !== \strpos( $url, 'oauth-protected-resource' ) ) {
					return array(
						'response' => array( 'code' => 200 ),
						'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ),
						'body'     => (string) \wp_json_encode(
							array( 'authorization_servers' => array( 'https://auth.example.com' ) )
						),
					);
				}

				if ( false !== \strpos( $url, 'oauth-authorization-server' ) ) {
					return array(
						'response' => array( 'code' => 200 ),
						'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ),
						'body'     => (string) \wp_json_encode(
							array(
								'issuer'                 => 'https://auth.example.com',
								'token_endpoint'         => 'https://auth.example.com/oauth/token',
								'authorization_endpoint' => 'https://auth.example.com/oauth/authorize',
								'pushed_authorization_request_endpoint' => 'https://auth.example.com/oauth/par',
							)
						),
					);
				}

				if ( false !== \strpos( $url, 'oauth/par' ) ) {
					$captured_args = $args;
					return array(
						'response' => array( 'code' => 200 ),
						'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ),
						'body'     => (string) \wp_json_encode( array( 'request_uri' => 'urn:ietf:params:oauth:request_uri:test' ) ),
					);
				}

				return $response;
			},
			10,
			3
		);
	}

	/**
	 * A handle that is not a handle gets plain advice, with the resolver's
	 * own message kept behind "Details:".
	 */
	public function test_authorize_explains_an_invalid_handle() {
		$result = Client::authorize( 'not a handle' );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_invalid_handle', $result->get_error_code() );
		$this->assertStringStartsWith( 'Enter your full Bluesky or ATmosphere handle, like name.bsky.social.', $result->get_error_message() );
		$this->assertStringContainsString( 'Details: Handle is not a valid DNS-style identifier.', $result->get_error_message() );
	}

	/**
	 * A handle that resolves to no account names the handle and says what
	 * to check.
	 */
	public function test_authorize_explains_a_handle_that_was_not_found() {
		$this->stub_response( '/.well-known/atproto-did', 404, 'Not Found' );

		$result = Client::authorize( 'alice.atmosphere-test.io' );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_resolve_handle', $result->get_error_code() );
		$this->assertStringContainsString( 'No account was found for @alice.atmosphere-test.io.', $result->get_error_message() );
		$this->assertStringContainsString( 'Details:', $result->get_error_message() );
	}

	/**
	 * A DID document without a PDS is the account's server answering
	 * wrongly, not something the person connecting can fix.
	 */
	public function test_authorize_explains_a_server_that_answers_wrongly() {
		$this->stub_response( '/.well-known/atproto-did', 200, 'did:plc:test' );
		$this->stub_response(
			'plc.directory/did:plc:test',
			200,
			array(
				'id'      => 'did:plc:test',
				'service' => array(),
			)
		);

		$result = Client::authorize( 'alice.atmosphere-test.io' );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_no_pds', $result->get_error_code() );
		$this->assertStringStartsWith( 'Your account’s server sent an answer ATmosphere cannot use.', $result->get_error_message() );
	}

	/**
	 * A failed status on a later hop can be a short outage, so it says to
	 * try again before it mentions the server's setup.
	 */
	public function test_authorize_says_to_wait_when_the_account_server_fails() {
		$this->stub_response( '/.well-known/atproto-did', 200, 'did:plc:test' );
		$this->stub_response( 'plc.directory/did:plc:test', 503, 'Service Unavailable' );

		$result = Client::authorize( 'alice.atmosphere-test.io' );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_upstream_error', $result->get_error_code() );
		$this->assertStringStartsWith( 'Your account’s server did not answer as expected. Please try again in a few minutes.', $result->get_error_message() );
	}

	/**
	 * A callback without its flow (expired, or started in another tab)
	 * asks to connect again instead of naming the OAuth state.
	 */
	public function test_handle_callback_explains_a_lost_connect_attempt() {
		$result = Client::handle_callback( 'code-123', 'state-abc' );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_state', $result->get_error_code() );
		$this->assertStringStartsWith( 'The connection attempt expired or was started in another tab. Please connect again.', $result->get_error_message() );
	}

	/**
	 * Every error the connect flow can return is decided: explained, or
	 * kept on purpose. A new code fails here until it is one or the other.
	 */
	public function test_every_connect_error_code_is_decided() {
		$root = \dirname( __DIR__, 4 ) . '/includes/oauth/';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local plugin source, not a remote URL.
		$source = (string) \file_get_contents( $root . 'class-resolver.php' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local plugin source, not a remote URL.
		$client = (string) \file_get_contents( $root . 'class-client.php' );

		// The flow methods of the client and the helpers they call, up to the next docblock.
		foreach ( array( 'start_authorization', 'authorize_via_par', 'finish_authorization', 'rate_limit_check' ) as $method ) {
			$this->assertSame( 1, \preg_match( '/function ' . $method . '\(.*?(?=\n\t\/\*\*)/s', $client, $body ), $method );
			$source .= $body[0];
		}

		// Helpers the flow calls: the client assertion and the DPoP key.
		foreach ( array( 'class-client-authentication.php', 'class-dpop.php' ) as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local plugin source, not a remote URL.
			$source .= (string) \file_get_contents( $root . $file );
		}

		\preg_match_all( "/new \\\\WP_Error\\(\\s*'(atmosphere_[a-z_]+)'/", $source, $matches );
		$codes = \array_unique( \array_merge( $matches[1], array( 'http_request_failed' ) ) );
		$this->assertContains( 'atmosphere_state', $codes, 'The client methods were read.' );
		$this->assertContains( 'atmosphere_no_pds', $codes, 'The resolver was read.' );
		$this->assertContains( 'atmosphere_rate_limited', $codes, 'The rate limit was read.' );
		$this->assertContains( 'atmosphere_client_authentication', $codes, 'Client authentication was read.' );
		$this->assertContains( 'atmosphere_dpop_keygen_failed', $codes, 'The DPoP key was read.' );

		/*
		 * Kept on purpose: the PAR and token errors carry the server's own
		 * text, the DPoP proof is internal, and the plugin's rate limit, the
		 * missing EC support, the unconfirmed sign-in and the sign-in with a
		 * different account are already plain words.
		 */
		$kept = array( 'atmosphere_dpop', 'atmosphere_par', 'atmosphere_token', 'atmosphere_rate_limited', 'atmosphere_dpop_keygen_failed', 'atmosphere_issuer_mismatch', 'atmosphere_account_mismatch' );

		$explain = new \ReflectionMethod( Client::class, 'explain_connect_error' );

		foreach ( $codes as $code ) {
			$result = $explain->invoke( null, new \WP_Error( $code, 'technical' ), 'alice.example.com' );

			$this->assertSame( $code, $result->get_error_code() );

			if ( \in_array( $code, $kept, true ) ) {
				$this->assertSame( 'technical', $result->get_error_message(), $code . ' should keep its message.' );
			} else {
				$this->assertStringEndsWith( 'Details: technical', $result->get_error_message(), $code . ' is not explained.' );
			}
		}
	}

	/**
	 * A rate limit on the handle's own domain says to wait, and names the domain.
	 */
	public function test_authorize_explains_a_busy_handle_domain() {
		$this->stub_response( '/.well-known/atproto-did', 429, 'Too Many Requests' );

		$result = Client::authorize( 'alice.atmosphere-test.io' );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_upstream_rate_limited', $result->get_error_code() );
		$this->assertStringStartsWith( 'The domain of @alice.atmosphere-test.io is busy.', $result->get_error_message() );
	}

	/**
	 * The handle's verification file sits on the handle's own domain, so its
	 * failures point there, not at the account's server.
	 */
	public function test_authorize_points_a_failing_handle_domain_at_the_domain() {
		$this->stub_response( '/.well-known/atproto-did', 503, 'Service Unavailable' );

		$result = Client::authorize( 'alice.atmosphere-test.io' );

		$this->assertWPError( $result );
		$this->assertSame( 'atmosphere_upstream_error', $result->get_error_code() );
		$this->assertSame( 503, $result->get_error_data()['upstream_status'] );
		$this->assertStringStartsWith( 'The domain of @alice.atmosphere-test.io did not answer as expected.', $result->get_error_message() );
	}

	/**
	 * A handle domain that can't be reached at all gets the same advice
	 * instead of the transport error.
	 */
	public function test_authorize_points_an_unreachable_handle_domain_at_the_domain() {
		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) {
				return \str_contains( $url, '/.well-known/atproto-did' )
					? new \WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host' )
					: $response;
			},
			10,
			3
		);

		$result = Client::authorize( 'alice.atmosphere-test.io' );

		$this->assertWPError( $result );
		$this->assertStringStartsWith( 'The domain of @alice.atmosphere-test.io did not answer as expected. Check the spelling.', $result->get_error_message() );
		$this->assertStringNotContainsString( 'your site', $result->get_error_message() );
	}

	/**
	 * A transport error on a later hop names the account's server, with
	 * the cURL text only behind "Details:".
	 */
	public function test_authorize_explains_an_unreachable_account_server() {
		$this->stub_response( '/.well-known/atproto-did', 200, 'did:plc:test' );
		\add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) {
				return \str_contains( $url, 'plc.directory' )
					? new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' )
					: $response;
			},
			10,
			3
		);

		$result = Client::authorize( 'alice.atmosphere-test.io' );

		$this->assertWPError( $result );
		$this->assertStringStartsWith( 'Could not reach your account’s server.', $result->get_error_message() );
		$this->assertStringEndsWith( 'Details: cURL error 28: Operation timed out', $result->get_error_message() );
	}
}
