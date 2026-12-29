<?php
/**
 * Tests for pure helpers in ApiHelpers (name sanitizer + idempotency keys).
 *
 * @package PagBank_WooCommerce\Tests\Presentation
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\ApiHelpers;
use PHPUnit\Framework\TestCase;

/**
 * Class ApiHelpersTest.
 */
class ApiHelpersTest extends TestCase {

	/**
	 * Only letters, plus apostrophes and hyphens inside a word, reach PagBank;
	 * whitespace is collapsed and trimmed.
	 *
	 * @dataProvider sanitize_name_provider
	 */
	public function test_sanitize_pagbank_name_strips_rejected_characters( string $input, string $expected ): void {
		$this->assertSame( $expected, ApiHelpers::sanitize_pagbank_name( $input ) );
	}

	public function sanitize_name_provider(): array {
		return array(
			'plain name unchanged'             => array( 'Maria Silva', 'Maria Silva' ),
			'digits inside a word'             => array( 'Elias jiniid5', 'Elias jiniid' ),
			'digits as a word'                 => array( 'Ana 2 Souza', 'Ana Souza' ),
			'digits between letters'           => array( 'Jo4o Silva', 'Joo Silva' ),
			'accents preserved'                => array( 'João Pereira de Açaí', 'João Pereira de Açaí' ),
			'cedilla and tilde preserved'      => array( 'Conceição Cunha', 'Conceição Cunha' ),
			'decomposed accents preserved'     => array( "Jose\u{0301} Silva", "Jose\u{0301} Silva" ),
			'apostrophe preserved'             => array( "Joana D'Ávila", "Joana D'Ávila" ),
			'typographic apostrophe'           => array( 'Liam O’Brien', "Liam O'Brien" ),
			'hyphen preserved'                 => array( 'Ana Silva-Neto', 'Ana Silva-Neto' ),
			'dangling hyphen and apostrophe'   => array( "Ana - Silva' -Neto", 'Ana Silva Neto' ),
			'hyphen left by a removed digit'   => array( 'Ana Silva-2', 'Ana Silva' ),
			'parens removed'                   => array( 'João (Tete) Silva', 'João Tete Silva' ),
			'quotes removed'                   => array( '"Maria" Silva', 'Maria Silva' ),
			'semicolons and angle brackets'    => array( 'Bob; <DROP>', 'Bob DROP' ),
			'square brackets and ampersand'    => array( 'Maria & Cia [Ltda]', 'Maria Cia Ltda' ),
			'dots and commas'                  => array( 'Dr. Silva, Jr.', 'Dr Silva Jr' ),
			'emoji removed'                    => array( 'Ana 😀 Silva', 'Ana Silva' ),
			'collapses repeated whitespace'    => array( "Ana  \t Silva", 'Ana Silva' ),
			'trims leading and trailing space' => array( '  Carlos  ', 'Carlos' ),
			'only digits'                      => array( '12345', '' ),
			'only forbidden chars'             => array( '!@#$%', '' ),
			'empty string'                     => array( '', '' ),
		);
	}

	/**
	 * Company names keep their digits ("3M do Brasil"); everything else still applies.
	 */
	public function test_sanitize_pagbank_name_keeps_digits_on_request(): void {
		$this->assertSame( '3M do Brasil', ApiHelpers::sanitize_pagbank_name( '3M do Brasil', true ) );
		$this->assertSame( 'Empresa 2024 Ltda', ApiHelpers::sanitize_pagbank_name( 'Empresa 2024 (Ltda.)', true ) );
		$this->assertSame( 'Auto-Peças 99', ApiHelpers::sanitize_pagbank_name( 'Auto-Peças 99!', true ) );
	}

	/**
	 * PagBank wants a first name and a surname, so a one-word name yields to the next candidate.
	 *
	 * @dataProvider pick_full_name_provider
	 */
	public function test_pick_pagbank_full_name( array $names, string $expected ): void {
		$this->assertSame( $expected, ApiHelpers::pick_pagbank_full_name( $names ) );
	}

