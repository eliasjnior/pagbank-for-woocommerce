<?php
/**
 * Takes the customer data that solved a refused renewal to its subscriptions.
 *
 * The customer corrects the renewal order, and the next ones are copied from the subscription. Only what
 * PagBank refused follows, and only when a renewal is paid with it, like the card of a failed renewal.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use PagBank_WooCommerce\Presentation\Blocks\CheckoutBlocksFields;
use WC_Order;

/**
 * Class RenewalCorrections.
 */
class RenewalCorrections {

	/**
	 * Renewal order meta with everything PagBank refused, in all the attempts to pay it.
	 */
	private const REFUSED_META = '_pagbank_renewal_refused_data';

	private const ADDRESS_FIELDS = array( 'country', 'postcode', 'address_1', 'address_2', 'number', 'neighborhood', 'city', 'state' );

	/**
	 * Fields that only make sense together, by what was refused and by address.
	 */
	private const FIELDS = array(
		// The company is the name PagBank gets with a CNPJ.
		'document'         => array( 'billing' => array( 'persontype', 'person_type', 'cpf', 'cnpj', 'tax_id', 'company' ) ),
		'name'             => array( 'billing' => array( 'first_name', 'last_name', 'company' ) ),
		'email'            => array( 'billing' => array( 'email' ) ),
		'cellphone'        => array( 'billing' => array( 'cellphone', 'cellphone_country_code', 'phone', 'phone_country_code' ) ),
		'billing_address'  => array( 'billing' => self::ADDRESS_FIELDS ),
		'shipping_address' => array( 'shipping' => self::ADDRESS_FIELDS ),
	);

	/**
	 * Blocks checkout copies of the fields, which ApiHelpers reads before the interop meta.
	 */
	private const BLOCKS_FIELDS = array( 'tax_id' => CheckoutBlocksFields::OLD_DOCUMENT_FIELD ) + OrderPayFields::BLOCKS_FIELDS;

	/**
	 * Instance.
	 */
	private static ?RenewalCorrections $instance = null;

	/**
	 * Init.
	 */
	public function __construct() {
		add_action( 'woocommerce_subscription_renewal_payment_complete', array( $this, 'update_subscription' ), 10, 2 );
		add_filter( 'wc_subscriptions_object_data', array( $this, 'leave_out_refused_fields' ) );
	}

	/**
	 * Get instance.
	 */
	public static function get_instance(): RenewalCorrections {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Remember what PagBank refused in a renewal.
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $errors Errors from OrderErrorAlerts::parse_errors().
	 */
	public static function remember( WC_Order $order, array $errors ): void {
		if ( ! function_exists( 'wcs_order_contains_renewal' ) || ! wcs_order_contains_renewal( $order ) ) {
			return;
		}

		$known   = array_filter( (array) $order->get_meta( self::REFUSED_META ) );
		$refused = $known;

		foreach ( $errors as $error ) {
			$refused = array_merge( $refused, self::get_refused_data( $order, $error ) );
		}

		$refused = array_values( array_unique( $refused ) );

		if ( $refused !== $known ) {
			$order->update_meta_data( self::REFUSED_META, $refused );
			$order->save_meta_data();
		}
	}

	/**
	 * What a PagBank error refused.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $error One of the errors from OrderErrorAlerts::parse_errors().
	 *
	 * @return string[] Keys of FIELDS.
	 */
	private static function get_refused_data( WC_Order $order, array $error ): array {
		$parameter = strtolower( $error['parameter_name'] ?? '' );
		$fields    = OrderPayFields::get_refused_fields( array( $error ) );

		if ( ! in_array( 'postcode', $fields, true ) ) {
			return array_map( static fn( string $field ): string => in_array( $field, array( 'first_name', 'last_name' ), true ) ? 'name' : $field, $fields );
		}

		if ( str_contains( $parameter, 'holder.address' ) ) {
			return array( 'billing_address' );
		}

		return OrderPayFields::is_sent_from_billing( $order, OrderPayFields::get_address_field( $parameter ) )
			? array( 'shipping_address', 'billing_address' )
			: array( 'shipping_address' );
	}

	/**
	 * Update a subscription whose renewal was paid.
	 *
	 * @param mixed $subscription Subscription.
	 * @param mixed $order        Renewal order.
	 */
	public function update_subscription( $subscription = null, $order = null ): void {
		if ( ! $subscription instanceof WC_Order || ! $order instanceof WC_Order ) {
			return;
		}

		$refused = array_filter( (array) $order->get_meta( self::REFUSED_META ) );

		// Someone else can pay the renewal, such as who received the subscription as a gift.
		if ( ! $refused || ! $order->get_customer_id() || $order->get_customer_id() !== $subscription->get_customer_id() ) {
			return;
		}

		foreach ( array_intersect_key( self::FIELDS, array_flip( $refused ) ) as $groups ) {
			foreach ( $groups as $group => $fields ) {
				foreach ( $fields as $field ) {
					self::copy_field( $order, $subscription, $group, $field );
				}
			}
		}

		$subscription->save();
	}

	/**
	 * Copy a field, which may be a WooCommerce property or our meta, and its copy of the Blocks checkout.
	 *
	 * @param WC_Order $order        Renewal order.
	 * @param WC_Order $subscription Subscription.
	 * @param string   $group        Address: billing or shipping.
	 * @param string   $field        Field.
	 */
	private static function copy_field( WC_Order $order, WC_Order $subscription, string $group, string $field ): void {
		$name = $group . '_' . $field;

		if ( is_callable( array( $subscription, 'set_' . $name ) ) ) {
			$subscription->{ 'set_' . $name }( $order->{ 'get_' . $name }() );
		} else {
			self::copy_meta( $order, $subscription, '_' . $name );
		}

		if ( isset( self::BLOCKS_FIELDS[ $field ] ) ) {
			self::copy_meta( $order, $subscription, CheckoutBlocksFields::blocks_meta_key( $group, self::BLOCKS_FIELDS[ $field ] ) );
		}
	}

	/**
	 * Copy a meta, or delete the one the order was paid without.
	 *
	 * @param WC_Order $order        Renewal order.
	 * @param WC_Order $subscription Subscription.
	 * @param string   $key          Meta key.
	 */
	private static function copy_meta( WC_Order $order, WC_Order $subscription, string $key ): void {
		if ( $order->meta_exists( $key ) ) {
			$subscription->update_meta_data( $key, $order->get_meta( $key ) );
		} else {
			$subscription->delete_meta_data( $key );
		}
	}

	/**
	 * Keep what was refused in one order out of the subscription created from it, and of its renewals.
	 *
	 * @param mixed $data Data copied by WooCommerce Subscriptions, by meta key.
	 *
	 * @return mixed
	 */
	public function leave_out_refused_fields( $data = array() ) {
		return is_array( $data ) ? array_diff_key( $data, array_flip( array( OrderPayFields::REFUSED_META, self::REFUSED_META ) ) ) : $data;
	}
}
