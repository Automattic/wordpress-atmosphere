<?php
/**
 * Native AT Protocol OAuth client.
 *
 * Implements the full PKCE + DPoP + PAR flow without an external proxy.
 * The plugin's REST endpoint (client-metadata) serves as the client_id.
 *
 * @package Atmosphere
 */

namespace Atmosphere\OAuth;

\defined( 'ABSPATH' ) || exit;

use Atmosphere\Atmosphere;
use function Atmosphere\clear_scheduled_hooks;
use function Atmosphere\debug_log;
use function Atmosphere\truncate_graphemes;
use function Atmosphere\get_connection;
use function Atmosphere\set_identity;
use function Atmosphere\is_success_status;

/**
 * OAuth client that manages the authorization lifecycle.
 */
class Client {

	/**
	 * Scopes requested from the auth server.
	 *
	 * MUST stay in lockstep with the `scope` value advertised in the
	 * client-metadata REST endpoint
	 * ({@see \Atmosphere\Rest\Client_Metadata_Controller::get_metadata()}). The auth
	 * server validates the requested scope against the metadata; a drift
	 * silently downgrades every connection to whichever value is smaller.
	 *
	 * @var string[]
	 */
	/**
	 * Scope that lets the plugin write reply restrictions.
	 *
	 * Named so the surfaces that check for it and the list that requests
	 * it cannot drift apart.
	 *
	 * @since 2.2.0
	 *
	 * @var string
	 */
	public const THREADGATE_SCOPE = 'repo:app.bsky.feed.threadgate';

	private const SCOPES = array(

		/*
		 * Baseline AT Protocol OAuth session.
		 * Defined in the OAuth spec:
		 * https://atproto.com/specs/oauth#authorization-scopes.
		 */
		'atproto',

		/*
		 * Write the Bluesky records ATmosphere publishes: posts, threads,
		 * and comment replies.
		 *
		 * `repo` permissions: https://atproto.com/specs/permission#repo.
		 */
		'repo:app.bsky.feed.post',

		/*
		 * Write the reply restrictions a post can carry. The threadgate is
		 * a separate record from the post it gates, so writing the post
		 * does not imply permission to write this one.
		 *
		 * `repo` permissions: https://atproto.com/specs/permission#repo.
		 */
		self::THREADGATE_SCOPE,

		/*
		 * Write one Standard.site document record per synced WordPress post.
		 *
		 * `repo` permissions: https://atproto.com/specs/permission#repo.
		 */
		'repo:site.standard.document',

		/*
		 * Write the root Standard.site publication record for the WordPress
		 * site.
		 *
		 * `repo` permissions: https://atproto.com/specs/permission#repo.
		 */
		'repo:site.standard.publication',

		/*
		 * Upload image blobs referenced by posts, document covers, and site
		 * icons.
		 *
		 * `blob` permissions: https://atproto.com/specs/permission#blob.
		 */
		'blob:image/*',

		/*
		 * Resolve actor profile metadata while syncing and rendering inbound
		 * reactions.
		 *
		 * `rpc` permissions: https://atproto.com/specs/permission#rpc.
		 * Bluesky AppView DID:
		 * https://docs.bsky.app/docs/advanced-guides/api-directory.
		 */
		'rpc:app.bsky.actor.getProfile?aud=did:web:api.bsky.app%23bsky_appview',

		/*
		 * Read Bluesky notification pages for inbound reply/like/repost sync.
		 *
		 * `rpc` permissions: https://atproto.com/specs/permission#rpc.
		 * Bluesky AppView DID:
		 * https://docs.bsky.app/docs/advanced-guides/api-directory.
		 */
		'rpc:app.bsky.notification.listNotifications?aud=did:web:api.bsky.app%23bsky_appview',

		/*
		 * Update the PDS-managed handle when a user opts into a domain handle.
		 *
		 * `identity` permissions:
		 * https://atproto.com/specs/permission#identity.
		 */
		'identity:handle',

		/*
		 * Standard.site's published full permission set. It also grants
		 * social collections, but ATmosphere keeps the documented set for
		 * Standard.site compatibility while leaving social record writes
		 * out of its publishing flow.
		 *
		 * Permission set: https://standard.site/docs/permissions.
		 */
		'include:site.standard.authFull',
	);

	/**
	 * `wp_options` row name used as the cross-process refresh lock.
	 *
	 * Public so `uninstall.php` and the test suite can refer to the same
	 * key without drifting from the canonical value used here.
	 *
	 * @var string
	 */
	public const REFRESH_LOCK_OPTION = '_atmosphere_refresh_lock';

	/**
	 * `wp_options` row name flagging an explicit operator-initiated disconnect.
	 *
	 * Set on {@see self::disconnect()} so the admin reauth notice can tell
	 * "user clicked Disconnect" apart from "refresh token failed". Cleared
	 * on the next successful authorization. Public so `uninstall.php` and
	 * the test suite can refer to the same key without drifting from the
	 * canonical value used here.
	 *
	 * @var string
	 */
	public const DISCONNECTED_OPTION = 'atmosphere_disconnected';

	/**
	 * `reauth_reason` marker: the encryption key material changed under
	 * the stored tokens (salt rotation, regenerated wp-config.php).
	 *
	 * Written by {@see self::flag_decrypt_failure()}; read by the admin
	 * reauth notice and Site Health, whose copy explains the cause. A
	 * mistyped comparison fails soft (falls through to generic expiry
	 * copy), so consumers MUST use these constants.
	 *
	 * @since 2.1.0
	 *
	 * @var string
	 */
	public const REAUTH_REASON_KEY_CHANGED = 'key_changed';

	/**
	 * `reauth_reason` marker: tokens unreadable although the key
	 * fingerprint still matches (corrupted ciphertext).
	 *
	 * @since 2.1.0
	 *
	 * @var string
	 */
	public const REAUTH_REASON_DECRYPT_FAILED = 'decrypt_failed';

	/**
	 * Reauth reason: the site's own client_id URL no longer matches the one
	 * the session was minted under (domain move, permalink change).
	 *
	 * @since 2.4.0
	 *
	 * @var string
	 */
	public const REAUTH_REASON_CLIENT_ID_CHANGED = 'client_id_changed';

	/**
	 * Reauth reason: a refresh returned tokens for a different account
	 * than the connected one.
	 *
	 * @since 2.6.2
	 *
	 * @var string
	 */
	public const REAUTH_REASON_ACCOUNT_MISMATCH = 'account_mismatch';

	/**
	 * Transient that pauses refresh attempts after a failure that will not
	 * clear on its own.
	 *
	 * Without it every API call past the access token's expiry would make
	 * a synchronous token request and hold the refresh lock, because such
	 * a failure neither moves `expires_at` nor flags a reconnect.
	 *
	 * @since 2.4.0
	 *
	 * @var string
	 */
	public const REFRESH_HOLD_TRANSIENT = 'atmosphere_refresh_hold';

	/**
	 * Failure codes that put refreshing on hold.
	 *
	 * @var string[]
	 */
	private const REFRESH_HOLD_CODES = array(
		'atmosphere_client_configuration',
		'atmosphere_client_authentication',
		'atmosphere_client_authentication_key',
	);

	/**
	 * Get the client_id URL (= confidential client metadata endpoint).
	 *
	 * Forces the `https` scheme, mirroring redirect_uri(). AT Protocol
	 * requires the client_id to be an https URL. rest_url() inherits its
	 * scheme from the request context, so on a site behind a
	 * TLS-terminating proxy a CLI/cron request (where is_ssl() is false)
	 * yields an http client_id — which the auth server rejects as
	 * "Invalid client ID" during the pre-publish token refresh, even
	 * though the browser-side authorize used https and succeeded.
	 * Forcing the scheme keeps the client_id stable across contexts and
	 * matches the value advertised in the client metadata document.
	 *
	 * @return string
	 */
	public static function client_id(): string {
		return \set_url_scheme( \rest_url( 'atmosphere/v2/client-metadata' ), 'https' );
	}

	/**
	 * OAuth client identifier used by connections created before confidential
	 * client authentication was introduced. Same scheme rule as client_id().
	 *
	 * @return string
	 */
	public static function legacy_client_id(): string {
		return \set_url_scheme( \rest_url( 'atmosphere/v1/client-metadata' ), 'https' );
	}

	/**
	 * OAuth scopes requested by authorization and advertised in metadata.
	 *
	 * @return string
	 */
	public static function scopes(): string {
		/**
		 * Filters the extra OAuth scopes requested with the connection.
		 *
		 * Lets a plugin that builds on the connection ask for permissions
		 * of its own, for example `repo:com.example.record` to write a
		 * custom collection. The returned scopes are added to the ones
		 * ATmosphere needs, which are always requested. Entries that are
		 * not a scope token are dropped.
		 *
		 * The list feeds the authorization request and the client metadata
		 * document alike, and the document is fetched without a logged-in
		 * user. Append to the list and return the same scopes on every
		 * request: if the two differ, connecting can fail for the whole
		 * site. A connection made before a scope was added does not hold
		 * it: read the granted scopes with
		 * {@see \Atmosphere\connection_scopes()} and ask for a reconnect.
		 *
		 * @since unreleased
		 *
		 * @param string[] $scopes Extra scope tokens. Default empty.
		 */
		$extra = \apply_filters( 'atmosphere_oauth_scopes', array() );

		$scopes = self::SCOPES;
		$valid  = \is_array( $extra );

		foreach ( $valid ? $extra : array() as $scope ) {
			// A scope token is printable ASCII without space, `"` or `\` (RFC 6749, section 3.3).
			if ( ! \is_string( $scope ) || 1 !== \preg_match( '/\A[\x21\x23-\x5B\x5D-\x7E]+\z/', $scope ) ) {
				$valid = false;
				continue;
			}

			if ( ! \in_array( $scope, $scopes, true ) ) {
				$scopes[] = $scope;
			}
		}

		if ( ! $valid ) {
			\_doing_it_wrong(
				__METHOD__,
				\esc_html__( 'atmosphere_oauth_scopes must return a list of OAuth scope tokens; other values are ignored.', 'atmosphere' ),
				'unreleased'
			);

			// `_doing_it_wrong()` is silent in production.
			debug_log( 'atmosphere_oauth_scopes filter returned an invalid value; the invalid scopes are ignored.' );
		}

		return \implode( ' ', $scopes );
	}

	/**
	 * OAuth callback URI (admin page with special query param).
	 *
	 * The return value of this method is sent to the auth server as
	 * `redirect_uri` in the PAR / authorize request and also baked into
	 * the public client metadata document. If a third-party filter
	 * returns a non-admin URL, the auth server happily redirects the
	 * authorization code to that destination on completion — which is
	 * an OAuth token-leak primitive. We validate the filter return is
	 * a string pointing at this site's admin and fall back to the
	 * default URI on anything else.
	 *
	 * @return string
	 */
	public static function redirect_uri(): string {
		/*
		 * Force the `https` scheme regardless of what `admin_url()`
		 * would default to. AT Protocol auth servers will return the
		 * authorization code by redirecting the browser to this URL;
		 * on an HTTP-configured admin that code would otherwise travel
		 * in cleartext. Sites that don't actually serve admin over
		 * HTTPS will fail to load the redirect, which is the safer
		 * failure mode.
		 */
		$uri = \admin_url( 'options-general.php?page=atmosphere', 'https' );

		/**
		 * Filters the OAuth redirect URI.
		 *
		 * Allows consumers (e.g. wrapper plugins) to set their own callback
		 * URL so the OAuth flow returns to their admin page instead of the
		 * default Atmosphere settings page. The return MUST be a string
		 * pointing at this site's admin area over HTTPS — anything else is
		 * rejected to prevent a malicious or buggy filter from redirecting
		 * OAuth codes off-site or over cleartext.
		 *
		 * @param string $uri Default redirect URI.
		 */
		$filtered = \apply_filters( 'atmosphere_oauth_redirect_uri', $uri );

		if ( ! \is_string( $filtered ) || '' === $filtered ) {
			return $uri;
		}

		if ( ! \str_starts_with( $filtered, 'https://' ) ) {
			return $uri;
		}

		if ( ! \str_starts_with( $filtered, \admin_url( '', 'https' ) ) ) {
			return $uri;
		}

		return $filtered;
	}

	/**
	 * Start the OAuth flow for a given handle.
	 *
	 * Resolves the handle, generates PKCE + DPoP key, pushes a PAR
	 * request, and returns the authorization URL to redirect to.
	 *
	 * @param string $handle AT Protocol handle.
	 * @param string $origin Which surface started the flow: `settings` (default)
	 *                       or `connectors`. Persisted with the flow so the
	 *                       callback returns the browser to the right screen
	 *                       without a separate, clobberable flag transient.
	 * @return string|\WP_Error Authorization URL or error.
	 */
	public static function authorize( string $handle, string $origin = 'settings' ): string|\WP_Error {
		$result = self::start_authorization( $handle, $origin );

		return \is_wp_error( $result ) ? self::explain_connect_error( $result, $handle ) : $result;
	}

