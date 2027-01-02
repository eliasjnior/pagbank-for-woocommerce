<?php
/**
 * Tests for the charge that checks a card added in My Account.
 *
 * @package PagBank_WooCommerce\Tests
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\Api;
use PagBank_WooCommerce\Presentation\ApiHelpers;
use PagBank_WooCommerce\Presentation\CardCheck;
use PHPUnit\Framework\TestCase;
use WC_Order;
use WP_Error;

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test doubles.

/**
 * Api that answers refunds from a queue and records the idempotency keys.
 */
class FakeCardCheckApi extends Api {

	public $keys = array();
	public $answers;
	public $order;

	public function __construct( array $answers, $order = null ) {
		$this->answers = $answers;
		$this->order   = $order ?? new WP_Error( 'pagbank_get_order_failed' );
	}

	public function refund( string $charge_id, float $amount, ?string $idempotency_key = null, ?array $debits = null ) {
		$this->keys[] = $idempotency_key;

		return array_shift( $this->answers ) ?? new WP_Error( 'pagbank_charge_refund_failed' );
	}

	public function get_order( string $order_id, ?string $access_token = null ) {
		return $this->order;
	}
}

/**
 * Billing data of a customer.
 */
class FakeBilling extends WC_Order {

	public $props;

	public function __construct( array $props, array $meta ) {
		parent::__construct( 0, '', false, $meta );
		$this->props = $props;
	}

	public function get_formatted_billing_full_name() {
		return trim( $this->props['first_name'] . ' ' . $this->props['last_name'] );
	}

	public function __call( $name, $arguments ) {
		return $this->props[ substr( $name, strlen( 'get_billing_' ) ) ] ?? '';
	}
}

/**
 * Class CardCheckTest.
 */
class CardCheckTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['pagbank_test_scheduled'] = array();
		$GLOBALS['pagbank_test_mails']     = array();
		$GLOBALS['pagbank_test_logs']      = array();
	}

	private static function charge( string $status ): array {
		return array(
			'id'     => 'CHAR_1',
			'status' => $status,
			'amount' => array( 'summary' => array( 'refunded' => 'CANCELED' === $status ? 100 : 0 ) ),
		);
	}

	public function test_a_confirmed_refund_leaves_nothing_scheduled(): void {
		CardCheck::refund( new FakeCardCheckApi( array( self::charge( 'CANCELED' ) ) ), 'sandbox', 'ORDE_1', 'CHAR_1' );

		$this->assertSame( array(), $GLOBALS['pagbank_test_scheduled'] );
	}

	public function test_a_refused_refund_is_retried_after_the_first_minute(): void {
		CardCheck::refund( new FakeCardCheckApi( array() ), 'sandbox', 'ORDE_1', 'CHAR_1' );

		$this->assertCount( 1, $GLOBALS['pagbank_test_scheduled'] );
		$this->assertSame( array( 'sandbox', 'ORDE_1', 'CHAR_1', 0 ), $GLOBALS['pagbank_test_scheduled'][0]['args'] );
		$this->assertEqualsWithDelta( 60, $GLOBALS['pagbank_test_scheduled'][0]['delay'], 1 );
	}

	public function test_a_charge_refunded_meanwhile_is_not_retried(): void {
		$api = new FakeCardCheckApi( array(), array( 'charges' => array( self::charge( 'CANCELED' ) ) ) );

		CardCheck::run_retry( $api, 'sandbox', 'ORDE_1', 'CHAR_1', 0 );

		$this->assertSame( array(), $GLOBALS['pagbank_test_scheduled'] );
		$this->assertSame( array(), $GLOBALS['pagbank_test_mails'] );
	}

	public function test_every_attempt_has_its_own_key_and_the_admin_hears_of_the_last(): void {
		$GLOBALS['pagbank_test_options']['admin_email'] = 'admin@example.com';

		$api = new FakeCardCheckApi( array(), array( 'charges' => array( self::charge( 'PAID' ) ) ) );

		CardCheck::refund( $api, 'sandbox', 'ORDE_1', 'CHAR_1' );

		$retries = 0;
		$action  = array_shift( $GLOBALS['pagbank_test_scheduled'] );

		while ( null !== $action ) {
			$this->assertSame( array(), $GLOBALS['pagbank_test_mails'] );
			CardCheck::run_retry( $api, ...$action['args'] );
			++$retries;
			$action = array_shift( $GLOBALS['pagbank_test_scheduled'] );
		}

		$this->assertSame( 6, $retries );
		$this->assertCount( 7, array_unique( $api->keys ) );
		$this->assertCount( 1, $GLOBALS['pagbank_test_mails'] );
		$this->assertStringContainsString( 'CHAR_1', $GLOBALS['pagbank_test_mails'][0]['message'] );
	}

	private static function billing( array $props = array(), array $meta = array() ): FakeBilling {
		return new FakeBilling(
			$props + array(
				'first_name' => 'Maria',
				'last_name'  => 'Silva',
				'email'      => 'maria@example.com',
			),
			$meta + array(
				'_billing_persontype' => '1',
				'_billing_cpf'        => '529.982.247-25',
			)
		);
	}

	public function test_payment_data_charges_one_real_and_stores_the_card(): void {
		$data   = ApiHelpers::get_card_check_payment_data( self::billing(), 7, 'encrypted', 'Maria Silva', '3DS_1' );
		$charge = $data['charges'][0];

		$this->assertStringStartsWith( 'card-check-7-', $data['reference_id'] );
		$this->assertArrayNotHasKey( 'notification_urls', $data );
		$this->assertSame( 100, $charge['amount']['value'] );
		$this->assertTrue( $charge['payment_method']['card']['store'] );
		$this->assertSame( '3DS_1', $charge['payment_method']['authentication_method']['id'] );
		$this->assertSame( '52998224725', $data['customer']['tax_id'] );
	}

	/**
	 * @dataProvider customer_data_provider
	 */
	public function test_has_customer_data( array $props, array $meta, bool $expected ): void {
		$this->assertSame( $expected, ApiHelpers::has_customer_data( self::billing( $props, $meta ) ) );
	}

	public function customer_data_provider(): array {
		$company = array(
			'_billing_persontype' => '2',
			'_billing_cnpj'       => '11.222.333/0001-81',
		);

		return array(
			'person'              => array( array(), array(), true ),
			'without surname'     => array( array( 'last_name' => '' ), array(), false ),
			'without e-mail'      => array( array( 'email' => '' ), array(), false ),
			'without CPF'         => array( array(), array( '_billing_cpf' => '' ), false ),
			'one-word company'    => array( array( 'company' => 'Acme' ), $company, true ),
			'nothing filled in'   => array( array( 'first_name' => '', 'last_name' => '', 'email' => '' ), array( '_billing_cpf' => '' ), false ),
		);
	}
}
