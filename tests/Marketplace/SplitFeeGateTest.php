<?php
/**
 * Tests for SplitFeeGate: payments whose fee is more than what the store keeps.
 *
 * @package PagBank_WooCommerce\Tests
 */

namespace PagBank_WooCommerce\Tests\Marketplace;

use PagBank_WooCommerce\Gateways\CreditCardPaymentGateway;
use PagBank_WooCommerce\Marketplace\SplitFeeGate;
use PagBank_WooCommerce\Marketplace\WcfmIntegration;
use PagBank_WooCommerce\Presentation\Connect;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use WC_Order;

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test double.

/**
 * Marketplace with a fixed purchase.
 */
class FeeGateMarketplace extends WcfmIntegration {

	/**
	 * Earnings of the vendors, or an exception to throw.
	 *
	 * @var array|null|RuntimeException
	 */
	public $earnings = array( 7 => 54.0 );

	public ?WC_Order $purchase = null;

	public function __construct() {}

	public function get_current_purchase(): ?WC_Order {
		return $this->purchase;
	}

	public function get_vendor_account_id( int $vendor_id ): string {
		return 7 === $vendor_id ? 'ACCO_VENDOR' : 'ACCO_STORE';
	}

	public function estimate_vendor_earnings( WC_Order $purchase ): ?array {
		if ( $this->earnings instanceof RuntimeException ) {
			throw $this->earnings;
		}

		return $this->earnings;
	}
}

/**
 * Class SplitFeeGateTest.
 */
class SplitFeeGateTest extends TestCase {

	private FeeGateMarketplace $marketplace;

	protected function setUp(): void {
		$GLOBALS['pagbank_test_transients']     = array();
		$GLOBALS['pagbank_test_http_requests']  = array();
		$GLOBALS['pagbank_test_http_responses'] = array();
		$GLOBALS['pagbank_test_options']        = array();
		$GLOBALS['pagbank_test_mails']          = array();

		$this->marketplace                  = new FeeGateMarketplace();
		$this->marketplace->purchase        = new WC_Order();
		$this->marketplace->purchase->total = 60.0;
	}

	protected function tearDown(): void {
		unset( $GLOBALS['pagbank_test_http_requests'], $GLOBALS['pagbank_test_http_responses'] );
		$GLOBALS['pagbank_test_transients'] = array();
		$GLOBALS['pagbank_test_options']    = array();
	}

	private function connect(): Connect {
		$connect = $this->createMock( Connect::class );

		$connect->method( 'get_data' )->willReturn( array( 'account_id' => 'ACCO_STORE' ) );

		return $connect;
	}

	/**
	 * Which gateways are left when PagBank answers a fee for Pix and then for boleto.
	 */
	private function offered( array $answers ): array {
		$gateway = (object) array(
			'environment' => 'production',
			'connect'     => $this->connect(),
		);

		$GLOBALS['pagbank_test_http_responses'] = $answers;

		return array_keys(
			( new SplitFeeGate( $this->marketplace ) )->filter_available_payment_gateways(
				array(
					'pagbank_credit_card' => $gateway,
					'pagbank_pix'         => $gateway,
					'pagbank_boleto'      => $gateway,
				)
			)
		);
	}

	private static function fee( string $method, int $value, int $fee ): array {
		return array( 200, json_encode( array( 'payment_methods' => array( $method => array( 'amount' => array( 'value' => $value, 'fees' => array( 'seller' => array( 'total' => $fee ) ) ) ) ) ) ) );
	}

