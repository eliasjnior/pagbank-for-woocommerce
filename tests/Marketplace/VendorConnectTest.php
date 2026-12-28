<?php
/**
 * Tests for the vendor account id capture through a PagBank login.
 *
 * @package PagBank_WooCommerce\Tests\Marketplace
 */

namespace PagBank_WooCommerce\Tests\Marketplace;

use PagBank_WooCommerce\Marketplace\MarketplaceIntegration;
use PagBank_WooCommerce\Marketplace\VendorConnect;
use PagBank_WooCommerce\Presentation\Api;
use PHPUnit\Framework\TestCase;
use WP_Error;

/**
 * Api answering the code exchange with a fixed result.
 */
class FakeVendorApi extends Api {

	public $result;
	public $calls = array();

	public function get_vendor_account_id_from_oauth_code( string $callback_url, string $oauth_code, string $code_verifier, string $application_id ) {
		$this->calls[] = array( $callback_url, $oauth_code, $code_verifier, $application_id );

		return $this->result;
	}
}

/**
 * VendorConnect with the API client swapped.
 */
class TestableVendorConnect extends VendorConnect {

	public $api;
	public $environments = array();

	protected function api( string $environment ): Api {
		$this->environments[] = $environment;

		return $this->api;
	}
}

/**
 * Class VendorConnectTest.
 */
class VendorConnectTest extends TestCase {

	private const ACCOUNT = 'ACCO_AAAAAAAA-AAAA-AAAA-AAAA-AAAAAAAAAAAA';

	private const PENDING = array(
		'code_verifier'  => 'verifier',
		'application_id' => 'app',
		'environment'    => 'production',
	);

	/**
	 * @var FakeMarketplace
	 */
	private $marketplace;

	/**
	 * @var TestableVendorConnect
	 */
	private $connect;

	protected function setUp(): void {
		$GLOBALS['pagbank_test_user_meta']    = array();
		$GLOBALS['pagbank_test_options']      = array();
		$GLOBALS['pagbank_test_transients']   = array();
		$GLOBALS['pagbank_test_http_requests'] = array();
		$GLOBALS['pagbank_test_http_responses'] = array();

		$this->marketplace       = new FakeMarketplace();
		$this->connect           = new TestableVendorConnect( $this->marketplace );
		$this->connect->api      = new FakeVendorApi( 'production' );
		$this->connect->api->result = ' acco_aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa ';
	}

	public function test_the_account_id_pagbank_reports_is_saved_for_the_vendor(): void {
		$result = $this->connect->complete_authorization( 7, self::PENDING, 'CODE', '' );

		$this->assertSame(
			array(
				'success'    => true,
				'account_id' => self::ACCOUNT,
			),
			$result
		);
		$this->assertSame( self::ACCOUNT, $GLOBALS['pagbank_test_user_meta'][7][ MarketplaceIntegration::ACCOUNT_ID_META ] );
		$this->assertSame( array( 'production' ), $this->connect->environments );
		$this->assertSame( array( VendorConnect::get_callback_url(), 'CODE', 'verifier', 'app' ), $this->connect->api->calls[0] );
	}

	public function test_nothing_is_saved_without_a_pending_authorization_of_a_vendor(): void {
		$this->assertFalse( $this->connect->complete_authorization( 7, null, 'CODE', '' )['success'], 'expired or never started' );
		$this->assertFalse( $this->connect->complete_authorization( 13, self::PENDING, 'CODE', '' )['success'], 'not a vendor' );
		$this->assertFalse( $this->connect->complete_authorization( 7, self::PENDING, '', '' )['success'], 'no code' );
		$this->assertSame( array(), $this->connect->api->calls );
		$this->assertSame( array(), $GLOBALS['pagbank_test_user_meta'] );
	}

	public function test_a_cancelled_login_is_reported_as_such(): void {
		$cancelled = $this->connect->complete_authorization( 7, self::PENDING, '', 'access_denied' );
		$failed    = $this->connect->complete_authorization( 7, self::PENDING, '', 'server_error' );

		$this->assertFalse( $cancelled['success'] );
		$this->assertNotSame( $failed['error'], $cancelled['error'] );
		$this->assertSame( array(), $this->connect->api->calls );
	}

	public function test_a_failed_exchange_or_an_invalid_id_saves_nothing(): void {
		$GLOBALS['pagbank_test_user_meta'][7][ MarketplaceIntegration::ACCOUNT_ID_META ] = 'ACCO_BBBBBBBB-BBBB-BBBB-BBBB-BBBBBBBBBBBB';

		$this->connect->api->result = new WP_Error( 'pagbank_vendor_oauth_failed', 'x' );
		$this->assertFalse( $this->connect->complete_authorization( 7, self::PENDING, 'CODE', '' )['success'] );

		$this->connect->api->result = 'ACCO_737348328392943';
		$this->assertFalse( $this->connect->complete_authorization( 7, self::PENDING, 'CODE', '' )['success'] );

		$this->assertSame( 'ACCO_BBBBBBBB-BBBB-BBBB-BBBB-BBBBBBBBBBBB', $GLOBALS['pagbank_test_user_meta'][7][ MarketplaceIntegration::ACCOUNT_ID_META ] );
	}

