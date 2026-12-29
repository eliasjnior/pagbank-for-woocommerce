<?php
/**
 * Tests for CPF/CNPJ parsing helpers, including the new alphanumeric CNPJ format.
 *
 * @package PagBank_WooCommerce\Tests\Presentation
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\Helpers;
use PHPUnit\Framework\TestCase;

/**
 * Class HelpersTest.
 */
class HelpersTest extends TestCase {

	/**
	 * With the alphanumeric flag OFF (default), an alphanumeric CNPJ must be
	 * rejected because letters are stripped and the value no longer validates.
	 */
	public function test_parse_rejects_alphanumeric_cnpj_when_flag_disabled(): void {
		$parsed = Helpers::parse_cpf_or_cnpj( '12.ABC.345/01DE-35' );

		$this->assertFalse( $parsed['is_valid'] );
		$this->assertSame( 'unknown', $parsed['type'] );
		$this->assertNull( $parsed['value'] );
	}

	/**
	 * A traditional numeric CNPJ keeps working regardless of the flag.
	 */
	public function test_parse_accepts_numeric_cnpj_when_flag_disabled(): void {
		$parsed = Helpers::parse_cpf_or_cnpj( '11.222.333/0001-81' );

		$this->assertTrue( $parsed['is_valid'] );
		$this->assertSame( 'cnpj', $parsed['type'] );
		$this->assertSame( '11222333000181', $parsed['value'] );
	}

	/**
	 * With the flag OFF, sanitize_cnpj keeps the legacy digits-only behavior.
	 */
	public function test_sanitize_cnpj_strips_letters_when_flag_disabled(): void {
		$this->assertSame( '123450135', Helpers::sanitize_cnpj( '12.ABC.345/01DE-35' ) );
	}

	/**
	 * With the alphanumeric flag ON, the whole CPF/CNPJ pipeline must preserve
	 * letters and validate/format the new alphanumeric CNPJ end-to-end.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_alphanumeric_cnpj_is_supported_when_flag_enabled(): void {
		define( 'PAGBANK_FEATURE_FLAG_ALPHANUMERIC_CNPJ_ENABLED', true );

		// Sanitization preserves letters and uppercases them.
		$this->assertSame( '12ABC34501DE35', Helpers::sanitize_cnpj( '12.abc.345/01de-35' ) );

		// Parsing recognizes the alphanumeric CNPJ and returns the raw value.
		$parsed = Helpers::parse_cpf_or_cnpj( '12.ABC.345/01DE-35' );
		$this->assertTrue( $parsed['is_valid'] );
		$this->assertSame( 'cnpj', $parsed['type'] );
		$this->assertSame( '12ABC34501DE35', $parsed['value'] );

		// Formatting applies the standard CNPJ mask to the alphanumeric value.
		$this->assertSame( '12.ABC.345/01DE-35', Helpers::format_cnpj( '12ABC34501DE35' ) );

		// Traditional numeric CNPJ and CPF remain valid with the flag enabled.
		$numeric = Helpers::parse_cpf_or_cnpj( '11.222.333/0001-81' );
		$this->assertTrue( $numeric['is_valid'] );
		$this->assertSame( 'cnpj', $numeric['type'] );
		$this->assertSame( '11222333000181', $numeric['value'] );

		$cpf = Helpers::parse_cpf_or_cnpj( '111.444.777-35' );
		$this->assertTrue( $cpf['is_valid'] );
		$this->assertSame( 'cpf', $cpf['type'] );
		$this->assertSame( '11144477735', $cpf['value'] );
	}

	/**
	 * Regression: the international format's +55 was read back as the DDD,
	 * turning "+55 11 99999-9999" into "(55) 11999-9999".
	 *
	 * @dataProvider cellphone_format_provider
	 */
	public function test_format_cellphone( string $input, string $expected ): void {
		$this->assertSame( $expected, Helpers::format_cellphone( $input ) );
	}

