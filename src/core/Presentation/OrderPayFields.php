<?php
/**
 * Asks on the "Pay for order" page, and when changing the card of a subscription, for the
 * customer data PagBank needs and the order does not have.
 *
 * WooCommerce prints no address fields there, so an order created by the store without a CPF, or with
 * data PagBank refused, could not be paid nor corrected by the customer.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberType;
use libphonenumber\PhoneNumberUtil;
use PagBank_WooCommerce\Presentation\Blocks\CheckoutBlocksFields;
use WC_Customer;
use WC_Order;

/**
 * Class OrderPayFields.
 */
class OrderPayFields {

	/**
	 * Order meta with the fields PagBank refused, asked again although they are filled in. In the session of
	 * the customer for a subscription, whose meta would reach the renewals.
	 */
	public const REFUSED_META = '_pagbank_refused_fields';

	/**
	 * Hidden field that proves the page showed the fields of an order. Also the prefix of its nonce action.
	 */
	private const SHOWN_FIELD = 'pagbank_order_pay_fields';

	private const NAME_FIELDS = array( 'first_name', 'last_name' );

	/**
	 * Address fields, by their key in the PagBank address.
	 */
	private const ADDRESS_FIELDS = array(
		'postal_code' => 'postcode',
		'street'      => 'address_1',
		'number'      => 'number',
		'locality'    => 'neighborhood',
		'city'        => 'city',
		'region_code' => 'state',
	);

	/**
	 * Blocks checkout copies of the fields, which ApiHelpers reads before the interop meta.
	 */
	public const BLOCKS_FIELDS = array(
		'persontype'   => 'pagbank/persontype',
		'cpf'          => 'pagbank/cpf',
		'cnpj'         => 'pagbank/cnpj',
		'number'       => 'pagbank/address-number',
		'neighborhood' => 'pagbank/neighborhood',
		'cellphone'    => 'pagbank/cellphone',
		'company'      => 'pagbank/company',
	);

	/**
	 * Instance.
	 */
	private static ?OrderPayFields $instance = null;

	/**
	 * Init.
	 */
	public function __construct() {
		add_action( 'woocommerce_pay_order_before_payment', array( $this, 'render' ) );
		add_action( 'woocommerce_before_pay_action', array( $this, 'save' ) );

		// WooCommerce Subscriptions has its own form to change the card, and My Account does not edit our fields of a subscription.
		add_action( 'woocommerce_subscriptions_change_payment_before_submit', array( $this, 'render' ) );
		add_action( 'woocommerce_subscription_change_payment_method_via_pay_shortcode', array( $this, 'save' ) );
	}

