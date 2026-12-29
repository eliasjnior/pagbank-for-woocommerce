<?php
/**
 * Keeps our address fields together with the address of a subscription, changed in My Account or at the
 * checkout that pays a failed renewal.
 *
 * WooCommerce Subscriptions copies the new address to the subscriptions, but only the fields WooCommerce
 * has setters for. The renewals would mix the new street with the old number, neighborhood and document.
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
		if ( ! isset( $_POST['update_all_subscriptions_addresses'] ) && ! isset( $_POST['update_subscription_address'] ) ) {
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
