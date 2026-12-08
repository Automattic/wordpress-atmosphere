<?php
/**
 * AT Protocol identity & service resolution.
 *
 * Walks the chain: Handle → DID → DID Document → PDS → Auth Server,
 * exactly as specified by the atproto OAuth specification.
 *
 * @package Atmosphere
 */

namespace Atmosphere\OAuth;

\defined( 'ABSPATH' ) || exit;

use function Atmosphere\is_success_status;

/**
 * Resolver for AT Protocol identities and services.
 */
class Resolver {

	/**
	 * Resolve a handle to a DID via DNS TXT or well-known fallback.
	 *
	 * @param string $handle AT Protocol handle (e.g. alice.bsky.social).
	 * @return string|\WP_Error DID string or error.
	 */
	public static function handle_to_did( string $handle ): string|\WP_Error {
		if ( ! self::is_valid_handle( $handle ) ) {
			return new \WP_Error(
				'atmosphere_invalid_handle',
				\__( 'Handle is not a valid DNS-style identifier.', 'atmosphere' )
			);
		}

		// Try DNS TXT first: _atproto.<handle>.
		$records = @\dns_get_record( '_atproto.' . $handle, DNS_TXT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( \is_array( $records ) ) {
			foreach ( $records as $record ) {
				if ( ! empty( $record['txt'] ) && \str_starts_with( $record['txt'], 'did=' ) ) {
					return \substr( $record['txt'], 4 );
				}
			}
		}

		// Fallback: HTTPS well-known.
		$response = \wp_safe_remote_get(
			'https://' . $handle . '/.well-known/atproto-did',
			array( 'timeout' => 10 )
		);

		if ( \is_wp_error( $response ) ) {
			return self::from_handle_host( $response );
		}

		/*
		 * This hop points at the user's own domain, so it is the one most
		 * likely to sit behind a CDN answering 503 or a WAF answering 429,
		 * and it is reached before plc.directory — without the gate a
		 * custom-domain user gets "could not resolve handle" for an outage.
		 *
		 * 404 is excluded on purpose: a host with no well-known file has
		 * simply not set up handle verification, which is a different
		 * problem from an upstream being down, and the existing
		 * `atmosphere_resolve_handle` message says so.
		 */
		if ( 404 !== (int) \wp_remote_retrieve_response_code( $response ) ) {
			$upstream_error = self::upstream_error( $response, \__( 'handle verification document', 'atmosphere' ) );

			if ( $upstream_error ) {
				return self::from_handle_host( $upstream_error );
			}
		}

		$body = \trim( \wp_remote_retrieve_body( $response ) );

		if ( \str_starts_with( $body, 'did:' ) ) {
			return $body;
		}

		return new \WP_Error(
			'atmosphere_resolve_handle',
			/* translators: %s: AT Protocol handle */
			\sprintf( \__( 'Could not resolve handle %s to a DID.', 'atmosphere' ), $handle )
		);
	}

	/**
	 * Mark an error as coming from the handle's own domain.
	 *
	 * The verification file sits on the domain the handle names, often the
	 * person's own site, not on the server that hosts the account. The
	 * code stays the same for existing callers; `source` lets the connect
	 * screen point at the right place.
	 *
	 * @param \WP_Error $error Error from the handle's verification file.
	 * @return \WP_Error The same error, with `source` set to `handle`.
	 */
	private static function from_handle_host( \WP_Error $error ): \WP_Error {
		$data = $error->get_error_data();
		$error->add_data( ( \is_array( $data ) ? $data : array() ) + array( 'source' => 'handle' ) );

		return $error;
	}

	/**
	 * Fetch the DID document for a given DID.
	 *
	 * Supports did:plc and did:web methods.
	 *
	 * @param string $did DID string.
	 * @return array|\WP_Error DID document array or error.
	 */
	public static function resolve_did( string $did ): array|\WP_Error {
		if ( \str_starts_with( $did, 'did:plc:' ) ) {
			$url = 'https://plc.directory/' . $did;
		} elseif ( \str_starts_with( $did, 'did:web:' ) ) {
			$domain = \substr( $did, 8 );
			if ( ! self::is_valid_handle( $domain ) ) {
				return new \WP_Error(
					'atmosphere_invalid_did',
					\__( 'did:web identifier is not a valid DNS-style host.', 'atmosphere' )
				);
			}
			$url = 'https://' . $domain . '/.well-known/did.json';
		} else {
			return new \WP_Error(
				'atmosphere_unsupported_did',
				\__( 'Unsupported DID method.', 'atmosphere' )
			);
		}

		$response = \wp_safe_remote_get( $url, array( 'timeout' => 10 ) );

		if ( \is_wp_error( $response ) ) {
			return $response;
		}

		$upstream_error = self::upstream_error( $response, \__( 'DID document', 'atmosphere' ) );
		if ( $upstream_error ) {
			return $upstream_error;
		}

		$body = \json_decode( \wp_remote_retrieve_body( $response ), true );

		if ( ! \is_array( $body ) || empty( $body['id'] ) ) {
			return new \WP_Error(
				'atmosphere_invalid_did_doc',
				\__( 'Invalid DID document received.', 'atmosphere' )
			);
		}

		return $body;
	}

	/**
	 * Reject a non-2xx HTTP response before its body is parsed.
	 *
	 * A fetch to plc.directory, a did:web host, or an auth server can answer
	 * with a 500 / 503 / 429 whose body still decodes — an HTML error page,
	 * or rate-limit JSON with no `id` — which would otherwise fall through
	 * to the generic "invalid document" branch and hide a transient upstream
	 * failure behind a malformed-document message.
	 *
	 * The status travels as `upstream_status`, deliberately not `status`:
	 * that key is what `rest_convert_error_to_response()` reads to set the
	 * REST response's own code, so an attacker-chosen host answering 401 or
	 * 403 must not be able to make it the site's API status. No caller
	 * branches on it today; the improvement users actually see is the
	 * message. Returns null for a 2xx response so the caller parses.
	 *
	 * @since 2.2.0
	 *
	 * @param array  $response `wp_remote_*` response array.
	 * @param string $label    Human label for the fetched resource.
	 * @return \WP_Error|null Error for a non-2xx status, null otherwise.
	 */
	private static function upstream_error( array $response, string $label ): ?\WP_Error {
		$status = (int) \wp_remote_retrieve_response_code( $response );

		if ( is_success_status( $status ) ) {
			return null;
		}

		if ( 429 === $status ) {
			/*
			 * The header comes from a host the submitted handle chose, and
			 * this message is rendered by `settings_errors()`, which prints
			 * it without escaping. Coercing to an int is the whole defence:
			 * a non-numeric value (an HTTP-date, markup, or the array PHP
			 * hands back for a repeated header) becomes 0 and falls through
			 * to the variant with no value in it.
			 *
			 * The range check then drops what survives the coercion but is
			 * not a wait worth printing: `Retry-After: 0`, whose string form
			 * is falsy and used to be dropped by accident; a negative, which
			 * `is_numeric()` accepts and would render as "Retry after -30
			 * seconds"; and exponent notation, where `1e5` expands to a
			 * 27-hour wait. Display noise rather than a hazard, since the
			 * value is an int by the time it reaches `%2$d`, but the
			 * no-value message reads better than a nonsense one.
			 */
			$retry_after = \wp_remote_retrieve_header( $response, 'retry-after' );
			$retry_after = \is_numeric( $retry_after ) ? (int) $retry_after : 0;

			if ( $retry_after < 1 || $retry_after > DAY_IN_SECONDS ) {
				$retry_after = 0;
			}

			$message = $retry_after
				? \sprintf(
					/* translators: 1: resource label, 2: seconds to wait before retrying. */
					\__( 'Rate limited while fetching the %1$s. Retry after %2$d seconds.', 'atmosphere' ),
					$label,
					$retry_after
				)
				: \sprintf(
					/* translators: %s: resource label. */
					\__( 'Rate limited while fetching the %s.', 'atmosphere' ),
					$label
				);

			return new \WP_Error( 'atmosphere_upstream_rate_limited', $message, array( 'upstream_status' => $status ) );
		}

		return new \WP_Error(
			'atmosphere_upstream_error',
			\sprintf(
				/* translators: 1: resource label, 2: HTTP status code. */
				\__( 'The %1$s could not be fetched (HTTP %2$d).', 'atmosphere' ),
				$label,
				$status
			),
			array( 'upstream_status' => $status )
		);
	}

	/**
	 * Extract the PDS endpoint from a DID document.
	 *
	 * Looks for the #atproto_pds service entry. The serviceEndpoint is
	 * attacker-controlled (anyone can publish a DID doc on plc.directory
	 * pointing at any URL), so we reject anything that isn't a plain
	 * HTTPS URL pointing at a publicly-routable host. `wp_http_validate_url()`
	 * does the host-reachability gate; the explicit `https` check rules
	 * out `http://` and exotic schemes that the spec doesn't allow.
	 *
	 * @param array $did_doc DID document.
	 * @return string|\WP_Error PDS URL or error.
	 */
	public static function pds_from_did_doc( array $did_doc ): string|\WP_Error {
		$services = $did_doc['service'] ?? array();

		/*
		 * The DID document is remote/untrusted. A malformed `service`
		 * field that decodes to a scalar (or to a list of scalars
		 * rather than a list of objects) would TypeError on the
		 * `$service['id']` offset access below. Bail cleanly instead.
		 */
		if ( ! \is_array( $services ) ) {
			return new \WP_Error(
				'atmosphere_invalid_did_doc',
				\__( 'DID document `service` field is malformed.', 'atmosphere' )
			);
		}

		foreach ( $services as $service ) {
			if ( ! \is_array( $service ) ) {
				continue;
			}

			$id   = $service['id'] ?? '';
			$type = $service['type'] ?? '';

			if ( '#atproto_pds' === $id && 'AtprotoPersonalDataServer' === $type && ! empty( $service['serviceEndpoint'] ) ) {
				$endpoint = $service['serviceEndpoint'];

				if ( ! \is_string( $endpoint ) || ! self::is_safe_https_url( $endpoint ) ) {
					return new \WP_Error(
						'atmosphere_unsafe_pds',
						\__( 'PDS endpoint in DID document is not a safe HTTPS URL.', 'atmosphere' )
					);
				}

				return $endpoint;
			}
		}

		return new \WP_Error(
			'atmosphere_no_pds',
			\__( 'No PDS endpoint found in DID document.', 'atmosphere' )
		);
	}

	/**
	 * Discover the authorization server for a given PDS.
	 *
	 * Fetches /.well-known/oauth-protected-resource, then
	 * /.well-known/oauth-authorization-server from the indicated issuer.
	 * Every URL produced by the response chain is re-validated before it
	 * is fetched — the DID-doc PDS endpoint, the issuer URL inside
	 * `authorization_servers`, and the `token_endpoint` /
	 * `authorization_endpoint` advertised by the auth server are all
	 * attacker-controlled in the worst case.
	 *
	 * @param string $pds_url PDS base URL.
	 * @return array|\WP_Error Authorization server metadata or error.
	 */
	public static function discover_auth_server( string $pds_url ): array|\WP_Error {
		$resource_url = \rtrim( $pds_url, '/' ) . '/.well-known/oauth-protected-resource';
		$response     = \wp_safe_remote_get( $resource_url, array( 'timeout' => 10 ) );

		if ( \is_wp_error( $response ) ) {
			return $response;
		}

		$upstream_error = self::upstream_error( $response, \__( 'authorization server discovery document', 'atmosphere' ) );
		if ( $upstream_error ) {
			return $upstream_error;
		}

		$resource = \json_decode( \wp_remote_retrieve_body( $response ), true );

		/*
		 * Malformed JSON (or a valid scalar/null payload like
		 * `"foo"` or `null`) decodes to a non-array. Bail before
		 * indexing so PHP 8 doesn't TypeError on offset access.
		 *
		 * Guard the parent `authorization_servers` separately: on
		 * PHP 8.1+ `empty( $resource['authorization_servers'][0] )`
		 * still evaluates the inner offset access first, and if the
		 * value is a scalar (`'foo'`, `42`) the offset read emits a
		 * warning before `empty()` short-circuits. Checking
		 * `is_array()` on the parent first sidesteps that.
		 */
		if ( ! \is_array( $resource )
			|| ! isset( $resource['authorization_servers'] )
			|| ! \is_array( $resource['authorization_servers'] )
			|| empty( $resource['authorization_servers'][0] )
			|| ! \is_string( $resource['authorization_servers'][0] )
		) {
			return new \WP_Error(
				'atmosphere_no_auth_server',
				\__( 'PDS did not advertise an authorization server.', 'atmosphere' )
			);
		}

		$issuer = $resource['authorization_servers'][0];

		if ( ! self::is_safe_https_url( $issuer ) ) {
			return new \WP_Error(
				'atmosphere_unsafe_auth_server',
				\__( 'Authorization server issuer is not a safe HTTPS URL.', 'atmosphere' )
			);
		}

		$meta_url = \rtrim( $issuer, '/' ) . '/.well-known/oauth-authorization-server';
		$response = \wp_safe_remote_get( $meta_url, array( 'timeout' => 10 ) );

		if ( \is_wp_error( $response ) ) {
			return $response;
		}

		$upstream_error = self::upstream_error( $response, \__( 'authorization server metadata', 'atmosphere' ) );
		if ( $upstream_error ) {
			return $upstream_error;
		}

		$meta = \json_decode( \wp_remote_retrieve_body( $response ), true );

		/*
		 * Same guard as above — a scalar / null payload would
		 * TypeError on the indexing checks below.
		 */
		if ( ! \is_array( $meta )
			|| empty( $meta['token_endpoint'] )
			|| empty( $meta['authorization_endpoint'] )
		) {
			return new \WP_Error(
				'atmosphere_incomplete_auth_meta',
				\__( 'Authorization server metadata is incomplete.', 'atmosphere' )
			);
		}

		/*
		 * The metadata must name the issuer it was fetched for (RFC 8414
		 * §3.3). The callback's `iss` is compared with this issuer, so it
		 * has to be the server's own, not only the one the PDS lists.
		 */
		if ( ! isset( $meta['issuer'] ) || ! \is_string( $meta['issuer'] ) || $meta['issuer'] !== $issuer ) {
			return new \WP_Error(
				'atmosphere_auth_meta_issuer_mismatch',
				\__( 'Authorization server metadata names a different issuer.', 'atmosphere' )
			);
		}

		if ( ! \is_string( $meta['token_endpoint'] ) || ! self::is_safe_https_url( $meta['token_endpoint'] ) ) {
			return new \WP_Error(
				'atmosphere_unsafe_token_endpoint',
				\__( 'Authorization server token endpoint is not a safe HTTPS URL.', 'atmosphere' )
			);
		}

		if ( ! \is_string( $meta['authorization_endpoint'] ) || ! self::is_safe_https_url( $meta['authorization_endpoint'] ) ) {
			return new \WP_Error(
				'atmosphere_unsafe_auth_endpoint',
				\__( 'Authorization server authorization endpoint is not a safe HTTPS URL.', 'atmosphere' )
			);
		}

		if ( ! empty( $meta['pushed_authorization_request_endpoint'] )
			&& ( ! \is_string( $meta['pushed_authorization_request_endpoint'] )
				|| ! self::is_safe_https_url( $meta['pushed_authorization_request_endpoint'] ) )
		) {
			return new \WP_Error(
				'atmosphere_unsafe_par_endpoint',
				\__( 'Authorization server PAR endpoint is not a safe HTTPS URL.', 'atmosphere' )
			);
		}

		/*
		 * `revocation_endpoint` is optional (RFC 8414 §2). When the auth
		 * server advertises one we keep it so disconnect can revoke the
		 * refresh token server-side; a malformed value gets dropped
		 * rather than failing the whole connect, since revocation is
		 * best-effort defence-in-depth.
		 */
		if ( ! empty( $meta['revocation_endpoint'] )
			&& ( ! \is_string( $meta['revocation_endpoint'] )
				|| ! self::is_safe_https_url( $meta['revocation_endpoint'] ) )
		) {
			unset( $meta['revocation_endpoint'] );
		}

		$meta['issuer_url'] = $issuer;

		return $meta;
	}

	/**
	 * Run the full resolution chain: handle → DID → PDS → auth server.
	 *
	 * @param string $handle AT Protocol handle.
	 * @return array|\WP_Error Array with did, pds_endpoint, auth_server keys.
	 */
	public static function resolve( string $handle ): array|\WP_Error {
		$did = self::handle_to_did( $handle );
		if ( \is_wp_error( $did ) ) {
			return $did;
		}

		$did_doc = self::resolve_did( $did );
		if ( \is_wp_error( $did_doc ) ) {
			return $did_doc;
		}

		$pds = self::pds_from_did_doc( $did_doc );
		if ( \is_wp_error( $pds ) ) {
			return $pds;
		}

		$auth_server = self::discover_auth_server( $pds );
		if ( \is_wp_error( $auth_server ) ) {
			return $auth_server;
		}

		return array(
			'did'          => $did,
			'pds_endpoint' => $pds,
			'auth_server'  => $auth_server,
		);
	}

	/**
	 * Reserved TLDs the AT Protocol handle spec explicitly disallows.
	 *
	 * Sourced from https://atproto.com/specs/handle — reserved or
	 * private-use TLDs that cannot resolve publicly and therefore
	 * cannot host a valid handle.
	 *
	 * @var array<int, string>
	 */
	private const RESERVED_TLDS = array(
		'alt',
		'arpa',
		'example',
		'internal',
		'invalid',
		'local',
		'localhost',
		'onion',
		'test',
	);

	/**
	 * Validate an AT Protocol handle or `did:web` host against the
	 * AT Protocol handle spec.
	 *
	 * Rejects empty strings, oversized labels, leading/trailing
	 * hyphens, single-label hosts (`localhost`), and characters
	 * outside `[A-Za-z0-9-]`. Also rejects per the handle spec:
	 *
	 *  - TLDs starting with a digit, or composed entirely of digits
	 *    (numeric-only TLDs aren't real TLDs and overlap with the
	 *    IP-literal class).
	 *  - Reserved TLDs (`.local`, `.localhost`, `.arpa`,
	 *    `.internal`, `.invalid`, `.onion`, `.test`, `.example`,
	 *    `.alt`) — these are private-use / reserved and can't host
	 *    a routable handle.
	 *
	 * Public so the facet / mention code in `Transformer\Facet` can
	 * reuse the same validation rules — keeping both paths in lock-step
	 * avoids the case where the mention path accepts a handle the
	 * resolver path then rejects (or vice versa).
	 *
	 * @param string $host Hostname (handle or did:web domain).
	 * @return bool
	 */
	public static function is_valid_handle( string $host ): bool {
		if ( '' === $host || \strlen( $host ) > 253 ) {
			return false;
		}

		$label = '[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?';

		if ( ! \preg_match( '/^' . $label . '(?:\.' . $label . ')+$/', $host ) ) {
			return false;
		}

		$labels = \explode( '.', $host );
		$tld    = \strtolower( \end( $labels ) );

		// TLD must not start with a digit, must not be all digits.
		if ( \ctype_digit( $tld[0] ) ) {
			return false;
		}

		if ( \in_array( $tld, self::RESERVED_TLDS, true ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Validate that a URL is well-formed, https-only, and safe to
	 * persist or hand off downstream.
	 *
	 * The actual host-safety gate (private-IP, loopback, link-local)
	 * lives in `wp_safe_remote_*`, which the resolver uses on every
	 * outbound request. This helper deliberately does NOT call
	 * `wp_http_validate_url()` — that function does a `gethostbyname`
	 * lookup, which is unreliable in CI (test domains like
	 * `pds.example.com` may not resolve) and redundant with the
	 * fetch-time check.
	 *
	 * What this helper does enforce:
	 *
	 *  - non-empty string input
	 *  - parses as a URL
	 *  - scheme is exactly `https` (the spec requires HTTPS; we narrow
	 *    further than WordPress's `http`/`https`/`ssl` allowlist)
	 *  - has a host
	 *  - host is NOT a raw IP literal — IPv4 (`127.0.0.1`,
	 *    `169.254.169.254`), IPv6 (`[::1]`, `[fd00::1]`), and any
	 *    other `FILTER_VALIDATE_IP`-recognised form. `wp_safe_remote_*`
	 *    catches RFC1918 and loopback but is IPv4-centric, and the
	 *    `authorization_endpoint` URL is handed straight to
	 *    `wp_redirect()` with no host-safety net at all. Rejecting IP
	 *    literals here closes both gaps in one place.
	 *  - the IP check judges the percent-decoded host, so an IP literal
	 *    hidden behind one pass of encoding (`%31%32%37.0.0.1` is
	 *    `127.0.0.1`) is still caught. A host that still contains `%`
	 *    after that pass is rejected as double-encoding.
	 *  - the decoded host contains no URL-structure delimiters
	 *    (`@`, `:`, `/`, `?`, `#`, whitespace). Decoding can turn
	 *    `user%40127.0.0.1` into `user@127.0.0.1`, which a downstream
	 *    parser reinterprets as `userinfo@host`, routing to loopback
	 *    with attacker-supplied credentials — the same smuggling the
	 *    IP-literal decode closes, via the userinfo/port grammar.
	 *  - no embedded `user:pass@` credentials (a known URL-injection
	 *    vector that would otherwise be carried into the persisted
	 *    connection)
	 *
	 * Public so other components that consume attacker-controlled
	 * URLs (e.g. facet / mention construction in `Transformer\Facet`)
	 * can share the same gate.
	 *
	 * @param mixed $url URL to validate.
	 * @return bool
	 */
	public static function is_safe_https_url( $url ): bool {
		if ( ! \is_string( $url ) || '' === $url ) {
			return false;
		}

		$parts = \wp_parse_url( $url );
		if ( ! \is_array( $parts ) ) {
			return false;
		}

		if ( \strtolower( $parts['scheme'] ?? '' ) !== 'https' ) {
			return false;
		}

		if ( empty( $parts['host'] ) ) {
			return false;
		}

		/*
		 * Percent-decode before validating: the gate sees the host as
		 * parsed, but any layer that normalizes the URL after this
		 * check (cURL, a proxy, a redirect target) may decode
		 * `%31%32%37.0.0.1` back to `127.0.0.1`. A legitimate hostname
		 * never carries a `%` — percent-encoded reg-names don't
		 * survive DNS — so any `%` remaining after one decode pass
		 * (i.e. double-encoding) is rejected outright.
		 */
		$host_candidate = \rawurldecode( $parts['host'] );
		if ( false !== \strpos( $host_candidate, '%' ) ) {
			return false;
		}

		/*
		 * PHP's parse_url() preserves the brackets around IPv6 hosts
		 * (host is `[::1]` for `https://[::1]/`), and
		 * FILTER_VALIDATE_IP rejects bracketed forms — strip them
		 * after decoding so encoded brackets are covered too.
		 */
		$host_candidate = \trim( $host_candidate, '[]' );
		if ( false !== \filter_var( $host_candidate, FILTER_VALIDATE_IP ) ) {
			return false;
		}

		/*
		 * Reject decoded hosts carrying URL-structure delimiters. A
		 * bare DNS hostname never contains `@`, `/`, `?`, `#`, `:`, or
		 * whitespace; if decoding produced one, a downstream parser can
		 * reinterpret the URL — `user@127.0.0.1` as userinfo + host,
		 * `host:1` as host + port — and route somewhere this gate never
		 * vetted. (A legitimate IPv6 literal also contains `:`, but
		 * those were already rejected by the IP check above.)
		 */
		if ( \preg_match( '#[@:/?\#\s]#', $host_candidate ) ) {
			return false;
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}

		return true;
	}
}