	/**
	 * Get instance.
	 */
	public static function get_instance(): OrderPayFields {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * The fields a payment method needs and the order does not have, or has with a value PagBank refuses.
	 *
	 * @param WC_Order $order              Order.
	 * @param bool     $needs_address      Whether the method sends an address.
	 * @param bool     $needs_billing_data Whether it must be the billing one, as boleto and 3DS require.
	 * @param bool     $needs_cellphone    Whether the method goes through 3DS.
	 *
	 * @return string[]
	 */
	public static function get_missing_fields( WC_Order $order, bool $needs_address, bool $needs_billing_data, bool $needs_cellphone ): array {
		$refused = self::get_remembered_fields( $order );
		$missing = array();

		if ( '' === ApiHelpers::get_order_customer_name( $order ) || array_intersect( self::NAME_FIELDS, $refused ) ) {
			$missing = '' !== ApiHelpers::get_order_company_name( $order ) ? array( 'company' ) : self::NAME_FIELDS;
		}

		if ( ! self::is_valid( 'email', $order->get_billing_email() ) || in_array( 'email', $refused, true ) ) {
			$missing[] = 'email';
		}

		if ( ! self::is_valid( 'document', ApiHelpers::get_order_tax_id_api_data( $order ) ) || in_array( 'document', $refused, true ) ) {
			$missing[] = 'document';
		}

		if ( $needs_cellphone && ( ! self::is_valid( 'cellphone', ApiHelpers::get_cellphone( $order ) ) || in_array( 'cellphone', $refused, true ) ) ) {
			$missing[] = 'cellphone';
		}

		// Only Brazilian addresses have these formats; the checkouts do not ask for them abroad either.
		if ( $needs_address && in_array( $order->get_billing_country(), array( '', 'BR' ), true ) ) {
			$address = $needs_billing_data ? ApiHelpers::get_order_billing_address_api_data( $order ) : ApiHelpers::get_order_shipping_address_api_data( $order );
			$fields  = array();
			// The page only edits the billing address, which would not correct a shipping one.
			$is_billing = $needs_billing_data || '' === $order->get_shipping_address_1();

			foreach ( self::ADDRESS_FIELDS as $key => $field ) {
				if ( 'neighborhood' === $field || ( ! $needs_billing_data && ! self::is_sent_from_billing( $order, $field ) ) ) {
					continue;
				}

				$is_refused = $is_billing && in_array( $field, $refused, true );

				if ( $is_refused || ! self::is_valid( $field, (string) $address[ $key ] ) ) {
					$fields[] = $field;
				}
			}

			// PagBank takes an address without neighborhood, so alone it does not stop a payment.
			if ( $fields && in_array( $address['locality'], array( '', 'N/A' ), true ) ) {
				$fields[] = 'neighborhood';
			}

			$missing = array_merge( $missing, $fields );
		}

		return $missing;
	}

	/**
	 * Whether the delivery address sent to PagBank takes a field from the billing one, as ApiHelpers does when it is empty.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $field Field.
	 */
	public static function is_sent_from_billing( WC_Order $order, string $field ): bool {
		return empty( self::get_stored_value( $order, '_shipping_' . $field ) );
	}

	/**
	 * The fields each available PagBank method needs from the customer.
	 *
	 * @param WC_Order $order Order.
	 *
	 * @return array<string,string[]> Fields by gateway id.
	 */
	private static function get_missing_fields_by_gateway( WC_Order $order ): array {
		$gateways = array_intersect_key(
			WC()->payment_gateways()->get_available_payment_gateways(),
			array_flip( PaymentGateways::get_gateway_ids() )
		);
		$fields   = array();
		// Changing the card of a subscription only checks it, without sending an address outside 3DS.
		$is_card_change = self::is_subscription( $order );

		foreach ( $gateways as $id => $gateway ) {
			$uses_threeds = ! empty( $gateway->threeds_enabled );

			$fields[ $id ] = self::get_missing_fields(
				$order,
				$is_card_change ? $uses_threeds : ( 'pagbank_checkout' !== $id || ApiHelpers::order_needs_shipping( $order ) ),
				$uses_threeds || 'pagbank_boleto' === $id,
				$uses_threeds
			);
		}

		return $fields;
	}

	/**
	 * Whether PagBank accepts a value.
	 *
	 * @param string $field Field.
	 * @param string $value Value.
	 */
	public static function is_valid( string $field, string $value ): bool {
		switch ( $field ) {
			case 'first_name':
			case 'last_name':
				return '' !== ApiHelpers::sanitize_pagbank_name( $value );
			case 'company':
				return '' !== ApiHelpers::sanitize_pagbank_name( $value, true );
			case 'email':
				// WooCommerce throws on what is_email() refuses, which is more than filter_var() does.
				return false !== filter_var( trim( $value ), FILTER_VALIDATE_EMAIL ) && false !== is_email( trim( $value ) );
			case 'document':
				return Helpers::parse_cpf_or_cnpj( $value )['is_valid'];
			case 'cellphone':
				return self::is_mobile( $value );
			case 'postcode':
				return 8 === strlen( Helpers::filter_only_numbers( $value ) );
			case 'state':
				return 1 === preg_match( '/^[A-Z]{2}$/', $value );
			default:
				return '' !== trim( $value );
		}
	}

	/**
	 * Whether a phone is a mobile one, the only kind the 3DS authentication takes.
	 *
	 * @param string $phone Phone number.
	 */
	private static function is_mobile( string $phone ): bool {
		$phone_util = PhoneNumberUtil::getInstance();

		try {
			$number = $phone_util->parse( $phone, 'BR' );
		} catch ( NumberParseException $e ) {
			return false;
		}

		return in_array( $phone_util->getNumberType( $number ), array( PhoneNumberType::MOBILE, PhoneNumberType::FIXED_LINE_OR_MOBILE ), true );
	}

	/**
	 * Fields of the page that correct what PagBank refused.
	 *
	 * @param array $errors Errors from OrderErrorAlerts::parse_errors().
	 *
	 * @return string[]
	 */
	public static function get_refused_fields( array $errors ): array {
		$fields = array();

		foreach ( $errors as $error ) {
			$parameter = strtolower( $error['parameter_name'] ?? '' );

			if ( str_contains( $parameter, 'tax_id' ) ) {
				$fields[] = array( 'document' );
			} elseif ( str_contains( $parameter, 'email' ) ) {
				$fields[] = array( 'email' );
			} elseif ( str_contains( $parameter, 'phones' ) ) {
				$fields[] = array( 'cellphone' );
			} elseif ( str_starts_with( $parameter, 'customer.name' ) || str_contains( $parameter, 'boleto.holder.name' ) ) {
				$fields[] = self::NAME_FIELDS;
			} elseif ( str_contains( $parameter, 'address' ) ) {
				$fields[] = array_values( self::ADDRESS_FIELDS );
			}
		}

		return array_values( array_unique( array_merge( ...$fields ) ) );
	}

	/**
	 * Whether the page can correct an address PagBank refused. It only edits the billing one, in Brazil.
	 *
	 * @param WC_Order $order     Order.
	 * @param string   $parameter Lowercase name of the refused parameter.
	 */
	public static function can_correct_address( WC_Order $order, string $parameter ): bool {
		if ( ! in_array( $order->get_billing_country(), array( '', 'BR' ), true ) ) {
			return false;
		}

		$field = self::get_address_field( $parameter );

		return str_contains( $parameter, 'holder.address' )
			|| ( '' === $order->get_shipping_address_1() && self::is_sent_from_billing( $order, $field ) );
	}

	/**
	 * The field behind a parameter of an address.
	 *
	 * @param string $parameter Lowercase name of the refused parameter.
	 */
	public static function get_address_field( string $parameter ): string {
		return self::ADDRESS_FIELDS[ preg_replace( '/^.*\./', '', $parameter ) ] ?? 'address_1';
	}

	/**
	 * Remember what PagBank refused, so the page asks for it again.
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $errors Errors from OrderErrorAlerts::parse_errors().
	 */
	public static function remember_refused_fields( WC_Order $order, array $errors ): void {
		$fields = self::get_refused_fields(
			array_filter(
				$errors,
				static function ( array $error ) use ( $order ): bool {
					$parameter = strtolower( $error['parameter_name'] ?? '' );

					return ! str_contains( $parameter, 'address' ) || self::can_correct_address( $order, $parameter );
				}
			)
		);

		if ( ! $fields ) {
			return;
		}

		if ( self::is_subscription( $order ) ) {
			WC()->session->set( self::REFUSED_META . $order->get_id(), $fields );
			return;
		}

		$order->update_meta_data( self::REFUSED_META, $fields );
		$order->save_meta_data();
	}

	/**
	 * The fields PagBank refused, not corrected yet.
	 *
	 * @param WC_Order $order Order or subscription.
	 *
	 * @return string[]
	 */
	private static function get_remembered_fields( WC_Order $order ): array {
		$fields = self::is_subscription( $order )
			? WC()->session->get( self::REFUSED_META . $order->get_id() )
			: $order->get_meta( self::REFUSED_META );

		return is_array( $fields ) ? $fields : array();
	}

	/**
	 * Whether the page changes the card of a subscription, instead of paying an order.
	 *
	 * @param WC_Order $order Order or subscription.
	 */
	private static function is_subscription( WC_Order $order ): bool {
		return function_exists( 'wcs_is_subscription' ) && wcs_is_subscription( $order );
	}

	/**
	 * Print the missing fields.
	 */
	public function render(): void {
		$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$by_gateway = self::get_missing_fields_by_gateway( $order );
		$methods    = array();

		foreach ( $by_gateway as $id => $fields ) {
			foreach ( $fields as $field ) {
				$methods[ $field ][] = $id;
			}
		}

		if ( ! $methods ) {
			return;
		}

		wp_enqueue_script(
			'pagbank-order-pay-fields',
			plugins_url( 'dist/public/legacy/order-pay-fields.js', PAGBANK_WOOCOMMERCE_FILE_PATH ),
			array(),
			PAGBANK_WOOCOMMERCE_VERSION,
			true
		);

		echo '<div class="pagbank-order-pay-fields woocommerce-billing-fields">';
		wp_nonce_field( self::SHOWN_FIELD . $order->get_id(), self::SHOWN_FIELD, false );
		echo '<h3>' . esc_html__( 'Complete your details to pay', 'pagbank-for-woocommerce' ) . '</h3>';

		foreach ( self::get_form_fields() as $field => $args ) {
			if ( ! isset( $methods[ $field ] ) ) {
				continue;
			}

			$args['class']             = array( 'form-row-wide' );
			$args['required']          = true;
			$args['custom_attributes'] = array(
				'required'             => 'required',
				'data-pagbank-methods' => implode( ' ', $methods[ $field ] ),
			) + ( $args['custom_attributes'] ?? array() );

			woocommerce_form_field( 'billing_' . $field, $args, $this->get_value( $order, $field ) );
		}

		echo '<div class="clear"></div></div>';
	}

	/**
	 * Fields in the order they are shown, with the names the checkout of the store gives them.
	 *
	 * The ids are the ones of the checkout too, where the 3DS script reads them.
	 *
	 * @return array<string,array>
	 */
	private static function get_form_fields(): array {
		$checkout = WC()->countries->get_address_fields( 'BR', 'billing_' );
		$labels   = CheckoutFieldsSettings::labels();
		$labels  += array( 'document' => __( 'CPF or CNPJ', 'pagbank-for-woocommerce' ) );
		$fields   = array();

		foreach ( array_merge( self::NAME_FIELDS, array( 'company', 'document', 'email', 'cellphone' ), array_values( self::ADDRESS_FIELDS ) ) as $field ) {
			$source = $checkout[ 'billing_' . $field ] ?? array();

			$fields[ $field ] = array(
				'type'         => array(
					'email'     => 'email',
					'cellphone' => 'tel',
					'state'     => 'state',
				)[ $field ] ?? 'text',
				'label'        => $source['label'] ?? $labels[ $field ] ?? $field,
				'autocomplete' => $source['autocomplete'] ?? '',
				'country'      => 'BR',
			);
		}

		// Not tel, for the same reason as the card number.
		$fields['postcode']['custom_attributes'] = array( 'inputmode' => 'numeric' );

		return $fields;
	}

	/**
	 * What to show in a field: what was just typed, what the order has or what the customer saved in the account.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $field Field.
	 */
	private function get_value( WC_Order $order, string $field ): string {
		$posted = self::get_posted_value( $field );

		if ( '' !== $posted ) {
			return $posted;
		}

		if ( 'document' === $field ) {
			$value = ApiHelpers::get_order_tax_id_api_data( $order );
		} elseif ( 'cellphone' === $field ) {
			$value = ApiHelpers::get_cellphone( $order );
		} else {
			$value = self::get_stored_value( $order, '_billing_' . $field );
		}

		$user_id = $order->get_customer_id();

		if ( '' !== $value || ! $user_id || get_current_user_id() !== $user_id ) {
			return $value;
		}

		$customer = new WC_Customer( $user_id );

		// The number of another street would be worse than an empty field.
		if ( in_array( $field, self::ADDRESS_FIELDS, true ) && ! self::is_same_address( $order, $customer ) ) {
			return '';
		}

		if ( 'document' === $field ) {
			return (string) $customer->get_meta( '2' === $customer->get_meta( 'billing_persontype' ) ? 'billing_cnpj' : 'billing_cpf' );
		}

		return self::get_stored_value( $customer, 'billing_' . $field );
	}

	/**
	 * Read a billing field of an order or customer, which may be a WooCommerce property or our meta.
	 *
	 * @param WC_Order|WC_Customer $wc_object Order or customer.
	 * @param string               $key       Meta key.
	 */
	private static function get_stored_value( $wc_object, string $key ): string {
		$getter = 'get_' . ltrim( $key, '_' );

		return (string) ( is_callable( array( $wc_object, $getter ) ) ? $wc_object->$getter() : $wc_object->get_meta( $key ) );
	}

	/**
	 * Whether the address of the order, as far as it goes, is the one saved in the account.
	 *
	 * @param WC_Order    $order    Order.
	 * @param WC_Customer $customer Customer.
	 */
	private static function is_same_address( WC_Order $order, WC_Customer $customer ): bool {
		$postcode = Helpers::filter_only_numbers( $order->get_billing_postcode() );

		return in_array( $postcode, array( '', Helpers::filter_only_numbers( $customer->get_billing_postcode() ) ), true )
			&& in_array( $order->get_billing_address_1(), array( '', $customer->get_billing_address_1() ), true );
	}

	/**
	 * What the customer typed in a field.
	 *
	 * @param string $field Field.
	 */
	private static function get_posted_value( string $field ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the nonce before the hook.
		return isset( $_POST[ 'billing_' . $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ 'billing_' . $field ] ) ) : '';
	}

