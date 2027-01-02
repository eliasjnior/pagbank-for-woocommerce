<?php
/**
 * Tests for PendingOrderCheck: when each payment is asked about and what is applied to the order.
 *
 * @package PagBank_WooCommerce\Tests
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\Api;
use PagBank_WooCommerce\Presentation\PendingOrderCheck;
use PHPUnit\Framework\TestCase;
use WC_Order;
use WP_Error;

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test double.

/**
 * Api with the answers of PagBank by id.
 */
class FakeCheckApi extends Api {

	public $answers;
	public $asked = array();

	public function __construct( array $answers ) {
		$this->answers = $answers;
	}

	private function answer( string $id ) {
		$this->asked[] = $id;

		return $this->answers[ $id ] ?? new WP_Error( 'not_found' );
	}

	public function get_charge( string $charge_id, ?string $access_token = null ) {
		return $this->answer( $charge_id );
	}

	public function get_order( string $order_id, ?string $access_token = null ) {
		return $this->answer( $order_id );
	}

	public function get_checkout( string $checkout_id ) {
		return $this->answer( $checkout_id );
	}
}

/**
 * Class PendingOrderCheckTest.
 */
class PendingOrderCheckTest extends TestCase {

	private const REFERENCE = '0123456789abcdef0123456789abcdef';

	protected function setUp(): void {
		$GLOBALS['pagbank_test_scheduled']    = array();
		$GLOBALS['pagbank_test_orders']       = array();
		$GLOBALS['pagbank_test_stale_orders'] = array();
	}

	private static function order( string $method, string $status, array $meta ): WC_Order {
		$order = new WC_Order(
			10,
			$method,
			false,
			$meta + array(
				'_pagbank_environment'         => 'sandbox',
				'_pagbank_reference_signature' => self::REFERENCE,
			)
		);

		$order->status = $status;
		$order->total  = 50.0;

		$GLOBALS['pagbank_test_orders'][10] = $order;

		return $order;
	}

	private static function charge( string $status, string $id = 'CHAR_1', string $type = 'PIX' ): array {
		return array(
			'id'             => $id,
			'status'         => $status,
			'amount'         => array(
				'value'    => 5000,
				'currency' => 'BRL',
			),
			'payment_method' => array( 'type' => $type ),
		);
	}

	private static function pagbank_order( array $charges, string $reference = '10:' . self::REFERENCE ): array {
		return array(
			'reference_id' => $reference,
			'charges'      => $charges,
		);
	}

	/**
	 * @dataProvider next_check_provider
	 */
	public function test_next_check( ?int $expected, string $type, ?int $expires, int $waiting ): void {
		$since = 1_000_000;
		$rule  = array(
			'type'    => $type,
			'expires' => null !== $expires ? $since + $expires : null,
		);
		$next  = PendingOrderCheck::get_next_check( $rule, $since, $since + $waiting );

		$this->assertSame( $expected, null !== $next ? $next - $since - $waiting : null );
	}

	public function next_check_provider(): array {
		return array(
			'Pix, 3 times an hour'               => array( 1200, 'code', 7200, 0 ),
			'Pix that expires before that'       => array( 900, 'code', 900, 0 ),
			'Pix after the last check'           => array( null, 'code', 900, 900 ),
			'page without an expiration'         => array( 1200, 'code', null, 6000 ),
			'boleto, once a day'                 => array( 86400, 'boleto', 500000, 100 ),
			'boleto on the last day'             => array( 100, 'boleto', 500000, 499900 ),
			'boleto after the last check'        => array( null, 'boleto', 500000, 500000 ),
			'card, every hour'                   => array( 3600, 'card', null, 0 ),
			'card, once a day after two days'    => array( 86400, 'card', null, 172800 ),
			'card after ten days without answer' => array( null, 'card', null, 864000 ),
		);
	}

	/**
	 * @dataProvider due_date_provider
	 */
	public function test_boletos_are_checked_until_two_business_days_after_the_due_date( string $due_date, ?string $expected ): void {
		$last = PendingOrderCheck::get_boleto_last_check( $due_date );

		$this->assertSame( $expected, null !== $last ? gmdate( 'Y-m-d H:i', $last - 3 * HOUR_IN_SECONDS ) : null );
	}