	/**
	 * Resolve the handle and build the authorization URL, see {@see self::authorize()}.
	 *
	 * @param string $handle AT Protocol handle.
	 * @param string $origin `settings` or `connectors`.
	 * @return string|\WP_Error Authorization URL or error.
	 */
	private static function start_authorization( string $handle, string $origin ): string|\WP_Error {
		/*
		 * Rate-limit AFTER a successful `Resolver::resolve()`, not
		 * before. The earlier ordering charged the per-user bucket on
		 * every handle-typo / DNS-miss / malformed-DID-document path,
		 * even though those failures never reach the auth server — so
		 * ten consecutive typos in fifteen minutes locked the admin
		 * out without any abusive request having occurred. Resolver
		 * itself is bounded by its own DNS + HTTP timeouts, so the
		 * pre-resolve flood surface stays narrow even without a
		 * bucket charge here.
		 */
		$resolved = Resolver::resolve( $handle );
		if ( \is_wp_error( $resolved ) ) {
			return $resolved;
		}

		$rate_limit = self::rate_limit_check();
		if ( \is_wp_error( $rate_limit ) ) {
			return $rate_limit;
		}

		$auth_meta = $resolved['auth_server'];

		// PKCE.
		$verifier  = self::generate_verifier();
		$challenge = self::generate_challenge( $verifier );

		// DPoP key pair.
		$dpop_jwk = DPoP::generate_key();
		if ( \is_wp_error( $dpop_jwk ) ) {
			return $dpop_jwk;
		}

		// State for CSRF.
		$state = \wp_generate_password( 40, false );

		/*
		 * Persist transient data needed for callback. The DPoP JWK
		 * contains the ES256 private `d` parameter and must never sit
		 * in plaintext in `wp_options` — encrypt it the same way the
		 * persisted connection encrypts the key after callback
		 * (`Encryption::encrypt()` below at the option write).
		 *
		 * Compute the ciphertext BEFORE writing any transients.
		 * `Encryption::encrypt()` ultimately calls `random_bytes()`
		 * and `sodium_crypto_secretbox()`, both of which can throw.
		 * If we wrote verifier + state first and the encrypt then
		 * threw, those transients would sit orphaned for an hour and
		 * the user would see `atmosphere_expired` on retry until they
		 * expired naturally. Doing the encrypt first means a thrown
		 * exception bubbles up cleanly with no orphans.
		 */
		$dpop_jwk_ciphertext = Encryption::encrypt( (string) \wp_json_encode( $dpop_jwk ) );

		\set_transient( 'atmosphere_oauth_verifier', $verifier, HOUR_IN_SECONDS );
		\set_transient( 'atmosphere_oauth_state', $state, HOUR_IN_SECONDS );
		\set_transient( 'atmosphere_oauth_dpop_jwk', $dpop_jwk_ciphertext, HOUR_IN_SECONDS );
		\set_transient(
			'atmosphere_oauth_resolved',
			array(
				'did'          => $resolved['did'],
				'pds_endpoint' => $resolved['pds_endpoint'],
				'auth_server'  => $auth_meta,
				'handle'       => $handle,
				'origin'       => 'connectors' === $origin ? 'connectors' : 'settings',
				'client_id'    => self::client_id(),
			),
			HOUR_IN_SECONDS
		);

		// PAR (Pushed Authorization Request).
		$par_endpoint = $auth_meta['pushed_authorization_request_endpoint'] ?? null;

		if ( $par_endpoint ) {
			return self::authorize_via_par(
				$par_endpoint,
				$auth_meta['authorization_endpoint'],
				$dpop_jwk,
				$state,
				$challenge,
				$resolved['did'],
				$auth_meta['issuer_url']
			);
		}

		// Fallback to plain authorization URL.
		$params = array(
			'client_id'             => self::client_id(),
			'redirect_uri'          => self::redirect_uri(),
			'response_type'         => 'code',
			'scope'                 => self::scopes(),
			'state'                 => $state,
			'code_challenge'        => $challenge,
			'code_challenge_method' => 'S256',
			'login_hint'            => $resolved['did'],
		);

		return $auth_meta['authorization_endpoint'] . '?' . \http_build_query( $params );
	}

	/**
	 * The origin surface of the OAuth flow currently awaiting its callback.
	 *
	 * Read from the same per-flow `atmosphere_oauth_resolved` record the callback
	 * validates, so the return destination can never diverge from the flow that
	 * is actually in progress — there is one flow at a time (the state, verifier,
	 * and DPoP key are all single site-wide transients).
	 *
	 * @return string `connectors` or `settings` (the default when unknown).
	 */
	public static function pending_origin(): string {
		$resolved = \get_transient( 'atmosphere_oauth_resolved' );

		return \is_array( $resolved ) && 'connectors' === ( $resolved['origin'] ?? '' )
			? 'connectors'
			: 'settings';
	}

	/**
	 * Use PAR to obtain a request_uri, then redirect to auth endpoint.
	 *
	 * @param string $par_url  PAR endpoint.
	 * @param string $auth_url Authorization endpoint.
	 * @param array  $dpop_jwk DPoP key.
	 * @param string $state    CSRF state.
	 * @param string $challenge PKCE challenge.
	 * @param string $did      Login hint.
	 * @param string $issuer   Authorization server issuer URL.
	 * @return string|\WP_Error
	 */
	private static function authorize_via_par(
		string $par_url,
		string $auth_url,
		array $dpop_jwk,
		string $state,
		string $challenge,
		string $did,
		string $issuer,
	): string|\WP_Error {
		$dpop_proof = DPoP::create_proof( $dpop_jwk, 'POST', $par_url );

		if ( false === $dpop_proof ) {
			return new \WP_Error( 'atmosphere_dpop', \__( 'Failed to create DPoP proof for PAR.', 'atmosphere' ) );
		}

		$body = array(
			'client_id'             => self::client_id(),
			'redirect_uri'          => self::redirect_uri(),
			'response_type'         => 'code',
			'scope'                 => self::scopes(),
			'state'                 => $state,
			'code_challenge'        => $challenge,
			'code_challenge_method' => 'S256',
			'login_hint'            => $did,
		);

		$body = Client_Authentication::sign_request( $body, $issuer );
		if ( \is_wp_error( $body ) ) {
			return $body;
		}

		$response = \wp_safe_remote_post(
			$par_url,
			array(
				'headers'     => array(
					'Content-Type' => 'application/x-www-form-urlencoded',
					'DPoP'         => $dpop_proof,
				),
				'body'        => $body,
				'timeout'     => 15,
				'redirection' => 0,
			)
		);

		if ( \is_wp_error( $response ) ) {
			return $response;
		}

		// Store nonce from response if present.
		$nonce = \wp_remote_retrieve_header( $response, 'dpop-nonce' );
		if ( $nonce ) {
			DPoP::persist_nonce( $dpop_jwk, $par_url, $nonce );
		}

		$status = \wp_remote_retrieve_response_code( $response );
		$data   = \json_decode( \wp_remote_retrieve_body( $response ), true );
		if ( ! \is_array( $data ) ) {
			$data = array();
		}

		// Retry once with nonce on use_dpop_nonce error.
		if ( \in_array( $status, array( 400, 401 ), true )
			&& ( $data['error'] ?? '' ) === 'use_dpop_nonce'
			&& $nonce
		) {
			$dpop_proof = DPoP::create_proof( $dpop_jwk, 'POST', $par_url, $nonce );

			if ( false === $dpop_proof ) {
				return new \WP_Error( 'atmosphere_dpop', \__( 'DPoP nonce retry failed.', 'atmosphere' ) );
			}

			$body = Client_Authentication::sign_request( $body, $issuer );
			if ( \is_wp_error( $body ) ) {
				return $body;
			}

			$response = \wp_safe_remote_post(
				$par_url,
				array(
					'headers'     => array(
						'Content-Type' => 'application/x-www-form-urlencoded',
						'DPoP'         => $dpop_proof,
					),
					'body'        => $body,
					'timeout'     => 15,
					'redirection' => 0,
				)
			);

			if ( \is_wp_error( $response ) ) {
				return $response;
			}

			$nonce_retry = \wp_remote_retrieve_header( $response, 'dpop-nonce' );
			if ( $nonce_retry ) {
				DPoP::persist_nonce( $dpop_jwk, $par_url, $nonce_retry );
			}

			$status = \wp_remote_retrieve_response_code( $response );
			$data   = \json_decode( \wp_remote_retrieve_body( $response ), true );
			if ( ! \is_array( $data ) ) {
				$data = array();
			}
		}

		if ( ! is_success_status( $status ) || empty( $data['request_uri'] ) ) {
			// Remote text: only a non-empty string may become the message.
			$msg = $data['error_description'] ?? ( $data['error'] ?? '' );
			if ( ! \is_string( $msg ) || '' === $msg ) {
				$msg = \__( 'PAR request failed.', 'atmosphere' );
			}

			return new \WP_Error( 'atmosphere_par', $msg, array( 'status' => $status ) );
		}

		$params = array(
			'client_id'   => self::client_id(),
			'request_uri' => $data['request_uri'],
		);

		return $auth_url . '?' . \http_build_query( $params );
	}

	/**
	 * Handle the OAuth callback: exchange code for tokens.
	 *
	 * @param string $code  Authorization code.
	 * @param string $state CSRF state from query string.
	 * @param string $iss   Issuer from query string; must match the resolved authorization server.
	 * @return true|\WP_Error
	 */
	public static function handle_callback( string $code, string $state, string $iss = '' ): true|\WP_Error {
		$result = self::finish_authorization( $code, $state, $iss );

		return \is_wp_error( $result ) ? self::explain_connect_error( $result ) : $result;
	}

