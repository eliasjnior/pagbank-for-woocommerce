<?php
/**
 * Tests for the address of the subscriptions edited in My Account.
 *
 * @package PagBank_WooCommerce\Tests\Presentation
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\ApiHelpers;
use PagBank_WooCommerce\Presentation\Blocks\CheckoutBlocksFields;
use PagBank_WooCommerce\Presentation\SubscriptionAddresses;
use PHPUnit\Framework\TestCase;
use WC_Customer;
use WC_Order;

/**
 * Class SubscriptionAddressesTest.
 */
class SubscriptionAddressesTest extends TestCase {

	private const USER = 7;

	private const FORM = array(
		'billing_country'      => 'BR',
		'billing_company'      => '',
		'billing_persontype'   => '1',
		'billing_cpf'          => '529.982.247-25',
		'billing_cnpj'         => '',
		'billing_number'       => '77',
		'billing_neighborhood' => 'Centro',
		'billing_cellphone'    => '(21) 98888-7777',
	);

	/**
	 * What the subscription had before.
	 */
	private const OLD = array(
		'_billing_persontype'    => '2',
		'_billing_cpf'           => '',
		'_billing_cnpj'          => '11.222.333/0001-81',
		'_billing_number'        => '10',
		'_billing_neighborhood'  => 'Sé',
		'_billing_cellphone'     => '(11) 98765-4321',
		'_shipping_number'       => '20',
		'_shipping_neighborhood' => 'Lapa',
	);

	/**
	 * Start as a customer who chose to update every subscription.
	 */
	protected function setUp(): void {
		$_POST = array( 'update_all_subscriptions_addresses' => '1' );
		$_GET  = array();

		$GLOBALS['pagbank_test_options']                 = array();
		$GLOBALS['pagbank_test_subscriptions']           = array();
		$GLOBALS['pagbank_test_dokan']['current_user'] = self::USER;
	}

	/**
	 * Leave nothing to the other tests.
	 */
	protected function tearDown(): void {
		$_POST = array();
		$_GET  = array();

		unset( $GLOBALS['pagbank_test_options'], $GLOBALS['pagbank_test_subscriptions'], $GLOBALS['pagbank_test_dokan']['current_user'] );
	}

	/**
	 * Submit the form of My Account, and have WooCommerce Subscriptions save a subscription.
	 *
	 * @param WC_Order $subscription The subscription.
	 * @param array    $form         The submitted values.
	 * @param string   $type         Address type.
	 */
	private function submit( WC_Order $subscription, array $form = self::FORM, string $type = 'billing' ): void {
		$_POST    += $form;
		$addresses = new SubscriptionAddresses();

		$addresses->start( self::USER, $type, array_fill_keys( array_keys( $form ), array() ), new WC_Customer( $form ) );
		$addresses->update_subscription( $subscription );
		$addresses->stop();
	}

	/**
	 * A subscription of the customer.
	 *
	 * @param array $meta Its data.
	 */
	private function subscription( array $meta = self::OLD ): WC_Order {
		$subscription          = new WC_Order( 50, 'pagbank_credit_card', false, $meta );
		$subscription->user_id = self::USER;

		return $subscription;
	}

	/**
	 * The billing form changes every billing field, and nothing of the shipping address.
	 */
	public function test_billing_fields_reach_the_subscription(): void {
		$subscription = $this->subscription();

		$this->submit( $subscription );

		$this->assertSame( '1', $subscription->get_meta( '_billing_persontype' ) );
		$this->assertSame( '529.982.247-25', $subscription->get_meta( '_billing_cpf' ) );
		$this->assertSame( '', $subscription->get_meta( '_billing_cnpj' ) );
		$this->assertSame( '77', $subscription->get_meta( '_billing_number' ) );
		$this->assertSame( 'Centro', $subscription->get_meta( '_billing_neighborhood' ) );
		$this->assertSame( '(21) 98888-7777', $subscription->get_meta( '_billing_cellphone' ) );
		$this->assertSame( '20', $subscription->get_meta( '_shipping_number' ) );
		$this->assertSame( '77', ApiHelpers::get_order_billing_address_api_data( $subscription )['number'] );
		$this->assertFalse( $subscription->meta_exists( '_wc_billing/pagbank/address-number' ) );
	}

