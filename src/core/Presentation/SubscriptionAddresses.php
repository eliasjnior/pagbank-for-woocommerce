<?php
/**
 * Keeps our address fields together with the address of a subscription, changed in My Account or at the
 * checkout that pays a failed renewal.
 *
 * WooCommerce Subscriptions copies the new address to the subscriptions, but only the fields WooCommerce
 * has setters for. The renewals would mix the new street with the old number, neighborhood and document.
 *
 * The address of the account does not reach the subscriptions of a customer who pays with PagBank: it is
 * changed on each subscription.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use PagBank_WooCommerce\Presentation\Blocks\CheckoutBlocksFields;
use WC_Customer;
use WC_Order;
use WP_REST_Request;

/**
 * Class SubscriptionAddresses.
 */
class SubscriptionAddresses {

	/**
	 * The fields that describe the address, not the customer.
	 */
	private const ADDRESS_FIELDS = array( 'pagbank/address-number', 'pagbank/neighborhood' );

	/**
	 * The statuses in which WooCommerce Subscriptions lets the customer change the address.
	 */
	private const RENEWING_STATUSES = array( 'active', 'on-hold' );

	/**
	 * The option of WooCommerce Subscriptions that copies the address of the account to every subscription.
	 */
	private const UPDATE_ALL_FIELD = 'update_all_subscriptions_addresses';

	/**
	 * Instance.
	 */
	private static ?SubscriptionAddresses $instance = null;

	/**
	 * The customer saving the address.
	 */
	private int $user_id = 0;

	/**
	 * The interop value of each submitted field, by address (billing|shipping) and field ID.
	 *
	 * @var array<string,array<string,string>>
	 */
	private array $values = array();