	/**
	 * Exchange the code for tokens, see {@see self::handle_callback()}.
	 *
	 * @param string $code  Authorization code.
	 * @param string $state CSRF state from query string.
	 * @param string $iss   Issuer from query string; must match the resolved authorization server.
	 * @return true|\WP_Error
	 */
	private static function finish_authorization( string $code, string $state, string $iss = '' ): true|\WP_Error {
		$rate_limit = self::rate_limit_check();
		if ( \is_wp_error( $rate_limit ) ) {
			return $rate_limit;
		}

		// Verify state.
		$stored_state = \get_transient( 'atmosphere_oauth_state' );
		if ( ! $stored_state || ! \hash_equals( $stored_state, $state ) ) {
			return new \WP_Error( 'atmosphere_state', \__( 'Invalid OAuth state. Please try again.', 'atmosphere' ) );
		}
		\delete_transient( 'atmosphere_oauth_state' );

		$verifier = \get_transient( 'atmosphere_oauth_verifier' );
		if ( ! $verifier ) {
			return new \WP_Error( 'atmosphere_expired', \__( 'OAuth session expired. Please try again.', 'atmosphere' ) );
		}
		\delete_transient( 'atmosphere_oauth_verifier' );

		$dpop_jwk_blob = \get_transient( 'atmosphere_oauth_dpop_jwk' );
		$resolved      = \get_transient( 'atmosphere_oauth_resolved' );
		\delete_transient( 'atmosphere_oauth_dpop_jwk' );
		\delete_transient( 'atmosphere_oauth_resolved' );

		if ( ! $dpop_jwk_blob || ! $resolved ) {
			return new \WP_Error( 'atmosphere_expired', \__( 'OAuth session data missing. Please try again.', 'atmosphere' ) );
		}

		/*
		 * Pre-encryption versions of the plugin stored the DPoP JWK as
		 * a plain array in the transient. A user who started OAuth on
		 * the old code and completes the callback after upgrading
		 * sees a non-string value here. Distinct error code from
		 * "transient expired" so support can tell the two cases apart.
		 */
		if ( ! \is_string( $dpop_jwk_blob ) ) {
			return new \WP_Error(
				'atmosphere_legacy_session',
				\__( 'OAuth session predates the latest update. Please try connecting again.', 'atmosphere' )
			);
		}

		$dpop_jwk_json = Encryption::decrypt( $dpop_jwk_blob );
		if ( false === $dpop_jwk_json ) {
			return new \WP_Error( 'atmosphere_decrypt', \__( 'Failed to decrypt OAuth session key.', 'atmosphere' ) );
		}

		$dpop_jwk = \json_decode( $dpop_jwk_json, true );
		if ( ! \is_array( $dpop_jwk ) ) {
			return new \WP_Error(
				'atmosphere_session_malformed',
				\__( 'OAuth session key is malformed. Please try again.', 'atmosphere' )
			);
		}

		$token_endpoint = $resolved['auth_server']['token_endpoint'];
		$issuer         = $resolved['auth_server']['issuer_url'];

		/*
		 * The authorization server names itself in the callback (RFC 9207,
		 * required by AT Protocol OAuth), so a response from a different
		 * server can't complete this flow.
		 */
		if ( '' === $iss || ! \hash_equals( (string) $issuer, $iss ) ) {
			return new \WP_Error(
				'atmosphere_issuer_mismatch',
				\__( 'The sign-in to your ATmosphere account could not be confirmed. Please connect again.', 'atmosphere' )
			);
		}

		/*
		 * A flow started under the previous plugin version carries no
		 * client_id in its transient. The code was issued to the public
		 * client, so it is exchanged as that client and the session is
		 * stored without a client_id, exactly like a legacy session.
		 */
		$confidential = ! empty( $resolved['client_id'] );
		$client_id    = $confidential ? (string) $resolved['client_id'] : self::legacy_client_id();

		// Build DPoP proof for token request.
		$dpop_proof = DPoP::create_proof( $dpop_jwk, 'POST', $token_endpoint );
		if ( false === $dpop_proof ) {
			return new \WP_Error( 'atmosphere_dpop', \__( 'Failed to create DPoP proof for token exchange.', 'atmosphere' ) );
		}

		$token_body = array(
			'grant_type'    => 'authorization_code',
			'code'          => $code,
			'client_id'     => $client_id,
			'redirect_uri'  => self::redirect_uri(),
			'code_verifier' => $verifier,
		);

		if ( $confidential ) {
			$token_body = Client_Authentication::sign_request( $token_body, $issuer );
			if ( \is_wp_error( $token_body ) ) {
				return $token_body;
			}
		}

		$response = \wp_safe_remote_post(
			$token_endpoint,
			array(
				'headers'     => array(
					'Content-Type' => 'application/x-www-form-urlencoded',
					'DPoP'         => $dpop_proof,
				),
				'body'        => $token_body,
				'timeout'     => 15,
				'redirection' => 0,
			)
		);

		if ( \is_wp_error( $response ) ) {
			return $response;
		}

		// Handle DPoP nonce requirement.
		$nonce  = \wp_remote_retrieve_header( $response, 'dpop-nonce' );
		$status = \wp_remote_retrieve_response_code( $response );
		$data   = \json_decode( \wp_remote_retrieve_body( $response ), true );
		if ( ! \is_array( $data ) ) {
			$data = array();
		}

		if ( $nonce ) {
			DPoP::persist_nonce( $dpop_jwk, $token_endpoint, $nonce );
		}

		if ( \in_array( $status, array( 400, 401 ), true )
			&& ( $data['error'] ?? '' ) === 'use_dpop_nonce'
			&& $nonce
		) {
			$dpop_proof = DPoP::create_proof( $dpop_jwk, 'POST', $token_endpoint, $nonce );
			if ( false === $dpop_proof ) {
				return new \WP_Error( 'atmosphere_dpop', \__( 'DPoP nonce retry failed during token exchange.', 'atmosphere' ) );
			}

			if ( $confidential ) {
				$token_body = Client_Authentication::sign_request( $token_body, $issuer );
				if ( \is_wp_error( $token_body ) ) {
					return $token_body;
				}
			}

			$response = \wp_safe_remote_post(
				$token_endpoint,
				array(
					'headers'     => array(
						'Content-Type' => 'application/x-www-form-urlencoded',
						'DPoP'         => $dpop_proof,
					),
					'body'        => $token_body,
					'timeout'     => 15,
					'redirection' => 0,
				)
			);

			if ( \is_wp_error( $response ) ) {
				return $response;
			}

			/*
			 * Persist the nonce from the retry response too. Auth
			 * servers rotate nonces per response; without this write
			 * the stored nonce stays at whatever the first response
			 * advertised, so the next DPoP-bound request issues a
			 * stale proof and forces another `use_dpop_nonce` retry.
			 */
			$nonce_retry = \wp_remote_retrieve_header( $response, 'dpop-nonce' );
			if ( $nonce_retry ) {
				DPoP::persist_nonce( $dpop_jwk, $token_endpoint, $nonce_retry );
			}

			$status = \wp_remote_retrieve_response_code( $response );
			$data   = \json_decode( \wp_remote_retrieve_body( $response ), true );
			if ( ! \is_array( $data ) ) {
				$data = array();
			}
		}

		if ( ! is_success_status( $status ) || empty( $data['access_token'] ) ) {
			// Remote text: only a non-empty string may become the message.
			$msg = $data['error_description'] ?? ( $data['error'] ?? '' );
			if ( ! \is_string( $msg ) || '' === $msg ) {
				$msg = \__( 'Token exchange failed.', 'atmosphere' );
			}

			return new \WP_Error( 'atmosphere_token', $msg, array( 'status' => $status ) );
		}

		/*
		 * The tokens must belong to the account the flow resolved. Someone can
		 * sign in with a different account on the consent screen, and a handle
		 * can name a PDS the account does not own. Nothing is stored then,
		 * and the refresh token is revoked so the other account keeps no
		 * grant for this site.
		 */
		$sub = $data['sub'] ?? '';
		if ( ! \is_string( $sub ) || ! \hash_equals( (string) $resolved['did'], $sub ) ) {
			if ( ! empty( $data['refresh_token'] ) && \is_string( $data['refresh_token'] ) ) {
				self::schedule_revocation(
					array(
						'dpop_jwk'            => Encryption::encrypt( (string) \wp_json_encode( $dpop_jwk ) ),
						'revocation_endpoint' => (string) ( $resolved['auth_server']['revocation_endpoint'] ?? '' ),
						'auth_server'         => (string) $issuer,
						'client_id'           => $confidential ? $client_id : '',
					),
					Encryption::encrypt( $data['refresh_token'] )
				);
			}

			return new \WP_Error(
				'atmosphere_account_mismatch',
				\sprintf(
					/* translators: %1$s: the handle entered to connect, without the leading @. */
					\__( 'You entered @%1$s, but signed in with a different ATmosphere account. Sign in as @%1$s, or enter the handle of the account you want to connect.', 'atmosphere' ),
					(string) $resolved['handle']
				)
			);
		}

		/*
		 * Persist identity separately from the credentials so a later
		 * refresh failure can wipe the live session without taking the
		 * domain's verification headers down with it. The credentials
		 * option still holds did/handle/pds_endpoint as well for
		 * backward compatibility with any external consumer reading the
		 * pre-split shape; the canonical source of truth for identity
		 * is `atmosphere_identity`.
		 */
		set_identity( $resolved );

		$connection = array(
			'did'                 => $resolved['did'],
			'handle'              => $resolved['handle'],
			'pds_endpoint'        => $resolved['pds_endpoint'],
			'auth_server'         => $resolved['auth_server']['issuer_url'],
			'token_endpoint'      => $token_endpoint,
			'revocation_endpoint' => isset( $resolved['auth_server']['revocation_endpoint'] )
				? (string) $resolved['auth_server']['revocation_endpoint']
				: '',
			'access_token'        => Encryption::encrypt( $data['access_token'] ),
			'refresh_token'       => ! empty( $data['refresh_token'] ) ? Encryption::encrypt( $data['refresh_token'] ) : '',
			'dpop_jwk'            => Encryption::encrypt( (string) \wp_json_encode( $dpop_jwk ) ),
			'key_fingerprint'     => Encryption::key_fingerprint(),
			'expires_at'          => \time() + ( $data['expires_in'] ?? 3600 ),
			'needs_reauth'        => false,

			/*
			 * What the server actually granted, when it says. Read back
			 * by `connection_scopes()` so a feature that needs a scope
			 * added after this site connected can tell, rather than
			 * failing the write.
			 */
			'scope'               => (string) ( $data['scope'] ?? '' ),
		);

		// Refresh reads this to decide whether to authenticate as the confidential client.
		if ( $confidential ) {
			$connection['client_id'] = $client_id;
		}

		/*
		 * Clear any prior explicit-disconnect marker BEFORE persisting
		 * the new connection. Doing so afterward exposes a cross-tab
		 * race: a stale Disconnect link fired from another admin tab
		 * during the OAuth callback would land between the
		 * `update_option('atmosphere_connection', ...)` and the
		 * `delete_option(DISCONNECTED_OPTION)`, stamping a fresh marker
		 * (Client::disconnect() also runs `delete_option`) — the
		 * callback would then clear the new marker on its way out.
		 * Final state: identity preserved, connection gone, marker
		 * gone — the reauth notice would fall through to "session
		 * expired" copy when the user actually triggered a deliberate
		 * disconnect from another tab.
		 *
		 * Clearing first means: any concurrent disconnect that lands
		 * between this delete and the persist below leaves the marker
		 * set AND the connection gone, which the notice gate correctly
		 * renders as "disconnected." The disconnect's own marker write
		 * is the authoritative signal of operator intent. Safe to call
		 * when nothing was set — `delete_option` is a no-op for missing
		 * rows.
		 */
		\delete_option( self::DISCONNECTED_OPTION );

		/*
		 * A fresh authorization starts a new session, so the previous
		 * one's refresh history must not carry over and make the new
		 * connection look like it has already been failing.
		 */
		\delete_option( self::REFRESH_STATUS_OPTION );

		/*
		 * Encrypted token blobs do not need to ride along in every
		 * request's `alloptions` payload; they're only read on the
		 * paths that actually talk to the PDS. WP 6.6+ honours the
		 * autoload flag on subsequent `update_option` calls too, so
		 * existing autoloaded rows flip on the next reconnect.
		 */
		\update_option( 'atmosphere_connection', $connection, false );

		/*
		 * Treat the initial token exchange as a successful credential
		 * renewal too. This establishes a baseline for Site Health, so a
		 * newly-connected but low-traffic site can be warned before the
		 * authorization server's refresh-token inactivity window expires.
		 */
		self::record_refresh_success();

		/*
		 * Connecting is the moment our well-known endpoints become
		 * meaningful — the PDS starts fetching `/.well-known/atproto-did`
		 * to verify a domain handle, and resolvers hit
		 * `/.well-known/site.standard.publication`. Make sure the
		 * persisted rewrite rules serve them on the very next request.
		 * See {@see Atmosphere::maybe_flush_wellknown_rewrites()} for the
		 * install paths that need this beyond activation.
		 */
		Atmosphere::maybe_flush_wellknown_rewrites();

		/**
		 * Fires after an AT Protocol account is connected.
		 *
		 * The OAuth callback has succeeded and the connection is persisted. Lets
		 * a host plugin embedding ATmosphere purely as a connection layer react
		 * to a card-driven connect without polling {@see \Atmosphere\is_connected()}
		 * — e.g. to invalidate its own caches or surface a confirmation.
		 *
		 * @since 2.1.0
		 *
		 * @param string $did    The connected account's DID.
		 * @param string $handle The connected account's handle.
		 */
		\do_action( 'atmosphere_connected', (string) $resolved['did'], (string) $resolved['handle'] );

		return true;
	}

	/**
	 * Timeout (seconds) of each refresh POST to the token endpoint.
	 *
	 * The auth server rotates the refresh token as soon as it handles
	 * the request, so a response the site gives up on is a lost token:
	 * the next attempt sends the old one, which the reference server
	 * treats as a replay and answers by deleting the whole session. A
	 * slow host or a slow client-metadata fetch on the server's side
	 * can push a legitimate answer past 15 seconds, so the refresh
	 * waits longer than the other OAuth requests.
	 *
	 * @var int
	 */
	private const REFRESH_TIMEOUT = 30;

	/**
	 * Maximum lifetime (seconds) of the refresh lock before it is
	 * presumed stale and reclaimed.
	 *
	 * `refresh_locked()` can issue up to two sequential HTTP POSTs on
	 * the `use_dpop_nonce` retry path, each with a
	 * {@see self::REFRESH_TIMEOUT} timeout. The first call typically
	 * returns the nonce error in well under a second, but on a degraded
	 * auth server both legs can run the full timeout, yielding a
	 * worst-case ~60s + encryption + option I/O overhead. 90 seconds
	 * covers that case plus a margin so a slow-but-legitimate refresh
	 * isn't stomped by a second worker's CAS-steal, which would send
	 * the same refresh token twice and get the session deleted as a
	 * replay. Going much higher keeps a crashed worker's lock alive for
	 * proportionally longer before any successor can take over.
	 *
	 * @var int
	 */
	private const REFRESH_LOCK_TTL = 90;

	/**
	 * Expiry this process wrote into the refresh lock, 0 when it holds none.
	 *
	 * The lock row carries no owner, so this is how a holder recognizes its
	 * own lock: {@see self::unlock()} releases only this value, and a token
	 * request is only started while enough of it is left. A holder that
	 * overran and lost the lock to a successor can then neither release the
	 * successor's lock nor race it with the same refresh token.
	 *
	 * @var int
	 */
	private static int $lock_expires_at = 0;

	/**
	 * Option holding the outcome of the most recent refresh attempt.
	 *
	 * Diagnostic only: nothing branches on it. A dead session looks the
	 * same from the outside whether the auth server rejected the refresh
	 * token, the site could not reach the auth server, or the worker
	 * never ran, and until now none of those left a trace. Site Health
	 * surfaces this so a support report carries the answer instead of a
	 * guess.
	 *
	 * Kept out of `atmosphere_connection` on purpose: that row is written
	 * under the careful mid-flight race checks in {@see self::refresh_locked()},
	 * and a failure record must not have to win those checks to be stored.
	 *
	 * @since 2.3.0
	 *
	 * @var string
	 */
	public const REFRESH_STATUS_OPTION = 'atmosphere_refresh_status';

	/**
	 * Refresh the access token.
	 *
	 * Gated by a cross-process coordination lock so a publish event
	 * firing inline through `access_token()`, the hourly refresh
	 * cron, an admin click, or any combination of those cannot both
	 * POST the same refresh token to the auth server. The auth server
	 * consumes the refresh token on first success and the loser would
	 * otherwise receive `invalid_grant`, which used to delete a
	 * perfectly-working connection.
	 *
	 * Atomicity comes from {@see self::lock()}, which uses
	 * `INSERT IGNORE` on the `wp_options` UNIQUE index — portable to
	 * every WP-supported DB and truly cross-process. When the lock is
	 * already held, this method short-circuits to success if the
	 * stored token has already been rotated to a fresh value,
	 * otherwise it returns a soft error and lets the other process
	 * finish.
	 *
	 * @return true|\WP_Error
	 */
	public static function refresh(): true|\WP_Error {
		self::invalidate_lock_option_cache( 'atmosphere_connection' );
		$conn = \get_option( 'atmosphere_connection', array() );

		// A corrupted scalar row must degrade like an empty one, not
		// fatal against the recorder's array-typed parameter.
		if ( ! \is_array( $conn ) ) {
			$conn = array();
		}

		if ( empty( $conn['refresh_token'] ) ) {
			/*
			 * Recorded so a malformed row does not read as a renewal that
			 * never ran; the rationale lives on REFRESH_STATUS_OPTION.
			 */
			self::record_refresh_failure( 'atmosphere_no_refresh', $conn );

			return new \WP_Error( 'atmosphere_no_refresh', \__( 'No refresh token available.', 'atmosphere' ) );
		}

		/*
		 * Its own code, deliberately absent from the permanent list in
		 * `Atmosphere::is_transient_publish_error()`: the hold is shorter
		 * than the publish retry ladder, so a post that lands inside it is
		 * retried instead of dropped. The cause rides along for triage.
		 */
		$hold = \get_transient( self::REFRESH_HOLD_TRANSIENT );
		if ( \is_array( $hold ) && ! empty( $hold['code'] ) ) {
			// A hold left by a session that has since been replaced is void.
			if ( ( $hold['session'] ?? '' ) !== self::session_fingerprint( $conn ) ) {
				\delete_transient( self::REFRESH_HOLD_TRANSIENT );
			} else {
				return new \WP_Error(
					'atmosphere_refresh_on_hold',
					(string) ( $hold['message'] ?? '' ),
					array( 'cause' => (string) $hold['code'] )
				);
			}
		}

		if ( ! self::lock() ) {
			self::invalidate_lock_option_cache( 'atmosphere_connection' );
			$fresh = \get_option( 'atmosphere_connection', array() );

			if ( ! empty( $fresh['access_token'] )
				&& empty( $fresh['needs_reauth'] )
				&& ! empty( $fresh['expires_at'] )
				&& $fresh['expires_at'] > \time() + 300
			) {
				return true;
			}

			return new \WP_Error(
				'atmosphere_refresh_locked',
				\__( 'Token refresh is already in progress; another request will pick up the new token.', 'atmosphere' )
			);
		}

		try {
			/*
			 * Re-read the connection after acquiring the lock. Another
			 * caller may have completed a refresh between our initial
			 * read and the lock acquisition; using a stale refresh
			 * token here would defeat the point of locking.
			 */
			self::invalidate_lock_option_cache( 'atmosphere_connection' );
			$conn = \get_option( 'atmosphere_connection', array() );

			if ( ! \is_array( $conn ) ) {
				$conn = array();
			}

			self::extend_time_limit();

			$result = self::refresh_locked( $conn );

			if ( true === $result ) {
				return true;
			}

			/*
			 * One recording site for every way the locked routine can
			 * fail, so a future early return cannot silently skip the
			 * history. The server's own code rides in the error data
			 * when it differs from the WP_Error code. Success is
			 * stamped inside `refresh_locked()`, under the same row
			 * check that guarded the token write.
			 */
			$data = $result->get_error_data();

			self::record_refresh_failure(
				\is_array( $data ) && ! empty( $data['refresh_error'] )
					? (string) $data['refresh_error']
					: (string) $result->get_error_code(),
				$conn,
				// A transport failure keeps its message: the code alone does not tell a timeout from a DNS or TLS problem.
				'http_request_failed' === $result->get_error_code()
					? $result->get_error_message()
					: ''
			);

			/*
			 * Same row check as the recorder above: a worker that was in
			 * flight when the operator disconnected must not leave a hold
			 * behind for the session that replaces it.
			 */
			self::invalidate_lock_option_cache( 'atmosphere_connection' );
			$current = \get_option( 'atmosphere_connection', array() );
			if ( \in_array( (string) $result->get_error_code(), self::REFRESH_HOLD_CODES, true )
				&& \is_array( $current )
				&& ! empty( $conn['refresh_token'] )
				&& self::connection_row_matches( $conn, $current, 'refresh_token' )
			) {
				\set_transient(
					self::REFRESH_HOLD_TRANSIENT,
					array(
						'code'    => (string) $result->get_error_code(),
						'message' => $result->get_error_message(),
						'session' => self::session_fingerprint( $conn ),
					),
					5 * MINUTE_IN_SECONDS
				);
			}

			return $result;
		} finally {
			self::unlock();
		}
	}

