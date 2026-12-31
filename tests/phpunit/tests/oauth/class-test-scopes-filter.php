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
		\remove_all_filters( 'atmosphere_client_metadata' );
		\delete_option( Client_Authentication::KEY_OPTION );
		parent::tear_down();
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
	 * Whatever `atmosphere_client_metadata` does to `scope`, both documents
	 * list every requested scope, and each scope once.
	 *
	 * @dataProvider provide_metadata_scopes
	 *
	 * @param string $controller Client metadata controller class.
	 * @param mixed  $scope      The `scope` the filter sets, null to remove it.
	 * @param string $added      What the document lists after the requested scopes.
	 */
	public function test_client_metadata_always_lists_the_requested_scopes( string $controller, $scope, string $added ) {
		\add_filter( 'atmosphere_oauth_scopes', static fn() => array( 'repo:com.example.record' ) );
		\add_filter(
			'atmosphere_client_metadata',
			static function ( $metadata ) use ( $scope ) {
				if ( null === $scope ) {
					unset( $metadata['scope'] );
				} else {
					$metadata['scope'] = \is_string( $scope ) ? \str_replace( '{scope}', $metadata['scope'], $scope ) : $scope;
				}

				return $metadata;
			}
		);

		$data = ( new $controller() )->get_metadata()->get_data();

		$this->assertSame( Client::scopes() . $added, $data['scope'] );
	}

	/**
	 * Ways to change `scope` in the metadata filter, for every controller.
	 *
	 * @return array[]
	 */
	public static function provide_metadata_scopes(): array {
		$scopes = array(
			'fixed string'     => array( 'atproto', '' ),
			'same scope twice' => array( '{scope} repo:com.example.record', '' ),
			'another scope'    => array( '{scope} repo:com.example.other', ' repo:com.example.other' ),
			'extra spaces'     => array( ' {scope}  repo:com.example.other ', ' repo:com.example.other' ),
			'empty'            => array( '', '' ),
			'not a string'     => array( array( 'atproto' ), '' ),
			'removed'          => array( null, '' ),
		);
		$cases  = array();

		foreach ( self::provide_metadata_controllers() as $version => list( $controller ) ) {
			foreach ( $scopes as $name => list( $scope, $added ) ) {
				$cases[ "{$version}, {$name}" ] = array( $controller, $scope, $added );
			}
		}

		return $cases;
	}

	/**
	 * An invalid return also reaches the debug log.
	 */
	public function test_invalid_return_is_logged() {
		$this->setExpectedIncorrectUsage( 'Atmosphere\OAuth\Client::scopes' );

		$messages = array();
		\add_filter(
			'atmosphere_debug_log',
			static function ( $enabled, $message ) use ( &$messages ) {
				$messages[] = $message;
				return $enabled;
			},
			10,
			2
		);
		\add_filter( 'atmosphere_oauth_scopes', static fn() => array( 'two scopes' ) );

		Client::scopes();

		$this->assertCount( 1, $messages );
		$this->assertStringContainsString( 'atmosphere_oauth_scopes', $messages[0] );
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
