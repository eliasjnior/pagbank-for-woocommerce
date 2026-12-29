<?php
/**
 * Tests for OrderPaymentPanel: what each order shows, the estimated net and the escaping.
 *
 * @package PagBank_WooCommerce\Tests
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use DateTimeImmutable;
use PagBank_WooCommerce\Marketplace\MarketplaceIntegration;
use PagBank_WooCommerce\Presentation\OrderPaymentPanel;
use PagBank_WooCommerce\Presentation\PaymentDetails;
use PagBank_WooCommerce\Presentation\SellerFeeQuote;
use PagBank_WooCommerce\Presentation\ThreeDSAuthentication;
use PHPUnit\Framework\TestCase;
use WC_Order;

/**
 * Class OrderPaymentPanelTest.
 */
class OrderPaymentPanelTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['pagbank_test_options']        = array(
			'date_format'     => 'd/m/Y',
			'time_format'     => 'H:i',
			'timezone_string' => 'America/Sao_Paulo',
		);
		$GLOBALS['pagbank_test_renewal_orders'] = array();
		$GLOBALS['pagbank_test_meta_boxes']     = array();
		$GLOBALS['pagbank_test_dokan']          = array();
	}

	protected function tearDown(): void {
		$GLOBALS['pagbank_test_options']        = array();
		$GLOBALS['pagbank_test_renewal_orders'] = array();
		$GLOBALS['pagbank_test_dokan']          = array();
	}

	/**
	 * Order with the details of a card charge of R$ 1.419,00, R$ 219,00 of them interest.
	 */
	private static function order( array $details = array(), ?int $fee = 5308, array $meta = array() ): WC_Order {
		$details += array(
			'order_id'              => 10,
			'charge_id'             => 'CHAR_1',
			'pagbank_order_id'      => 'ORDE_1',
			'status'                => 'PAID',
			'type'                  => 'CREDIT_CARD',
			'value'                 => 141900,
			'refunded'              => 0,
			'paid_at'               => '2026-12-29T18:40:38.000-03:00',
			'brand'                 => 'visa',
			'last_digits'           => '2097',
			'installments'          => 12,
			'interest'              => 21900,
			'interest_installments' => 9,
			'nsu'                   => '032416400102',
		);
		$meta    += array(
			'_pagbank_charge_id'   => 'CHAR_1',
			'_pagbank_order_id'    => 'ORDE_1',
			'_pagbank_environment' => 'production',
			PaymentDetails::META   => $details,
		);

		if ( null !== $fee ) {
			$meta[ SellerFeeQuote::META ] = array(
				'order_id'  => 10,
				'charge_id' => 'CHAR_1',
				'amount'    => $details['value'],
				'fee'       => $fee,
			);
		}

		return new WC_Order( 10, 'pagbank_credit_card', true, $meta );
	}

	private static function text( WC_Order $order ): string {
		ob_start();
		OrderPaymentPanel::get_instance()->render( $order );

		return html_entity_decode( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( ob_get_clean() ) ), ENT_QUOTES );
	}

	public function test_net_leaves_out_the_interest_and_the_fee(): void {
		$panel = OrderPaymentPanel::get_data( self::order() );

		$this->assertSame( array( 'Paid', 'success' ), $panel['status'] );
		$this->assertSame( 'Estimated net', $panel['headline'][0] );
		$this->assertStringContainsString( '1.146,92', $panel['headline'][1] );
		$this->assertStringContainsString( '12x of', $panel['sections']['Installments']['Installment plan'] );
		$this->assertStringContainsString( '118,25', $panel['sections']['Installments']['Installment plan'] );
		$this->assertSame( '3 of 12', $panel['sections']['Installments']['Interest-free installments'] );
		$this->assertSame(
			array( 'Order value', 'Customer interest', 'Total charged', 'Estimated PagBank fee' ),
			array_keys( $panel['sections']['Amounts'] )
		);
		$this->assertStringContainsString( '1.200,00', $panel['sections']['Amounts']['Order value'] );
		$this->assertSame( 'Visa ending in 2097', $panel['payment']['Card'] );
		$this->assertSame( '29/12/2026 18:40', $panel['payment']['Paid on'] );
		$this->assertFalse( $panel['sandbox'] );
	}

	public function test_net_of_a_charge_paid_in_production(): void {
		$charge = array(
			'id'             => 'CHAR_1',
			'status'         => 'PAID',
			'amount'         => array(
				'value'    => 7095,
				'currency' => 'BRL',
				'summary'  => array(
					'total'       => 7095,
					'paid'        => 7095,
					'refunded'    => 0,
					'incremented' => 0,
				),
				'fees'     => array(
					'buyer' => array(
						'interest' => array(
							'total'        => 1095,
							'installments' => 9,
						),
					),
				),
			),
			'payment_method' => array(
				'type'                  => 'CREDIT_CARD',
				'installments'          => 12,
				'authentication_method' => array( 'status' => 'AUTHENTICATED' ),
			),
		);
		$meta   = array( PaymentDetails::META => array( 'order_id' => 10 ) + PaymentDetails::from_charge( $charge ) );
		$panel  = OrderPaymentPanel::get_data( self::order( array( 'value' => 7095 ), 303, $meta ) );

		$this->assertStringContainsString( '56,97', $panel['headline'][1] );
		$this->assertStringContainsString( '60,00', $panel['sections']['Amounts']['Order value'] );
		$this->assertStringContainsString( '10,95', $panel['sections']['Amounts']['Customer interest'] );
		$this->assertSame( '3 of 12', $panel['sections']['Installments']['Interest-free installments'] );
	}

	/**
	 * @dataProvider no_net_provider
	 */
	public function test_net_is_omitted_when_it_cannot_be_known( array $details, ?int $fee, array $meta = array(), float $refunded = 0.0 ): void {
		$order = self::order( $details, $fee, $meta );

		$order->total_refunded = $refunded;

		$this->assertNotSame( 'Estimated net', OrderPaymentPanel::get_data( $order )['headline'][0] );
	}

	public function no_net_provider(): array {
		return array(
			'no quote'                 => array( array(), null ),
			'refunded'                 => array( array( 'refunded' => 100 ), 5308 ),
			'refunded outside PagBank' => array( array(), 5308, array(), 10.0 ),
			'waiting'                  => array( array( 'status' => 'WAITING' ), 5308 ),
			'fee above the value'      => array( array(), 141900 ),
			'split'                    => array(
				array(),
				5308,
				array(
					MarketplaceIntegration::SPLIT_META => array(
						5 => array(
							'account' => 'ACCO_1',
							'amount'  => 1000,
						),
					),
				),
			),
		);
	}

	public function test_an_unknown_fee_has_no_row(): void {
		$this->assertStringNotContainsString( 'fee', self::text( self::order( array(), null ) ) );
	}

	/**
	 * @dataProvider status_provider
	 */
	public function test_status( array $details, array $meta, ?string $expected ): void {
		$this->assertSame( $expected, OrderPaymentPanel::get_data( self::order( $details, null, $meta ) )['status'][0] ?? null );
	}

	public function status_provider(): array {
		return array(
			'waiting'            => array( array( 'status' => 'WAITING' ), array(), 'Awaiting payment' ),
			'in analysis'        => array( array( 'status' => 'IN_ANALYSIS' ), array(), 'Under review' ),
			'declined'           => array( array( 'status' => 'DECLINED' ), array(), 'Declined' ),
			'cancelled'          => array( array( 'status' => 'CANCELED' ), array(), 'Cancelled' ),
			'partially refunded' => array( array( 'refunded' => 100 ), array(), 'Partially refunded' ),
			// PagBank answers a refund in full with the charge cancelled.
			'refunded'           => array(
				array(
					'status'   => 'CANCELED',
					'refunded' => 141900,
				),
				array(),
				'Refunded',
			),
			'refund by us'       => array( array(), array( '_pagbank_refunded_amount' => '141900' ), 'Refunded' ),
			'without 3DS'        => array( array(), array( ThreeDSAuthentication::REJECTED_CHARGE_META => 'CHAR_1' ), 'Refused without 3DS' ),
			'unknown status'     => array( array( 'status' => 'NEW' ), array(), null ),
		);
	}

	public function test_a_declined_card_explains_why(): void {
		$panel = OrderPaymentPanel::get_data(
			self::order(
				array(
					'status'       => 'DECLINED',
					'decline_code' => '10000',
				),
				null
			)
		);

		$this->assertNotSame( '', $panel['message'] );
		$this->assertSame( 'Amount', $panel['headline'][0] );
	}

	public function test_a_boleto_keeps_the_day_pagbank_told(): void {
		$order = self::order(
			array(
				'type'    => 'BOLETO',
				'paid_at' => '2026-12-29T00:00:00.000Z',
			),
			null
		);

		$this->assertSame( '29/12/2026', OrderPaymentPanel::get_data( $order )['payment']['Paid on'] );
	}

	public function test_escapes_what_comes_from_pagbank(): void {
		ob_start();
		OrderPaymentPanel::get_instance()->render(
			self::order(
				array(
					'brand' => '<script>alert(1)</script>',
					'nsu'   => '"><img src=x>',
				)
			)
		);
		$html = ob_get_clean();

		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( '<img', $html );
	}

	private static function legacy( array $meta, string $method = 'pagbank_credit_card' ): WC_Order {
		$order = new WC_Order(
			10,
			$method,
			true,
			$meta + array(
				'_pagbank_charge_id' => 'CHAR_1',
				'_pagbank_order_id'  => 'ORDE_1',
			)
		);

		$order->transaction_id = 'CHAR_1';
		$order->date_paid      = new DateTimeImmutable( '2026-05-01T12:00:00-03:00' );

		return $order;
	}

	public function test_orders_of_earlier_versions_show_what_they_stored(): void {
		$order = self::legacy(
			array(
				'_pagbank_credit_card_brand'        => 'visa',
				'_pagbank_credit_card_installments' => '12',
			)
		);
		$panel = OrderPaymentPanel::get_data( $order );

		$this->assertSame( 'Paid', $panel['status'][0] );
		$this->assertNull( $panel['headline'] );
		$this->assertSame( 'Visa', $panel['payment']['Card'] );
		$this->assertSame( '01/05/2026 12:00', $panel['payment']['Paid on'] );
		$this->assertSame( array( 'Installments' => array( 'Installment plan' => '12x' ) ), $panel['sections'] );
	}

	public function test_an_earlier_order_that_ended_is_not_called_paid(): void {
		$order = self::legacy( array( '_pagbank_charge_amount' => '0' ) );

		$order->status = 'refunded';
		$panel         = OrderPaymentPanel::get_data( $order );

		$this->assertNull( $panel['status'] );
		$this->assertNull( $panel['headline'] );
	}

	public function test_a_charge_copied_from_another_order_is_not_shown(): void {
		$renewal = self::legacy( array() );

		$renewal->transaction_id                = '';
		$GLOBALS['pagbank_test_renewal_orders'] = array( 10 );
		$this->assertNull( OrderPaymentPanel::get_data( $renewal ) );

		$vendor_order = self::legacy( array( '_pagbank_order_id' => '' ) );

		$vendor_order->parent_id = 9;
		$this->assertNull( OrderPaymentPanel::get_data( $vendor_order ) );
	}

	public function test_the_card_check_of_a_free_order_shows_no_amounts(): void {
		$panel = OrderPaymentPanel::get_data( self::legacy( array( '_pagbank_card_check_charge_id' => 'CHAR_1' ) ) );

		$this->assertSame( 'Card check', $panel['status'][0] );
		$this->assertNull( $panel['headline'] );
		$this->assertSame( array(), $panel['sections'] );
	}

	/**
	 * @dataProvider meta_box_provider
	 *
	 * @param mixed $screen Screen.
	 * @param mixed $order  Order.
	 */
	public function test_adds_the_panel_only_where_it_belongs( $screen, $order, bool $can_edit, int $expected ): void {
		$GLOBALS['pagbank_test_dokan']['can_manage'] = $can_edit;

		OrderPaymentPanel::get_instance()->add_meta_box( $screen, $order );

		$this->assertCount( $expected, $GLOBALS['pagbank_test_meta_boxes'] );
	}

	public function meta_box_provider(): array {
		return array(
			'order'            => array( 'shop_order', self::order(), true, 1 ),
			'not allowed'      => array( 'shop_order', self::order(), false, 0 ),
			'another screen'   => array( 'page', self::order(), true, 0 ),
			'another gateway'  => array( 'shop_order', new WC_Order( 10, 'bacs' ), true, 0 ),
			'nothing recorded' => array( 'shop_order', new WC_Order( 10, 'pagbank_pix' ), true, 0 ),
			'no order'         => array( null, null, true, 0 ),
		);
	}
}