	public function test_hides_the_method_whose_fee_does_not_fit(): void {
		$this->marketplace->earnings = array( 7 => 58.0 );

		$answers = array( self::fee( 'pix', 6000, 59 ), self::fee( 'boleto', 6000, 299 ) );

		$this->assertSame( array( 'pagbank_credit_card', 'pagbank_pix' ), $this->offered( $answers ) );

		$alert = $GLOBALS['pagbank_test_options']['woocommerce_pagbank_order_error_alerts']['production:split_fee'];

		$this->assertSame( 'pagbank_boleto', $alert['gateway'] );
		$this->assertStringContainsString( '2,99', $alert['details'] );
		$this->assertCount( 1, $GLOBALS['pagbank_test_mails'] );

		// The same purchase again: neither PagBank nor the merchant is asked twice.
		$this->assertSame( array( 'pagbank_credit_card', 'pagbank_pix' ), $this->offered( array() ) );
		$this->assertCount( 2, $GLOBALS['pagbank_test_http_requests'] );
		$this->assertCount( 1, $GLOBALS['pagbank_test_mails'] );
	}

	public function test_a_fee_equal_to_the_share_fits(): void {
		$this->marketplace->earnings = array( 7 => 57.01 );

		$this->assertContains( 'pagbank_boleto', $this->offered( array( self::fee( 'pix', 6000, 59 ), self::fee( 'boleto', 6000, 299 ) ) ) );
	}

	public function test_everything_is_offered_when_pagbank_does_not_tell_the_fee(): void {
		$this->marketplace->earnings = array( 7 => 60.0 );

		$this->assertCount( 3, $this->offered( array( array( 400, '' ), array( 500, '' ) ) ) );
		$this->assertCount( 2, $GLOBALS['pagbank_test_http_requests'] );
	}

	/**
	 * @dataProvider unknown_share_provider
	 */
	public function test_pagbank_is_not_asked_when_there_is_nothing_to_check( $earnings, float $total ): void {
		$this->marketplace->earnings        = $earnings;
		$this->marketplace->purchase->total = $total;

		$this->assertCount( 3, $this->offered( array() ) );
		$this->assertCount( 0, $GLOBALS['pagbank_test_http_requests'] );
	}

	public function unknown_share_provider(): array {
		return array(
			'large commission'      => array( array( 7 => 45.0 ), 60.0 ),
			'no vendor'             => array( array(), 60.0 ),
			'vendor is the store'   => array( array( 9 => 60.0 ), 60.0 ),
			'marketplace unsure'    => array( null, 60.0 ),
			'marketplace throws'    => array( new RuntimeException( 'x' ), 60.0 ),
			'nothing to pay'        => array( array( 7 => 60.0 ), 0.0 ),
		);
	}

	private function installments( float $earning, int $amount = 6000 ): array {
		$fixture  = json_decode( file_get_contents( __DIR__ . '/../../dev/pagbank-mock/fixtures/seller-fees.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$response = $fixture['exchanges'][0]['response'];
		$gateway  = ( new ReflectionClass( CreditCardPaymentGateway::class ) )->newInstanceWithoutConstructor();

		$gateway->environment                        = 'production';
		$gateway->connect                            = $this->connect();
		$gateway->maximum_installments               = 12;
		$gateway->maximum_installments_interest_free = 3;

		$this->marketplace->earnings            = array( 7 => $earning );
		$GLOBALS['pagbank_test_http_responses'] = array( array( 200, json_encode( $response ) ) );

		$plans = $response['payment_methods']['credit_card']['mastercard']['installment_plans'];

		return array_column( ( new SplitFeeGate( $this->marketplace ) )->filter_installment_plans( $plans, $amount, '223786', $gateway ), 'installments' );
	}

	public function test_leaves_out_the_installments_whose_fee_does_not_fit(): void {
		// The store keeps R$ 6.00, and PagBank charges R$ 6.45 for three interest-free installments.
		$this->assertSame( array( 1, 2, 4, 5, 6, 7, 8, 9, 10, 11, 12 ), $this->installments( 54.0 ) );
	}

	public function test_keeps_the_plans_when_none_fits_or_the_amount_is_of_another_order(): void {
		$this->assertCount( 12, $this->installments( 60.0 ) );
		$this->assertCount( 12, $this->installments( 54.0, 5000 ) );
	}
}