	/**
	 * The street typed at the checkout, by address. WooCommerce Subscriptions may keep one of them as it was.
	 *
	 * @var array<string,string>
	 */
	private array $streets = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		// WooCommerce Subscriptions updates its addresses at 10, and for a single one it also ends the request.
		// Following what it saves in between leaves to it which subscriptions the customer may change.
		add_action( 'woocommerce_customer_save_address', array( $this, 'start' ), 9, 4 );
		add_action( 'woocommerce_before_subscription_object_save', array( $this, 'update_subscription' ) );
		add_action( 'woocommerce_customer_save_address', array( $this, 'stop' ), 11 );
		// The checkout that pays a failed renewal, classic and Blocks, updated at 10 too.
		add_action( 'woocommerce_checkout_update_user_meta', array( $this, 'start_checkout' ), 9, 2 );
		add_action( 'woocommerce_checkout_update_user_meta', array( $this, 'stop' ), 11 );
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', array( $this, 'start_blocks_checkout' ), 9, 2 );
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', array( $this, 'stop' ), 11 );
		// After WooCommerce Subscriptions fills in the other fields (10).
		add_filter( 'woocommerce_address_to_edit', array( $this, 'fill_from_subscription' ), 20, 2 );
		// After every callback that adds to the option, such as the one for gifts.
		add_filter( 'woocommerce_form_field_checkbox', array( $this, 'replace_update_all_option' ), PHP_INT_MAX, 2 );
		add_filter( 'wcs_view_subscription_actions', array( $this, 'add_billing_address_action' ), 11, 2 );
		// Around the text WooCommerce Subscriptions prints on this form (10).
		add_action( 'woocommerce_after_edit_address_form_billing', array( $this, 'start_billing_form_text' ), 9 );
		add_action( 'woocommerce_after_edit_address_form_billing', array( $this, 'stop_billing_form_text' ), 11 );
	}

	/**
	 * Get instance.
	 */
	public static function get_instance(): SubscriptionAddresses {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Read the fields of the submitted form, already validated and saved on the customer.
	 *
	 * @param mixed $user_id      User ID.
	 * @param mixed $address_type Address type (billing|shipping).
	 * @param mixed $address      The address fields of the submitted form.
	 * @param mixed $customer     The saved customer.
	 */
	public function start( $user_id = 0, $address_type = '', $address = array(), $customer = null ): void {
		$this->stop();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verified the nonce of the form.
		if ( isset( $_POST[ self::UPDATE_ALL_FIELD ] ) && self::pays_subscriptions_with_pagbank( (int) $user_id ) ) {
			// The form does not offer it, but a page opened before still sends it.
			unset( $_POST[ self::UPDATE_ALL_FIELD ] );
		}

		if ( ! isset( $_POST[ self::UPDATE_ALL_FIELD ] ) && ! isset( $_POST['update_subscription_address'] ) ) {
			return;
		}

		if ( ! in_array( $address_type, array( 'billing', 'shipping' ), true ) || ! is_array( $address ) || ! $customer instanceof WC_Customer ) {
			return;
		}

		$values    = array();
		$is_brazil = 'BR' === ( 'billing' === $address_type ? $customer->get_billing_country() : $customer->get_shipping_country() );

		foreach ( array_keys( $address ) as $key ) {
			$field = CheckoutBlocksFields::blocks_field_for_legacy_key( (string) $key );

			if ( ! $field || $address_type !== $field['group'] || ! isset( $_POST[ $key ] ) ) {
				continue;
			}

			if ( $is_brazil || ! LegacyCheckoutFields::is_ours( self::settings_group( $field['id'] ) ) ) {
				$values[ $field['id'] ] = (string) $customer->get_meta( (string) $key );
			} elseif ( in_array( $field['id'], self::ADDRESS_FIELDS, true ) ) {
				// Hidden abroad, but posted. The document stays as it is: PagBank renews nothing without one.
				$values[ $field['id'] ] = '';
			}
		}

		// An individual may post the company name typed before changing the person type.
		if ( 'billing' === $address_type && isset( $address['billing_company'], $_POST['billing_company'] ) ) {
			$values['pagbank/company'] = $customer->get_billing_company();
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$this->values  = array( $address_type => $values );
		$this->user_id = (int) $user_id;
	}

	/**
	 * Read the addresses of the classic checkout.
	 *
	 * @param mixed $customer_id Customer ID.
	 * @param mixed $data        The posted data.
	 */
	public function start_checkout( $customer_id = 0, $data = array() ): void {
		$this->stop();

		if ( ! is_array( $data ) ) {
			return;
		}

		foreach ( array( 'billing', 'shipping' ) as $group ) {
			$address = array();

			foreach ( array( 'country', 'address_1' ) as $key ) {
				$address[ $key ] = $data[ $group . '_' . $key ] ?? null;
			}

			foreach ( self::ADDRESS_FIELDS as $field_id ) {
				$address[ $field_id ] = $data[ CheckoutBlocksFields::legacy_meta_key( $field_id, $group, false ) ] ?? null;
			}

			$this->add_checkout_address( $group, $address, false );
		}

		$this->user_id = (int) $customer_id;
	}

	/**
	 * Read the addresses of the Blocks checkout.
	 *
	 * @param mixed $customer The customer.
	 * @param mixed $request  The checkout request.
	 */
	public function start_blocks_checkout( $customer = null, $request = null ): void {
		$this->stop();

		if ( ! $customer instanceof WC_Customer || ! $request instanceof WP_REST_Request ) {
			return;
		}

		$billing = $request['billing_address'];

		// Without a shipping address, WooCommerce Subscriptions uses the billing one.
		$this->add_checkout_address( 'billing', (array) $billing, true );
		$this->add_checkout_address( 'shipping', (array) ( $request['shipping_address'] ?? $billing ), true );

		$this->user_id = (int) $customer->get_id();
	}

	/**
	 * Keep our fields of an address of the checkout.
	 *
	 * Only what describes the address: the document and the cellphone wait for the payment, see RenewalCorrections.
	 *
	 * @param string $group     Address type (billing|shipping).
	 * @param array  $address   The address, with our fields by field ID.
	 * @param bool   $is_blocks Whether it comes from the Blocks checkout.
	 */
	private function add_checkout_address( string $group, array $address, bool $is_blocks ): void {
		if ( ! isset( $address['address_1'], $address['country'] ) ) {
			return;
		}

		$providers = $is_blocks
			? LegacyCheckoutFields::resolve_blocks_providers( LegacyCheckoutFields::plugin_state() )
			: LegacyCheckoutFields::resolve_providers( LegacyCheckoutFields::plugin_state() );

		foreach ( self::ADDRESS_FIELDS as $field_id ) {
			if ( 'BR' !== $address['country'] && LegacyCheckoutFields::PROVIDED_BY_PAGBANK === $providers[ self::settings_group( $field_id ) ] ) {
				$this->values[ $group ][ $field_id ] = '';
			} elseif ( isset( $address[ $field_id ] ) ) {
				$this->values[ $group ][ $field_id ] = (string) $address[ $field_id ];
			}
		}

		$this->streets[ $group ] = (string) $address['address_1'];
	}

	/**
	 * Forget what was submitted.
	 */
	public function stop(): void {
		$this->user_id = 0;
		$this->values  = array();
		$this->streets = array();
	}

	/**
	 * Set the fields on a subscription WooCommerce Subscriptions is saving with the new address.
	 *
	 * @param mixed $subscription The subscription, before it is saved.
	 */
	public function update_subscription( $subscription = null ): void {
		if ( ! $this->values || ! $subscription instanceof WC_Order ) {
			return;
		}

		foreach ( $this->values as $group => $values ) {
			// The billing data is of who pays; the shipping address of a gift is of who receives it.
			if ( 'billing' === $group && $this->user_id !== (int) $subscription->get_user_id() ) {
				continue;
			}

			if ( isset( $this->streets[ $group ] ) && $this->streets[ $group ] !== $subscription->{ "get_{$group}_address_1" }( 'edit' ) ) {
				continue;
			}

			self::set_values( $subscription, $group, $values );
		}
	}

	/**
	 * Set the fields of an address on a subscription.
	 *
	 * @param WC_Order             $subscription The subscription.
	 * @param string               $group        Address type (billing|shipping).
	 * @param array<string,string> $values       The interop values, by field ID.
	 */
	private static function set_values( WC_Order $subscription, string $group, array $values ): void {
		$has_blocks_copy = self::has_blocks_copy( $subscription );

		foreach ( $values as $field_id => $value ) {
			$blocks_key = CheckoutBlocksFields::blocks_meta_key( $group, $field_id );

			if ( 'pagbank/company' === $field_id ) {
				$subscription->set_billing_company( $value );

				// Not every store has this field, and nothing reads it before the core one.
				if ( ! $subscription->meta_exists( $blocks_key ) ) {
					continue;
				}
			} else {
				$subscription->update_meta_data( CheckoutBlocksFields::legacy_meta_key( $field_id, $group, true ), $value );
				$value = CheckoutBlocksFields::from_legacy_value( $field_id, $value );
			}

			if ( $has_blocks_copy ) {
				$subscription->update_meta_data( $blocks_key, $value );
			}
		}
	}

	/**
	 * Show our fields of the subscription whose address is being edited.
	 *
	 * The form would show the ones of the account next to the street of the subscription, and save them on it.
	 *
	 * @param mixed $address      The fields of the form.
	 * @param mixed $address_type Address type (billing|shipping).
	 *
	 * @return mixed
	 */
	public function fill_from_subscription( $address = array(), $address_type = '' ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only chooses what the form shows.
		$subscription_id = isset( $_GET['subscription'] ) ? absint( $_GET['subscription'] ) : 0;

		if ( ! $subscription_id || ! is_array( $address ) || ! function_exists( 'wcs_get_subscription' ) || ! current_user_can( 'view_order', $subscription_id ) ) {
			return $address;
		}

		$subscription = wcs_get_subscription( $subscription_id );

		if ( ! $subscription instanceof WC_Order || ( 'shipping' !== $address_type && get_current_user_id() !== (int) $subscription->get_user_id() ) ) {
			return $address;
		}

		foreach ( array_keys( $address ) as $key ) {
			$field = CheckoutBlocksFields::blocks_field_for_legacy_key( (string) $key );

			if ( ! $field || $address_type !== $field['group'] ) {
				continue;
			}

			$value = self::get_value( $subscription, $field['group'], $field['id'] );

			// The document of the account is a good guess for a subscription without one; its number is not.
			if ( '' !== $value || in_array( $field['id'], self::ADDRESS_FIELDS, true ) ) {
				$address[ $key ]['value'] = $value;
			}
		}

		return $address;
	}

	/**
	 * Tell where to change the address of a subscription, instead of offering to change all of them.
	 *
	 * @param mixed $field The HTML of the field.
	 * @param mixed $key   The name of the field.
	 *
	 * @return mixed
	 */
	public function replace_update_all_option( $field = '', $key = '' ) {
		if ( self::UPDATE_ALL_FIELD !== $key || ! self::pays_subscriptions_with_pagbank( get_current_user_id() ) ) {
			return $field;
		}

		$text = __( 'Your subscriptions keep their own address. To change it, open the subscription in your account.', 'pagbank-for-woocommerce' );

		return '<p class="form-row form-row-wide">' . esc_html( $text ) . '</p>';
	}

	/**
	 * Offer to change the billing address of a subscription: WooCommerce Subscriptions only does it for shipping.
	 *
	 * @param mixed $actions      The buttons of the subscription.
	 * @param mixed $subscription The subscription.
	 *
	 * @return mixed
	 */
	public function add_billing_address_action( $actions = array(), $subscription = null ) {
		$user_id = get_current_user_id();

		if (
			! is_array( $actions )
			|| ! $subscription instanceof WC_Order
			|| (int) $subscription->get_user_id() !== $user_id
			|| ! $subscription->has_status( self::RENEWING_STATUSES )
			|| ! self::pays_subscriptions_with_pagbank( $user_id )
		) {
			return $actions;
		}

		$actions['pagbank_change_billing_address'] = array(
			'url'  => esc_url( add_query_arg( 'subscription', $subscription->get_id(), wc_get_endpoint_url( 'edit-address', 'billing', wc_get_page_permalink( 'myaccount' ) ) ) ),
			'name' => __( 'Change billing address', 'pagbank-for-woocommerce' ),
			'role' => 'link',
		);

		return $actions;
	}

	/**
	 * Start correcting the text of the billing form of a subscription, which only speaks of shipping.
	 */
	public function start_billing_form_text(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only chooses a text.
		if ( isset( $_GET['subscription'] ) ) {
			add_filter( 'gettext_woocommerce-subscriptions', array( $this, 'get_billing_form_text' ) );
		}
	}

	/**
	 * Stop correcting the text.
	 */
	public function stop_billing_form_text(): void {
		remove_filter( 'gettext_woocommerce-subscriptions', array( $this, 'get_billing_form_text' ) );
	}

	/**
	 * The text of the billing form of a subscription.
	 */
	public function get_billing_form_text(): string {
		return __( 'This changes the billing address of the subscription and of your account.', 'pagbank-for-woocommerce' );
	}

	/**
	 * Whether a customer has subscriptions that PagBank renews.
	 *
	 * The others keep what WooCommerce Subscriptions does.
	 *
	 * @param int $user_id User ID.
	 */
	private static function pays_subscriptions_with_pagbank( int $user_id ): bool {
		if ( ! $user_id || ! function_exists( 'wcs_get_users_subscriptions' ) ) {
			return false;
		}

		foreach ( wcs_get_users_subscriptions( $user_id ) as $subscription ) {
			// The list also has the gifts the customer receives, which someone else pays.
			if (
				(int) $subscription->get_user_id() === $user_id
				&& $subscription->has_status( self::RENEWING_STATUSES )
				&& str_starts_with( (string) $subscription->get_payment_method(), 'pagbank_' )
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The value of a field of a subscription, as the classic form takes it.
	 *
	 * @param WC_Order $subscription The subscription.
	 * @param string   $group        Address type (billing|shipping).
	 * @param string   $field_id     Field ID.
	 */
	private static function get_value( WC_Order $subscription, string $group, string $field_id ): string {
		// Same order as ApiHelpers, so the form shows what PagBank gets.
		$value = (string) $subscription->get_meta( CheckoutBlocksFields::blocks_meta_key( $group, $field_id ) );
		$value = '' === $value ? (string) $subscription->get_meta( CheckoutBlocksFields::legacy_meta_key( $field_id, $group, true ) ) : $value;

		if ( 'pagbank/ie-indicator' === $field_id && '' === $value ) {
			return ExtraCheckoutFields::indicator_for_ie( (string) $subscription->get_meta( '_billing_ie' ) );
		}

		foreach ( ExtraCheckoutFields::FIELDS as $key => $extra ) {
			if ( $field_id === $extra['block_id'] ) {
				return ExtraCheckoutFields::to_field( $key, $value );
			}
		}

		return $value;
	}

	/**
	 * Whether a subscription has fields of the Blocks checkout, which ApiHelpers reads before the interop meta.
	 *
	 * Any of them counts, in either address: a missing billing field is read from the shipping one, and the older
	 * unified document from both.
	 *
	 * @param WC_Order $subscription The subscription.
	 */
	private static function has_blocks_copy( WC_Order $subscription ): bool {
		foreach ( array( 'billing', 'shipping' ) as $group ) {
			foreach ( array_merge( CheckoutBlocksFields::FIELD_IDS, array( CheckoutBlocksFields::OLD_DOCUMENT_FIELD ) ) as $field_id ) {
				if ( $subscription->meta_exists( CheckoutBlocksFields::blocks_meta_key( $group, $field_id ) ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * The CheckoutFieldsSettings group of a field.
	 *
	 * @param string $field_id Field ID.
	 */
	private static function settings_group( string $field_id ): string {
		foreach ( ExtraCheckoutFields::FIELDS as $extra ) {
			if ( $field_id === $extra['block_id'] ) {
				return $extra['group'];
			}
		}

		$groups = array(
			'pagbank/address-number' => 'number',
			'pagbank/neighborhood'   => 'neighborhood',
			'pagbank/cellphone'      => 'cellphone',
		);

		return $groups[ $field_id ] ?? 'document';
	}
}
