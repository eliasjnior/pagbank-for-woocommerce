<?php
/**
 * Tests for CacheControl: which wc-api answers stay out of the page caches.
 *
 * @package PagBank_WooCommerce\Tests
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\CacheControl;
use PHPUnit\Framework\TestCase;

/**
 * Class CacheControlTest.
 */
class CacheControlTest extends TestCase {

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider endpoint_provider
	 */
	public function test_keeps_only_our_endpoints_out_of_the_caches( bool $expected, $endpoint ): void {
		( new CacheControl() )->handle_wc_api_request( $endpoint );

		$this->assertSame( $expected, defined( 'DONOTCACHEPAGE' ) );
	}

	public function endpoint_provider(): array {
		return array(
			'installments'   => array( true, 'pagbank_credit_card_installments' ),
			'3DS session'    => array( true, 'pagbank_debit_card_3ds_session' ),
			'webhook'        => array( true, 'pagbank_woocommerce_handler' ),
			'another plugin' => array( false, 'wc_gateway_paypal' ),
			'not a name'     => array( false, null ),
		);
	}
}