	public function pick_full_name_provider(): array {
		return array(
			'first full name wins'         => array( array( 'Maria Silva', 'Ana Souza' ), 'Maria Silva' ),
			'single word yields'           => array( array( 'Maria', 'Maria Silva' ), 'Maria Silva' ),
			'empty yields'                 => array( array( '', 'Ana Souza' ), 'Ana Souza' ),
			'no full name keeps the first' => array( array( '', 'Maria', 'Ana' ), 'Maria' ),
			'all empty'                    => array( array( '', '' ), '' ),
			'no candidates'                => array( array(), '' ),
		);
	}

	/**
	 * The boleto holder e-mail is rejected with 40002 on any capital letter.
	 *
	 * @dataProvider sanitize_email_provider
	 */
	public function test_sanitize_pagbank_email_normalizes_case_and_spacing( string $input, string $expected ): void {
		$this->assertSame( $expected, ApiHelpers::sanitize_pagbank_email( $input ) );
	}

	public function sanitize_email_provider(): array {
		return array(
			'lowercase unchanged'  => array( 'john.doe@example.com', 'john.doe@example.com' ),
			'capitalized local'    => array( 'John.Doe@example.com', 'john.doe@example.com' ),
			'uppercase domain'     => array( 'john.doe@EXAMPLE.COM', 'john.doe@example.com' ),
			'all uppercase'        => array( 'JOHN.DOE@EXAMPLE.COM', 'john.doe@example.com' ),
			'surrounding spaces'   => array( '  John.Doe@Example.com  ', 'john.doe@example.com' ),
			'plus addressing kept' => array( 'John+Store@example.com', 'john+store@example.com' ),
			'subdomain and dashes' => array( 'Jo-Hn@Mail.Example.co.uk', 'jo-hn@mail.example.co.uk' ),
			'empty string'         => array( '', '' ),
		);
	}

