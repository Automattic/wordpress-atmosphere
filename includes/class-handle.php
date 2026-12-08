<?php
/**
 * Domain-handle service: replace the connected Bluesky handle with the site host.
 *
 * @package Atmosphere
 */

namespace Atmosphere;

\defined( 'ABSPATH' ) || exit;

use Atmosphere\OAuth\Client;

/**
 * Coordinates the "use my domain as my Bluesky handle" feature.
 *
 * Calls `com.atproto.identity.updateHandle` on the connected PDS so the
 * site's host (e.g. `example.com`) becomes the public AT Protocol handle.
 * Bluesky verifies the change against `/.well-known/atproto-did`, which
 * `Atmosphere::serve_wellknown_atproto_did()` already serves.
 *
 * Changing a handle is destructive — the previous handle stops resolving
 * — so the call ALWAYS requires explicit user confirmation. There is no
 * automatic mode.
 */
class Handle {

	/**
	 * Filter name for the feature kill-switch.
	 *
	 * @var string
	 */
	public const FILTER_ENABLED = 'atmosphere_domain_handle_enabled';

	/**
	 * Filter name for short-circuiting the actual `updateHandle` call.
	 *
	 * @var string
	 */
	public const FILTER_PRE_UPDATE = 'atmosphere_pre_update_handle';

	/**
	 * Settings-error slug used when surfacing notices.
	 *
	 * @var string
	 */
	public const NOTICE_SETTING = 'atmosphere';

