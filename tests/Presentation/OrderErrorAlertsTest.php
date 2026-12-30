<?php
/**
 * OrderErrorAlerts tests.
 *
 * @package PagBank_WooCommerce
 */

use PagBank_WooCommerce\Presentation\OrderErrorAlerts;
use PHPUnit\Framework\TestCase;

/**
 * Class OrderErrorAlertsTest.
 */
class OrderErrorAlertsTest extends TestCase {

	private const NOW = 1800000000;
	private const DAY = 86400;

	/**
	 * Build a PagBank error body.
	 *
	 * @param array ...$messages Error messages.
	 */
	private function body( array ...$messages ): array {
		return array( 'error_messages' => $messages );
	}

	/**
	 * The missing Pix key from a real sandbox response.
	 */
	public function test_classifies_missing_pix_key(): void {
		$errors = OrderErrorAlerts::parse_errors(
			$this->body(
				array(
					'code'           => '40010',
					'error'          => 'PIX_KEY_NOT_FOUND',
					'description'    => 'Pix key was not found for pix payment method',
					'parameter_name' => 'charges[0].payment_method.type',
				)
			)
		);

		$this->assertSame( OrderErrorAlerts::KEY_PIX_KEY_NOT_FOUND, OrderErrorAlerts::classify( 400, $errors ) );
		$this->assertSame(
			'Pix key was not found for pix payment method (code 40010, PIX_KEY_NOT_FOUND, field charges[0].payment_method.type); HTTP 400',
			OrderErrorAlerts::describe_errors( 400, $errors )
		);
	}

	/**
	 * Charge errors carry the identifier in the description.
	 */
	public function test_classifies_missing_pix_key_by_description(): void {
		$errors = OrderErrorAlerts::parse_errors( $this->body( array( 'description' => 'pix_key_not_found' ) ) );

		$this->assertSame( OrderErrorAlerts::KEY_PIX_KEY_NOT_FOUND, OrderErrorAlerts::classify( 400, $errors ) );
	}

	/**
	 * Split errors, by identifier or by the rejected field.
	 */
	public function test_classifies_split_errors(): void {
		$this->assertSame( OrderErrorAlerts::KEY_SPLIT, OrderErrorAlerts::classify( 400, OrderErrorAlerts::parse_errors( $this->body( array( 'error' => 'account_inactive' ) ) ) ) );
		$this->assertSame(
			OrderErrorAlerts::KEY_SPLIT,
			OrderErrorAlerts::classify( 404, OrderErrorAlerts::parse_errors( $this->body( array( 'error' => 'invalid_id', 'parameter_name' => 'receivers.account.id' ) ) ) )
		);
		$this->assertSame(
			OrderErrorAlerts::KEY_SPLIT,
			OrderErrorAlerts::classify( 403, OrderErrorAlerts::parse_errors( $this->body( array( 'error' => 'forbidden', 'parameter_name' => 'splits.receivers' ) ) ) )
		);
	}