	/**
	 * The shipping form leaves the billing data alone.
	 */
	public function test_shipping_fields_leave_the_billing_ones(): void {
		$subscription = $this->subscription();

		$this->submit(
			$subscription,
			array(
				'shipping_country'      => 'BR',
				'shipping_number'       => '88',
				'shipping_neighborhood' => 'Funcionários',
				'billing_number'        => '99',
			),
			'shipping'
		);

		$this->assertSame( '88', $subscription->get_meta( '_shipping_number' ) );
		$this->assertSame( 'Funcionários', $subscription->get_meta( '_shipping_neighborhood' ) );
		$this->assertSame( '10', $subscription->get_meta( '_billing_number' ) );
		$this->assertSame( '11.222.333/0001-81', $subscription->get_meta( '_billing_cnpj' ) );
	}

	/**
	 * The fields of the Blocks checkout are read first, so they change too, in their own format.
	 */
	public function test_blocks_fields_change_too(): void {
		$subscription = $this->subscription(
			self::OLD + array(
				'_wc_billing/pagbank/address-number'  => '10',
				'_wc_billing/pagbank/cnpj'            => '11.222.333/0001-81',
				'_wc_shipping/pagbank/address-number' => '20',
			)
		);

		$this->submit( $subscription, self::FORM + array( 'billing_birthdate' => '1990-05-31' ) );

		$this->assertSame( '77', $subscription->get_meta( '_wc_billing/pagbank/address-number' ) );
		$this->assertSame( '', $subscription->get_meta( '_wc_billing/pagbank/cnpj' ) );
		$this->assertSame( '529.982.247-25', $subscription->get_meta( '_wc_billing/pagbank/cpf' ) );
		$this->assertSame( '20', $subscription->get_meta( '_wc_shipping/pagbank/address-number' ) );
		$this->assertSame( '1990-05-31', $subscription->get_meta( '_billing_birthdate' ) );
		$this->assertSame( '31/05/1990', $subscription->get_meta( '_wc_billing/pagbank/birthdate' ) );
	}

	/**
	 * The unified document of older versions is read before the interop meta, so the new one goes before it.
	 */
	public function test_document_replaces_the_unified_one(): void {
		$subscription = $this->subscription( array( CheckoutBlocksFields::blocks_meta_key( 'billing', CheckoutBlocksFields::OLD_DOCUMENT_FIELD ) => '11.222.333/0001-81' ) );

		$this->submit( $subscription );

		$this->assertSame( '529.982.247-25', $subscription->get_meta( '_wc_billing/pagbank/cpf' ) );
	}

	/**
	 * An optional field the customer emptied is emptied on the subscription.
	 */
	public function test_cleared_field(): void {
		$subscription = $this->subscription( array( '_billing_rg' => '12.345.678-9' ) + self::OLD );

		$this->submit(
			$subscription,
			array(
				'billing_neighborhood' => '',
				'billing_rg'           => '',
			) + self::FORM
		);

		$this->assertSame( '', $subscription->get_meta( '_billing_neighborhood' ) );
		$this->assertSame( '', $subscription->get_meta( '_billing_rg' ) );
	}

	/**
	 * A field that was not in the form keeps the value of the subscription.
	 */
	public function test_fields_missing_from_the_form(): void {
		$subscription = $this->subscription();
		$form         = array(
			'billing_country' => 'BR',
			'billing_number'  => '77',
		);

		$_POST    += $form;
		$addresses = new SubscriptionAddresses();

		// A template may print less than the registered fields.
		$addresses->start( self::USER, 'billing', array_fill_keys( array_keys( self::FORM ), array() ), new WC_Customer( $form ) );
		$addresses->update_subscription( $subscription );

		$this->assertSame( '77', $subscription->get_meta( '_billing_number' ) );
		$this->assertSame( 'Sé', $subscription->get_meta( '_billing_neighborhood' ) );
		$this->assertSame( '11.222.333/0001-81', $subscription->get_meta( '_billing_cnpj' ) );
	}