	/**
	 * Whether the entire feature is enabled.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		/**
		 * Filter whether the domain-handle feature is enabled.
		 *
		 * Filter to false to fully disable: the Settings panel suppresses
		 * the confirm button.
		 *
		 * @param bool $enabled Default true.
		 */
		return (bool) \apply_filters( self::FILTER_ENABLED, true );
	}

	/**
	 * Whether the site is at the root of its domain.
	 *
	 * Subdirectory installs (e.g. `https://example.com/blog/`) cannot serve
	 * the AT Protocol verification endpoint at the domain root, so the
	 * feature must skip them — Bluesky's PDS would reject the handle change
	 * because it cannot fetch `/.well-known/atproto-did` at the host root.
	 *
	 * Also rejects split installs where `home_url` is at the host root but
	 * `site_url` lives in a subdirectory (e.g. `WP_HOME=https://example.com`,
	 * `WP_SITEURL=https://example.com/wp`). The `.well-known/atproto-did`
	 * rewrite resolves through WordPress's request parser rooted at
	 * `site_url`, so the verification fetch would 404 even though `home_url`
	 * looks correct — and the PDS would have already accepted the new
	 * handle by the time we found out.
	 *
	 * @return bool
	 */
	public static function is_root_install(): bool {
		$home = \wp_parse_url( \home_url() );
		$site = \wp_parse_url( \site_url() );

		if ( ! \is_array( $home ) || ! \is_array( $site ) ) {
			return false;
		}

		$home_path = isset( $home['path'] ) ? (string) $home['path'] : '';
		$site_path = isset( $site['path'] ) ? (string) $site['path'] : '';

		if ( '' !== $home_path && '/' !== $home_path ) {
			return false;
		}

		if ( '' !== $site_path && '/' !== $site_path ) {
			return false;
		}

		$home_host = isset( $home['host'] ) ? \strtolower( (string) $home['host'] ) : '';
		$site_host = isset( $site['host'] ) ? \strtolower( (string) $site['host'] ) : '';

		return '' !== $home_host && $home_host === $site_host;
	}

	/**
	 * Compute the handle that the site would advertise.
	 *
	 * Reads the host portion of `home_url()`. Returns empty when the host
	 * cannot be resolved so callers refuse to send an empty payload.
	 *
	 * @return string
	 */
	public static function get_target_handle(): string {
		$host = \wp_parse_url( \home_url(), PHP_URL_HOST );

		return \is_string( $host ) ? \strtolower( $host ) : '';
	}

	/**
	 * Replace the connected user's Bluesky handle with the site host.
	 *
	 * Fail-safe default: short-circuits when the current user lacks
	 * `manage_options`. Callers in admin contexts (e.g.
	 * {@see \Atmosphere\WP_Admin\Admin::handle_set_domain_handle()}) still
	 * verify nonce themselves; the cap gate here is belt-and-braces so a
	 * future caller (cron, REST, WP-CLI) cannot accidentally trigger an
	 * `updateHandle` against the user's connected account without an
	 * explicit cap-bearing context.
	 *
	 * On success: invokes `com.atproto.identity.updateHandle` via
	 * Atmosphere's DPoP client and posts a settings notice describing
	 * the outcome.
	 *
	 * @return true|\WP_Error|null Null when the feature is disabled, the
	 *                              install is ineligible, the current user
	 *                              lacks the required capability, the
	 *                              connection handle already matches the
	 *                              site host, or no host can be derived.
	 *                              True on success. WP_Error on failure.
	 */
	public static function set_handle(): true|\WP_Error|null {
		if ( ! \current_user_can( 'manage_options' ) ) {
			return null;
		}

		if ( ! self::is_enabled() || ! self::is_root_install() ) {
			return null;
		}

		$target = self::get_target_handle();
		if ( '' === $target ) {
			return null;
		}

		if ( ! is_connected() ) {
			self::add_settings_notice(
				\__( 'Connect your site to the ATmosphere before setting your domain handle.', 'atmosphere' ),
				'error'
			);
			return new \WP_Error(
				'atmosphere_not_connected',
				\__( 'Your site is not connected to the ATmosphere.', 'atmosphere' )
			);
		}

		$connection = get_connection();
		$current    = isset( $connection['handle'] ) ? \strtolower( (string) $connection['handle'] ) : '';

		if ( $current === $target ) {
			return null;
		}

		/*
		 * Self-heal the well-known rewrite before the XRPC call: the PDS
		 * fetches `/.well-known/atproto-did` within milliseconds of
		 * `updateHandle`, so the persisted rule must be in place by then.
		 * This is the exact failure surface from issue 90. See
		 * {@see Atmosphere::maybe_flush_wellknown_rewrites()} for why the
		 * activation-time flush alone is not enough.
		 */
		Atmosphere::maybe_flush_wellknown_rewrites();

		$result = self::call_update_handle( $target );

		if ( \is_wp_error( $result ) ) {
			self::add_settings_notice(
				\sprintf(
					/* translators: 1: target handle (the site domain); 2: error message from the PDS. */
					\__( 'Could not set %1$s as your ATmosphere handle: %2$s', 'atmosphere' ),
					$target,
					$result->get_error_message()
				),
				'error'
			);
			return $result;
		}

		self::sync_connection_handle( $target );

		self::add_settings_notice(
			\sprintf(
				/* translators: %s: the handle the site set itself to (e.g. example.com). */
				\__( 'Your ATmosphere handle is now %s.', 'atmosphere' ),
				$target
			),
			'success'
		);

		return true;
	}

	/**
	 * Issue the `com.atproto.identity.updateHandle` call.
	 *
	 * Runs the `atmosphere_pre_update_handle` short-circuit filter first so
	 * tests and integrations can observe / mock the call without going
	 * through the DPoP layer (which would otherwise require real encrypted
	 * keys to even build a request).
	 *
	 * @param string $handle Handle to set on the connected account.
	 * @return true|\WP_Error
	 */
	private static function call_update_handle( string $handle ): true|\WP_Error {
		/**
		 * Short-circuits the `com.atproto.identity.updateHandle` call.
		 *
		 * Return `true` to fake success, a `WP_Error` to fake failure, or
		 * `null` (the default) to fall through to the real PDS request.
		 *
		 * @param null|true|\WP_Error $short_circuit Short-circuit value.
		 * @param string              $handle        Handle that would be set.
		 */
		$short_circuit = \apply_filters( self::FILTER_PRE_UPDATE, null, $handle );

		if ( true === $short_circuit ) {
			return true;
		}

		if ( \is_wp_error( $short_circuit ) ) {
			return $short_circuit;
		}

		if ( null !== $short_circuit ) {
			return new \WP_Error(
				'atmosphere_invalid_pre_update_handle_return',
				\__( 'atmosphere_pre_update_handle must return null, true, or a WP_Error.', 'atmosphere' )
			);
		}

		/*
		 * Called synchronously from `Admin::maybe_set_domain_handle()`
		 * on `admin_init`, so the submitting administrator waits on
		 * this HTTP round-trip. The PDS asks the host's
		 * `/.well-known/atproto-did` for the DID associated with the
		 * domain; that lookup typically completes well under five
		 * seconds in practice but can stretch to 15-45s for slow DNS
		 * or slow-origin combinations. The 60s timeout (versus the
		 * `wp_safe_remote_post` default of 30s) gives a slow-but-
		 * eventual success room to land instead of failing the
		 * verification mid-handshake. The wait is paid by an
		 * administrator who explicitly clicked the button.
		 */
		$response = API::request(
			'POST',
			'/xrpc/com.atproto.identity.updateHandle',
			array(
				'body'    => array( 'handle' => $handle ),
				'timeout' => 60,
			)
		);

		if ( \is_wp_error( $response ) ) {
			return $response;
		}

		return true;
	}

	/**
	 * Mirror a successful PDS handle change into the local connection option.
	 *
	 * The PDS is now serving the new handle, but `atmosphere_connection`
	 * still holds the value captured at OAuth time. Without this update
	 * the Settings page shows the stale handle and {@see self::should_offer()}
	 * keeps offering the panel because `current !== target`.
	 *
	 * @param string $handle New handle to record locally.
	 */
	private static function sync_connection_handle( string $handle ): void {
		/*
		 * Through the compare-and-swap writer: the PDS call above can take a
		 * minute, and a token refresh landing meanwhile must not be
		 * overwritten with the tokens this request read before it.
		 */
		Client::update_connection(
			static function ( array $connection ) use ( $handle ): ?array {
				if ( empty( $connection ) ) {
					return null;
				}

				$connection['handle'] = $handle;
				return $connection;
			}
		);

		/*
		 * Mirror to the durable identity option as well — that is now
		 * the canonical store consulted by `get_identity()` /
		 * `has_identity()`, and the publishing UI / verification
		 * headers read from there. Without this write, a handle change
		 * would silently drift on the public surface even though the
		 * PDS has accepted it. Use the namespace helper rather than
		 * `get_option` directly so a legacy connection still on the
		 * pre-split shape gets lazy-migrated as a side effect. Identity
		 * stays autoloaded (true) because it is read on every public
		 * verification request and contains no secret material; the
		 * autoload=false above applies only to `atmosphere_connection`,
		 * which holds the encrypted tokens.
		 */
		$identity = get_identity();
		if ( ! empty( $identity['did'] ) ) {
			$identity['handle'] = $handle;
			set_identity( $identity );
		}
	}

	/**
	 * Persist a settings notice under the Atmosphere group.
	 *
	 * Stores via the `settings_errors` transient so the message survives
	 * the `wp_safe_redirect` admin-post handlers issue. Does not redirect.
	 *
	 * The message is escaped here because `settings_errors()` prints it as
	 * HTML and it can carry error text from the PDS.
	 *
	 * @param string $message Translated plain-text message to surface.
	 * @param string $type    Notice type (`success`, `error`, `warning`, `info`).
	 */
	private static function add_settings_notice( string $message, string $type ): void {
		\add_settings_error( self::NOTICE_SETTING, 'atmosphere_domain_handle', \esc_html( $message ), $type );
		\set_transient( 'settings_errors', \get_settings_errors(), 30 );
	}

	/**
	 * Whether the confirm-handle UI should render for the given status.
	 *
	 * @param array<string, mixed> $status Connection status snapshot with at
	 *                                     least `connected` and `handle`.
	 * @return bool
	 */
	public static function should_offer( array $status ): bool {
		if ( ! self::is_enabled() ) {
			return false;
		}

		if ( ! self::is_root_install() ) {
			return false;
		}

		$target = self::get_target_handle();
		if ( '' === $target ) {
			return false;
		}

		if ( empty( $status['connected'] ) ) {
			return false;
		}

		$current = isset( $status['handle'] ) ? (string) $status['handle'] : '';
		if ( '' !== $current && \strtolower( $current ) === $target ) {
			return false;
		}

		return true;
	}
}