	/**
	 * Two requests with the same payment intent must produce the same key
	 * so the PagBank API can dedupe them server-side.
	 */
	public function test_get_create_order_idempotency_key_is_stable_for_same_intent(): void {
		$data = $this->sample_order_payload();

		$first  = ApiHelpers::get_create_order_idempotency_key( $data );
		$second = ApiHelpers::get_create_order_idempotency_key( $data );

		$this->assertSame( $first, $second );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $first );
	}

	/**
	 * Changing the customer must yield a different key.
	 */
	public function test_get_create_order_idempotency_key_changes_with_customer(): void {
		$data           = $this->sample_order_payload();
		$other_customer = $data;

		$other_customer['customer']['email'] = 'other@example.com';

		$this->assertNotSame(
			ApiHelpers::get_create_order_idempotency_key( $data ),
			ApiHelpers::get_create_order_idempotency_key( $other_customer )
		);
	}

	/**
	 * Changing the cart items must yield a different key.
	 */
	public function test_get_create_order_idempotency_key_changes_with_items(): void {
		$data        = $this->sample_order_payload();
		$other_items = $data;

		$other_items['items'][0]['quantity'] = 5;

		$this->assertNotSame(
			ApiHelpers::get_create_order_idempotency_key( $data ),
			ApiHelpers::get_create_order_idempotency_key( $other_items )
		);
	}

	/**
	 * Changing the amount (e.g., different installments plan with interest)
	 * must yield a different key.
	 */
	public function test_get_create_order_idempotency_key_changes_with_amount(): void {
		$data         = $this->sample_order_payload();
		$other_amount = $data;

		$other_amount['charges'][0]['amount']['value'] = 12000;

		$this->assertNotSame(
			ApiHelpers::get_create_order_idempotency_key( $data ),
			ApiHelpers::get_create_order_idempotency_key( $other_amount )
		);
	}

	/**
	 * Changing the payment method (e.g., card → boleto) must yield a different key.
	 */
	public function test_get_create_order_idempotency_key_changes_with_payment_method(): void {
		$data         = $this->sample_order_payload();
		$other_method = $data;

		$other_method['charges'][0]['payment_method']['type'] = 'BOLETO';

		$this->assertNotSame(
			ApiHelpers::get_create_order_idempotency_key( $data ),
			ApiHelpers::get_create_order_idempotency_key( $other_method )
		);
	}

	/**
	 * Missing fields must not crash; the function should still produce a deterministic key.
	 */
	public function test_get_create_order_idempotency_key_handles_missing_fields(): void {
		$key = ApiHelpers::get_create_order_idempotency_key( array() );

		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $key );
	}

	/**
	 * The submission identifier is what separates resending one attempt from
	 * retrying: the same identifier must collapse to the same key.
	 */
	public function test_get_create_order_idempotency_key_is_stable_for_same_submission(): void {
		$data = $this->sample_order_payload();

		$this->assertSame(
			ApiHelpers::get_create_order_idempotency_key( $data, 75, 'submission-a' ),
			ApiHelpers::get_create_order_idempotency_key( $data, 75, 'submission-a' )
		);
	}

	/**
	 * A retry on the same order carries a new submission identifier, so the key
	 * must change even though order, customer, amount and items are identical.
	 */
	public function test_get_create_order_idempotency_key_changes_with_submission(): void {
		$data = $this->sample_order_payload();

		$this->assertNotSame(
			ApiHelpers::get_create_order_idempotency_key( $data, 75, 'submission-a' ),
			ApiHelpers::get_create_order_idempotency_key( $data, 75, 'submission-b' )
		);
	}

	/**
	 * Without a submission identifier the key stays scoped to the order, which
	 * is what renewals and admin-created orders rely on.
	 */
	public function test_get_create_order_idempotency_key_falls_back_to_order_scope(): void {
		$data = $this->sample_order_payload();

		$this->assertSame(
			ApiHelpers::get_create_order_idempotency_key( $data, 75 ),
			ApiHelpers::get_create_order_idempotency_key( $data, 75, null )
		);

		$this->assertNotSame(
			ApiHelpers::get_create_order_idempotency_key( $data, 75 ),
			ApiHelpers::get_create_order_idempotency_key( $data, 76 )
		);
	}

	/**
	 * With no submission identifier (stale checkout script), a retry still has
	 * to get a new key: the payload stands in for the missing discriminator.
	 */
	public function test_get_create_order_idempotency_key_uses_payload_without_submission(): void {
		$data           = $this->sample_order_payload();
		$data['charges'][0]['payment_method']['card'] = array( 'encrypted' => 'blob-one' );

		$retry = $data;
		$retry['charges'][0]['payment_method']['card'] = array( 'encrypted' => 'blob-two' );

		$this->assertNotSame(
			ApiHelpers::get_create_order_idempotency_key( $data, 75 ),
			ApiHelpers::get_create_order_idempotency_key( $retry, 75 )
		);
	}

	/**
	 * A deterministic payload with no submission identifier — a renewal
	 * charging a stored card — must stay deduped so a re-run cron cannot
	 * charge twice.
	 */
	public function test_get_create_order_idempotency_key_dedupes_deterministic_payload(): void {
		$data = $this->sample_order_payload();
		$data['charges'][0]['payment_method']['card'] = array( 'id' => 'CARD_ABC' );

		$this->assertSame(
			ApiHelpers::get_create_order_idempotency_key( $data, 75 ),
			ApiHelpers::get_create_order_idempotency_key( $data, 75 )
		);
	}

	/**
	 * A submission identifier takes precedence: the same attempt dedupes even
	 * though the encrypted blob differs on every encrypt() call.
	 */
	public function test_get_create_order_idempotency_key_ignores_payload_with_submission(): void {
		$data           = $this->sample_order_payload();
		$data['charges'][0]['payment_method']['card'] = array( 'encrypted' => 'blob-one' );

		$same_attempt = $data;
		$same_attempt['charges'][0]['payment_method']['card'] = array( 'encrypted' => 'blob-two' );

		$this->assertSame(
			ApiHelpers::get_create_order_idempotency_key( $data, 75, 'submission-a' ),
			ApiHelpers::get_create_order_idempotency_key( $same_attempt, 75, 'submission-a' )
		);
	}

	/**
	 * Same charge + same amount = same refund key.
	 */
	public function test_get_refund_idempotency_key_is_stable(): void {
		$first  = ApiHelpers::get_refund_idempotency_key( 'CHAR_ABC', 25.50 );
		$second = ApiHelpers::get_refund_idempotency_key( 'CHAR_ABC', 25.50 );

		$this->assertSame( $first, $second );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $first );
	}

	/**
	 * @dataProvider sanitize_item_name_provider
	 */
	public function test_sanitize_pagbank_item_name( string $input, int $max_length, string $expected ): void {
		$this->assertSame( $expected, ApiHelpers::sanitize_pagbank_item_name( $input, $max_length ) );
	}

	public function sanitize_item_name_provider(): array {
		return array(
			'ordinary text is kept'       => array( 'Caneca ☕ «Edição» 100% “top” d\'água & cia', 100, 'Caneca ☕ «Edição» 100% “top” d\'água & cia' ),
			'dash entity'                 => array( 'Camisa &ndash; azul', 100, 'Camisa - azul' ),
			'tags'                        => array( 'Camisa <b>azul</b>', 100, 'Camisa azul' ),
			'unclosed script'             => array( 'Livro: <script> para iniciantes', 100, 'Livro: para iniciantes' ),
			'signs that look like a tag'  => array( 'Kit < 5 kg > 2', 100, 'Kit ‹ 5 kg › 2' ),
			'a lone sign is kept'         => array( 'Cabo <5m azul', 100, 'Cabo <5m azul' ),
			'only a tag'                  => array( '<br>', 100, '' ),
			'cut by characters not bytes' => array( str_repeat( 'ã', 101 ), 100, str_repeat( 'ã', 100 ) ),
			'at most 255 bytes'           => array( str_repeat( 'ã', 200 ), 200, str_repeat( 'ã', 127 ) ),
			'no space left at the cut'    => array( 'abc def', 4, 'abc' ),
		);
	}

	/**
	 * @dataProvider sanitize_boleto_email_provider
	 */
	public function test_sanitize_pagbank_boleto_email( string $input, string $expected ): void {
		$this->assertSame( $expected, ApiHelpers::sanitize_pagbank_boleto_email( $input ) );
	}

	public function sanitize_boleto_email_provider(): array {
		return array(
			'plain'          => array( 'nome@example.com', 'nome@example.com' ),
			'tag'            => array( 'Nome+Loja@example.com', 'nome@example.com' ),
			'two plus signs' => array( 'nome+a+b@example.com', 'nome@example.com' ),
			'no local part'  => array( '+loja@example.com', '+loja@example.com' ),
		);
	}

	/**
	 * Different charge IDs must produce different keys, so unrelated refunds
	 * do not collide in PagBank's dedup window.
	 */
	public function test_get_refund_idempotency_key_changes_with_charge_id(): void {
		$this->assertNotSame(
			ApiHelpers::get_refund_idempotency_key( 'CHAR_ABC', 25.50 ),
			ApiHelpers::get_refund_idempotency_key( 'CHAR_XYZ', 25.50 )
		);
	}

	/**
	 * A partial refund of a different amount must produce a different key,
	 * so the merchant can issue multiple partial refunds on the same charge.
	 */
	public function test_get_refund_idempotency_key_changes_with_amount(): void {
		$this->assertNotSame(
			ApiHelpers::get_refund_idempotency_key( 'CHAR_ABC', 25.50 ),
			ApiHelpers::get_refund_idempotency_key( 'CHAR_ABC', 30.00 )
		);
	}

	/**
	 * Equal refunds recorded on different orders of one charge (Dokan sub-orders)
	 * or one after another on the same order must not be replayed as one request.
	 */
	public function test_get_refund_idempotency_key_changes_with_scope(): void {
		$first_order  = ApiHelpers::get_refund_idempotency_key( 'CHAR_ABC', 10.00, '11|1' );
		$second_order = ApiHelpers::get_refund_idempotency_key( 'CHAR_ABC', 10.00, '12|1' );
		$next_refund  = ApiHelpers::get_refund_idempotency_key( 'CHAR_ABC', 10.00, '11|2' );

		$this->assertNotSame( $first_order, $second_order );
		$this->assertNotSame( $first_order, $next_refund );
		$this->assertSame( $first_order, ApiHelpers::get_refund_idempotency_key( 'CHAR_ABC', 10.00, '11|1' ) );
	}

	/**
	 * The QR code image link must be selected by its rel, not by index, since
	 * the Pix charge response also carries QRCODE.BASE64 and JSR_BIOMETRIC_PIX.
	 */
	public function test_find_charge_link_href_returns_matching_rel(): void {
		$links = array(
			array(
				'rel'  => 'SELF',
				'href' => 'https://api/charges/CHAR_1',
			),
			array(
				'rel'  => 'QRCODE.PNG',
				'href' => 'https://api/qrcode/QRCO_1/png',
			),
			array(
				'rel'  => 'QRCODE.BASE64',
				'href' => 'https://api/qrcode/QRCO_1/base64',
			),
			array(
				'rel'  => 'JSR_BIOMETRIC_PIX',
				'href' => 'https://openfinance/checkout?intentId=1',
			),
		);

		$this->assertSame( 'https://api/qrcode/QRCO_1/png', ApiHelpers::find_charge_link_href( $links, 'QRCODE.PNG' ) );
		$this->assertSame( 'https://api/qrcode/QRCO_1/base64', ApiHelpers::find_charge_link_href( $links, 'QRCODE.BASE64' ) );
	}

	/**
	 * A missing rel (or an empty links array) must yield an empty string
	 * instead of raising an undefined-index error.
	 */
	public function test_find_charge_link_href_returns_empty_when_absent(): void {
		$links = array(
			array(
				'rel'  => 'SELF',
				'href' => 'https://api/charges/CHAR_1',
			),
		);

		$this->assertSame( '', ApiHelpers::find_charge_link_href( $links, 'QRCODE.PNG' ) );
		$this->assertSame( '', ApiHelpers::find_charge_link_href( array(), 'QRCODE.PNG' ) );
	}

	/**
	 * The due date counts from the day in Brazil, on a site in any timezone.
	 *
	 * @dataProvider boleto_due_date_provider
	 */
	public function test_get_boleto_due_date( string $issued_at, int $days, string $expected ): void {
		$original = $GLOBALS['pagbank_test_options'] ?? array();

		try {
			foreach ( array( 'UTC', 'America/Sao_Paulo', 'Asia/Tokyo' ) as $timezone ) {
				$GLOBALS['pagbank_test_options'] = array( 'timezone_string' => $timezone );

				$this->assertSame( $expected, ApiHelpers::get_boleto_due_date( $days, strtotime( $issued_at ) ) );
			}
		} finally {
			$GLOBALS['pagbank_test_options'] = $original;
		}
	}

	public function boleto_due_date_provider(): array {
		return array(
			'midday'                       => array( '2026-08-10T12:00:00-03:00', 3, '2026-08-13' ),
			'last second before UTC turns' => array( '2026-08-10T20:59:59-03:00', 3, '2026-08-13' ),
			'already tomorrow in UTC'      => array( '2026-08-10T21:00:00-03:00', 3, '2026-08-13' ),
			'last second of the day'       => array( '2026-08-10T23:59:59-03:00', 1, '2026-08-11' ),
			'first second of the day'      => array( '2026-08-11T00:00:00-03:00', 1, '2026-08-12' ),
			'end of the year'              => array( '2026-12-31T22:00:00-03:00', 1, '2027-01-01' ),
		);
	}

	/**
	 * Boleto links share the SELF rel, and a split charge puts a SPLIT link among them.
	 */
	public function test_find_charge_link_href_by_media_ignores_rel_and_position(): void {
		$links = array(
			array(
				'rel'   => 'SPLIT',
				'href'  => 'https://api/splits/SPLI_1',
				'media' => 'application/json',
			),
			array(
				'rel'   => 'SELF',
				'href'  => 'https://boleto/1.png',
				'media' => 'image/png',
			),
			array(
				'rel'   => 'SELF',
				'href'  => 'https://boleto/1.pdf',
				'media' => 'APPLICATION/PDF',
			),
		);

		$this->assertSame( 'https://boleto/1.pdf', ApiHelpers::find_charge_link_href_by_media( $links, 'application/pdf' ) );
		$this->assertSame( 'https://boleto/1.png', ApiHelpers::find_charge_link_href_by_media( $links, 'image/png' ) );
		$this->assertSame( '', ApiHelpers::find_charge_link_href_by_media( $links, 'text/html' ) );
		$this->assertSame( '', ApiHelpers::find_charge_link_href_by_media( array(), 'image/png' ) );
	}

	/**
	 * Build a representative create-order payload.
	 */
	private function sample_order_payload(): array {
		return array(
			'customer' => array(
				'email'  => 'maria@example.com',
				'tax_id' => array( 'value' => '12345678901' ),
			),
			'charges'  => array(
				array(
					'amount'         => array( 'value' => 10000 ),
					'payment_method' => array( 'type' => 'CREDIT_CARD' ),
				),
			),
			'items'    => array(
				array(
					'name'        => 'Pizza',
					'unit_amount' => 5000,
					'quantity'    => 2,
				),
			),
		);
	}

	/**
	 * A partial refund keeps the charge PAID; only the refunded summary proves it went through.
	 *
	 * @dataProvider refund_success_provider
	 */
	public function test_is_refund_successful( $charge, float $amount, bool $expected ): void {
		$this->assertSame( $expected, ApiHelpers::is_refund_successful( $charge, $amount ) );
	}

	public function refund_success_provider(): array {
		$charge = static function ( string $status, int $refunded ): array {
			return array(
				'status' => $status,
				'amount' => array(
					'value'   => 1000,
					'summary' => array(
						'total'    => 1000,
						'paid'     => 1000,
						'refunded' => $refunded,
					),
				),
			);
		};

		return array(
			'full refund'                       => array( $charge( 'CANCELED', 1000 ), 10.00, true ),
			'partial refund'                    => array( $charge( 'PAID', 500 ), 5.00, true ),
			'second partial refund, cumulative' => array( $charge( 'PAID', 800 ), 3.00, true ),
			'refunded below requested'          => array( $charge( 'PAID', 300 ), 5.00, false ),
			'nothing refunded'                  => array( $charge( 'PAID', 0 ), 5.00, false ),
			'missing summary'                   => array( array( 'status' => 'PAID' ), 5.00, false ),
			'not an array'                      => array( null, 5.00, false ),
		);
	}

	/**
	 * The production response for a refund the account balance cannot cover.
	 */
	public function test_get_refund_error_message_explains_missing_balance(): void {
		$message = ApiHelpers::get_refund_error_message(
			array(
				'error_messages' => array(
					array(
						'code'        => '40008',
						'message'     => 'refund_temporarily_unavailable',
						'description' => 'Insufficient balance to refund transaction.',
						'error'       => 'refund_temporarily_unavailable',
					),
				),
			)
		);

		$this->assertStringContainsString( 'available balance', $message );
		$this->assertStringContainsString( 'PagBank dashboard', $message );
	}

	public function test_get_refund_error_message_keeps_details_of_other_temporary_failures(): void {
		$message = ApiHelpers::get_refund_error_message(
			array(
				'error_messages' => array(
					array(
						'code'        => '40008',
						'description' => 'Transaction is not found.',
						'error'       => 'refund_temporarily_unavailable',
					),
				),
			)
		);

		$this->assertStringContainsString( 'right after', $message );
		$this->assertStringContainsString( 'Transaction is not found. (code 40008, refund_temporarily_unavailable)', $message );
	}

	public function test_get_refund_error_message_includes_unknown_error_details(): void {
		$message = ApiHelpers::get_refund_error_message(
			array(
				'error_messages' => array(
					array(
						'code'        => '40002',
						'description' => '<b>invalid</b> amount',
						'error'       => 'invalid_parameter',
					),
				),
			)
		);

		$this->assertSame( 'PagBank declined the refund: invalid amount (code 40002, invalid_parameter)', $message );
	}

	/**
	 * @dataProvider refund_error_without_details_provider
	 */
	public function test_get_refund_error_message_falls_back_without_details( $body ): void {
		$this->assertSame( 'An error occurred while trying to process the refund.', ApiHelpers::get_refund_error_message( $body ) );
	}

	public function refund_error_without_details_provider(): array {
		return array(
			'null body'            => array( null ),
			'html body'            => array( '<html>Bad Gateway</html>' ),
			'empty error_messages' => array( array( 'error_messages' => array() ) ),
		);
	}

	/**
	 * Charges made before cents were rounded can be 1 cent below the order total.
	 *
	 * @dataProvider cap_refund_amount_provider
	 */
	public function test_cap_refund_amount( float $amount, $charged, $refunded, float $expected ): void {
		$this->assertSame( $expected, ApiHelpers::cap_refund_amount( $amount, $charged, $refunded ) );
	}

	public function cap_refund_amount_provider(): array {
		return array(
			'full refund of a truncated charge' => array( 19.99, '1998', '', 19.98 ),
			'full refund of a rounded charge'   => array( 19.99, '1999', '', 19.99 ),
			'partial refund below the charge'   => array( 10.00, '1998', '', 10.00 ),
			'last refund after a partial one'   => array( 9.99, '1998', '1000', 9.98 ),
			'charge with card interest'         => array( 100.00, 10500, '', 100.00 ),
			'no stored charge amount'           => array( 19.99, '', '', 19.99 ),
			'already fully refunded'            => array( 5.00, '1998', '1998', 5.00 ),
		);
	}

	/**
	 * A company buys in its own name; whoever typed the order only appears when
	 * there is no company.
	 *
	 * @dataProvider customer_name_provider
	 *
	 * @param array<string,string> $meta     Order data.
	 * @param string               $expected Name sent to PagBank.
	 */
	public function test_order_customer_name( array $meta, string $expected ): void {
		$order = new \WC_Order( 1, '', false, $meta + array( '_billing_name' => 'Maria Silva' ) );

		$this->assertSame( $expected, ApiHelpers::get_order_customer_name( $order ) );
	}

	public function customer_name_provider(): array {
		$cnpj = array(
			'_billing_persontype' => '2',
			'_billing_cnpj'       => '11222333000181',
		);
		$cpf  = array(
			'_billing_persontype' => '1',
			'_billing_cpf'        => '52998224725',
		);

		return array(
			'company'              => array( $cnpj + array( '_billing_company' => '3M do Brasil Ltda.' ), '3M do Brasil Ltda' ),
			'company without name' => array( $cnpj, 'Maria Silva' ),
			'person'               => array( $cpf, 'Maria Silva' ),
			'person with company'  => array( $cpf + array( '_billing_company' => 'Empresa Ltda' ), 'Maria Silva' ),
		);
	}

	/**
	 * LinkNacional's plugin keeps the country of a phone out of the number.
	 *
	 * @dataProvider cellphone_provider
	 *
	 * @param array<string,string> $meta     Order data.
	 * @param string               $expected Phone sent to the 3DS authentication.
	 */
	public function test_cellphone( array $meta, string $expected ): void {
		$this->assertSame( $expected, ApiHelpers::get_cellphone( new \WC_Order( 1, '', false, $meta ) ) );
	}

	public function cellphone_provider(): array {
		$portugal = array( '_billing_phone_country_code' => '+351' );

		return array(
			'none'                             => array( $portugal, '' ),
			'phone'                            => array( array( '_billing_phone' => '11987654321' ), '11987654321' ),
			'cellphone before phone'           => array(
				array(
					'_billing_phone'     => '1133334444',
					'_billing_cellphone' => '11987654321',
				),
				'11987654321',
			),
			'Brazilian code'                   => array(
				array(
					'_billing_phone'              => '11987654321',
					'_billing_phone_country_code' => '+55',
				),
				'11987654321',
			),
			'foreign phone'                    => array( $portugal + array( '_billing_phone' => '912345678' ), '+351 912345678' ),
			'foreign phone already complete'   => array( $portugal + array( '_billing_phone' => '+351912345678' ), '+351912345678' ),
			'only a foreign cellphone'         => array( $portugal + array( '_billing_cellphone' => '912345678' ), '+351 912345678' ),
			'cellphone mirroring the phone'    => array(
				$portugal + array(
					'_billing_phone'     => '912345678',
					'_billing_cellphone' => '912 345 678',
				),
				'+351 912 345 678',
			),
			'cellphone with its own code'      => array(
				array(
					'_billing_phone'                  => '1133334444',
					'_billing_cellphone'              => '912345678',
					'_billing_cellphone_country_code' => '+351',
				),
				'+351 912345678',
			),
			'Brazilian next to a foreign one'  => array(
				$portugal + array(
					'_billing_phone'     => '912345678',
					'_billing_cellphone' => '11987654321',
				),
				'11987654321',
			),
			'corrected without the other code' => array( $portugal + array( '_billing_cellphone' => '11987654321' ), '11987654321' ),
		);
	}
}