	/**
	 * Abroad the fields are hidden: the old number leaves with the old street, and the document stays.
	 */
	public function test_country_other_than_brazil(): void {
		$subscription = $this->subscription();

		$this->submit( $subscription, array( 'billing_country' => 'PT' ) + self::FORM );

		$this->assertSame( '', $subscription->get_meta( '_billing_number' ) );
		$this->assertSame( '', $subscription->get_meta( '_billing_neighborhood' ) );
		$this->assertSame( '11.222.333/0001-81', $subscription->get_meta( '_billing_cnpj' ) );
		$this->assertSame( '', $subscription->get_meta( '_billing_cpf' ) );
	}

	/**
	 * The billing data never reaches a subscription somebody else pays.
	 */
	public function test_subscription_of_another_customer(): void {
		$subscription          = $this->subscription();
		$subscription->user_id = 8;

		$this->submit( $subscription );

		$this->assertSame( self::OLD, $subscription->meta );
	}

	/**
	 * Without the option of WooCommerce Subscriptions, or outside of the form, nothing changes.
	 */
	public function test_nothing_changes_when_not_asked(): void {
		$_POST        = array();
		$subscription = $this->subscription();

		$this->submit( $subscription );
		$this->assertSame( self::OLD, $subscription->meta );

		$addresses                                    = new SubscriptionAddresses();
		$_POST['update_all_subscriptions_addresses'] = '1';

		$addresses->start( self::USER, 'billing', array_fill_keys( array_keys( self::FORM ), array() ), new WC_Customer( self::FORM ) );
		$addresses->stop();
		$addresses->update_subscription( $subscription );
		$this->assertSame( self::OLD, $subscription->meta );
	}

	/**
	 * Submit the classic checkout that pays a failed renewal.
	 *
	 * @param WC_Order $subscription The subscription, already with the core address WooCommerce Subscriptions copied.
	 * @param array    $data         What changes in the posted data.
	 */
	private function pay_renewal( WC_Order $subscription, array $data = array() ): void {
		$addresses = new SubscriptionAddresses();

		$addresses->start_checkout(
			self::USER,
			$data + self::FORM + array(
				'billing_address_1'     => 'Rua da Assembleia',
				'shipping_country'      => 'BR',
				'shipping_address_1'    => 'Avenida Afonso Pena',
				'shipping_number'       => '88',
				'shipping_neighborhood' => 'Funcionários',
			)
		);
		$addresses->update_subscription( $subscription );
		$addresses->stop();
	}

	/**
	 * The checkout of a failed renewal changes the address right away, and leaves the document for the payment.
	 */
	public function test_checkout_of_a_failed_renewal(): void {
		$subscription = $this->subscription(
			self::OLD + array(
				'_billing_address_1'                 => 'Rua da Assembleia',
				'_shipping_address_1'                => 'Avenida Afonso Pena',
				'_wc_billing/pagbank/address-number' => '10',
			)
		);

		$this->pay_renewal( $subscription );

		$this->assertSame( '77', $subscription->get_meta( '_billing_number' ) );
		$this->assertSame( '77', $subscription->get_meta( '_wc_billing/pagbank/address-number' ) );
		$this->assertSame( 'Centro', $subscription->get_meta( '_billing_neighborhood' ) );
		$this->assertSame( '88', $subscription->get_meta( '_shipping_number' ) );
		$this->assertSame( '11.222.333/0001-81', $subscription->get_meta( '_billing_cnpj' ) );
		$this->assertSame( '(11) 98765-4321', $subscription->get_meta( '_billing_cellphone' ) );
	}

	/**
	 * An address WooCommerce Subscriptions did not change, such as the one of who received a gift, keeps its number.
	 */
	public function test_checkout_that_keeps_an_address(): void {
		$subscription = $this->subscription(
			self::OLD + array(
				'_billing_address_1'  => 'Rua da Assembleia',
				'_shipping_address_1' => 'Rua do Presenteado',
			)
		);

		$this->pay_renewal( $subscription );

		$this->assertSame( '77', $subscription->get_meta( '_billing_number' ) );
		$this->assertSame( '20', $subscription->get_meta( '_shipping_number' ) );
	}

	/**
	 * A foreign address has no number, whatever the hidden field posted.
	 */
	public function test_checkout_with_an_address_abroad(): void {
		$subscription = $this->subscription( self::OLD + array( '_billing_address_1' => 'Rua da Assembleia' ) );

		$this->pay_renewal( $subscription, array( 'billing_country' => 'PT' ) );

		$this->assertSame( '', $subscription->get_meta( '_billing_number' ) );
		$this->assertSame( '11.222.333/0001-81', $subscription->get_meta( '_billing_cnpj' ) );
	}