	public function cellphone_format_provider(): array {
		return array(
			'as typed'                   => array( '(11) 99999-9999', '(11) 99999-9999' ),
			'digits only'                => array( '11999999999', '(11) 99999-9999' ),
			'the old stored format'      => array( '+55 11 99999-9999', '(11) 99999-9999' ),
			'E164'                       => array( '+5511999999999', '(11) 99999-9999' ),
			'landline length'            => array( '(11) 3333-3333', '(11) 3333-3333' ),
			'area code 55 is a real DDD' => array( '(55) 99999-9999', '(55) 99999-9999' ),
		);
	}

	/**
	 * Keeping the raw value lets validation show what the customer typed.
	 */
	public function test_format_cellphone_keeps_unparseable_input(): void {
		$this->assertSame( '', Helpers::format_cellphone( '' ) );
		$this->assertSame( 'abc', Helpers::format_cellphone( 'abc' ) );
	}

	/**
	 * Otherwise the stored value drifts every time the customer reopens the
	 * checkout.
	 */
	public function test_format_cellphone_is_idempotent(): void {
		$once  = Helpers::format_cellphone( '+55 11 99999-9999' );
		$twice = Helpers::format_cellphone( $once );

		$this->assertSame( $once, $twice );
	}

	/**
	 * @dataProvider cellphone_validity_provider
	 */
	public function test_is_valid_cellphone( string $input, bool $expected ): void {
		$this->assertSame( $expected, Helpers::is_valid_cellphone( $input ) );
	}

	public function cellphone_validity_provider(): array {
		return array(
			'national'      => array( '(11) 99999-9999', true ),
			'international' => array( '+55 11 99999-9999', true ),
			'digits only'   => array( '11999999999', true ),
			'empty'         => array( '', false ),
			'letters'       => array( 'abc', false ),
			'too short'     => array( '1199', false ),
			'bad area code' => array( '(00) 99999-9999', false ),
		);
	}

	/**
	 * The legacy checkout renders the notice queue, so the message must be there.
	 */
	public function test_add_payment_error_notice_queues_on_the_legacy_checkout(): void {
		$GLOBALS['pagbank_test_notices']              = array();
		$GLOBALS['pagbank_test_is_store_api_request'] = false;

		Helpers::add_payment_error_notice( 'Pagamento recusado.' );

		$this->assertSame(
			array(
				array(
					'message' => 'Pagamento recusado.',
					'type'    => 'error',
				),
			),
			$GLOBALS['pagbank_test_notices']
		);
	}

	/**
	 * A notice queued during a Store API request is never flushed, and the next
	 * place-order request turns it into a 409 cart error that blocks the retry.
	 */
	public function test_add_payment_error_notice_queues_nothing_on_the_store_api(): void {
		$GLOBALS['pagbank_test_notices']              = array();
		$GLOBALS['pagbank_test_is_store_api_request'] = true;

		Helpers::add_payment_error_notice( 'Pagamento recusado.' );

		$this->assertSame( array(), $GLOBALS['pagbank_test_notices'] );
	}

	/**
	 * Floats such as 19.99 * 100 land just below the integer, so the cast alone dropped a cent.
	 *
	 * @dataProvider money_cents_provider
	 */
	public function test_format_money_cents_rounds_to_nearest_cent( float $value, int $expected ): void {
		$this->assertSame( $expected, Helpers::format_money_cents( $value ) );
	}

	public function money_cents_provider(): array {
		return array(
			'19.99'    => array( 19.99, 1999 ),
			'9.95'     => array( 9.95, 995 ),
			'4.35'     => array( 4.35, 435 ),
			'1.15'     => array( 1.15, 115 ),
			'0.57'     => array( 0.57, 57 ),
			'39.90'    => array( 39.90, 3990 ),
			'129.90'   => array( 129.90, 12990 ),
			'zero'     => array( 0.0, 0 ),
			'negative' => array( -19.99, -1999 ),
		);
	}