	/**
	 * Give the locked refresh enough time to store the rotated token.
	 *
	 * Once the auth server answers, the old refresh token is spent. A
	 * PHP time limit that ends the request between that answer and the
	 * option write loses the new token for good, and the next refresh
	 * gets the session deleted as a replay. The limit is only ever
	 * raised: an unlimited run (WP-CLI, `0`) stays unlimited, and a
	 * longer configured limit restarts at its own value.
	 */
	private static function extend_time_limit(): void {
		$limit = (int) \ini_get( 'max_execution_time' );

		if ( 0 === $limit || ! \function_exists( 'set_time_limit' ) ) {
			return;
		}

		\set_time_limit( \max( $limit, self::REFRESH_LOCK_TTL ) );
	}

	/**
	 * Whether a token request started now still ends inside this
	 * process's refresh lock.
	 *
	 * Once the lock expires another worker may take it and send the same
	 * refresh token, which the auth server treats as a replay and answers
	 * by ending the session. A request that could still be running by then
	 * is not started; the renewal is retried on the next run instead. The
	 * margin covers storing the result after the response arrives.
	 *
	 * @since 2.4.1
	 *
	 * @return true|\WP_Error
	 */
	private static function request_fits_in_lock(): true|\WP_Error {
		if ( \time() + self::REFRESH_TIMEOUT + 5 < self::$lock_expires_at ) {
			return true;
		}

		return new \WP_Error(
			'atmosphere_refresh_lock_expiring',
			\__( 'Token refresh ran out of time and will be retried.', 'atmosphere' )
		);
	}

	/**
	 * Inner refresh routine. Runs under the refresh lock acquired in
	 * `refresh()`. Do not call directly — concurrent callers will
	 * burn the refresh token. Always go through `refresh()` which
	 * holds the lock.
	 *
	 * @param array $conn Connection option as read at lock-acquisition time.
	 * @return true|\WP_Error
	 */
	private static function refresh_locked( array $conn ): true|\WP_Error {
		/*
		 * Re-checked here because the caller re-read the row after
		 * taking the lock; a reconnect can land a token-less row too
		 * (`handle_callback()` stores an empty `refresh_token` when the
		 * token response carries none).
		 */
		if ( empty( $conn['refresh_token'] ) ) {
			return new \WP_Error( 'atmosphere_no_refresh', \__( 'No refresh token available.', 'atmosphere' ) );
		}

		$refresh_token = self::decrypt_field( $conn, 'refresh_token' );
		if ( \is_wp_error( $refresh_token ) ) {
			return $refresh_token;
		}

		$dpop_jwk_json = self::decrypt_field( $conn, 'dpop_jwk' );
		if ( \is_wp_error( $dpop_jwk_json ) ) {
			return $dpop_jwk_json;
		}

		$dpop_jwk       = \json_decode( $dpop_jwk_json, true );
		$token_endpoint = $conn['token_endpoint'];

		$dpop_proof = DPoP::create_proof( $dpop_jwk, 'POST', $token_endpoint );
		if ( false === $dpop_proof ) {
			return new \WP_Error( 'atmosphere_dpop', \__( 'Failed to create DPoP proof for refresh.', 'atmosphere' ) );
		}

		/*
		 * A session minted by the confidential client stores its client_id;
		 * older public-client sessions have none and must keep refreshing
		 * without an assertion under the frozen legacy client_id.
		 */
		$confidential = ! empty( $conn['client_id'] );
		$client_id    = $confidential ? (string) $conn['client_id'] : self::legacy_client_id();
		$issuer       = (string) ( $conn['auth_server'] ?? '' );

		$body = array(
			'grant_type'    => 'refresh_token',
			'refresh_token' => $refresh_token,
			'client_id'     => $client_id,
		);

		if ( $confidential ) {
			$body = Client_Authentication::sign_request( $body, $issuer );
			if ( \is_wp_error( $body ) ) {
				return $body;
			}
		}

		$in_time = self::request_fits_in_lock();
		if ( \is_wp_error( $in_time ) ) {
			return $in_time;
		}

		$response = \wp_safe_remote_post(
			$token_endpoint,
			array(
				'headers'     => array(
					'Content-Type' => 'application/x-www-form-urlencoded',
					'DPoP'         => $dpop_proof,
				),
				'body'        => $body,
				'timeout'     => self::REFRESH_TIMEOUT,
				'redirection' => 0,
			)
		);

		if ( \is_wp_error( $response ) ) {
			/*
			 * The site could not reach the auth server at all. The
			 * refresh token is almost certainly still good, so nothing
			 * is flagged; the attempt is recorded because a run of these
			 * is what a firewalled or offline site looks like from the
			 * outside, and it is otherwise indistinguishable from a
			 * worker that never ran.
			 */
			return $response;
		}

		$nonce  = \wp_remote_retrieve_header( $response, 'dpop-nonce' );
		$status = \wp_remote_retrieve_response_code( $response );
		$data   = \json_decode( \wp_remote_retrieve_body( $response ), true );
		if ( ! \is_array( $data ) ) {
			$data = array();
		}

		if ( $nonce ) {
			DPoP::persist_nonce( $dpop_jwk, $token_endpoint, $nonce );
		}

		// Retry with nonce.
		if ( \in_array( $status, array( 400, 401 ), true )
			&& ( $data['error'] ?? '' ) === 'use_dpop_nonce'
			&& $nonce
		) {
			$dpop_proof = DPoP::create_proof( $dpop_jwk, 'POST', $token_endpoint, $nonce );
			if ( false === $dpop_proof ) {
				return new \WP_Error( 'atmosphere_dpop', \__( 'DPoP nonce retry failed during refresh.', 'atmosphere' ) );
			}

			if ( $confidential ) {
				$body = Client_Authentication::sign_request( $body, $issuer );
				if ( \is_wp_error( $body ) ) {
					return $body;
				}
			}

			$in_time = self::request_fits_in_lock();
			if ( \is_wp_error( $in_time ) ) {
				return $in_time;
			}

			$response = \wp_safe_remote_post(
				$token_endpoint,
				array(
					'headers'     => array(
						'Content-Type' => 'application/x-www-form-urlencoded',
						'DPoP'         => $dpop_proof,
					),
					'body'        => $body,
					'timeout'     => self::REFRESH_TIMEOUT,
					'redirection' => 0,
				)
			);

			if ( \is_wp_error( $response ) ) {
				return $response;
			}

			/*
			 * Persist the nonce from the retry response too. Auth
			 * servers rotate nonces per response; without this write
			 * the stored nonce stays at whatever the first response
			 * advertised, so the next DPoP-bound refresh issues a
			 * stale proof and forces another `use_dpop_nonce` retry.
			 */
			$nonce_retry = \wp_remote_retrieve_header( $response, 'dpop-nonce' );
			if ( $nonce_retry ) {
				DPoP::persist_nonce( $dpop_jwk, $token_endpoint, $nonce_retry );
			}

			$status = \wp_remote_retrieve_response_code( $response );
			$data   = \json_decode( \wp_remote_retrieve_body( $response ), true );
			if ( ! \is_array( $data ) ) {
				$data = array();
			}
		}

		if ( ! is_success_status( $status ) || empty( $data['access_token'] ) ) {
			/*
			 * Only mark the connection as needing reauth for permanent
			 * errors where the refresh token has been consumed or revoked.
			 * Transient errors (rate-limiting, server errors) may not have
			 * consumed the token, so the connection can recover on the
			 * next attempt without operator action.
			 *
			 * The two branches must not share an error code. Everything
			 * downstream classifies the failure through
			 * {@see self::is_reconnect_error()}: the publish retry ladder
			 * decides whether another attempt could ever succeed, and the
			 * editor and posts-list surfaces decide between offering a
			 * reconnect prompt and reporting a retryable glitch. One code
			 * would force one answer onto both branches — either dropping a
			 * post the auth server would have accepted a minute later, or
			 * leaving the author with a raw OAuth string and no way to act
			 * on it while the site-wide notice says to reconnect.
			 *
			 * So the permanent branch returns `atmosphere_needs_reauth`,
			 * the same code (and wording) `access_token()` returns once the
			 * flag is set, and the auth server's own `error_description` is
			 * dropped: it reaches authors verbatim in the posts-list column,
			 * where "invalid_grant" tells them nothing they can use.
			 *
			 * The connection row itself is preserved (rather than deleted)
			 * so the durable identity inside it stays available for the
			 * public verification headers — see `Atmosphere\has_identity()`
			 * and the gates in `output_document_link()` and the well-known
			 * endpoints. `is_connected()` returns false while
			 * `needs_reauth` is set, so the publish, comment, and API
			 * callers short-circuit until the user re-authorizes.
			 */

			/*
			 * The auth server is whatever the admin's handle resolved to,
			 * so its body shape is not ours to trust: a member that
			 * arrives as an object or a number must not reach a `string`
			 * parameter, where PHP would raise an uncatchable TypeError
			 * and turn a graceful failure into a fatal on the cron and
			 * inline-publish paths.
			 */
			$error = $data['error'] ?? '';
			$error = \is_string( $error ) ? $error : '';

			$msg = $data['error_description'] ?? $error;
			if ( ! \is_string( $msg ) || '' === $msg ) {
				$msg = \__( 'Token refresh failed.', 'atmosphere' );
			}

			if ( 'invalid_grant' === $error ) {
				self::mark_needs_reauth( $conn, 'refresh_token' );

				/*
				 * The generic message above is what authors need; the raw
				 * auth-server text is what triage needs. `log_cron_error()`
				 * only ever sees the message we return, so the detail has
				 * to be logged here or it is gone.
				 */
				debug_log( \sprintf( 'refresh rejected permanently (%s): %s', $error, $msg ) );

				/*
				 * The server's own code rides along in the data for the
				 * recorder in `refresh()`: the WP_Error code says a
				 * reconnect is required but not why. Without it, every
				 * report of "it disconnected again" starts from zero.
				 */
				return new \WP_Error(
					'atmosphere_needs_reauth',
					\__( 'Your ATmosphere session has expired. Reconnect to resume publishing.', 'atmosphere' ),
					array(
						'status'        => $status,
						'refresh_error' => $error,
					)
				);
			}

			/*
			 * A client-registration failure is not repaired by authorizing
			 * the same client again. Keeping the session intact avoids a
			 * misleading "disconnected" state and leaves a still-valid access
			 * token usable while the administrator fixes stale client metadata,
			 * a blocked client-metadata endpoint, or a provider-side policy.
			 */
			if ( self::is_client_configuration_error( $error ) ) {
				/*
				 * The rejected registration is the stored client_id. When the
				 * site's own client_id URL has moved (domain change, permalink
				 * switch, a `rest_url` filter), that document is gone and only
				 * a reconnect under the current URL repairs it. A legacy
				 * session reconnects for any such rejection: reconnecting
				 * moves it to the confidential client, which is the fix
				 * whatever the server objected to.
				 */
				$moved = $confidential && self::client_id() !== $client_id;

				if ( ! $confidential || $moved ) {
					self::mark_needs_reauth( $conn, 'refresh_token', $moved ? self::REAUTH_REASON_CLIENT_ID_CHANGED : '' );
					debug_log(
						$moved
							? \sprintf( 'refresh rejected (%s): stored client_id %s no longer matches %s', $error, $client_id, self::client_id() )
							: \sprintf( 'refresh rejected (%s) on the legacy client; reconnect required', $error )
					);

					return new \WP_Error(
						'atmosphere_needs_reauth',
						\__( 'Your ATmosphere session has expired. Reconnect to resume publishing.', 'atmosphere' ),
						array(
							'status'        => $status,
							'refresh_error' => $error,
						)
					);
				}

				debug_log( \sprintf( 'refresh rejected client configuration (%s): %s', $error, $msg ) );

				return new \WP_Error(
					'atmosphere_client_configuration',
					\__( 'Your account’s server rejected this site’s login setup. Check Site Health before trying again.', 'atmosphere' ),
					array(
						'status'        => $status,
						'refresh_error' => $error,
					)
				);
			}

			// Same reason as above: the recorder wants the server's code.
			return new \WP_Error(
				'atmosphere_refresh',
				$msg,
				array(
					'status'        => $status,
					'refresh_error' => '' !== $error
						? $error
						// An unparseable status leaves the key empty; the
						// boundary then records the WP_Error code itself.
						: ( \is_numeric( $status ) && (int) $status > 0 ? 'http_' . (int) $status : '' ),
				)
			);
		}

		/*
		 * Refreshed tokens must still belong to the connected account. A
		 * mismatch is permanent: the rotated refresh token is spent, so the
		 * site needs a reconnect, the same as a revoked session. The new
		 * refresh token belongs to the other account, so it is revoked.
		 *
		 * A response without `sub` is accepted. It comes from the server
		 * that issued the earlier tokens, and rejecting it would disconnect
		 * every site whose server leaves `sub` out.
		 */
		$sub = $data['sub'] ?? null;
		if ( null !== $sub && ( ! \is_string( $sub ) || ! \hash_equals( (string) ( $conn['did'] ?? '' ), $sub ) ) ) {
			self::mark_needs_reauth( $conn, 'refresh_token', self::REAUTH_REASON_ACCOUNT_MISMATCH );
			debug_log( 'refresh rejected: token response is for a different account' );

			if ( ! empty( $data['refresh_token'] ) && \is_string( $data['refresh_token'] ) ) {
				self::schedule_revocation( $conn, Encryption::encrypt( $data['refresh_token'] ) );
			}

			return new \WP_Error(
				'atmosphere_needs_reauth',
				\__( 'Your account’s server answered for a different account. Reconnect to resume publishing.', 'atmosphere' ),
				array(
					'status'        => $status,
					'refresh_error' => 'account_mismatch',
				)
			);
		}

		/*
		 * Re-read the connection before persisting the rotated token.
		 * Two races are possible while the worker is in-flight:
		 *
		 *  1. Admin clicks Disconnect — `atmosphere_connection` is
		 *     deleted. Writing the post-network token back would
		 *     resurrect the row the admin just removed.
		 *  2. Admin clicks Disconnect AND immediately reconnects to a
		 *     different account. The row exists, but `refresh_token`
		 *     belongs to the NEW account; writing our rotated tokens
		 *     would overwrite the new account's access_token with
		 *     credentials minted against the OLD account's session.
		 *
		 * Both are closed by comparing the refresh-token ciphertext we
		 * read at lock-acquisition time against the current row. The
		 * ciphertexts are random per encryption (libsodium uses a
		 * fresh nonce on every `encrypt()`), so delete-then-recreate
		 * or a reconnect fails the equality check and the worker
		 * bails. The check and the write are one compare-and-swap, so
		 * nothing can land between them either.
		 */
		$refresh_ciphertext = ! empty( $data['refresh_token'] ) ? Encryption::encrypt( $data['refresh_token'] ) : '';

		$written = self::update_connection(
			static function ( array $current ) use ( $conn, $data, $refresh_ciphertext ): ?array {
				if ( ! self::connection_row_matches( $conn, $current, 'refresh_token' ) ) {
					return null;
				}

				$current['access_token'] = Encryption::encrypt( $data['access_token'] );
				$current['expires_at']   = \time() + ( $data['expires_in'] ?? 3600 );
				$current['needs_reauth'] = false;
				unset( $current['reauth_reason'] );

				/*
				 * Opportunistic backfill for rows connected before fingerprints
				 * existed: the refresh token just decrypted with the current key,
				 * so the current fingerprint is the right one for this row.
				 */
				$current['key_fingerprint'] = Encryption::key_fingerprint();

				/*
				 * Same opportunistic backfill for the granted scope: rows
				 * connected before it was stored pick it up on their next
				 * refresh, so a scope gap becomes visible within the hour
				 * without anyone reconnecting just to find out.
				 */
				if ( ! empty( $data['scope'] ) ) {
					$current['scope'] = (string) $data['scope'];
				}

				if ( '' !== $refresh_ciphertext ) {
					$current['refresh_token'] = $refresh_ciphertext;
				}

				return $current;
			}
		);

		if ( null === $written ) {
			/*
			 * The session these tokens belong to is gone. Nothing will
			 * ever use them, so they are revoked like a disconnect would.
			 */
			if ( '' !== $refresh_ciphertext ) {
				self::schedule_revocation( $conn, $refresh_ciphertext );
			}

			return new \WP_Error(
				'atmosphere_disconnected_mid_refresh',
				\__( 'Connection changed while the refresh was in-flight; new tokens were discarded.', 'atmosphere' )
			);
		}

		/*
		 * Stamped right behind the token write, under the row check that
		 * just passed, so a disconnect or reconnect cannot slip between
		 * the write and the stamp and get the old session's history. A
		 * long gap on a still-connected site is the signal that the
		 * refresh worker stopped running.
		 */
		self::record_refresh_success();

		return true;
	}