	/**
	 * What the sandbox answered to each refused split; most of them name no field.
	 */
	public function test_classifies_the_split_errors_of_the_sandbox(): void {
		$fixture = json_decode( file_get_contents( __DIR__ . '/../../dev/pagbank-mock/fixtures/split.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$refused = array_filter( $fixture['exchanges'], fn( array $exchange ) => 400 === $exchange['status'] );
		$answers = array_column( $refused, 'response', 'step' );

		$answers['vendor without a seller account'] = $this->body(
			array(
				'code'        => '40002',
				'error'       => 'SELLER_ACCOUNT_REQUIRED',
				'description' => 'One or more split receivers cannot receive payments.',
			)
		);

		$this->assertGreaterThan( 5, count( $answers ) );

		foreach ( $answers as $step => $answer ) {
			$is_fee = str_contains( (string) json_encode( $answer ), 'PagSeguro fees' );

			$this->assertSame( $is_fee ? OrderErrorAlerts::KEY_SPLIT_FEE : OrderErrorAlerts::KEY_SPLIT, OrderErrorAlerts::classify( 400, OrderErrorAlerts::parse_errors( $answer ) ), $step );
		}
	}

	/**
	 * Credential and permission failures need the admin whatever the body says.
	 */
	public function test_classifies_by_http_status(): void {
		$this->assertSame( OrderErrorAlerts::KEY_UNAUTHORIZED, OrderErrorAlerts::classify( 401, array() ) );
		$this->assertSame( OrderErrorAlerts::KEY_FORBIDDEN, OrderErrorAlerts::classify( 403, OrderErrorAlerts::parse_errors( $this->body( array( 'error' => 'forbidden' ) ) ) ) );
	}

	/**
	 * The firewall answers only `{"message": "Forbidden"}`, which says nothing about the account.
	 */
	public function test_tells_the_firewall_from_a_missing_permission(): void {
		$this->assertSame( OrderErrorAlerts::KEY_BLOCKED, OrderErrorAlerts::classify( 403, OrderErrorAlerts::parse_errors( array( 'message' => 'Forbidden' ) ) ) );
		$this->assertStringContainsString( 'security filter', OrderErrorAlerts::get_admin_message( OrderErrorAlerts::KEY_BLOCKED ) );
	}

	/**
	 * Customer data errors and transient errors are not admin alerts.
	 */
	public function test_leaves_other_errors_alone(): void {
		$tax_id = OrderErrorAlerts::parse_errors( $this->body( array( 'code' => '40002', 'error' => 'invalid_parameter', 'parameter_name' => 'customer.tax_id' ) ) );

		$this->assertNull( OrderErrorAlerts::classify( 400, $tax_id ) );
		$this->assertNull( OrderErrorAlerts::classify( 400, OrderErrorAlerts::parse_errors( $this->body( array( 'code' => '40004', 'error' => 'rate_limit' ) ) ) ) );
		$this->assertNull( OrderErrorAlerts::classify( 500, array() ) );
		$this->assertNull( OrderErrorAlerts::classify( null, array() ) );
	}

	/**
	 * Malformed bodies parse to nothing.
	 */
	public function test_parses_malformed_bodies(): void {
		$this->assertSame( array(), OrderErrorAlerts::parse_errors( null ) );
		$this->assertSame( array(), OrderErrorAlerts::parse_errors( 'error' ) );
		$this->assertSame( array(), OrderErrorAlerts::parse_errors( array( 'error_messages' => 'x' ) ) );
		$this->assertSame( array(), OrderErrorAlerts::parse_errors( array( 'error_messages' => array( 'x' ) ) ) );
	}

	/**
	 * The customer is told what to fix when the field is theirs.
	 */
	public function test_customer_fixable_messages(): void {
		$message = static function ( string $parameter ): ?string {
			return OrderErrorAlerts::get_customer_fixable_message( OrderErrorAlerts::parse_errors( array( 'error_messages' => array( array( 'error' => 'invalid_parameter', 'parameter_name' => $parameter ) ) ) ) );
		};

		$this->assertStringContainsString( 'CPF/CNPJ', $message( 'customer.tax_id' ) );
		$this->assertStringContainsString( 'CPF/CNPJ', $message( 'charges[0].payment_method.boleto.holder.tax_id' ) );
		$this->assertStringContainsString( 'e-mail provided', $message( 'customer.email' ) );
		$this->assertStringContainsString( 'phone number', $message( 'customer.phones[0].number' ) );
		$this->assertStringContainsString( 'cardholder name', $message( 'charges[0].payment_method.card.holder.name' ) );
		$this->assertStringContainsString( 'name provided', $message( 'customer.name' ) );
		$this->assertStringContainsString( 'address provided', $message( 'shipping.address.postal_code' ) );
		$this->assertNull( $message( 'charges[0].amount.value' ) );
		$this->assertNull( $message( 'items[0].name' ) );
		$this->assertNull( OrderErrorAlerts::get_customer_fixable_message( array() ) );
	}

	/**
	 * On the page of an order, an address it cannot edit is a matter for the store.
	 */
	public function test_address_message_on_the_order_pay_page(): void {
		$message = static function ( string $parameter, array $data ): ?string {
			return OrderErrorAlerts::get_customer_fixable_message( array( array( 'parameter_name' => $parameter ) ), new WC_Order( 1, '', false, $data ) );
		};
		$boleto  = 'charges[0].payment_method.boleto.holder.address.postal_code';

		$this->assertStringContainsString( 'Check the postcode', $message( 'shipping.address.postal_code', array( '_billing_country' => 'BR' ) ) );
		$this->assertStringContainsString( 'Contact the store', $message( 'shipping.address.postal_code', array( '_shipping_address_1' => 'Rua Augusta' ) ) );
		$this->assertStringContainsString( 'Check the postcode', $message( $boleto, array( '_shipping_address_1' => 'Rua Augusta' ) ) );
		$this->assertStringContainsString( 'Contact the store', $message( $boleto, array( '_billing_country' => 'US' ) ) );
	}

	/**
	 * Occurrences accumulate while the alert is live and start over after it lapses.
	 */
	public function test_merge_alert(): void {
		$first = OrderErrorAlerts::merge_alert( null, 'pagbank_pix', 'x', 10, self::NOW );

		$this->assertSame( 1, $first['count'] );
		$this->assertSame( self::NOW, $first['first_at'] );
		$this->assertSame( 0, $first['notified_at'] );

		$first['notified_at'] = self::NOW;
		$second               = OrderErrorAlerts::merge_alert( $first, 'pagbank_pix', 'y', 11, self::NOW + 60 );

		$this->assertSame( 2, $second['count'] );
		$this->assertSame( self::NOW, $second['first_at'] );
		$this->assertSame( self::NOW, $second['notified_at'] );
		$this->assertSame( 11, $second['order_id'] );
		$this->assertSame( 'y', $second['details'] );

		$lapsed = OrderErrorAlerts::merge_alert( $second, 'pagbank_pix', 'z', 12, self::NOW + 8 * self::DAY );

		$this->assertSame( 1, $lapsed['count'] );
		$this->assertSame( 0, $lapsed['notified_at'] );
	}

	/**
	 * The admin is emailed right away, then at most daily while it keeps failing.
	 */
	public function test_should_notify(): void {
		$alert = OrderErrorAlerts::merge_alert( null, 'pagbank_pix', 'x', 10, self::NOW );

		$this->assertTrue( OrderErrorAlerts::should_notify( $alert, self::NOW ) );

		$alert['notified_at'] = self::NOW;

		$this->assertFalse( OrderErrorAlerts::should_notify( $alert, self::NOW + self::DAY - 1 ) );
		$this->assertTrue( OrderErrorAlerts::should_notify( $alert, self::NOW + self::DAY ) );
	}

	/**
	 * Alerts lapse after a week without occurrences.
	 */
	public function test_is_active(): void {
		$alert = array( 'last_at' => self::NOW );

		$this->assertTrue( OrderErrorAlerts::is_active( $alert, self::NOW + 7 * self::DAY - 1 ) );
		$this->assertFalse( OrderErrorAlerts::is_active( $alert, self::NOW + 7 * self::DAY ) );
	}

	/**
	 * A success clears its own gateway's alerts, and credential alerts from any gateway, in the same environment only.
	 */
	public function test_is_resolved_by(): void {
		$pix = array( 'gateway' => 'pagbank_pix' );

		$this->assertTrue( OrderErrorAlerts::is_resolved_by( 'production:pix_key_not_found', $pix, 'production', 'pagbank_pix' ) );
		$this->assertFalse( OrderErrorAlerts::is_resolved_by( 'production:pix_key_not_found', $pix, 'production', 'pagbank_boleto' ) );
		$this->assertFalse( OrderErrorAlerts::is_resolved_by( 'production:pix_key_not_found', $pix, 'sandbox', 'pagbank_pix' ) );
		$this->assertTrue( OrderErrorAlerts::is_resolved_by( 'production:unauthorized', $pix, 'production', 'pagbank_boleto' ) );
		$this->assertFalse( OrderErrorAlerts::is_resolved_by( 'sandbox:unauthorized', $pix, 'production', 'pagbank_boleto' ) );
	}

	/**
	 * A decline comes back on a created order, so only an authorized charge of the same gateway clears it.
	 */
	public function test_merchant_decline_is_resolved_by_an_authorized_charge_only(): void {
		$alert = array( 'gateway' => 'pagbank_credit_card' );
		$id    = 'production:' . OrderErrorAlerts::KEY_MERCHANT_DECLINE;

		$this->assertFalse( OrderErrorAlerts::is_resolved_by( $id, $alert, 'production', 'pagbank_credit_card' ) );
		$this->assertFalse( OrderErrorAlerts::is_resolved_by( $id, $alert, 'production', 'pagbank_credit_card', array( 'status' => 'DECLINED' ) ) );
		$this->assertFalse( OrderErrorAlerts::is_resolved_by( $id, $alert, 'production', 'pagbank_credit_card', array( 'status' => 'IN_ANALYSIS' ) ) );
		$this->assertFalse( OrderErrorAlerts::is_resolved_by( $id, $alert, 'production', 'pagbank_google_pay', array( 'status' => 'PAID' ) ) );
		$this->assertTrue( OrderErrorAlerts::is_resolved_by( $id, $alert, 'production', 'pagbank_credit_card', array( 'status' => 'PAID' ) ) );
		$this->assertTrue( OrderErrorAlerts::is_resolved_by( $id, $alert, 'production', 'pagbank_credit_card', array( 'status' => 'AUTHORIZED' ) ) );
	}

	/**
	 * Only declines the store must solve become alerts, described with the codes the admin gives PagBank support.
	 */
	public function test_describe_merchant_decline(): void {
		$merchant = array(
			'payment_response' => array(
				'code'     => '20017',
				'message'  => 'TRANSACAO NAO PERMITIDA',
				'raw_data' => array( 'reason_code' => '03' ),
			),
		);

		$this->assertSame( 'TRANSACAO NAO PERMITIDA (code 20017, reason_code 03)', OrderErrorAlerts::describe_merchant_decline( $merchant ) );
		$this->assertSame(
			'LOJISTA, CONTATE O ADQUIRENTE (code 20999)',
			OrderErrorAlerts::describe_merchant_decline(
				array(
					'payment_response' => array(
						'code'    => '20999',
						'message' => 'LOJISTA, CONTATE O ADQUIRENTE',
					),
				)
			)
		);
		$this->assertNull( OrderErrorAlerts::describe_merchant_decline( array( 'payment_response' => array( 'code' => '20003' ) ) ) );
		$this->assertNull( OrderErrorAlerts::describe_merchant_decline( array( 'status' => 'DECLINED' ) ) );
	}

	/**
	 * A customer-side decline only gets the order note, once per charge.
	 */
	public function test_customer_side_decline_only_adds_the_note(): void {
		$order  = new WC_Order( 1, 'pagbank_credit_card' );
		$charge = array(
			'id'               => 'CHAR_1',
			'payment_response' => array( 'code' => '20003' ),
		);

		OrderErrorAlerts::handle_declined_charge( 'production', $order, $charge );
		OrderErrorAlerts::handle_declined_charge( 'production', $order, $charge );

		$this->assertCount( 1, $order->notes );
	}

	/**
	 * Each alert has its own subject, and none says that every payment fails.
	 */
	public function test_alert_emails(): void {
		$GLOBALS['pagbank_test_mails']          = array();
		$GLOBALS['pagbank_test_options']        = array();
		$GLOBALS['pagbank_test_renewal_orders'] = array( 8 );

		$gateway = new class() extends WC_Payment_Gateway {
			public $id = 'pagbank_pix';

			public function get_title() {
				return 'Pague com Pix';
			}
		};

		$errors = array(
			array( 400, array( 'code' => '40010' ) ),
			array( 400, array( 'error' => 'account_inactive' ) ),
			array( 401, array( 'code' => 'UNAUTHORIZED' ) ),
			array( 403, array( 'code' => '40300' ) ),
			array( 403, null ),
		);

		foreach ( $errors as list( $status, $message ) ) {
			$data = $this->body( ...array_filter( array( $message ) ) ) + array( 'http_status' => $status );

			OrderErrorAlerts::handle_order_error( $gateway, 'production', new WC_Order( 7 ), new WP_Error( 'x', 'x', $data ), '' );
		}

		$decline = array(
			'id'               => 'CHAR_1',
			'payment_response' => array( 'code' => '20999' ),
		);

		OrderErrorAlerts::handle_declined_charge( 'production', new WC_Order( 8, 'pagbank_credit_card' ), $decline );

		$mails = $GLOBALS['pagbank_test_mails'];

		unset( $GLOBALS['pagbank_test_mails'], $GLOBALS['pagbank_test_options'], $GLOBALS['pagbank_test_renewal_orders'] );

		$this->assertCount( 6, array_unique( array_column( $mails, 'subject' ) ) );
		$this->assertStringNotContainsString( 'payments are failing', implode( array_column( $mails, 'subject' ) ) );

		foreach ( $mails as $index => $mail ) {
			$is_renewal = 5 === $index;

			$this->assertStringContainsString( $is_renewal ? 'Payment method: PagBank Credit Card' : 'Payment method: PagBank Pix', $mail['message'] );
			$this->assertSame( $is_renewal, str_contains( $mail['message'], 'the renewal was not paid' ) );
			$this->assertSame( ! $is_renewal, str_contains( $mail['message'], 'choose another payment method' ) );
			$this->assertSame( 2 === $index, str_contains( $mail['message'], '>Reconnect to PagBank</a>' ) );
		}
	}
}
