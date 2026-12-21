<?php
/**
 * Tests for the `atmosphere_oauth_scopes` filter.
 *
 * The filter adds scopes to the ones ATmosphere requests. It must never
 * take one away, and a malformed return must leave the default list as
 * it is.
 *
 * @package Atmosphere
 * @group atmosphere
 * @group oauth
 */

namespace Atmosphere\Tests\OAuth;

use Atmosphere\OAuth\Client;
use Atmosphere\OAuth\Client_Authentication;
use Atmosphere\Rest\Client_Metadata_Controller;
use Atmosphere\Rest\Legacy_Client_Metadata_Controller;

/**
 * `atmosphere_oauth_scopes` filter tests.
 */
class Test_Scopes_Filter extends \WP_UnitTestCase {

	/**
	 * The scope string without any filter.
	 *
	 * @var string
	 */
	private string $default_scopes;

	/**
	 * Remember the unfiltered scope string.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->default_scopes = Client::scopes();
	}

	/**
	 * Remove the filters and options that tests in this class added.
	 */
	public function tear_down(): void {
		\remove_all_filters( 'atmosphere_oauth_scopes' );
		\delete_option( Client_Authentication::KEY_OPTION );
		parent::tear_down();
	}

	/**
	 * A filter that adds nothing leaves the scope string as it is.
	 */
	public function test_empty_filter_keeps_the_default() {
		\add_filter( 'atmosphere_oauth_scopes', static fn( $scopes ) => $scopes );

		$this->assertSame( $this->default_scopes, Client::scopes() );
	}

	/**
	 * Extra scopes are requested after the plugin's own.
	 */
	public function test_extra_scopes_are_appended() {
		\add_filter(
			'atmosphere_oauth_scopes',
			static fn() => array( 'repo:com.example.record', 'space:com.example.type?action=read' )
		);

		$this->assertSame(
			$this->default_scopes . ' repo:com.example.record space:com.example.type?action=read',
			Client::scopes()
		);
	}

	/**
	 * A scope that is already requested is not repeated.
	 */
	public function test_duplicates_are_not_repeated() {
		\add_filter(
			'atmosphere_oauth_scopes',
			static fn() => array( 'repo:com.example.record', Client::THREADGATE_SCOPE, 'repo:com.example.record' )
		);

		$this->assertSame( $this->default_scopes . ' repo:com.example.record', Client::scopes() );
	}

	/**
	 * A return that is not a list of scopes leaves the default scopes and
	 * is reported.
	 *
	 * @dataProvider provide_malformed_returns
	 *
	 * @param mixed $value What the filter returns.
	 */
	public function test_malformed_return_keeps_the_default( $value ) {
		$this->setExpectedIncorrectUsage( 'Atmosphere\OAuth\Client::scopes' );

		\add_filter( 'atmosphere_oauth_scopes', static fn() => $value );

		$this->assertSame( $this->default_scopes, Client::scopes() );
	}

	/**
	 * Filter returns that are not a list of scopes.
	 *
	 * @return array[]
	 */
	public static function provide_malformed_returns(): array {
		return array(
			'null'        => array( null ),
			'false'       => array( false ),
			'string'      => array( 'repo:com.example.record' ),
			'true'        => array( true ),
			'object'      => array( new \stdClass() ),
			'nested list' => array( array( array( 'repo:com.example.record' ) ) ),
		);
	}

	/**
	 * Entries that are not a scope token are dropped and reported, the
	 * others are kept.
	 *
	 * @dataProvider provide_invalid_tokens
	 *
	 * @param mixed $token An entry that is not a scope token.
	 */
	public function test_invalid_tokens_are_dropped( $token ) {
		$this->setExpectedIncorrectUsage( 'Atmosphere\OAuth\Client::scopes' );

		\add_filter(
			'atmosphere_oauth_scopes',
			static fn() => array( $token, 'repo:com.example.record' )
		);

		$this->assertSame( $this->default_scopes . ' repo:com.example.record', Client::scopes() );
	}

	/**
	 * Entries that are not a scope token.
	 *
	 * @return array[]
	 */
	public static function provide_invalid_tokens(): array {
		return array(
			'empty string'     => array( '' ),
			'two scopes'       => array( 'repo:com.example.one repo:com.example.two' ),
			'trailing newline' => array( "repo:com.example.one\n" ),
			'double quote'     => array( 'repo:"com.example.one"' ),
			'backslash'        => array( 'repo:com.example\\one' ),
			'non-ascii'        => array( 'repo:com.exämple.one' ),
			'integer'          => array( 1 ),
			'array'            => array( array( 'repo:com.example.one' ) ),
			'null'             => array( null ),
		);
	}

	/**
	 * Both client metadata documents advertise the scopes the
	 * authorization request asks for.
	 *
	 * @dataProvider provide_metadata_controllers
	 *
	 * @param string $controller Client metadata controller class.
	 */
	public function test_client_metadata_carries_the_extra_scopes( string $controller ) {
		\add_filter( 'atmosphere_oauth_scopes', static fn() => array( 'repo:com.example.record' ) );

		$data = ( new $controller() )->get_metadata()->get_data();

		$this->assertSame( Client::scopes(), $data['scope'] );
		$this->assertContains( 'repo:com.example.record', \explode( ' ', $data['scope'] ) );
	}

	/**
	 * Every client metadata controller.
	 *
	 * @return array[]
	 */
	public static function provide_metadata_controllers(): array {
		return array(
			'v2'        => array( Client_Metadata_Controller::class ),
			'legacy v1' => array( Legacy_Client_Metadata_Controller::class ),
		);
	}
}