	/**
	 * Decrypt a stored connection credential, flagging the row for
	 * reauth on failure.
	 *
	 * The single chokepoint for reading connection ciphertext, so the
	 * invariant "a failed credential decrypt always flags the row" is
	 * enforced by the mechanism instead of repeated at every call site
	 * (see {@see self::flag_decrypt_failure()} for why the failure is
	 * permanent).
	 *
	 * @since 2.1.0
	 *
	 * @param array  $conn  Connection row the credential was read from.
	 * @param string $field Connection field to decrypt (`access_token`,
	 *                      `refresh_token`, `dpop_jwk`).
	 * @return string|\WP_Error The plaintext, or the reauth error.
	 */
	public static function decrypt_field( array $conn, string $field ): string|\WP_Error {
		$plaintext = Encryption::decrypt( (string) ( $conn[ $field ] ?? '' ) );

		if ( false === $plaintext ) {
			return self::flag_decrypt_failure( $conn, $field );
		}

		return $plaintext;
	}

	/**
	 * Failure codes resolvable only by reconnecting the ATmosphere account.
	 *
	 * Consumed by the `atmosphere_publish_error` REST field as the
	 * `needs_reconnect` flag so the editor panel never keeps its own
	 * copy of this judgment. Lives here, next to the code paths that
	 * mint these codes, so a future reconnect-class error is added in
	 * one place. A curated subset of the permanent codes in
	 * {@see \Atmosphere\Atmosphere::is_transient_publish_error()} —
	 * deliberately without `atmosphere_did_mismatch`, which reconnecting
	 * to the current account does not fix.
	 *
	 * @var string[]
	 */
	private const RECONNECT_ERROR_CODES = array(
		'atmosphere_key_changed',
		'atmosphere_decrypt',
		'atmosphere_needs_reauth',
		'atmosphere_not_connected',
	);

	/**
	 * Whether a failure code can only be resolved by reconnecting.
	 *
	 * @since 2.1.0
	 *
	 * @param string $code Machine-readable failure code.
	 * @return bool
	 */
	public static function is_reconnect_error( string $code ): bool {
		return \in_array( $code, self::RECONNECT_ERROR_CODES, true );
	}

	/**
	 * Auth-server error codes that reject the client registration itself.
	 *
	 * Reconnecting the same client cannot repair these, so `refresh()`
	 * keeps the session and Site Health points at the client metadata
	 * instead. Declared once here so both stay in step.
	 *
	 * @var string[]
	 */
	private const CLIENT_CONFIGURATION_ERRORS = array(
		'invalid_client',
		// What the reference server answers when it cannot fetch, or does
		// not accept, the client metadata document behind the client_id.
		'invalid_client_metadata',
		'unauthorized_client',
	);

	/**
	 * Whether an auth-server error code means the client registration was rejected.
	 *
	 * @since 2.4.0
	 *
	 * @param string $error OAuth error code as returned by the authorization server.
	 * @return bool
	 */
	public static function is_client_configuration_error( string $error ): bool {
		return \in_array( $error, self::CLIENT_CONFIGURATION_ERRORS, true );
	}

	/**
	 * Build the error for an undecryptable connection credential and
	 * flag the connection for reauth.
	 *
	 * A decrypt failure is never transient: the ciphertext can only be
	 * read with the exact key material it was written under, so every
	 * subsequent attempt fails identically until the user reconnects.
	 * The key fingerprint stored at connect/refresh time classifies the
	 * failure — a mismatch means the site's security keys changed (salt
	 * rotation, regenerated `wp-config.php`), while a match (or a
	 * pre-fingerprint row) points at corrupted data. Either way the row
	 * is flagged `needs_reauth` so publishing short-circuits and the
	 * admin reconnect notice appears, instead of every save failing
	 * again with a retry hint that can never succeed.
	 *
	 * @since 2.1.0
	 *
	 * @param array  $conn  Connection row the failed decrypt ran against.
	 * @param string $field Connection field that failed to decrypt
	 *                      (`access_token`, `refresh_token`, `dpop_jwk`).
	 *                      The reauth stamp is guarded on this field's
	 *                      ciphertext so a concurrent worker that already
	 *                      repaired it (e.g. a refresh rewriting
	 *                      `access_token`) is left alone.
	 * @return \WP_Error `atmosphere_key_changed` when the stored
	 *                   fingerprint mismatches the current key,
	 *                   `atmosphere_decrypt` otherwise.
	 */
	public static function flag_decrypt_failure( array $conn, string $field ): \WP_Error {
		$stored = (string) ( $conn['key_fingerprint'] ?? '' );

		/*
		 * Only a well-formed stored fingerprint (32 hex chars, exactly
		 * what `Encryption::key_fingerprint()` writes) is authoritative
		 * for the "key changed" diagnosis. A mangled row proves only
		 * that the row is corrupt, so it falls back to the generic
		 * classification below — like a pre-fingerprint row.
		 */
		$key_changed = \preg_match( '/^[0-9a-f]{32}$/', $stored )
			&& ! \hash_equals( Encryption::key_fingerprint(), $stored );

		self::mark_needs_reauth(
			$conn,
			$field,
			$key_changed ? self::REAUTH_REASON_KEY_CHANGED : self::REAUTH_REASON_DECRYPT_FAILED
		);

		if ( $key_changed ) {
			return new \WP_Error(
				'atmosphere_key_changed',
				\__( 'Your site’s security keys have changed, so the saved ATmosphere login can no longer be read. Reconnect your ATmosphere account to resume sharing.', 'atmosphere' )
			);
		}

		return new \WP_Error(
			'atmosphere_decrypt',
			\__( 'The saved ATmosphere login could not be read. Reconnect your ATmosphere account to resume sharing.', 'atmosphere' )
		);
	}

	/**
	 * Whether the stored row still holds the ciphertext the caller read,
	 * i.e. no disconnect or reconnect landed mid-flight. Libsodium
	 * re-encrypts with a fresh nonce on every write, so any
	 * re-encryption of the compared field fails the comparison. Other
	 * fields may change without failing it — the failure recording at
	 * the `refresh()` boundary depends on that, because
	 * `mark_needs_reauth()` rewrites the row (keeping the token
	 * ciphertext) before the failure is recorded.
	 *
	 * @since 2.3.0
	 *
	 * @param array  $conn    Connection as read by the caller.
	 * @param array  $current Connection as stored now.
	 * @param string $field   Ciphertext field to compare.
	 * @return bool
	 */
	private static function connection_row_matches( array $conn, array $current, string $field ): bool {
		return ! empty( $conn[ $field ] )
			&& ! empty( $current[ $field ] )
			&& \hash_equals( (string) $conn[ $field ], (string) $current[ $field ] );
	}

	/**
	 * Change the stored connection without losing a concurrent write.
	 *
	 * `get_option()` followed by `update_option()` is a read-modify-write:
	 * a token rotation, disconnect or reconnect landing in between is
	 * silently overwritten, and an overwritten refresh token ends the
	 * session on its next use. This reads the raw row, applies `$change`
	 * and writes back only if the row still holds exactly what was read,
	 * starting over with the new row otherwise.
	 *
	 * A missing row stays missing; `$change` is not called for it.
	 *
	 * @since 2.4.1
	 *
	 * @param callable $change Receives the stored row and returns the row
	 *                         to store, an empty array to delete it, or
	 *                         null to leave it alone.
	 * @return array|null The row as it was before the change, or null
	 *                    when nothing was written.
	 */
	public static function update_connection( callable $change ): ?array {
		global $wpdb;

		/*
		 * Every lost round means another write landed in between, so a
		 * handful is plenty; the bound only keeps a runaway writer from
		 * pinning this request.
		 */
		for ( $attempt = 0; $attempt < 10; $attempt++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$raw = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
					'atmosphere_connection'
				)
			);

			if ( null === $raw ) {
				return null;
			}

			$current = \maybe_unserialize( $raw );
			if ( ! \is_array( $current ) ) {
				$current = array();
			}

			$next = $change( $current );
			if ( null === $next ) {
				return null;
			}