	/**
	 * Covers every combination of the 3DS settings and what the checkout posts.
	 *
	 * @dataProvider threeds_requirement_provider
	 *
	 * @param bool        $enabled           Whether 3DS is required.
	 * @param bool        $allow_unsupported Whether payments without 3DS authentication are accepted.
	 * @param string|null $id                Posted authentication id.
	 * @param string|null $status            Posted authentication status.
	 * @param bool        $expected          Expected result.
	 */
	public function test_is_threeds_requirement_met( bool $enabled, bool $allow_unsupported, ?string $id, ?string $status, bool $expected ): void {
		$this->assertSame( $expected, Helpers::is_threeds_requirement_met( $enabled, $allow_unsupported, $id, $status ) );
	}

	/**
	 * Cases for test_is_threeds_requirement_met.
	 */
	public function threeds_requirement_provider(): array {
		$id = '3DS_EFE7F199-FCA1-47AC-8F8D-3E4D23678481';

		return array(
			'3DS disabled'                                => array( false, false, null, null, true ),
			'authenticated card'                          => array( true, false, $id, null, true ),
			'no authentication'                           => array( true, false, null, null, false ),
			'empty id'                                    => array( true, true, '', null, false ),
			'not eligible, store rejects them'            => array( true, false, null, 'AUTH_NOT_SUPPORTED', false ),
			'not eligible, store accepts them'            => array( true, true, null, 'AUTH_NOT_SUPPORTED', true ),
			'store accepts them, but no status posted'    => array( true, true, null, null, false ),
			'store accepts them, but PagBank denied card' => array( true, true, null, 'CHANGE_PAYMENT_METHOD', false ),
		);
	}

	/**
	 * A foreign cellphone keeps its country code, a Brazilian one never had it.
	 */
	public function test_cellphone_of_another_country(): void {
		$this->assertTrue( Helpers::is_valid_cellphone( '+351 912345678' ) );
		$this->assertFalse( Helpers::is_valid_cellphone( '+351 12' ) );
		$this->assertSame( '+351 912 345 678', Helpers::format_cellphone( '+351 912345678' ) );
		$this->assertSame( '(11) 98765-4321', Helpers::format_cellphone( '+55 11987654321' ) );
	}

	/**
	 * The posted value only counts when the customer could choose it, and is never below one.
	 *
	 * @dataProvider installments_provider
	 *
	 * @param bool        $is_choice_allowed Whether the customer chooses installments.
	 * @param string|null $posted            Posted value.
	 * @param int         $expected          Expected installments.
	 */
	public function test_resolve_installments( bool $is_choice_allowed, ?string $posted, int $expected ): void {
		$this->assertSame( $expected, Helpers::resolve_installments( $is_choice_allowed, $posted ) );
	}

	/**
	 * Cases for test_resolve_installments.
	 */
	public function installments_provider(): array {
		return array(
			'chosen'                 => array( true, '12', 12 ),
			'nothing posted'         => array( true, null, 1 ),
			'empty'                  => array( true, '', 1 ),
			'zero'                   => array( true, '0', 1 ),
			'negative'               => array( true, '-3', 1 ),
			'tampered, not a choice' => array( false, '12', 1 ),
			'nothing, not a choice'  => array( false, null, 1 ),
		);
	}

	/**
	 * Every copy WooCommerce keeps of an order: the post, its meta, its items, its refunds and the HPOS caches.
	 */
	public function test_fresh_order_skips_every_cache(): void {
		$order = new \WC_Order( 5 );

		$GLOBALS['pagbank_test_orders']        = array( 5 => $order );
		$GLOBALS['pagbank_test_stale_orders']  = array( 5 => new \WC_Order( 5 ) );
		$GLOBALS['pagbank_test_cache_deletes'] = array();

		$this->assertSame( $order, Helpers::get_fresh_order( 5 ) );
		$this->assertSame(
			array(
				array( 5, 'posts' ),
				array( 'orders_meta_5', 'orders' ),
				array( 'order-items-5', 'orders' ),
				array( 'orders_prefix_refunds5', 'orders' ),
				array( 'orders_prefix_refund_ids5', 'orders' ),
				array( 'orders_prefix_total_refunded5', 'orders' ),
				array( 5, 'order_data' ),
				array( 5, 'order_objects' ),
			),
			$GLOBALS['pagbank_test_cache_deletes']
		);

		$this->assertNull( Helpers::get_fresh_order( 404 ) );
	}
}