	public function due_date_provider(): array {
		return array(
			'Monday'             => array( '2026-08-03', '2026-08-05 23:00' ),
			'Thursday'           => array( '2026-08-06', '2026-08-10 23:00' ),
			'Friday'             => array( '2026-08-07', '2026-08-11 23:00' ),
			'Saturday'           => array( '2026-08-08', '2026-08-12 23:00' ),
			'before Christmas'   => array( '2026-12-24', '2026-12-29 23:00' ),
			'date with the time' => array( '2026-08-03T23:59:59-03:00', '2026-08-05 23:00' ),
			'no date'            => array( '', null ),
		);
	}

	public function test_applies_a_payment_whose_webhook_was_lost(): void {
		$order = self::order( 'pagbank_pix', 'on-hold', array( '_pagbank_charge_id' => 'CHAR_1' ) );

		PendingOrderCheck::check( new FakeCheckApi( array( 'CHAR_1' => self::charge( 'PAID' ) ) ), $order );

		$this->assertContains( array( 'payment_complete', 'CHAR_1' ), $order->calls );
		$this->assertStringContainsString( 'without waiting for its webhook', implode( ' ', $order->notes ) );
	}

	public function test_a_payment_still_expected_leaves_the_order_alone(): void {
		$order = self::order( 'pagbank_boleto', 'on-hold', array( '_pagbank_charge_id' => 'CHAR_1' ) );

		$charge = PendingOrderCheck::check( new FakeCheckApi( array( 'CHAR_1' => self::charge( 'WAITING', 'CHAR_1', 'BOLETO' ) ) ), $order );

		$this->assertSame( 'WAITING', $charge['status'] ?? null );
		$this->assertSame( array(), $order->notes );
	}

	public function test_an_unanswered_check_changes_nothing(): void {
		$order = self::order( 'pagbank_pix', 'on-hold', array( '_pagbank_charge_id' => 'CHAR_1' ) );

		$this->assertInstanceOf( WP_Error::class, PendingOrderCheck::check( new FakeCheckApi( array() ), $order ) );
		$this->assertSame( 'on-hold', $order->status );
		$this->assertSame( array(), $order->notes );
	}

	public function test_finds_the_payment_made_on_the_page_of_pagbank(): void {
		$order = self::order( 'pagbank_checkout', 'pending', array( '_pagbank_checkout_id' => 'CHEC_1' ) );
		$api   = new FakeCheckApi(
			array(
				'CHEC_1' => array( 'orders' => array( array( 'id' => 'ORDE_1' ), array( 'id' => 'ORDE_2' ) ) ),
				'ORDE_1' => self::pagbank_order( array( self::charge( 'DECLINED', 'CHAR_1', 'CREDIT_CARD' ) ) ),
				'ORDE_2' => self::pagbank_order( array( self::charge( 'PAID', 'CHAR_2' ) ) ),
			)
		);

		PendingOrderCheck::check( $api, $order );

		$this->assertContains( array( 'payment_complete', 'CHAR_2' ), $order->calls );
		$this->assertSame( 'ORDE_2', $order->get_meta( '_pagbank_order_id' ) );
	}

	public function test_ignores_the_payment_of_another_order(): void {
		$order = self::order( 'pagbank_pay_with_pagbank', 'on-hold', array( '_pagbank_order_id' => 'ORDE_1' ) );
		$api   = new FakeCheckApi( array( 'ORDE_1' => self::pagbank_order( array( self::charge( 'PAID' ) ), '10:' . str_repeat( 'f', 32 ) ) ) );

		$this->assertNull( PendingOrderCheck::check( $api, $order ) );
		$this->assertSame( array(), $order->calls );
	}

	/**
	 * @dataProvider start_provider
	 */
	public function test_starts_with_the_first_check_of_the_method( ?int $delay, string $method, string $status, array $meta ): void {
		PendingOrderCheck::start( self::order( $method, $status, $meta ) );

		$this->assertSame( null !== $delay ? array( $delay ) : array(), array_column( $GLOBALS['pagbank_test_scheduled'], 'delay' ) );
	}

	public function start_provider(): array {
		return array(
			'Pix'                       => array( 1200, 'pagbank_pix', 'on-hold', array( '_pagbank_pix_expiration_date' => gmdate( DATE_ATOM, time() + 3600 ) ) ),
			'boleto'                    => array( 86400, 'pagbank_boleto', 'on-hold', array( '_pagbank_boleto_expiration_date' => gmdate( 'Y-m-d', time() + 5 * 86400 ) ) ),
			'card under review'         => array( 3600, 'pagbank_credit_card', 'on-hold', array() ),
			'page of PagBank'           => array( 1200, 'pagbank_checkout', 'pending', array() ),
			'paid'                      => array( null, 'pagbank_pix', 'processing', array() ),
			'another plugin'            => array( null, 'cod', 'on-hold', array() ),
			'sub-order of a marketplace' => array( null, 'pagbank_pix', 'on-hold', array( '_pagbank_environment' => '' ) ),
		);
	}