			if ( array() === $next ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$written = $wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
						'atmosphere_connection',
						$raw
					)
				);
			} else {
				$value = \maybe_serialize( $next );

				// MySQL reports an unchanged row as zero affected rows.
				if ( $value === $raw ) {
					return $current;
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$written = $wpdb->query(
					$wpdb->prepare(
						"UPDATE {$wpdb->options} SET option_value = %s, autoload = 'off' WHERE option_name = %s AND option_value = %s",
						$value,
						'atmosphere_connection',
						$raw
					)
				);
			}

			if ( 1 === (int) $written ) {
				self::invalidate_lock_option_cache( 'atmosphere_connection' );
				return $current;
			}
		}

		return null;
	}

	/**
	 * The recorded refresh history, tolerating a corrupted row.
	 *
	 * @since 2.3.0
	 *
	 * @return array
	 */
	public static function refresh_status(): array {
		$status = \get_option( self::REFRESH_STATUS_OPTION, array() );

		if ( ! \is_array( $status ) ) {
			return array();
		}

		/*
		 * Member types are enforced here too, so every reader inherits
		 * the corruption tolerance: a non-numeric timestamp would render
		 * as a 1970 delta and a non-string error would fatal the Site
		 * Health screen, the one place a broken site's admin is sent.
		 */
		foreach ( array( 'last_success', 'last_failure' ) as $key ) {
			if ( isset( $status[ $key ] ) && ( ! \is_numeric( $status[ $key ] ) || (int) $status[ $key ] <= 0 ) ) {
				unset( $status[ $key ] );
			}
		}

		if ( isset( $status['last_error'] ) && ! \is_string( $status['last_error'] ) ) {
			unset( $status['last_error'] );
		}

		return $status;
	}

	/**
	 * Merge fields into the refresh history.
	 *
	 * @since 2.3.0
	 *
	 * @param array $fields Fields to stamp.
	 */
	private static function update_refresh_status( array $fields ): void {
		\update_option( self::REFRESH_STATUS_OPTION, \array_merge( self::refresh_status(), $fields ), false );
	}

	/**
	 * Identify a session by its refresh-token ciphertext without storing it.
	 *
	 * The hold is written after the row check and the two are not atomic;
	 * a reconnect landing in between would otherwise inherit the hold.
	 *
	 * @param array $conn Connection row.
	 * @return string
	 */
	private static function session_fingerprint( array $conn ): string {
		return \hash( 'sha256', (string) ( $conn['refresh_token'] ?? '' ) );
	}

	/**
	 * Record that a refresh attempt succeeded.
	 *
	 * The previous failure is kept rather than cleared: a session that
	 * recovers after one rejected attempt is a different story from one
	 * that never failed, and the difference matters when reading a
	 * support report weeks later.
	 *
	 * @since 2.3.0
	 */
	private static function record_refresh_success(): void {
		\delete_transient( self::REFRESH_HOLD_TRANSIENT );
		self::update_refresh_status( array( 'last_success' => \time() ) );
	}

	/**
	 * Record why a refresh attempt failed.
	 *
	 * @since 2.3.0
	 *
	 * @param string $error Auth-server error code, or a transport error code.
	 * @param array  $conn  Connection as read by the caller (required, so no
	 *                      call site can silently skip the session check); a
	 *                      failure belonging to a session that ended
	 *                      mid-flight is dropped.
	 * @param string $detail Optional. The transport error message, stored
	 *                       after the code. Default ''.
	 */
	private static function record_refresh_failure( string $error, array $conn, string $detail = '' ): void {
		self::invalidate_lock_option_cache( 'atmosphere_connection' );
		$current = \get_option( 'atmosphere_connection', array() );

		/*
		 * A worker can still be in flight when the operator disconnects
		 * or reconnects, and both of those clear this option on purpose.
		 * Writing the dead session's failure afterwards would resurrect
		 * the row and date-stamp a brand-new connection with the old
		 * account's error. Same ciphertext comparison the token write
		 * uses — see {@see self::connection_row_matches()}.
		 */
		if ( ! \is_array( $current ) || empty( $current ) ) {
			return;
		}

		/*
		 * Symmetric session check: exactly one side holding a token
		 * means the session changed mid-flight and the failure belongs
		 * to the dead one; both sides token-less is the same malformed
		 * row the failure describes, so it is kept.
		 */
		if ( empty( $conn['refresh_token'] ) !== empty( $current['refresh_token'] ) ) {
			return;
		}

		if ( ! empty( $conn['refresh_token'] ) && ! self::connection_row_matches( $conn, $current, 'refresh_token' ) ) {
			return;
		}

		/*
		 * The code comes from a remote server and is rendered into the
		 * Site Health panel that people paste into public threads, so it
		 * is stripped of markup and bounded. Real OAuth error codes are
		 * short; anything longer is noise or an attempt to use the panel
		 * as a canvas.
		 */
		$error = truncate_graphemes( \sanitize_text_field( $error ), 64 );

		/*
		 * The transport message comes from the site's own HTTP library,
		 * but it is bounded the same way. A cURL message fits in 200.
		 */
		$detail = truncate_graphemes( \sanitize_text_field( $detail ), 200 );
		if ( '' !== $detail ) {
			$error .= ': ' . $detail;
		}

		/*
		 * A row that fails on every API-touching request (a token-less
		 * connection that never flags `needs_reauth`) must not turn the
		 * history into one options UPDATE per request. The same error
		 * within a short window adds nothing a support thread needs.
		 */
		$status = self::refresh_status();
		if ( ( $status['last_error'] ?? null ) === $error
			&& ! empty( $status['last_failure'] )
			&& \time() - (int) $status['last_failure'] < 5 * MINUTE_IN_SECONDS
		) {
			return;
		}

		debug_log( 'token refresh failed: ' . $error );

		self::update_refresh_status(
			array(
				'last_failure' => \time(),
				'last_error'   => $error,
			)
		);
	}

	/**
	 * Stamp `needs_reauth` on the stored connection, guarded against a
	 * concurrent disconnect or reconnect.
	 *
	 * Re-reads the row and only writes when it still holds the same
	 * token ciphertext the caller read. Two races close here:
	 *
	 *   - Admin disconnected mid-flight: the row is gone and the
	 *     ciphertext check below fails.
	 *   - Admin disconnected + reconnected to a different account
	 *     mid-flight: the row exists but the ciphertext is different
	 *     (libsodium re-encrypts with a fresh nonce). Stamping
	 *     `needs_reauth` on the NEW account because the OLD account's
	 *     credentials failed would be wrong.
	 *
	 * @param array  $conn   Connection as read by the caller.
	 * @param string $field  Ciphertext field the guard compares — the one
	 *                       the caller's failure was observed on, so a
	 *                       concurrent worker that already rewrote it
	 *                       doesn't get its repair wiped.
	 * @param string $reason Optional machine-readable marker stored as
	 *                       `reauth_reason` so the admin notice can
	 *                       explain the failure (e.g. `key_changed`).
	 *                       An empty reason clears any stale marker, so
	 *                       a later session-expiry stamp is not
	 *                       explained with an earlier failure's cause.
	 */
	private static function mark_needs_reauth( array $conn, string $field, string $reason = '' ): void {
		$before = self::update_connection(
			static function ( array $current ) use ( $conn, $field, $reason ): ?array {
				if ( ! self::connection_row_matches( $conn, $current, $field ) ) {
					return null;
				}

				$current['needs_reauth'] = true;
				$current['access_token'] = '';
				unset( $current['expires_at'] );

				if ( '' !== $reason ) {
					$current['reauth_reason'] = $reason;
				} else {
					unset( $current['reauth_reason'] );
				}

				return $current;
			}
		);

		if ( null === $before ) {
			return;
		}

		/*
		 * Fire the lifecycle action only on the first transition into the
		 * reauth-required state, not on every repeated mark (this method is
		 * idempotent and can be reached by several failure paths).
		 */
		if ( empty( $before['needs_reauth'] ) ) {
			/**
			 * Fires when the connection first enters a reauth-required state.
			 *
			 * A permanent OAuth failure (rejected/expired refresh token, a
			 * changed encryption key, ...) has left the stored token unusable:
			 * the account stays on file but publishing and sync short-circuit
			 * until the user reconnects. Lets a host plugin surface its own
			 * reconnect prompt without polling {@see \Atmosphere\needs_reauth()}.
			 * Fires once per transition, not on every repeated mark.
			 *
			 * @since 2.1.0
			 *
			 * @param string $did    The affected account's DID, or '' if unknown.
			 * @param string $reason Machine-readable reauth reason (e.g. 'refresh_token', 'key_changed'), or '' if unspecified.
			 */
			\do_action( 'atmosphere_reauth_required', (string) ( $before['did'] ?? '' ), $reason );
		}
	}

	/**
	 * Acquire the refresh-in-progress lock. Returns true if this caller
	 * now owns the lock; false if another request already holds a
	 * non-expired lock.
	 *
	 * Atomicity comes from the `UNIQUE` index on `wp_options.option_name`:
	 * `INSERT IGNORE` will succeed for exactly one concurrent caller and
	 * silently no-op for the rest. The stored value is the expiry
	 * timestamp; if a holder crashes mid-refresh, the next caller reads
	 * a past expiry and atomically steals the row via a `UPDATE ... WHERE
	 * option_value = $previous` compare-and-swap.
	 *
	 * Direct `$wpdb` queries are used (rather than `add_option`) because
	 * `add_option` is itself a check-then-INSERT and is not safe under
	 * concurrent acquisition. The options cache is invalidated by hand
	 * on every write so a subsequent `get_option` lookup elsewhere in
	 * the codebase does not return a cached value.
	 *
	 * Note: re-locking by the same caller returns false. The lock has
	 * no notion of owner identity; pair every successful `lock()` with
	 * a matching `unlock()` in a `try`/`finally`.
	 *
	 * @return bool
	 */
	public static function lock(): bool {
		global $wpdb;

		$key        = self::REFRESH_LOCK_OPTION;
		$now        = \time();
		$expires_at = $now + self::REFRESH_LOCK_TTL;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)",
				$key,
				(string) $expires_at,
				'no'
			)
		);

		if ( 1 === (int) $inserted ) {
			self::invalidate_lock_option_cache( $key );
			self::$lock_expires_at = $expires_at;
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
				$key
			)
		);

		if ( $existing > 0 && $now < $existing ) {
			return false;
		}

		/*
		 * Compare-and-swap: only steal the lock if the row still holds
		 * the timestamp we just read. If a third caller stole the row
		 * between the SELECT and this UPDATE, the WHERE clause filters
		 * us out and we report failure.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$stolen = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				(string) $expires_at,
				$key,
				(string) $existing
			)
		);

		if ( 1 === (int) $stolen ) {
			self::invalidate_lock_option_cache( $key );
			self::$lock_expires_at = $expires_at;
			return true;
		}

		return false;
	}

	/**
	 * Release the refresh-in-progress lock.
	 *
	 * Safe to call unconditionally — a missing row is a no-op. A process
	 * that took the lock releases only its own: once its lock expired and
	 * another worker took over, the row holds a different expiry and stays.
	 */
	public static function unlock(): void {
		global $wpdb;

		$where = array( 'option_name' => self::REFRESH_LOCK_OPTION );
		if ( self::$lock_expires_at ) {
			$where['option_value'] = (string) self::$lock_expires_at;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->options, $where );
		self::$lock_expires_at = 0;
		self::invalidate_lock_option_cache( self::REFRESH_LOCK_OPTION );
	}

	/**
	 * Whether the refresh lock is currently held by any caller.
	 *
	 * Returns false when the lock row is absent or its stored expiry is
	 * in the past — both states indicate the next {@see self::lock()}
	 * call would succeed. Useful for diagnostics and for tests; the
	 * production refresh path uses {@see self::lock()}'s return value
	 * directly to avoid a redundant SELECT.
	 *
	 * @return bool
	 */
	public static function locked(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$value = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
				self::REFRESH_LOCK_OPTION
			)
		);

		if ( null === $value ) {
			return false;
		}

		return \time() < (int) $value;
	}

	/**
	 * Invalidate the WP options cache for the lock row so a later
	 * `get_option` call does not see a stale value written by the
	 * direct `$wpdb` queries above.
	 *
	 * Also used before every read of `atmosphere_connection` that must
	 * see another process's write. The row is not autoloaded, so the
	 * first `get_option()` caches it for the rest of the request, and
	 * a waiter or a long cron/CLI run would otherwise keep the copy it
	 * loaded first (a rotated refresh token included). A row from before
	 * autoload was switched off lives in `alloptions` instead, so that
	 * cache goes too until the next write flips the row.
	 *
	 * @param string $key Option name.
	 */
	private static function invalidate_lock_option_cache( string $key ): void {
		\wp_cache_delete( $key, 'options' );
		\wp_cache_delete( 'notoptions', 'options' );

		if ( isset( \wp_load_alloptions()[ $key ] ) ) {
			\wp_cache_delete( 'alloptions', 'options' );
		}
	}

	/**
	 * Poll the connection option waiting for the concurrent refresh
	 * holder to write a fresh access token (or to flip
	 * `needs_reauth` on a permanent failure).
	 *
	 * The deadline matches `REFRESH_LOCK_TTL` (90s) rather than a
	 * conservative few-seconds wait. The previous 5-second budget
	 * was shorter than the realistic worst case — two sequential
	 * `wp_safe_remote_post` calls at `REFRESH_TIMEOUT` on the
	 * `use_dpop_nonce` retry path plus encryption overhead — which
	 * meant single-shot publish / comment cron events that arrived
	 * mid-refresh would silently drop their content even though the
	 * holder was about to land a fresh token. Aligning with the
	 * lock TTL guarantees we either see the holder's result or
	 * conclude the holder crashed (lock will be reclaimable on the
	 * next call).
	 *
	 * Returns `true` when the stored token has been rotated and is
	 * safe to use, or a `WP_Error` when the holder either flipped
	 * `needs_reauth` (permanent failure) or did not finish in time.
	 * Used by {@see self::access_token()} so that a publish or
	 * comment cron event does not get silently dropped when it
	 * arrives mid-refresh.
	 *
	 * `$current_access_token_ciphertext` lets callers in the API
	 * 401-recovery path require the access-token ciphertext to
	 * *differ* from a known-stale snapshot before declaring the
	 * wait done. The default behaviour (empty string) trusts the
	 * `expires_at` window alone — fine for the `access_token()`
	 * caller, which only waits when `expires_at` was within 5
	 * minutes of now. For a 401 from the PDS, `expires_at` may
	 * still be in the future (the auth server invalidated the jti
	 * without the local clock catching up), so the ciphertext
	 * snapshot is the only reliable "token has actually rotated"
	 * signal.
	 *
	 * @param string $current_access_token_ciphertext Snapshot of
	 *               `atmosphere_connection['access_token']` taken
	 *               BEFORE the failed request whose retry is
	 *               waiting on a fresh token. Empty string disables
	 *               the ciphertext-change requirement.
	 * @return true|\WP_Error
	 */
	public static function wait_for_token_refresh( string $current_access_token_ciphertext = '' ): true|\WP_Error {
		$deadline = \microtime( true ) + (float) self::REFRESH_LOCK_TTL;

		while ( \microtime( true ) < $deadline ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			\usleep( 100000 );

			self::invalidate_lock_option_cache( 'atmosphere_connection' );
			$conn = \get_option( 'atmosphere_connection', array() );

			if ( ! empty( $conn['needs_reauth'] ) ) {
				return new \WP_Error(
					'atmosphere_needs_reauth',
					\__( 'Your ATmosphere session has expired. Reconnect to resume publishing.', 'atmosphere' )
				);
			}

			if ( ! empty( $conn['access_token'] )
				&& ! empty( $conn['expires_at'] )
				&& $conn['expires_at'] > \time() + 300
				&& ( '' === $current_access_token_ciphertext
					|| ( $conn['access_token'] ?? '' ) !== $current_access_token_ciphertext )
			) {
				return true;
			}
		}

		return new \WP_Error(
			'atmosphere_refresh_locked',
			\__( 'Token refresh did not complete in time.', 'atmosphere' )
		);
	}

	/**
	 * Get a usable access token, refreshing if close to expiry.
	 *
	 * @return string|\WP_Error
	 */
	public static function access_token(): string|\WP_Error {
		self::invalidate_lock_option_cache( 'atmosphere_connection' );
		$conn = \get_option( 'atmosphere_connection', array() );

		if ( ! empty( $conn['needs_reauth'] ) ) {
			return new \WP_Error(
				'atmosphere_needs_reauth',
				\__( 'Your ATmosphere session has expired. Reconnect to resume publishing.', 'atmosphere' )
			);
		}

		if ( empty( $conn['access_token'] ) ) {
			return new \WP_Error( 'atmosphere_not_connected', \__( 'Your site is not connected to the ATmosphere.', 'atmosphere' ) );
		}

		// Refresh if expiring within 5 minutes.
		if ( ! empty( $conn['expires_at'] ) && $conn['expires_at'] < \time() + 300 ) {
			$result = self::refresh();

			if ( \is_wp_error( $result ) ) {
				/*
				 * Another caller is refreshing right now. Wait briefly
				 * for them to finish before failing the publish/comment
				 * cron event we are part of: those events are consumed
				 * on dispatch and not retried, so propagating the
				 * `atmosphere_refresh_locked` error would silently drop
				 * the post or comment even though the other caller is
				 * about to rotate the token.
				 */
				if ( 'atmosphere_refresh_locked' === $result->get_error_code() ) {
					$waited = self::wait_for_token_refresh();

					if ( \is_wp_error( $waited ) ) {
						return $waited;
					}
				} else {
					return $result;
				}
			}

			$conn = \get_option( 'atmosphere_connection', array() );
		}

		return self::decrypt_field( $conn, 'access_token' );
	}

	/**
	 * Disconnect: remove stored credentials and clear queued cron events.
	 *
	 * Drops `atmosphere_connection` (the OAuth session) but deliberately
	 * preserves `atmosphere_identity`. Identity holds the DID, handle, and
	 * PDS endpoint that drive the bidirectional verification headers
	 * (`/.well-known/atproto-did` and the publication link tag). Sites that
	 * adopted a custom domain handle (e.g. `example.com` instead of
	 * `alice.bsky.social`) depend on that route to resolve their handle
	 * back to a DID during reconnect — wiping identity here breaks the
	 * chain: `Resolver::handle_to_did()` then 404s on both DNS TXT and the
	 * HTTPS well-known, and the user is locked out of reconnecting with
	 * their domain handle. The split between identity and credentials was
	 * introduced precisely so a failed token refresh would not break this
	 * route (see `get_identity()`); explicit disconnect must honor the
	 * same invariant. A reconnect overwrites identity in place; sites that
	 * truly want to forget the DID should clear `atmosphere_identity`
	 * separately.
	 *
	 * Queued events (`atmosphere_delete_records`,
	 * `atmosphere_delete_comment_record`) issue applyWrites without a
	 * connection check, so a disconnect→reconnect-to-different-account
	 * cycle would otherwise fire deletes against the new account's repo.
	 * Mirrors the cleanup performed on plugin deactivate / uninstall.
	 *
	 * Best-effort revokes the refresh token at the auth server (RFC 7009)
	 * so a leaked refresh token stops working server-side even though
	 * disconnect already removed it locally. The revocation POST is
	 * deferred to a single-shot WP-Cron event scheduled AFTER
	 * `clear_scheduled_hooks()` runs (so the helper does not clear the
	 * very event we just queued), keeping the admin click responsive:
	 * a slow or unreachable auth server otherwise blocks disconnect
	 * for up to ~20 seconds (two synchronous 10-second POSTs).
	 */
	public static function disconnect(): void {
		/*
		 * Mark the disconnect as operator-initiated BEFORE wiping the
		 * connection row so the admin reauth notice's copy swap is
		 * race-free. With the marker set first, any concurrent admin
		 * request that loads `Admin::maybe_render_reauth_notice()` while
		 * this method is in-flight sees either: (a) a live connection
		 * (needs_reauth false, notice silent), or (b) a missing
		 * connection AND a set marker (the "disconnected" copy renders).
		 * Reversing the order would expose a narrow window where the
		 * connection is gone but the marker is not yet present — the
		 * gate would fall through to the misleading "session has
		 * expired" wording the marker exists to suppress. Set with
		 * `autoload = false` because the value is only consulted by the
		 * admin notice (single per-request read after a needs_reauth
		 * gate), so paying for it on every page-load is wasteful.
		 *
		 * Stamped with `\time()` so a future caller could expire stale
		 * markers (e.g. after N days); the notice gate itself only
		 * reads truthiness. Cleared on the next successful
		 * authorization (see `handle_callback()`).
		 */
		\update_option( self::DISCONNECTED_OPTION, \time(), false );

		/*
		 * Deleted as one compare-and-swap, so the token revoked below is
		 * the one that was stored at the moment of deletion, not one a
		 * concurrent refresh already rotated away.
		 */
		$conn = self::update_connection(
			static function (): array {
				return array();
			}
		) ?? array();

		\delete_option( self::REFRESH_LOCK_OPTION );

		/*
		 * The refresh history described the session that just ended.
		 * Keeping it would date-stamp a reconnected account with the
		 * previous one's last failure.
		 */
		\delete_option( self::REFRESH_STATUS_OPTION );
		\delete_transient( self::REFRESH_HOLD_TRANSIENT );

		/*
		 * Sweep a stale option from 1.0.0 installs. `atmosphere_publication_uri`
		 * was cached state that nothing in production ever read — the
		 * well-known endpoint and the Document transformer's `site`
		 * reference both derive the publication URI on demand from
		 * `get_did()` + the publication TID. Drop the row so it does
		 * not linger on disconnected installs. `atmosphere_publication_tid`
		 * stays put because that TID is the stable site-level
		 * identifier that survives reconnects to the same account.
		 */
		\delete_option( 'atmosphere_publication_uri' );

		clear_scheduled_hooks();

		self::schedule_revocation( $conn, (string) ( $conn['refresh_token'] ?? '' ) );

		/**
		 * Fires after the AT Protocol connection is torn down.
		 *
		 * The local connection has been wiped (token revocation, if any, is
		 * queued separately). Counterpart to {@see 'atmosphere_connected'}: lets
		 * a host plugin drop its own connection-derived state without polling.
		 *
		 * @since 2.1.0
		 *
		 * @param string $did The DID of the account that was disconnected, or '' if unknown.
		 */
		\do_action( 'atmosphere_disconnected', (string) ( $conn['did'] ?? '' ) );
	}

	/**
	 * Queue the revocation of a refresh token the site will never use again.
	 *
	 * The encrypted ciphertexts are passed directly to the cron worker so
	 * it can decrypt them later without re-reading `atmosphere_connection`,
	 * which by then is gone or belongs to another session.
	 *
	 * The auth-server issuer URL rides along with the revocation endpoint.
	 * The cron worker binds the two at use time: if a tampered or
	 * backup-restored `atmosphere_connection` row pointed
	 * `revocation_endpoint` at an attacker host, the refresh token would
	 * otherwise be POSTed to that host even though `is_safe_https_url()`
	 * would not block it (the check only confirms HTTPS + safe host, not
	 * the issuer-binding). Including the issuer lets the worker reject
	 * endpoint↔issuer mismatches before the decryption step.
	 *
	 * The session's own client_id rides along too: the token was minted
	 * for that client, and a confidential session has to authenticate the
	 * revocation as it. Empty means a legacy public-client session.
	 *
	 * @since 2.4.1
	 *
	 * @param array  $conn               Connection the token belongs to.
	 * @param string $refresh_ciphertext Encrypted refresh token to revoke.
	 */
	private static function schedule_revocation( array $conn, string $refresh_ciphertext ): void {
		if ( '' === $refresh_ciphertext
			|| empty( $conn['dpop_jwk'] )
			|| empty( $conn['revocation_endpoint'] )
			|| empty( $conn['auth_server'] )
		) {
			return;
		}

		\wp_schedule_single_event(
			\time(),
			'atmosphere_revoke_refresh_token',
			array(
				$refresh_ciphertext,
				(string) $conn['dpop_jwk'],
				(string) $conn['revocation_endpoint'],
				(string) $conn['auth_server'],
				(string) ( $conn['client_id'] ?? '' ),
			)
		);
	}

	/**
	 * Best-effort revoke a refresh token at the auth server.
	 *
	 * Invoked by the `atmosphere_revoke_refresh_token` cron hook from
	 * `disconnect()`. Decrypts the ciphertexts the caller captured
	 * before the local state was wiped, and POSTs the token to the
	 * auth server's `revocation_endpoint` per RFC 7009. AT Protocol
	 * auth servers require DPoP-bound revocation, so the request
	 * carries a DPoP proof and retries once on `use_dpop_nonce`
	 * exactly like `refresh()` does. Any failure path returns
	 * silently after logging — disconnect already succeeded locally
	 * by the time this fires.
	 *
	 * @param string $refresh_token_ciphertext Encrypted refresh token
	 *                                         captured at disconnect.
	 * @param string $dpop_jwk_ciphertext      Encrypted DPoP JWK.
	 * @param string $revocation_endpoint      Auth server revocation URL.
	 * @param string $auth_server_issuer       Auth server issuer URL the
	 *                                         revocation endpoint must
	 *                                         share an origin with.
	 * @param string $client_id                Client the session was minted
	 *                                         for. Empty for a legacy
	 *                                         public-client session, and for
	 *                                         events queued before this
	 *                                         argument existed.
	 */
	public static function revoke_refresh_token(
		string $refresh_token_ciphertext,
		string $dpop_jwk_ciphertext,
		string $revocation_endpoint,
		string $auth_server_issuer = '',
		string $client_id = ''
	): void {
		if ( '' === $revocation_endpoint ) {
			return;
		}

		/*
		 * Validate at call time, not just at the resolver during
		 * connect. The stored option may have been imported from a
		 * backup, restored from a migration tool, or filtered by a
		 * misbehaving plugin since the connection was minted. POSTing
		 * a refresh token to a non-HTTPS or otherwise-unsafe URL on
		 * disconnect would leak it to whoever controls that endpoint.
		 */
		if ( ! Resolver::is_safe_https_url( $revocation_endpoint ) ) {
			return;
		}

		/*
		 * Bind the revocation endpoint to the auth-server issuer
		 * origin. `is_safe_https_url()` above confirms the URL is
		 * well-formed HTTPS to a non-private host, but says nothing
		 * about which host. A tampered `atmosphere_connection` row
		 * could have swapped `revocation_endpoint` for
		 * `https://attacker.example/collect` between connect and
		 * disconnect; without this check the cron worker would
		 * happily POST the decrypted refresh token there.
		 *
		 * The comparison is scheme + host + port (origin in the RFC
		 * 6454 sense). The auth-server is always HTTPS (the resolver
		 * already enforces that), so in practice this comes down to
		 * matching the host plus an explicit port if either side
		 * declares one. Missing ports normalise to the HTTPS default
		 * (443) so `auth.example.com` and `auth.example.com:443`
		 * compare equal.
		 */
		if ( '' !== $auth_server_issuer ) {
			$revoke_host = $revocation_endpoint ? \wp_parse_url( $revocation_endpoint, PHP_URL_HOST ) : '';
			$issuer_host = \wp_parse_url( $auth_server_issuer, PHP_URL_HOST );
			$revoke_port = \wp_parse_url( $revocation_endpoint, PHP_URL_PORT );
			$issuer_port = \wp_parse_url( $auth_server_issuer, PHP_URL_PORT );

			if ( ! \is_string( $revoke_host )
				|| ! \is_string( $issuer_host )
				|| '' === $revoke_host
				|| \strtolower( $revoke_host ) !== \strtolower( $issuer_host )
				|| ( $revoke_port ?? 443 ) !== ( $issuer_port ?? 443 )
			) {
				return;
			}
		}

		if ( '' === $refresh_token_ciphertext || '' === $dpop_jwk_ciphertext ) {
			return;
		}

		$refresh_token = Encryption::decrypt( $refresh_token_ciphertext );
		$dpop_jwk_json = Encryption::decrypt( $dpop_jwk_ciphertext );
		if ( false === $refresh_token || false === $dpop_jwk_json ) {
			return;
		}

		$dpop_jwk = \json_decode( $dpop_jwk_json, true );
		if ( ! \is_array( $dpop_jwk ) ) {
			return;
		}

		/*
		 * Revoke as the client the token belongs to. RFC 7009 defers
		 * client authentication to RFC 6749, so a confidential session
		 * signs the request; a legacy session revokes as the public client.
		 */
		$confidential = '' !== $client_id;

		// Same call-time distrust as the endpoint above: the row may have been restored or tampered with.
		if ( $confidential && ! Resolver::is_safe_https_url( $client_id ) ) {
			return;
		}

		$body = array(
			'token'           => $refresh_token,
			'token_type_hint' => 'refresh_token',
			'client_id'       => $confidential ? $client_id : self::legacy_client_id(),
		);

		if ( $confidential ) {
			$body = Client_Authentication::sign_request( $body, $auth_server_issuer );
			if ( \is_wp_error( $body ) ) {
				debug_log( \sprintf( 'refresh-token revocation skipped: %s', $body->get_error_message() ) );
				return;
			}
		}

		$dpop_proof = DPoP::create_proof( $dpop_jwk, 'POST', $revocation_endpoint );
		if ( false === $dpop_proof ) {
			return;
		}

		$response = \wp_safe_remote_post(
			$revocation_endpoint,
			array(
				'headers'     => array(
					'Content-Type' => 'application/x-www-form-urlencoded',
					'DPoP'         => $dpop_proof,
				),
				'body'        => $body,
				'timeout'     => 10,
				'redirection' => 0,
			)
		);

		if ( \is_wp_error( $response ) ) {
			debug_log(
				\sprintf(
					'refresh-token revocation failed: %s',
					$response->get_error_message()
				)
			);
			return;
		}

		$nonce = \wp_remote_retrieve_header( $response, 'dpop-nonce' );
		if ( $nonce ) {
			DPoP::persist_nonce( $dpop_jwk, $revocation_endpoint, $nonce );
		}

		$status = \wp_remote_retrieve_response_code( $response );
		$data   = \json_decode( \wp_remote_retrieve_body( $response ), true );
		if ( ! \is_array( $data ) ) {
			$data = array();
		}

		if ( \in_array( $status, array( 400, 401 ), true )
			&& ( $data['error'] ?? '' ) === 'use_dpop_nonce'
			&& $nonce
		) {
			$dpop_proof = DPoP::create_proof( $dpop_jwk, 'POST', $revocation_endpoint, $nonce );
			if ( false === $dpop_proof ) {
				return;
			}

			if ( $confidential ) {
				$body = Client_Authentication::sign_request( $body, $auth_server_issuer );
				if ( \is_wp_error( $body ) ) {
					debug_log( \sprintf( 'refresh-token revocation retry skipped: %s', $body->get_error_message() ) );
					return;
				}
			}

			$response = \wp_safe_remote_post(
				$revocation_endpoint,
				array(
					'headers'     => array(
						'Content-Type' => 'application/x-www-form-urlencoded',
						'DPoP'         => $dpop_proof,
					),
					'body'        => $body,
					'timeout'     => 10,
					'redirection' => 0,
				)
			);

			if ( \is_wp_error( $response ) ) {
				debug_log(
					\sprintf(
						'refresh-token revocation retry failed: %s',
						$response->get_error_message()
					)
				);
				return;
			}

			$nonce_retry = \wp_remote_retrieve_header( $response, 'dpop-nonce' );
			if ( $nonce_retry ) {
				DPoP::persist_nonce( $dpop_jwk, $revocation_endpoint, $nonce_retry );
			}

			$status = \wp_remote_retrieve_response_code( $response );
		}

		/*
		 * RFC 7009 §2.2: revocation responses are 200 even when the
		 * token is unknown to the auth server. A 4xx/5xx generally
		 * indicates a misconfigured client or a server outage; either
		 * way disconnect proceeds.
		 */
		if ( ! is_success_status( $status ) ) {
			debug_log(
				\sprintf(
					'refresh-token revocation returned status %d',
					$status
				)
			);
		}
	}

	/**
	 * Maximum OAuth attempts (authorize + callback combined) per user
	 * inside a single rate-limit window.
	 *
	 * @var int
	 */
	private const RATE_LIMIT_MAX = 10;

	/**
	 * Rate-limit window in seconds.
	 *
	 * @var int
	 */
	private const RATE_LIMIT_WINDOW = 900;

	/**
	 * Explain a connect error in words the person connecting can act on.
	 *
	 * The settings page, the Connectors card and the callback notice all
	 * show what `authorize()` and `handle_callback()` return, so the
	 * wording is decided here once. The resolver and session messages name
	 * DIDs, PDS documents and OAuth state; they stay behind "Details:" for
	 * support threads. Errors not listed keep their message: the plugin's
	 * own rate limit, the DPoP key, a sign-in that could not be confirmed
	 * or was made with a different account, and PAR or token errors that
	 * carry the server's own text.
	 *
	 * Failures of the handle's verification file carry `source: handle`
	 * (see {@see Resolver::from_handle_host()}): that file sits on the
	 * handle's domain, often the person's own site, not on the account's
	 * server, so they get their own advice whatever their code.
	 *
	 * @param \WP_Error $error  The error from the flow.
	 * @param string    $handle The handle being connected, if known.
	 * @return \WP_Error Same code and data, with the explained message.
	 */
	private static function explain_connect_error( \WP_Error $error, string $handle = '' ): \WP_Error {
		$data = $error->get_error_data();

		if ( \is_array( $data ) && 'handle' === ( $data['source'] ?? '' ) ) {
			return self::explained_connect_error(
				$error,
				'atmosphere_upstream_rate_limited' === $error->get_error_code()
					? \sprintf(
						/* translators: %s: the handle entered to connect, without the leading @. */
						\__( 'The domain of @%s is busy. Please try again in a few minutes.', 'atmosphere' ),
						$handle
					)
					: \sprintf(
						/* translators: %s: the handle entered to connect, without the leading @. */
						\__( 'The domain of @%s did not answer as expected. Check the spelling. If you use your own domain as your handle, check that the domain is online and that no firewall or CDN blocks the request.', 'atmosphere' ),
						$handle
					)
			);
		}

		switch ( $error->get_error_code() ) {
			case 'atmosphere_invalid_handle':
				$message = \__( 'Enter your full Bluesky or ATmosphere handle, like name.bsky.social.', 'atmosphere' );
				break;

			case 'atmosphere_resolve_handle':
				$message = \sprintf(
					/* translators: %s: the handle entered to connect, without the leading @. */
					\__( 'No account was found for @%s. Check the spelling. If you use your own domain as your handle, check that its DNS record or verification file is still in place.', 'atmosphere' ),
					$handle
				);
				break;

			case 'atmosphere_invalid_did':
			case 'atmosphere_unsupported_did':
			case 'atmosphere_invalid_did_doc':
			case 'atmosphere_no_pds':
			case 'atmosphere_unsafe_pds':
			case 'atmosphere_no_auth_server':
			case 'atmosphere_unsafe_auth_server':
			case 'atmosphere_incomplete_auth_meta':
			case 'atmosphere_auth_meta_issuer_mismatch':
			case 'atmosphere_unsafe_token_endpoint':
			case 'atmosphere_unsafe_auth_endpoint':
			case 'atmosphere_unsafe_par_endpoint':
				$message = \__( 'Your account’s server sent an answer ATmosphere cannot use. If you run your own server, check its sign-in setup.', 'atmosphere' );
				break;

			// Any failed status, so a short outage lands here too: say to wait first.
			case 'atmosphere_upstream_error':
				$message = \__( 'Your account’s server did not answer as expected. Please try again in a few minutes. If you run your own server, check its sign-in setup.', 'atmosphere' );
				break;

			case 'atmosphere_upstream_rate_limited':
				$message = \__( 'Your account’s server is busy. Please try again in a few minutes.', 'atmosphere' );
				break;

			case 'atmosphere_client_authentication':
				$message = \__( 'Your site could not sign in to your account’s server. Please try again.', 'atmosphere' );
				break;

			case 'atmosphere_client_authentication_key':
				$message = \__( 'ATmosphere could not use its signing key. Disconnect and connect again to create a new one.', 'atmosphere' );
				break;

			case 'http_request_failed':
				$message = \__( 'Could not reach your account’s server. Please try again in a few minutes.', 'atmosphere' );
				break;

			case 'atmosphere_state':
			case 'atmosphere_expired':
			case 'atmosphere_session_malformed':
				$message = \__( 'The connection attempt expired or was started in another tab. Please connect again.', 'atmosphere' );
				break;

			case 'atmosphere_legacy_session':
			case 'atmosphere_decrypt':
				$message = \__( 'The connection attempt could no longer be read, for example after a plugin update or a change of the site’s security keys. Please connect again.', 'atmosphere' );
				break;

			default:
				return $error;
		}

		return self::explained_connect_error( $error, $message );
	}

	/**
	 * The error with its message explained, technical text kept as details.
	 *
	 * @param \WP_Error $error   The error from the flow.
	 * @param string    $message What went wrong, in plain words.
	 * @return \WP_Error Same code and data.
	 */
	private static function explained_connect_error( \WP_Error $error, string $message ): \WP_Error {
		return new \WP_Error(
			$error->get_error_code(),
			\sprintf(
				/* translators: 1: what went wrong, in plain words; 2: the technical error message. */
				\__( '%1$s Details: %2$s', 'atmosphere' ),
				$message,
				$error->get_error_message()
			),
			$error->get_error_data()
		);
	}

	/**
	 * Throttle OAuth start and callback per WordPress user.
	 *
	 * The admin-only capability gate keeps the surface narrow, but a
	 * compromised admin or a chain that survives the nonce check (a
	 * settings-screen XSS in another plugin, for example) could
	 * otherwise drive unbounded outbound requests to an attacker-chosen
	 * auth server via the handle field. The counter is cheap, scoped to
	 * the current user (or a shared `0` bucket for unauthenticated
	 * callers, which the admin nonce normally rejects anyway), and
	 * naturally resets when the window expires.
	 *
	 * @return true|\WP_Error
	 */
	private static function rate_limit_check(): true|\WP_Error {
		global $wpdb;

		/*
		 * Why direct $wpdb instead of the options API or a transient?
		 * The rate-limit semantics require atomicity: two concurrent
		 * callers at `attempts = N - 1` must not both pass the cap.
		 * None of the WordPress-idiomatic primitives give us that
		 * cross-process guarantee on a default install:
		 *
		 *   - `set_transient` / `get_transient` is a check-then-set
		 *     pair; the two callers above both `get` 9, both pass
		 *     the `>=` check, both `set` 10. The cap silently
		 *     doubles under contention.
		 *   - `add_option` does a preflight `SELECT` then an
		 *     `INSERT ... ON DUPLICATE KEY UPDATE`, so on the second
		 *     INSERT it overwrites the first caller's value rather
		 *     than failing — also not atomic for our purpose.
		 *   - `wp_cache_add` is atomic on installs with a persistent
		 *     object cache (Redis, Memcached) but degrades to a
		 *     per-request store on default WP, where it cannot see
		 *     a concurrent worker's bucket at all.
		 *
		 * `INSERT IGNORE` is atomic at the SQL layer because of the
		 * UNIQUE index on `wp_options.option_name`. Combined with
		 * the CAS-loop below (`UPDATE ... WHERE option_value = $previous`),
		 * the entire read-decide-write cycle becomes lock-free and
		 * cross-process correct. The bespoke SQL is the price of an
		 * actually-atomic counter; the per-user bucket holds two
		 * digits and an integer expiry, so the storage is cheap.
		 *
		 * The encoded value is `attempts|expires_at` so the whole
		 * bucket is a single packed payload the CAS can replace
		 * with one statement. Window expiry is encoded in the value
		 * itself (rather than relying on transient TTL) so stale
		 * windows reset themselves on the next CAS-iteration.
		 */
		$key        = \sprintf( '_atmosphere_oauth_rate_%d', \get_current_user_id() );
		$now        = \time();
		$expires_at = $now + self::RATE_LIMIT_WINDOW;

		/*
		 * First-in-window race: `INSERT IGNORE` is atomic on the
		 * `wp_options` UNIQUE index, so exactly one concurrent
		 * caller writes the initial `1|expires_at` row. Everyone
		 * else falls through to the CAS-loop below.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)",
				$key,
				'1|' . $expires_at,
				'no'
			)
		);

		if ( 1 === (int) $inserted ) {
			self::invalidate_lock_option_cache( $key );
			return true;
		}

		/*
		 * Row exists. Walk a bounded compare-and-swap loop: read the
		 * current packed value, decide what the next value should be
		 * (cap-reached / window-expired-reset / increment), then
		 * `UPDATE ... WHERE option_value = $previous`. The WHERE
		 * clause filters out anyone else who beat us between SELECT
		 * and UPDATE, so the loser retries on a fresh read. Five
		 * tries is more than enough under realistic contention; if
		 * we still cannot land an update, fail closed so the
		 * caller backs off rather than passing in a torn state.
		 */
		for ( $i = 0; $i < 5; $i++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$current = (string) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
					$key
				)
			);

			$parts            = \explode( '|', $current, 2 );
			$current_attempts = (int) ( $parts[0] ?? 0 );
			$current_expiry   = (int) ( $parts[1] ?? 0 );

			if ( $now >= $current_expiry ) {
				// Window has expired; reset to 1 attempt in a fresh window.
				$next = '1|' . ( $now + self::RATE_LIMIT_WINDOW );
			} elseif ( $current_attempts >= self::RATE_LIMIT_MAX ) {
				return new \WP_Error(
					'atmosphere_rate_limited',
					\__( 'Too many connection attempts. Please wait a few minutes and try again.', 'atmosphere' )
				);
			} else {
				$next = ( $current_attempts + 1 ) . '|' . $current_expiry;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$updated = (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
					$next,
					$key,
					$current
				)
			);

			if ( 1 === $updated ) {
				self::invalidate_lock_option_cache( $key );
				return true;
			}
		}

		return new \WP_Error(
			'atmosphere_rate_limited',
			\__( 'Too many connection attempts. Please wait a few minutes and try again.', 'atmosphere' )
		);
	}

	/**
	 * Generate a PKCE code verifier.
	 *
	 * @return string
	 */
	private static function generate_verifier(): string {
		return \rtrim( \strtr( \base64_encode( \random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Generate a PKCE S256 code challenge.
	 *
	 * @param string $verifier Code verifier.
	 * @return string
	 */
	private static function generate_challenge( string $verifier ): string {
		return \rtrim( \strtr( \base64_encode( \hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}
}