	public function test_the_dashboard_collects_the_result_once(): void {
		$this->assertSame( array( 'pending' => true ), $this->connect->take_result( 7 ) );

		$result = $this->connect->complete_authorization( 7, self::PENDING, 'CODE', '' );
		$this->connect->keep_result( 7, $result );

		$this->assertSame( array( 'pending' => true ), $this->connect->take_result( 9 ) );
		$this->assertSame( $result, $this->connect->take_result( 7 ) );
		$this->assertSame( array( 'pending' => true ), $this->connect->take_result( 7 ) );
	}

	public function test_environment_follows_the_enabled_split_gateways(): void {
		$this->assertSame( 'sandbox', VendorConnect::get_environment(), 'nothing configured' );

		$GLOBALS['pagbank_test_options']['woocommerce_pagbank_credit_card_settings'] = array(
			'enabled'     => 'no',
			'environment' => 'production',
		);
		$this->assertSame( 'production', VendorConnect::get_environment(), 'configured but disabled' );

		$GLOBALS['pagbank_test_options']['woocommerce_pagbank_pix_settings'] = array(
			'enabled'     => 'yes',
			'environment' => 'sandbox',
		);
		$this->assertSame( 'sandbox', VendorConnect::get_environment(), 'an enabled gateway wins' );
	}

	public function test_only_vendors_on_their_own_settings_of_a_connected_store_get_the_button(): void {
		$GLOBALS['pagbank_test_dokan']['current_user'] = 7;

		$this->assertFalse( $this->connect->is_available( 7 ), 'store not connected' );

		$GLOBALS['pagbank_test_options']['woocommerce_pagbank_connect_data_sandbox'] = array(
			'application_id'  => 'app',
			'expiration_date' => gmdate( 'Y-m-d\TH:i:s\Z', time() + 90 * 86400 ),
		);

		$this->assertTrue( $this->connect->is_available( 7 ) );
		$this->assertFalse( $this->connect->is_available( 9 ), 'someone else editing the vendor' );

		$GLOBALS['pagbank_test_dokan']['current_user'] = 13;
		$this->assertFalse( $this->connect->is_available( 13 ), 'not a vendor' );
	}

	public function test_authorization_url_asks_only_for_the_account(): void {
		$url = ( new Api( 'production' ) )->get_vendor_authorization_url( 'https://shop.test/wp-admin/admin-ajax.php?action=cb', 'app-id', 'nonce', 'challenge' );

		$this->assertStringStartsWith( 'https://connect.pagseguro.uol.com.br/oauth2/authorize?', $url );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame(
			array(
				'response_type'         => 'code',
				'client_id'             => 'app-id',
				'redirect_uri'          => 'https://shop.test/wp-admin/admin-ajax.php?action=cb',
				'scope'                 => 'accounts.read',
				'state'                 => 'nonce',
				'code_challenge'        => 'challenge',
				'code_challenge_method' => 'S256',
			),
			$query
		);
	}

	public function test_code_exchange_keeps_only_the_account_id_and_revokes_the_token(): void {
		$GLOBALS['pagbank_test_http_responses'] = array(
			array( 200, '{"access_token":"TOKEN","refresh_token":"REFRESH","account_id":"ACCO_X"}' ),
			array( 200, '{}' ),
		);

		$account_id = ( new Api( 'sandbox' ) )->get_vendor_account_id_from_oauth_code( 'https://shop.test/cb', 'CODE', 'verifier', 'fa1553af-5f0c-4ff2-92c3-a0dd8984b6a1' );
		$requests   = $GLOBALS['pagbank_test_http_requests'];

		$this->assertSame( 'ACCO_X', $account_id );
		$this->assertSame( 'https://sandbox.api.pagseguro.com/oauth2/token', $requests[0][0] );
		$this->assertSame(
			array(
				'grant_type'    => 'authorization_code',
				'code'          => 'CODE',
				'redirect_uri'  => 'https://shop.test/cb',
				'code_verifier' => 'verifier',
			),
			json_decode( $requests[0][1]['body'], true )
		);
		$this->assertSame( 'https://sandbox.api.pagseguro.com/oauth2/revoke', $requests[1][0] );
		$this->assertSame(
			array(
				'token_type_hint' => 'access_token',
				'token'           => 'TOKEN',
			),
			json_decode( $requests[1][1]['body'], true )
		);
		$this->assertStringStartsWith( 'Pub ', $requests[1][1]['headers']['Authorization'] );
	}

	public function test_code_exchange_refuses_unknown_applications_and_failed_answers(): void {
		$this->assertInstanceOf( WP_Error::class, ( new Api( 'sandbox' ) )->get_vendor_account_id_from_oauth_code( 'cb', 'CODE', 'v', 'unknown' ) );
		$this->assertSame( array(), $GLOBALS['pagbank_test_http_requests'] );

		$GLOBALS['pagbank_test_http_responses'] = array( array( 400, '{"error_messages":[{"code":"invalid_grant"}]}' ) );
		$this->assertInstanceOf( WP_Error::class, ( new Api( 'sandbox' ) )->get_vendor_account_id_from_oauth_code( 'cb', 'CODE', 'v', 'fa1553af-5f0c-4ff2-92c3-a0dd8984b6a1' ) );
		$this->assertCount( 1, $GLOBALS['pagbank_test_http_requests'], 'nothing to revoke' );
	}
}
