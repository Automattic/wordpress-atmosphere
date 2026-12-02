<?php
/**
 * Tests for the Akismet integration.
 *
 * @package Atmosphere
 * @group atmosphere
 * @group integrations
 */

namespace Atmosphere\Tests\Integrations;

use Atmosphere\Integrations\Akismet;
use Atmosphere\Reaction_Sync;

/**
 * Akismet integration tests.
 */
class Test_Akismet extends \WP_UnitTestCase {

	/**
	 * Register the integration. Hooks are restored by the test case.
	 */
	public function set_up(): void {
		parent::set_up();

		Akismet::init();
	}

	/**
	 * Run comment data through `preprocess_comment` and report the nonce
	 * setting Akismet would see at its own priority.
	 *
	 * @param array $fields Comment fields that mark (or fake) an import.
	 * @return string The nonce setting during `preprocess_comment`.
	 */
	private function nonce_during_preprocess( array $fields ): string {
		$during = '';
		\add_filter(
			'preprocess_comment',
			static function ( $data ) use ( &$during ) {
				$during = \apply_filters( 'akismet_comment_nonce', 'true' );
				return $data;
			},
			1
		);

		\apply_filters( 'preprocess_comment', array( 'comment_content' => 'Hello.' ) + $fields );

		return $during;
	}

	/**
	 * Imports skip the nonce check, and it is back on afterwards.
	 */
	public function test_import_skips_the_nonce_check() {
		$import = array(
			'comment_agent' => 'ATmosphere/1.0.0',
			'comment_meta'  => array( Reaction_Sync::META_PROTOCOL => 'atproto' ),
		);

		$this->assertSame( 'inactive', $this->nonce_during_preprocess( $import ) );
		$this->assertSame( 'true', \apply_filters( 'akismet_comment_nonce', 'true' ) );
	}

	/**
	 * Imports are never discarded: with "discard the worst spam" on, Akismet
	 * would end the request with `die()` before the sync saves its progress.
	 * Form comments keep the setting.
	 */
	public function test_import_is_never_discarded() {
		\update_option( 'akismet_strictness', '1' );

		$strictness = static function ( array $fields ): string {
			$during = '';
			\add_filter(
				'preprocess_comment',
				static function ( $data ) use ( &$during ) {
					$during = (string) \get_option( 'akismet_strictness' );
					return $data;
				},
				1
			);
			\apply_filters( 'preprocess_comment', array( 'comment_content' => 'Hello.' ) + $fields );

			return $during;
		};

		$this->assertSame( '0', $strictness( array( 'comment_meta' => array( Reaction_Sync::META_PROTOCOL => 'atproto' ) ) ) );
		$this->assertSame( '1', \get_option( 'akismet_strictness' ), 'The setting is back afterwards.' );
		$this->assertSame( '1', $strictness( array( 'comment_agent' => 'Mozilla/5.0' ) ) );
	}

	/**
	 * Run comment data through `preprocess_comment` and return the request
	 * Akismet would send from the cron request that imports it.
	 *
	 * @param array  $fields   Comment fields that mark (or fake) an import.
	 * @param string $endpoint Akismet API endpoint.
	 * @return array The request after `akismet_request_args`.
	 */
	private function request_during_preprocess( array $fields, string $endpoint = 'comment-check' ): array {
		// What Akismet adds from `$_SERVER` while WP-Cron runs the sync.
		$cron_request = array(
			'comment_author'    => 'Alice',
			'comment_author_IP' => '',
			'comment_agent'     => 'ATmosphere/1.0.0',
			'comment_content'   => 'Hello.',
			'user_ip'           => '203.0.113.7',
			'user_agent'        => 'WordPress/6.9; https://example.org',
			'referrer'          => 'https://example.org/wp-cron.php',
			'REMOTE_ADDR'       => '203.0.113.7',
			'REQUEST_URI'       => '/wp-cron.php?doing_wp_cron',
			'DOCUMENT_URI'      => '/wp-cron.php',
			'HTTP_HOST'         => 'example.org',
			'HTTP_USER_AGENT'   => 'WordPress/6.9; https://example.org',
			'POST_foo'          => 'bar',
		);

		$during = array();
		\add_filter(
			'preprocess_comment',
			static function ( $data ) use ( &$during, $cron_request, $endpoint ) {
				$during = \apply_filters( 'akismet_request_args', $cron_request, $endpoint );
				return $data;
			},
			1
		);

		\apply_filters( 'preprocess_comment', array( 'comment_content' => 'Hello.' ) + $fields );

		return $during;
	}

	/**
	 * Akismet takes IP, user agent, referrer and headers from the request that
	 * runs the check. For an import that is the site's own cron, which Akismet
	 * scored as spam. The import sends what Akismet's own recheck sends for a
	 * stored comment: the comment's IP and agent, no referrer, no headers.
	 */
	public function test_import_request_matches_akismets_recheck() {
		$request = $this->request_during_preprocess( array( 'comment_meta' => array( Reaction_Sync::META_PROTOCOL => 'atproto' ) ) );

		$this->assertSame(
			array(
				'comment_author'    => 'Alice',
				'comment_author_IP' => '',
				'comment_agent'     => 'ATmosphere/1.0.0',
				'comment_content'   => 'Hello.',
				'user_ip'           => '',
				'user_agent'        => 'ATmosphere/1.0.0',
				'referrer'          => '',
			),
			$request
		);
	}

	/**
	 * Form comments, other endpoints, and requests after the import keep
	 * everything Akismet collected.
	 */
	public function test_other_requests_keep_the_request_values() {
		$this->assertSame( '203.0.113.7', $this->request_during_preprocess( array( 'comment_agent' => 'Mozilla/5.0' ) )['user_ip'] );
		$this->assertSame( '203.0.113.7', $this->request_during_preprocess( array( 'comment_meta' => array( Reaction_Sync::META_PROTOCOL => 'atproto' ) ), 'submit-spam' )['user_ip'] );
		$this->assertSame( array( 'user_ip' => '203.0.113.7' ), \apply_filters( 'akismet_request_args', array( 'user_ip' => '203.0.113.7' ), 'comment-check' ), 'The filter is gone after the import.' );
	}

	/**
	 * Comments from the comment form keep the nonce check.
	 */
	public function test_form_comment_keeps_the_nonce_check() {
		$this->assertSame( 'true', $this->nonce_during_preprocess( array( 'comment_agent' => 'Mozilla/5.0' ) ) );
	}

	/**
	 * A commenter who sends an `ATmosphere/` User-Agent keeps the nonce check:
	 * the agent comes from the request, the protocol meta does not.
	 */
	public function test_spoofed_agent_keeps_the_nonce_check() {
		$this->assertSame( 'true', $this->nonce_during_preprocess( array( 'comment_agent' => 'ATmosphere/1.0.0' ) ) );
	}
}
