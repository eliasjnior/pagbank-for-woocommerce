<?php
/**
 * Tests for the e-mails to the merchant.
 *
 * @package PagBank_WooCommerce\Tests
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use Error;
use PagBank_WooCommerce\Presentation\MerchantEmail;
use PHPUnit\Framework\TestCase;
use WC_Order;

/**
 * Class MerchantEmailTest.
 */
class MerchantEmailTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['pagbank_test_mails']   = array();
		$GLOBALS['pagbank_test_options'] = array(
			'admin_email' => 'admin@example.com',
			'blogname'    => 'Tom &amp; Jerry',
		);
	}

	protected function tearDown(): void {
		unset(
			$GLOBALS['pagbank_test_mails'],
			$GLOBALS['pagbank_test_options'],
			$GLOBALS['pagbank_test_filters'],
			$GLOBALS['pagbank_test_features'],
			$GLOBALS['pagbank_test_locale'],
			$GLOBALS['pagbank_test_new_order_email'],
			$GLOBALS['pagbank_test_template_error']
		);
	}

	private static function send( ?WC_Order $order = null ): array {
		$is_sent = MerchantEmail::send(
			static fn(): array => array(
				'Check <b>it</b>',
				array( "Error: <script>\nMethod: Pix", array( 'View order #1', 'https://shop.test/?a=1&b=2' ) ),
			),
			$order
		);

		self::assertTrue( $is_sent );
		self::assertCount( 1, $GLOBALS['pagbank_test_mails'] );

		return $GLOBALS['pagbank_test_mails'][0];
	}

	public function test_sends_escaped_html_with_real_links(): void {
		$mail = self::send();

		$this->assertSame( '[Tom & Jerry] Check <b>it</b>', $mail['subject'] );
		$this->assertSame( "Content-Type: text/html\r\n", $mail['headers'] );
		$this->assertStringContainsString( '<h1>Check &lt;b&gt;it&lt;/b&gt;</h1>', $mail['message'] );
		$this->assertStringContainsString( "Error: &lt;script&gt;\nMethod: Pix\n\n", $mail['message'] );
		$this->assertStringContainsString( '<a href="https://shop.test/?a=1&amp;b=2">View order #1</a>', $mail['message'] );
	}

	public function test_sends_plain_text_when_the_new_order_email_is_plain(): void {
		$GLOBALS['pagbank_test_new_order_email'] = array( 'email_type' => 'plain' );

		$mail = self::send();

		$this->assertSame( "Content-Type: text/plain\r\n", $mail['headers'] );
		$this->assertSame( "Error: <script>\nMethod: Pix\n\nView order #1: https://shop.test/?a=1&b=2", $mail['message'] );
	}

	public function test_goes_to_whoever_receives_the_new_order_email(): void {
		$GLOBALS['pagbank_test_features']        = array( 'email_improvements' );
		$GLOBALS['pagbank_test_new_order_email'] = array(
			'recipient' => 'sales@example.com, nobody, owner@example.com',
			'cc'        => 'cc@example.com',
			'bcc'       => 'bcc@example.com',
		);

		$mail = self::send();

		$this->assertSame( 'sales@example.com, owner@example.com', $mail['to'] );
		$this->assertStringContainsString( "Cc: cc@example.com\r\nBcc: bcc@example.com\r\n", $mail['headers'] );
	}

	public function test_goes_to_the_site_admin_without_a_valid_recipient(): void {
		$GLOBALS['pagbank_test_new_order_email'] = array( 'recipient' => 'nobody' );

		$this->assertSame( 'admin@example.com', self::send()['to'] );
	}

	public function test_the_recipient_filter_gets_the_order_of_the_email(): void {
		$objects = array();

		$GLOBALS['pagbank_test_filters']['woocommerce_email_recipient_new_order'] = static function ( $recipient, $order ) use ( &$objects ) {
			$objects[] = $order;

			return $recipient;
		};

		$order = new WC_Order( 7 );
		self::send( $order );

		$GLOBALS['pagbank_test_mails'] = array();
		self::send();

		$this->assertSame( array( $order, null ), $objects );
	}

	public function test_an_error_in_the_mailer_still_sends_the_text_to_the_site_admin(): void {
		$GLOBALS['pagbank_test_template_error'] = new Error( 'theme template' );

		$ob_level = ob_get_level();
		$mail     = self::send();

		$this->assertSame( $ob_level, ob_get_level() );
		$this->assertSame( 'admin@example.com', $mail['to'] );
		$this->assertStringContainsString( 'View order #1: https://shop.test/', $mail['message'] );
	}

	public function test_uses_the_language_of_the_store_and_restores_the_one_of_the_request(): void {
		$GLOBALS['pagbank_test_locale'] = 'en_US';

		$locale = null;

		MerchantEmail::send(
			static function () use ( &$locale ): array {
				$locale = $GLOBALS['pagbank_test_locale'];

				return array( 'Title', array( 'Text' ) );
			}
		);

		$this->assertSame( 'pt_BR', $locale );
		$this->assertSame( 'en_US', $GLOBALS['pagbank_test_locale'] );
	}
}