	/**
	 * The form of a single subscription shows its values instead of the ones of the account.
	 */
	public function test_form_of_a_single_subscription(): void {
		$_GET['subscription'] = '50';

		$GLOBALS['pagbank_test_subscriptions'][50] = $this->subscription(
			array(
				'_billing_number'                    => '10',
				'_wc_billing/pagbank/address-number' => '11',
				'_wc_billing/pagbank/birthdate'      => '31/05/1990',
				'_billing_ie'                        => 'ISENTO',
			)
		);

		$fields  = array( 'billing_first_name', 'billing_cpf', 'billing_number', 'billing_neighborhood', 'billing_birthdate', 'billing_ie_indicator', 'billing_ie' );
		$address = ( new SubscriptionAddresses() )->fill_from_subscription( array_fill_keys( $fields, array( 'value' => 'account' ) ), 'billing' );

		$this->assertSame(
			array(
				'billing_first_name'   => 'account',
				'billing_cpf'          => 'account',
				'billing_number'       => '11',
				'billing_neighborhood' => '',
				'billing_birthdate'    => '1990-05-31',
				'billing_ie_indicator' => '2',
				'billing_ie'           => 'account',
			),
			array_map(
				static function ( array $field ): string {
					return $field['value'];
				},
				$address
			)
		);
	}

	/**
	 * The billing data of a subscription is only shown to who pays it.
	 */
	public function test_form_of_a_subscription_of_another_customer(): void {
		$_GET['subscription'] = '50';

		$GLOBALS['pagbank_test_subscriptions'][50]          = $this->subscription();
		$GLOBALS['pagbank_test_subscriptions'][50]->user_id = 8;

		$form = array( 'billing_number' => array( 'value' => 'account' ) );

		$this->assertSame( $form, ( new SubscriptionAddresses() )->fill_from_subscription( $form, 'billing' ) );
	}

	/**
	 * Who pays a subscription with PagBank changes its address on it, not in the account.
	 */
	public function test_the_address_of_the_account_does_not_reach_the_subscriptions(): void {
		$subscription         = $this->subscription();
		$subscription->status = 'active';

		$GLOBALS['pagbank_test_subscriptions'][50] = $subscription;

		$this->submit( $subscription );

		$this->assertArrayNotHasKey( 'update_all_subscriptions_addresses', $_POST );
		$this->assertSame( self::OLD, $subscription->meta );

		$addresses = new SubscriptionAddresses();

		$this->assertStringNotContainsString( '<input', $addresses->replace_update_all_option( '<input>', 'update_all_subscriptions_addresses' ) );
		$this->assertSame( '<input>', $addresses->replace_update_all_option( '<input>', 'another_field' ) );
	}

	/**
	 * Subscriptions PagBank does not renew keep the option of WooCommerce Subscriptions.
	 *
	 * @dataProvider other_subscriptions
	 *
	 * @param string $gateway The payment method.
	 * @param string $status  The status.
	 * @param int    $user_id Who pays it.
	 */
	public function test_the_option_stays_for_other_subscriptions( string $gateway, string $status, int $user_id ): void {
		$subscription          = new WC_Order( 50, $gateway, false, self::OLD );
		$subscription->user_id = $user_id;
		$subscription->status  = $status;

		$GLOBALS['pagbank_test_subscriptions'][50] = $subscription;

		$addresses = new SubscriptionAddresses();
		$addresses->start( self::USER );

		$this->assertArrayHasKey( 'update_all_subscriptions_addresses', $_POST );
		$this->assertSame( '<input>', $addresses->replace_update_all_option( '<input>', 'update_all_subscriptions_addresses' ) );
		$this->assertSame( array(), $addresses->add_billing_address_action( array(), $subscription ) );
	}

	/**
	 * Subscriptions PagBank does not renew for the customer.
	 */
	public static function other_subscriptions(): array {
		return array(
			'another gateway' => array( 'stripe', 'active', self::USER ),
			'cancelled'       => array( 'pagbank_credit_card', 'cancelled', self::USER ),
			'a gift'          => array( 'pagbank_credit_card', 'active', 8 ),
		);
	}
}