	/**
	 * Save what was typed on the order, before WooCommerce hands it to the gateway.
	 *
	 * Only the fields the chosen method lacks are read: whoever has the link cannot change the rest.
	 * Without the proof that they were shown, PagBank judges the order as it is.
	 *
	 * @param WC_Order $order Order being paid.
	 */
	public function save( WC_Order $order ): void {
		if ( ! self::can_fill_in( $order ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the nonce before the hook.
		$gateway_id = isset( $_POST['payment_method'] ) ? sanitize_text_field( wp_unslash( $_POST['payment_method'] ) ) : '';
		$fields     = self::get_missing_fields_by_gateway( $order )[ $gateway_id ] ?? array();

		if ( ! $fields ) {
			return;
		}

		$invalid = array();

		foreach ( array_intersect_key( self::get_form_fields(), array_flip( $fields ) ) as $field => $args ) {
			$value = self::get_posted_value( $field );

			if ( self::is_valid( $field, $value ) ) {
				self::set_value( $order, $field, $value );
			} else {
				$invalid[] = $args['label'];
			}
		}

		if ( $invalid ) {
			/* translators: %s: names of the fields */
			wc_add_notice( sprintf( __( 'To pay with this method, fill in correctly: %s.', 'pagbank-for-woocommerce' ), esc_html( implode( ', ', $invalid ) ) ), 'error' );
		} elseif ( self::is_subscription( $order ) ) {
			WC()->session->set( self::REFUSED_META . $order->get_id(), null );
		} else {
			$order->delete_meta_data( self::REFUSED_META );
		}

		$order->save();
	}

	/**
	 * Whether this visitor may fill in the order, and saw the fields.
	 *
	 * WooCommerce only prints the page after confirming the e-mail of a guest, so the nonce proves that too.
	 * Asking WooCommerce again would refuse them: its older versions forget the confirmation after that request.
	 *
	 * @param WC_Order $order Order being paid.
	 */
	private static function can_fill_in( WC_Order $order ): bool {
		$nonce = isset( $_POST[ self::SHOWN_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::SHOWN_FIELD ] ) ) : '';

		return false !== wp_verify_nonce( $nonce, self::SHOWN_FIELD . $order->get_id() ) && current_user_can( 'pay_for_order', $order->get_id() );
	}

	/**
	 * Set a valid value on the order.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $field Field.
	 * @param string   $value Value.
	 */
	private static function set_value( WC_Order $order, string $field, string $value ): void {
		switch ( $field ) {
			case 'document':
				$document = Helpers::parse_cpf_or_cnpj( $value );
				$is_cpf   = 'cpf' === $document['type'];

				self::set_meta( $order, 'persontype', $is_cpf ? '1' : '2' );
				self::set_meta( $order, 'cpf', $is_cpf ? Helpers::format_cpf( $value ) : '' );
				self::set_meta( $order, 'cnpj', $is_cpf ? '' : Helpers::format_cnpj( $value ) );
				$order->delete_meta_data( CheckoutBlocksFields::blocks_meta_key( 'billing', CheckoutBlocksFields::OLD_DOCUMENT_FIELD ) );
				return;
			case 'cellphone':
				self::set_meta( $order, $field, Helpers::format_cellphone( $value ) );
				return;
			case 'number':
			case 'neighborhood':
				self::set_meta( $order, $field, $value );
				return;
			case 'company':
				self::update_blocks_copy( $order, $field, $value );
				break;
			case 'postcode':
				$value = (string) preg_replace( '/^(\d{5})(\d{3})$/', '$1-$2', Helpers::filter_only_numbers( $value ) );
				break;
			case 'email':
				// Otherwise WooCommerce asks a guest to confirm the e-mail that was typed right here.
				if ( ! is_user_logged_in() ) {
					WC()->customer->set_billing_email( $value );
				}
				break;
		}

		$order->{ 'set_billing_' . $field }( $value );

		if ( in_array( $field, self::ADDRESS_FIELDS, true ) && '' === $order->get_billing_country() ) {
			$order->set_billing_country( 'BR' );
		}
	}

	/**
	 * Set one of our fields, and its copy when the order came from the Blocks checkout.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $field Field.
	 * @param string   $value Value.
	 */
	private static function set_meta( WC_Order $order, string $field, string $value ): void {
		$order->update_meta_data( '_billing_' . $field, $value );
		self::update_blocks_copy( $order, $field, $value );
	}

	/**
	 * Update the copy of a field the Blocks checkout left on the order.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $field Field.
	 * @param string   $value Value.
	 */
	private static function update_blocks_copy( WC_Order $order, string $field, string $value ): void {
		$blocks_key = CheckoutBlocksFields::blocks_meta_key( 'billing', self::BLOCKS_FIELDS[ $field ] );

		if ( $order->meta_exists( $blocks_key ) ) {
			$order->update_meta_data( $blocks_key, $value );
		}
	}
}
