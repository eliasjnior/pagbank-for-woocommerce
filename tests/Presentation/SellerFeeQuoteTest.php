<?php
/**
 * Tests for SellerFeeQuote: what is asked to the calculator and which answers are trusted.
 *
 * @package PagBank_WooCommerce\Tests
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\Api;
use PagBank_WooCommerce\Presentation\SellerFeeQuote;
use PHPUnit\Framework\TestCase;
use WC_Order;
use WP_Error;

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test double.

/**
 * Api with one charge and one answer of the calculator.
 */
class FakeFeesApi extends Api {

	public $charge;
	public $answer;
	public $queries = array();

	public function __construct( $charge, $answer ) {
		$this->charge = $charge;
		$this->answer = $answer;
	}

	public function get_charge( string $charge_id, ?string $access_token = null ) {
		return $this->charge;
	}

	public function get_order( string $order_id, ?string $access_token = null ) {
		return new WP_Error( 'pagbank_get_order_failed' );
	}

	public function seller_fees( array $query, int $timeout = 15 ) {
		$this->queries[] = $query;

		return $this->answer;
	}
}

/**
 * Class SellerFeeQuoteTest.
 */
class SellerFeeQuoteTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['pagbank_test_scheduled']    = array();
		$GLOBALS['pagbank_test_orders']       = array();
		$GLOBALS['pagbank_test_stale_orders'] = array();
	}

	/**
	 * What the calculator answered in production.
	 */
	private static function recorded( string $step ): array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		$fixture = json_decode( file_get_contents( dirname( __DIR__, 2 ) . '/dev/pagbank-mock/fixtures/seller-fees.json' ), true );

		return array_column( $fixture['exchanges'], 'response', 'step' )[ $step ];
	}

	private static function card( int $value, int $installments, ?array $interest = null, string $brand = 'mastercard' ): array {
		return array(
			'id'             => 'CHAR_1',
			'status'         => 'PAID',
			'amount'         => array(
				'value'    => $value,
				'currency' => 'BRL',
			) + ( null !== $interest ? array( 'fees' => array( 'buyer' => array( 'interest' => $interest ) ) ) : array() ),
			'payment_method' => array(
				'type'         => 'CREDIT_CARD',
				'installments' => $installments,
				'card'         => array(
					'brand'        => $brand,
					'first_digits' => '223786',
				),
			),
		);
	}

	private static function other( string $type ): array {
		return array(
			'id'             => 'CHAR_1',
			'status'         => 'PAID',
			'amount'         => array(
				'value'    => 6000,
				'currency' => 'BRL',
			),
			'payment_method' => array( 'type' => $type ),
		);
	}

	private static function order( array $meta = array(), string $method = 'pagbank_credit_card' ): WC_Order {
		$order = new WC_Order( 10, $method, true, $meta + array( '_pagbank_charge_id' => 'CHAR_1' ) );

		$GLOBALS['pagbank_test_orders'][10] = $order;

		return $order;
	}

	public function test_repeats_the_plan_of_the_charge(): void {
		$with_interest = self::card(
			7095,
			12,
			array(
				'total'        => 1095,
				'installments' => 9,
			)
		);

		$this->assertSame(
			array(
				'payment_methods'             => 'CREDIT_CARD',
				'value'                       => 6000,
				'show_seller_fees'            => 'true',
				'credit_card_bin'             => '223786',
				'max_installments'            => 12,
				'max_installments_no_interest' => 3,
			),
			SellerFeeQuote::get_query( $with_interest )
		);
		$this->assertSame( 3, SellerFeeQuote::get_query( self::card( 1500, 3 ) )['max_installments_no_interest'] );

		// Paid on the page of PagBank, in production.
		$on_page = SellerFeeQuote::get_query(
			self::card(
				7447,
				12,
				array(
					'total'        => 1447,
					'installments' => 12,
				)
			)
		);
		$this->assertSame( 6000, $on_page['value'] );
		$this->assertSame( 0, $on_page['max_installments_no_interest'] );

		// PagBank refuses 1.
		$this->assertSame( 0, SellerFeeQuote::get_query( self::card( 1500, 1 ) )['max_installments_no_interest'] );
	}

	/**
	 * @dataProvider unquotable_provider
	 */
	public function test_does_not_ask_about_what_the_charge_does_not_tell( array $charge, ?int $order_interest = null ): void {
		$this->assertNull( SellerFeeQuote::get_query( $charge, $order_interest ) );
	}

	public function unquotable_provider(): array {
		$no_bin = self::card( 6000, 1 );
		unset( $no_bin['payment_method']['card']['first_digits'] );

		return array(
			'debit card, which has no quote' => array( self::other( 'DEBIT_CARD' ) ),
			'declined'                       => array( array( 'status' => 'DECLINED' ) + self::card( 6000, 1 ) ),
			'no BIN'                         => array( $no_bin ),
			'interest only on the order'     => array( self::card( 7095, 12 ), 1095 ),
			'interest above the value'       => array(
				self::card(
					1000,
					2,
					array(
						'total'        => 1000,
						'installments' => 1,
					)
				),
			),
			'empty'                          => array( array() ),
		);
	}

	/**
	 * @dataProvider recorded_fee_provider
	 */
	public function test_finds_the_fee_production_answered( string $step, array $charge, ?int $expected ): void {
		$this->assertSame( $expected, SellerFeeQuote::find_fee( self::recorded( $step ), $charge ) );
	}

	public function recorded_fee_provider(): array {
		return array(
			'12x with interest'     => array( 'twelve with three free', self::card( 7095, 12 ), 303 ),
			'3x the store pays for' => array( 'twelve with three free', self::card( 6000, 3 ), 645 ),
			'1x'                    => array( 'one installment', self::card( 6000, 1 ), 303 ),
			'Pix'                   => array( 'Pix', self::other( 'PIX' ), 59 ),
			'boleto'                => array( 'boleto', self::other( 'BOLETO' ), 299 ),
			'debit card'            => array( 'debit card', self::other( 'DEBIT_CARD' ), null ),
			'another brand'         => array( 'one installment', self::card( 6000, 1, null, 'visa' ), null ),
			'another amount'        => array( 'one installment', self::card( 6001, 1 ), null ),
			'no such plan'          => array( 'three free', self::card( 1500, 4 ), null ),
		);
	}

	public function test_a_fee_of_zero_is_unknown(): void {
		$answer = self::recorded( 'Pix' );

		$answer['payment_methods']['pix']['amount']['fees']['seller']['total'] = 0;

		$this->assertNull( SellerFeeQuote::find_fee( $answer, self::other( 'PIX' ) ) );
	}

	public function test_saves_the_quote_without_the_bin(): void {
		$order = self::order();

		SellerFeeQuote::run( new FakeFeesApi( self::card( 6000, 3 ), self::recorded( 'twelve with three free' ) ), $order, 'CHAR_1', 0 );

		$quote = SellerFeeQuote::get( $order, 'CHAR_1' );

		$this->assertSame( 645, $quote['fee'] );
		$this->assertSame( 6000, $quote['amount'] );
		$this->assertStringNotContainsString( '223786', wp_json_encode( $order->meta ) );
		$this->assertNull( SellerFeeQuote::get( $order, 'CHAR_2' ) );
	}

	/**
	 * @dataProvider error_provider
	 */
	public function test_retries_only_what_may_work_later( int $status, int $attempt, array $delays ): void {
		$error = new WP_Error( 'failed', '', array( 'http_status' => $status ) );

		SellerFeeQuote::run( new FakeFeesApi( self::card( 6000, 1 ), $error ), self::order(), 'CHAR_1', $attempt );

		$this->assertSame( $delays, array_column( $GLOBALS['pagbank_test_scheduled'], 'delay' ) );
	}

	public function error_provider(): array {
		return array(
			'sandbox, which always refuses' => array( 400, 0, array() ),
			'not allowed'                   => array( 403, 0, array() ),
			'too many requests'             => array( 429, 0, array( 300 ) ),
			'PagBank is down'               => array( 503, 1, array( 3600 ) ),
			'last attempt'                  => array( 503, 3, array() ),
		);
	}

	public function test_does_not_quote_a_charge_the_order_no_longer_has(): void {
		$api = new FakeFeesApi( self::card( 6000, 1 ), self::recorded( 'one installment' ) );

		SellerFeeQuote::run( $api, self::order( array( '_pagbank_charge_id' => 'CHAR_2' ) ), 'CHAR_1', 0 );

		$this->assertSame( array(), $api->queries );
	}

	public function test_schedules_each_paid_charge_once(): void {
		$order = self::order();
		$quote = SellerFeeQuote::get_instance();

		$quote->handle_payment_complete( 10, 'CHAR_1' );
		$quote->handle_payment_complete( 10, 'CHAR_1' );
		$this->assertCount( 1, $GLOBALS['pagbank_test_scheduled'] );

		$quote->handle_payment_complete( 10, 'other' );
		$quote->handle_payment_complete();
		$order->payment_method = 'pagbank_debit_card';
		$quote->handle_payment_complete( 10, 'CHAR_2' );
		$order->payment_method = 'bacs';
		$quote->handle_payment_complete( 10, 'CHAR_2' );
		$this->assertCount( 1, $GLOBALS['pagbank_test_scheduled'] );
	}
}
