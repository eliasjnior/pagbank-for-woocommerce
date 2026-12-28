<?php
/**
 * Tests for ErrorExplanations.
 *
 * @package PagBank_WooCommerce\Tests\Presentation
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\ErrorExplanations;
use PagBank_WooCommerce\Presentation\OrderErrorAlerts;
use PHPUnit\Framework\TestCase;

/**
 * Class ErrorExplanationsTest.
 */
class ErrorExplanationsTest extends TestCase {

	/**
	 * Parse error messages as the API client returns them.
	 *
	 * @param array ...$messages Error messages.
	 */
	private function parse( array ...$messages ): array {
		return OrderErrorAlerts::parse_errors( array( 'error_messages' => $messages ) );
	}

	/**
	 * @dataProvider order_errors_provider
	 *
	 * @param array  $error    Error message.
	 * @param string $expected Part of the explanation.
	 */
	public function test_explains_order_errors( array $error, string $expected ): void {
		$this->assertStringContainsString( $expected, ErrorExplanations::explain_order( 400, $this->parse( $error ) ) );
	}

	/**
	 * Mostly real answers, from dev/pagbank-mock/fixtures.
	 */
	public function order_errors_provider(): array {
		return array(
			'tax id'               => array( array( 'code' => '40002', 'description' => 'must be a valid CPF or CNPJ', 'parameter_name' => 'customer.tax_id' ), 'customer: CPF or CNPJ.' ),
			'e-mail size'          => array( array( 'code' => '40002', 'description' => 'size must be between 5 and 60', 'parameter_name' => 'customer.email' ), 'e-mail. It must have between 5 and 60 characters.' ),
			'missing name'         => array( array( 'code' => '40001', 'description' => 'must not be null', 'parameter_name' => 'customer.name' ), 'The order has no name' ),
			'customer name size'   => array( array( 'code' => '40002', 'description' => 'must have at most 120 characters', 'parameter_name' => 'customer.name' ), 'The limit is 120 characters.' ),
			'phone'                => array( array( 'code' => '40002', 'parameter_name' => 'customer.phones[0].number' ), 'phone number' ),
			'boleto street'        => array( array( 'code' => '40002', 'description' => 'invalid_parameter', 'parameter_name' => 'charges[0].payment_method.boleto.holder.address.street' ), 'customer: street.' ),
			'shipping number'      => array( array( 'code' => '40001', 'parameter_name' => 'shipping.address.number' ), 'no address number' ),
			'no items'             => array( array( 'code' => '40002', 'description' => 'must have at least 1 element', 'parameter_name' => 'items' ), 'no product' ),
			'item name'            => array( array( 'code' => '40002', 'description' => 'must have at most 200 characters', 'parameter_name' => 'items[1].name' ), 'name of product 2' ),
			'item quantity'        => array( array( 'code' => '40002', 'description' => 'must be between 1 and 99999', 'parameter_name' => 'items[0].quantity' ), 'quantity of product 1' ),
			'amount limits'        => array( array( 'code' => '40002', 'error' => 'THIS CHARGE DOES NOT COMPLY WITH THE MIN AND MAX AMOUNT VALUE REQUIREMENTS', 'description' => 'invalid_parameter', 'parameter_name' => 'charges[0].amount.value' ), 'order amounts' ),
			'checkout discount'    => array( array( 'error' => 'invalid_discount_value', 'parameter_name' => 'discount_amount' ), 'order amounts' ),
			'debit without 3DS'    => array( array( 'code' => '40002', 'description' => 'invalid_parameter', 'parameter_name' => 'charges[0].payment_method.authentication_method' ), '3DS' ),
			'fees not configured'  => array( array( 'error' => 'fees_not_configured', 'parameter_name' => 'payment_methods' ), 'account manager' ),
			'installment settings' => array( array( 'error' => 'max_installments_no_interest_must_not_be_1' ), 'installment settings' ),
			'repeated key'         => array( array( 'code' => 'IDEMPOTENCY_CONFLICT', 'parameter_name' => 'x-idempotency-key' ), 'twice' ),
			'unknown parameter'    => array( array( 'code' => '40003', 'error' => 'parameter_unknow' ), 'another plugin' ),
			'rate limit'           => array( array( 'code' => '40004', 'error' => 'rate_limit' ), 'too many requests' ),
		);
	}

	public function test_explains_failures_without_error_messages(): void {
		$this->assertStringContainsString( 'did not answer', ErrorExplanations::explain_order( null, array() ) );
		$this->assertStringContainsString( 'internal error', ErrorExplanations::explain_order( 500, array() ) );
		$this->assertStringContainsString( 'too many requests', ErrorExplanations::explain_order( 429, array() ) );
	}

	public function test_joins_explanations_without_repeating_them(): void {
		$amount = array( 'error' => 'invalid_discount_value' );
		$text   = ErrorExplanations::explain_order( 400, $this->parse( $amount, $amount, array( 'code' => '40002', 'parameter_name' => 'customer.email' ) ) );

		$this->assertSame( 1, substr_count( $text, 'order amounts' ) );
		$this->assertStringContainsString( 'e-mail', $text );
	}

	public function test_does_not_guess_unknown_errors(): void {
		$this->assertSame( '', ErrorExplanations::explain_order( 400, $this->parse( array( 'code' => '49999', 'parameter_name' => 'something.new' ) ) ) );
		$this->assertSame( '', ErrorExplanations::explain_order( 400, $this->parse( array( 'code' => '40002', 'description' => 'invalid_parameter' ) ) ) );
		$this->assertSame( '', ErrorExplanations::explain_refund( $this->parse( array( 'code' => '49999' ) )[0] ) );
	}

	/**
	 * @dataProvider refund_errors_provider
	 *
	 * @param array  $error    Error message.
	 * @param string $expected Part of the explanation.
	 */
	public function test_explains_refund_errors( array $error, string $expected ): void {
		$this->assertStringContainsString( $expected, ErrorExplanations::explain_refund( $this->parse( $error )[0] ) );
	}

	/**
	 * All but the last two are real production or sandbox answers.
	 */
	public function refund_errors_provider(): array {
		$unavailable = static fn( string $description ): array => array( 'code' => '40008', 'message' => 'refund_temporarily_unavailable', 'description' => $description );

		return array(
			'balance'         => array( $unavailable( 'Insufficient balance to refund transaction.' ), 'available balance' ),
			'first minute'    => array( $unavailable( 'Transaction is not found.' ), 'right after' ),
			'in progress'     => array( $unavailable( 'There is a refund in progress. Try again in a few minutes.' ), 'another refund' ),
			'blocked'         => array( $unavailable( 'Transaction blocked. Try again in a few minutes.' ), 'another refund' ),
			'invalid status'  => array( array( 'code' => '40007', 'message' => 'unable_refund', 'description' => 'Invalid transaction status to refund.' ), 'already refunded or cancelled' ),
			'another account' => array( array( 'code' => 'resource_not_found', 'message' => 'Resource not found.' ), 'another PagBank account' ),
			'credentials'     => array( array( 'code' => 'UNAUTHORIZED', 'description' => 'Invalid credential. Review AUTHORIZATION header' ), 'Reconnect' ),
			'other temporary' => array( $unavailable( '' ), 'temporarily unavailable' ),
			'amount'          => array( array( 'code' => '40002', 'parameter_name' => 'amount.value' ), 'refund amount' ),
		);
	}
}