	public function test_a_check_without_an_answer_goes_on_for_one_more_day(): void {
		$rule = array(
			'type'    => 'code',
			'expires' => 1000,
		);

		$this->assertSame( 4600, PendingOrderCheck::get_next_check( $rule, 0, 1000, true ) );
		$this->assertNull( PendingOrderCheck::get_next_check( $rule, 0, 87400, true ) );
	}

	/**
	 * @dataProvider attempts_provider
	 */
	public function test_an_attempt_under_way_wins_over_a_refused_one( string $status, array $charges ): void {
		$order = self::order( 'pagbank_checkout', 'pending', array( '_pagbank_checkout_id' => 'CHEC_1' ) );
		$api   = new FakeCheckApi(
			array(
				'CHEC_1' => array( 'orders' => array( array( 'id' => 'ORDE_1' ) ) ),
				'ORDE_1' => self::pagbank_order( $charges ),
			)
		);

		PendingOrderCheck::check( $api, $order );

		$this->assertSame( $status, $order->status );
	}

	public function attempts_provider(): array {
		$declined = self::charge( 'DECLINED', 'CHAR_1', 'CREDIT_CARD' );
		$review   = self::charge( 'IN_ANALYSIS', 'CHAR_2', 'CREDIT_CARD' );

		return array(
			'refused first' => array( 'on-hold', array( $declined, $review ) ),
			'refused last'  => array( 'on-hold', array( $review, $declined ) ),
			'paid'          => array( 'processing', array( $review, $declined, self::charge( 'PAID', 'CHAR_3' ) ) ),
		);
	}

	public function test_a_pix_of_the_page_is_followed_until_its_own_expiration(): void {
		$order  = self::order( 'pagbank_checkout', 'on-hold', array( '_pagbank_checkout_expiration_date' => gmdate( DATE_ATOM, time() - 3600 ) ) );
		$charge = self::charge( 'WAITING' );

		$charge['payment_method']['pix']['expiration_date'] = gmdate( 'Y-m-d\TH:i:s', time() + 7200 ) . '.139050964Z';

		( new \ReflectionMethod( PendingOrderCheck::class, 'schedule_next' ) )->invoke( null, $order, $charge );

		$this->assertSame( array( 1200 ), array_column( $GLOBALS['pagbank_test_scheduled'], 'delay' ) );
	}

	public function test_an_attempt_without_an_answer_is_not_taken_as_refused(): void {
		$order = self::order( 'pagbank_checkout', 'pending', array( '_pagbank_checkout_id' => 'CHEC_1' ) );
		$api   = new FakeCheckApi(
			array(
				'CHEC_1' => array( 'orders' => array( array( 'id' => 'ORDE_1' ), array( 'id' => 'ORDE_2' ) ) ),
				'ORDE_1' => self::pagbank_order( array( self::charge( 'DECLINED' ) ) ),
			)
		);

		$this->assertInstanceOf( WP_Error::class, PendingOrderCheck::check( $api, $order ) );
		$this->assertSame( 'pending', $order->status );
	}

	/**
	 * @dataProvider cancelled_provider
	 */
	public function test_only_a_payment_changes_a_cancelled_order( string $expected, string $status ): void {
		$order = self::order( 'pagbank_checkout', 'cancelled', array( '_pagbank_checkout_id' => 'CHEC_1' ) );
		$api   = new FakeCheckApi(
			array(
				'CHEC_1' => array( 'orders' => array( array( 'id' => 'ORDE_1' ) ) ),
				'ORDE_1' => self::pagbank_order( array( self::charge( $status ) ) ),
			)
		);

		PendingOrderCheck::check( $api, $order );

		$this->assertSame( $expected, $order->status );
	}

	public function cancelled_provider(): array {
		return array(
			'paid'     => array( 'processing', 'PAID' ),
			'declined' => array( 'cancelled', 'DECLINED' ),
		);
	}

	public function test_a_new_payment_replaces_the_scheduled_check(): void {
		$order = self::order( 'pagbank_credit_card', 'on-hold', array() );

		PendingOrderCheck::start( $order );
		PendingOrderCheck::start( $order );

		$this->assertCount( 1, $GLOBALS['pagbank_test_scheduled'] );
	}
}
