<?php
/**
 * PHPUnit bootstrap file.
 *
 * @package PagBank_WooCommerce
 */

// Define ABSPATH for WordPress compatibility.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

// Load Composer autoloader.
require_once dirname( __DIR__ ) . '/vendor/autoload.php';

// Shim WordPress functions used by code under test that are otherwise unavailable
// in this pure-PHPUnit context.
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, $options = 0, $depth = 512 ) {
		return json_encode( $data, $options, $depth );
	}
}

if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) {
		return $text;
	}
}

if ( ! function_exists( '_x' ) ) {
	function _x( $text, $context, $domain = 'default' ) {
		return $text;
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'is_email' ) ) {
	// The rules of WordPress that filter_var() does not have.
	function is_email( $email ) {
		return strlen( $email ) >= 6 && preg_match( '/^[^@]+@([a-z0-9-]+\.)+[a-z0-9-]+$/i', $email ) ? $email : false;
	}
}

if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in() {
		return false;
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $str ) {
		return trim( (string) preg_replace( '/\s+/', ' ', strip_tags( (string) $str ) ) );
	}
}

// Minimal WooCommerce/WordPress surface, so the tests can call the email hook
// callbacks for real instead of only testing the helpers.
if ( ! class_exists( 'WC_Order' ) ) {
	/**
	 * Stand-in for WC_Order carrying only what the callbacks under test read.
	 */
	class WC_Order {

		public $id;
		public $parent_id = 0;
		public $user_id   = 0;
		public $payment_method;
		public $paid;
		public $meta;
		public $status         = 'pending';
		public $total          = 0.0;
		public $total_refunded = 0.0;
		public $refunds        = array();
		public $notes          = array();
		public $calls          = array();
		public $items          = array();
		public $saved          = 0;
		public $date_created   = null;
		public $date_paid      = null;
		public $transaction_id = '';
		public $customer_id    = 0;

		/** Items in the database, an ArrayObject shared by the copies of the order in different requests. */
		public $database = null;

		private $deleted_items = array();

		public function __construct( $id = 1, $payment_method = '', $paid = false, $meta = array() ) {
			$this->id             = $id;
			$this->payment_method = $payment_method;
			$this->paid           = $paid;
			$this->meta           = $meta;
		}

		public function get_id() {
			return $this->id;
		}

		public function get_parent_id() {
			return $this->parent_id;
		}

		public function get_user_id() {
			return $this->user_id;
		}

		public function get_payment_method() {
			return $this->payment_method;
		}

		public function get_customer_id() {
			return $this->customer_id;
		}

		public function is_paid() {
			return $this->paid;
		}

		public function get_meta( $key ) {
			return $this->meta[ $key ] ?? '';
		}

		public function get_billing_company() {
			return $this->meta['_billing_company'] ?? '';
		}

		public function get_formatted_billing_full_name() {
			return $this->meta['_billing_name'] ?? '';
		}

		public function get_formatted_shipping_full_name() {
			return '';
		}

		public function __call( $name, $arguments ) {
			if ( ! preg_match( '/^(get|set)(_(?:billing|shipping)_\w+)$/', $name, $matches ) ) {
				throw new BadMethodCallException( $name );
			}

			if ( 'set' === $matches[1] ) {
				if ( '_billing_email' === $matches[2] && ! is_email( $arguments[0] ) ) {
					throw new InvalidArgumentException( 'Invalid billing email address' );
				}

				$this->meta[ $matches[2] ] = $arguments[0];
			}

			return $this->meta[ $matches[2] ] ?? '';
		}

		public function get_status() {
			return $this->status;
		}

		public function has_status( $status ) {
			return in_array( $this->status, (array) $status, true );
		}

		public function get_total() {
			return $this->total;
		}

		public function get_currency() {
			return 'BRL';
		}

		public function get_transaction_id() {
			return $this->transaction_id;
		}

		public function get_order_number() {
			return (string) $this->id;
		}

		public function get_edit_order_url() {
			return 'https://shop.test/wp-admin/order/' . $this->id;
		}

		public function get_refunds() {
			return $this->refunds;
		}

		public function get_total_refunded() {
			return $this->total_refunded;
		}

		public function add_order_note( $note ) {
			$this->notes[] = $note;
		}

		public function update_status( $new_status, $note = '' ) {
			$this->calls[] = array( 'update_status', $new_status );
			$this->status  = $new_status;
		}

		public function payment_complete( $transaction_id = '' ) {
			$this->calls[] = array( 'payment_complete', $transaction_id );
			$this->paid    = true;
			$this->status  = 'processing';
		}

		public function update_meta_data( $key, $value ) {
			$this->meta[ $key ] = $value;
		}

		public static function generate_meta_cache_key( $id, $cache_group ) {
			return $cache_group . '_meta_' . $id;
		}

		public function get_items( $type = 'line_item' ) {
			return array_replace( array(), ...array_values( array_intersect_key( $this->items, array_flip( (array) $type ) ) ) );
		}

		public function remove_item( $item_id ) {
			foreach ( array_keys( $this->items ) as $type ) {
				unset( $this->items[ $type ][ $item_id ] );
			}

			$this->deleted_items[] = $item_id;
		}

		public function add_item( $item ) {
			$item_id = $item->get_id() ? $item->get_id() : 'new:fee_lines' . count( $this->items['fee'] ?? array() );

			$this->items['fee'][ $item_id ] = $item;
		}

		public function get_data_store() {
			return $this;
		}

		/** Like WooCommerce, returns what this request had read until the cache is cleared. */
		public function read_items( $order, $type ) {
			$is_cached = ! in_array( array( 'order-items-' . $this->id, 'orders' ), $GLOBALS['pagbank_test_cache_deletes'] ?? array(), true );

			$GLOBALS['pagbank_test_cache_deletes'] = array();

			return $is_cached || null === $this->database ? $this->get_items( $type ) : $this->database[ $type ];
		}

		/** Writes only what this copy of the order changed. */
		private function save_items() {
			$fees = array_diff_key( $this->database['fee'], array_flip( $this->deleted_items ) );

			foreach ( $this->items['fee'] ?? array() as $key => $item ) {
				if ( ! $item->get_id() ) {
					$item->id = ++$GLOBALS['pagbank_test_last_item_id'];

					unset( $this->items['fee'][ $key ] );
					$this->items['fee'][ $item->id ] = $item;
					$fees[ $item->id ]               = $item;
				}
			}

			$this->database['fee'] = $fees;
			$this->deleted_items   = array();
		}

		public function calculate_totals( $and_taxes = true ) {
			$this->calls[] = array( 'calculate_totals', $and_taxes );
			$this->total   = 0.0;

			foreach ( $this->items as $items ) {
				foreach ( $items as $item ) {
					$this->total += (float) $item->get_total();
				}
			}

			if ( null !== $this->database ) {
				$this->save_items();
			}

			return $this->total;
		}

		public function get_date_created() {
			return $this->date_created;
		}

		public function get_date_paid() {
			return $this->date_paid;
		}

		public function delete_meta_data( $key ) {
			unset( $this->meta[ $key ] );
		}

		public function meta_exists( $key ) {
			return isset( $this->meta[ $key ] );
		}

		public function save_meta_data() {
			++$this->saved;
		}

		public function save() {
			++$this->saved;

			return $this->id;
		}
	}
}

if ( ! class_exists( 'WC_Customer' ) ) {
	/**
	 * Stand-in for WC_Customer, whose address fields are kept without a leading underscore.
	 */
	class WC_Customer {

		public $meta;

		public function __construct( $meta = array() ) {
			$this->meta = $meta;
		}

		public function get_meta( $key ) {
			return $this->meta[ $key ] ?? '';
		}

		public function get_billing_company() {
			return $this->get_meta( 'billing_company' );
		}

		public function get_billing_country() {
			return $this->get_meta( 'billing_country' );
		}

		public function get_shipping_country() {
			return $this->get_meta( 'shipping_country' );
		}
	}
}

if ( ! function_exists( 'wcs_get_users_subscriptions' ) ) {
	function wcs_get_users_subscriptions( $user_id ) {
		return $GLOBALS['pagbank_test_subscriptions'] ?? array();
	}
}

if ( ! function_exists( 'wcs_get_subscription' ) ) {
	function wcs_get_subscription( $subscription_id ) {
		return $GLOBALS['pagbank_test_subscriptions'][ $subscription_id ] ?? false;
	}
}

if ( ! class_exists( 'WP_Error' ) ) {
	/**
	 * Stand-in for WP_Error.
	 */
	class WP_Error {

		private $errors = array();
		private $data   = array();

		public function __construct( $code = '', $message = '', $data = '' ) {
			if ( '' !== $code ) {
				$this->add( $code, $message, $data );
			}
		}

		public function add( $code, $message, $data = '' ) {
			$this->errors[ $code ][] = $message;
			$this->data[ $code ]     = $data;
		}

		public function has_errors() {
			return array() !== $this->errors;
		}

		public function get_error_codes() {
			return array_keys( $this->errors );
		}

		public function get_error_code() {
			return $this->get_error_codes()[0] ?? '';
		}

		public function get_error_message( $code = '' ) {
			return $this->errors[ '' === $code ? $this->get_error_code() : $code ][0] ?? '';
		}

		public function get_error_data( $code = '' ) {
			return $this->data[ '' === $code ? $this->get_error_code() : $code ] ?? null;
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
}

if ( ! function_exists( 'as_schedule_single_action' ) ) {
	function as_schedule_single_action( $timestamp, $hook, $args = array(), $group = '' ) {
		$GLOBALS['pagbank_test_scheduled'][] = array(
			'delay' => $timestamp - time(),
			'hook'  => $hook,
			'args'  => $args,
		);

		return count( $GLOBALS['pagbank_test_scheduled'] );
	}
}

if ( ! function_exists( 'as_has_scheduled_action' ) ) {
	function as_has_scheduled_action( $hook, $args = null, $group = '' ) {
		foreach ( $GLOBALS['pagbank_test_scheduled'] ?? array() as $action ) {
			if ( $action['hook'] === $hook && $action['args'] === $args ) {
				return true;
			}
		}

		return false;
	}
}

if ( ! function_exists( 'wc_get_credit_card_type_label' ) ) {
	function wc_get_credit_card_type_label( $type ) {
		return ucfirst( $type );
	}
}

if ( ! function_exists( 'add_meta_box' ) ) {
	function add_meta_box( $id, $title, $callback, $screen = null, $context = 'advanced', $priority = 'default' ) {
		$GLOBALS['pagbank_test_meta_boxes'][] = compact( 'id', 'screen', 'context', 'priority' );
	}
}

if ( ! function_exists( 'as_unschedule_action' ) ) {
	function as_unschedule_action( $hook, $args = array(), $group = '' ) {
		$GLOBALS['pagbank_test_scheduled'] = array_values(
			array_filter(
				$GLOBALS['pagbank_test_scheduled'],
				static fn( $action ) => $action['hook'] !== $hook || $action['args'] !== $args
			)
		);
	}
}

if ( ! function_exists( 'wp_specialchars_decode' ) ) {
	function wp_specialchars_decode( $text, $quote_style = ENT_NOQUOTES ) {
		return htmlspecialchars_decode( $text, $quote_style );
	}
}

if ( ! function_exists( 'get_bloginfo' ) ) {
	function get_bloginfo( $show = '' ) {
		return 'Test store';
	}
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text ) {
		return trim( strip_tags( $text ) );
	}
}

if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( $key, $group = '' ) {
		$GLOBALS['pagbank_test_cache_deletes'][] = array( $key, $group );

		return true;
	}
}

if ( ! class_exists( 'WooCommerce' ) ) {
	class WooCommerce {
		public static function instance() {
			return new self();
		}

		public function api_request_url( $request ) {
			return 'https://shop.test/wc-api/' . $request;
		}
	}
}

if ( ! function_exists( 'clean_post_cache' ) ) {
	function clean_post_cache( $post ) {
		wp_cache_delete( $post, 'posts' );
		unset( $GLOBALS['pagbank_test_stale_orders'][ $post ] );
	}
}

if ( ! class_exists( 'WC_Cache_Helper' ) ) {
	/**
	 * Stand-in for WC_Cache_Helper.
	 */
	class WC_Cache_Helper {

		public static function get_cache_prefix( $group ) {
			return $group . '_prefix_';
		}
	}
}

if ( ! class_exists( 'wpdb' ) ) {
	/**
	 * Records the queries, and lets something happen while one waits, such as for a lock.
	 */
	class wpdb { // phpcs:ignore PEAR.NamingConventions.ValidClassName -- Name of the class of WordPress.

		public $prefix   = 'wp_';
		public $queries  = array();
		public $on_query = null;

		public function prepare( $query, ...$args ) {
			return vsprintf( $query, $args );
		}

		public function query( $query ) {
			$this->queries[] = $query;

			if ( $this->on_query ) {
				( $this->on_query )( $query );
			}
		}
	}
}

if ( ! class_exists( 'WC_Payment_Token' ) ) {
	/**
	 * Saved card.
	 */
	class WC_Payment_Token {

		public function get_token() {
			return 'CARD_1';
		}
	}

	/**
	 * Finds the saved cards.
	 */
	class WC_Payment_Tokens {

		public static function get( $token_id ) {
			return $GLOBALS['pagbank_test_tokens'][ $token_id ] ?? null;
		}
	}
}

if ( ! class_exists( 'WC_Data_Store' ) ) {
	/**
	 * Stand-in for the HPOS data store of the orders.
	 */
	class WC_Data_Store {

		public static function load( $object_type ) {
			return new self();
		}

		public function has_callable( $method ) {
			return is_callable( array( $this, $method ) );
		}

		public function clear_cached_data( $order_ids ) {
			wp_cache_delete( $order_ids[0], 'order_data' );
		}
	}
}

if ( ! function_exists( 'wc_get_container' ) ) {
	function wc_get_container() {
		return new class() {
			public function get( $class_name ) {
				return $this;
			}

			public function remove( $order_id ) {
				wp_cache_delete( $order_id, 'order_objects' );
			}
		};
	}
}

if ( ! function_exists( 'wp_mail' ) ) {
	function wp_mail( $to, $subject, $message, $headers = '' ) {
		$GLOBALS['pagbank_test_mails'][] = compact( 'to', 'subject', 'message', 'headers' );

		return $GLOBALS['pagbank_test_mail_result'] ?? true;
	}
}

if ( ! function_exists( 'do_action' ) ) {
	function do_action( $hook_name, ...$args ) {
		$GLOBALS['pagbank_test_actions'][]     = $hook_name;
		$GLOBALS['pagbank_test_action_args'][] = array_merge( array( $hook_name ), $args );
	}
}

if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
	/**
	 * Stand-in for the parent class of the gateways.
	 */
	abstract class WC_Payment_Gateway {

		public $id = '';

		public function get_option( $key, $empty_value = null ) {
			return 1;
		}

		public function get_return_url( $order = null ) {
			return 'https://shop.test/order-received/' . $order->get_id();
		}
	}
}

if ( ! function_exists( 'wp_is_mobile' ) ) {
	function wp_is_mobile() {
		return false;
	}
}

if ( ! function_exists( 'wc_reduce_stock_levels' ) ) {
	function wc_reduce_stock_levels( $order_id ) {
		$GLOBALS['pagbank_test_stock_reductions'][] = $order_id;
	}
}

if ( ! class_exists( 'WC_Payment_Gateway_CC' ) ) {
	/**
	 * Stand-in for the parent class of the card gateways.
	 */
	abstract class WC_Payment_Gateway_CC extends WC_Payment_Gateway {
	}
}

if ( ! class_exists( 'WC_Product' ) ) {
	/**
	 * Stand-in for WC_Product: only identity and parent.
	 */
	class WC_Product {

		public $id;
		public $parent_id;

		public function __construct( $id = 0, $parent_id = 0 ) {
			$this->id        = $id;
			$this->parent_id = $parent_id;
		}

		public function get_id() {
			return $this->id;
		}

		public function get_parent_id() {
			return $this->parent_id;
		}
	}
}

if ( ! class_exists( 'PagBank_Test_Order_Item' ) ) {
	/**
	 * Stand-in for an order line item.
	 */
	class PagBank_Test_Order_Item {

		public $id = 0;
		public $type = 'line_item';
		public $product_id;
		public $meta;
		public $total;
		public $name    = '';
		public $product = true;

		public function __construct( $product_id = 0, $meta = array(), $total = 0.0 ) {
			$this->product_id = $product_id;
			$this->meta       = $meta;
			$this->total      = $total;
		}

		public function get_id() {
			return $this->id;
		}

		public function get_name() {
			return $this->name;
		}

		public function get_total() {
			return $this->total;
		}

		public function get_total_tax() {
			return 0.0;
		}

		public function get_product_id() {
			return $this->product_id;
		}

		public function get_product() {
			return $this->product;
		}

		public function get_meta( $key, $single = true ) {
			return $this->meta[ $key ] ?? '';
		}
	}
}

if ( ! class_exists( 'WC_Order_Item_Fee' ) ) {
	/**
	 * Stand-in for a fee of an order.
	 */
	class WC_Order_Item_Fee extends PagBank_Test_Order_Item {

		public $tax_status = 'taxable';

		public function set_name( $name ) {
			$this->name = $name;
		}

		public function set_amount( $amount ) {}

		public function set_tax_class( $tax_class ) {}

		public function set_tax_status( $tax_status ) {
			$this->tax_status = $tax_status;
		}

		public function set_total( $total ) {
			$this->total = (float) $total;
		}

		public function add_meta_data( $key, $value, $unique = false ) {
			$this->meta[ $key ] = $value;
		}

		public function delete_meta_data( $key ) {
			unset( $this->meta[ $key ] );
		}

		public function save_meta_data() {}
	}
}

if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta( $user_id, $key = '', $single = false ) {
		return $GLOBALS['pagbank_test_user_meta'][ $user_id ][ $key ] ?? '';
	}
}

if ( ! function_exists( 'update_user_meta' ) ) {
	function update_user_meta( $user_id, $key, $value ) {
		$GLOBALS['pagbank_test_user_meta'][ $user_id ][ $key ] = $value;

		return true;
	}
}

if ( ! function_exists( 'delete_user_meta' ) ) {
	function delete_user_meta( $user_id, $key ) {
		unset( $GLOBALS['pagbank_test_user_meta'][ $user_id ][ $key ] );

		return true;
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
	}
}

if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = 'default' ) {
		return $text;
	}
}

if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $text, $domain = 'default' ) {
		echo esc_html( $text );
	}
}

if ( ! function_exists( 'esc_attr_e' ) ) {
	function esc_attr_e( $text, $domain = 'default' ) {
		echo esc_html( $text );
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url ) {
		return esc_html( $url );
	}
}

if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url ) {
		return (string) $url;
	}
}

if ( ! function_exists( 'wc_strtoupper' ) ) {
	function wc_strtoupper( $text ) {
		return mb_strtoupper( (string) $text );
	}
}

if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $format, $timestamp = null, $timezone = null ) {
		$timezone = $timezone ?? new DateTimeZone( get_option( 'timezone_string', 'UTC' ) );

		return ( new DateTimeImmutable( '@' . ( $timestamp ?? time() ) ) )->setTimezone( $timezone )->format( $format );
	}
}

if ( ! function_exists( 'date_i18n' ) ) {
	// Like WordPress, takes the timestamp as already shifted to the site's timezone.
	function date_i18n( $format, $timestamp_with_offset = false, $gmt = false ) {
		return gmdate( $format, $timestamp_with_offset );
	}
}

if ( ! function_exists( 'absint' ) ) {
	function absint( $value ) {
		return abs( (int) $value );
	}
}

if ( ! class_exists( 'WC_Subscription' ) ) {
	class WC_Subscription extends WC_Order {}
}

if ( ! function_exists( 'wcs_is_subscription' ) ) {
	function wcs_is_subscription( $order ) {
		return $order instanceof WC_Subscription;
	}
}

if ( ! function_exists( 'wcs_order_contains_renewal' ) ) {
	function wcs_order_contains_renewal( $order ) {
		return in_array( $order->get_id(), $GLOBALS['pagbank_test_renewal_orders'] ?? array(), true );
	}
}

if ( ! function_exists( 'wc_get_order' ) ) {
	/** Like WooCommerce, answers with what this request had read, until the caches are cleared. */
	function wc_get_order( $order_id ) {
		if ( isset( $GLOBALS['pagbank_test_stale_orders'][ $order_id ] ) ) {
			return $GLOBALS['pagbank_test_stale_orders'][ $order_id ];
		}

		return $GLOBALS['pagbank_test_orders'][ $order_id ] ?? false;
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook_name, $value, ...$args ) {
		$callback = $GLOBALS['pagbank_test_filters'][ $hook_name ] ?? null;

		return is_callable( $callback ) ? $callback( $value, ...$args ) : $value;
	}
}

if ( ! function_exists( 'wc_get_template' ) ) {
	function wc_get_template( $template_name, $args = array(), $template_path = '', $default_path = '' ) {
		$GLOBALS['pagbank_test_rendered_templates'][] = array(
			'template' => $template_name,
			'args'     => $args,
		);
	}
}

if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook_name ) {
		return true;
	}
}

if ( ! function_exists( 'nocache_headers' ) ) {
	function nocache_headers() {}
}

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook_name ) {
		return true;
	}
}

if ( ! function_exists( 'wc_get_order_statuses' ) ) {
	function wc_get_order_statuses() {
		return $GLOBALS['pagbank_test_order_statuses'] ?? array();
	}
}

if ( ! function_exists( 'plugin_basename' ) ) {
	function plugin_basename( $file ) {
		return $file;
	}
}

if ( ! function_exists( 'wc_add_notice' ) ) {
	function wc_add_notice( $message, $notice_type = 'success', $data = array() ) {
		$GLOBALS['pagbank_test_notices'][] = array(
			'message' => $message,
			'type'    => $notice_type,
		);
	}
}

if ( ! class_exists( 'PagBank_Test_WooCommerce' ) ) {
	/**
	 * Stand-in for the WooCommerce instance returned by WC().
	 */
	class PagBank_Test_WooCommerce {

		public $cart;
		public $customer;
		public $countries;
		public $session;

		public function __construct() {
			$this->cart      = $GLOBALS['pagbank_test_cart'] ?? null;
			$this->customer  = new WC_Order();
			$this->session   = new class() {
				public function get( $key ) {
					return $GLOBALS['pagbank_test_session'][ $key ] ?? null;
				}

				public function set( $key, $value ) {
					$GLOBALS['pagbank_test_session'][ $key ] = $value;
				}
			};
			$this->countries = new class() {
				public function get_address_fields() {
					return array();
				}
			};
		}

		public function payment_gateways() {
			return new class() {
				public function get_available_payment_gateways() {
					return $GLOBALS['pagbank_test_gateways'] ?? array();
				}
			};
		}

		public function mailer() {
			return new PagBank_Test_Mailer();
		}

		public function is_store_api_request() {
			return ! empty( $GLOBALS['pagbank_test_is_store_api_request'] );
		}
	}
}

if ( ! function_exists( 'WC' ) ) {
	function WC() {
		return new PagBank_Test_WooCommerce();
	}
}

if ( ! defined( 'PAGBANK_WOOCOMMERCE_FILE_PATH' ) ) {
	define( 'PAGBANK_WOOCOMMERCE_FILE_PATH', dirname( __DIR__ ) . '/pagbank-for-woocommerce.php' );
}

if ( ! defined( 'PAGBANK_WOOCOMMERCE_TEMPLATES_PATH' ) ) {
	define( 'PAGBANK_WOOCOMMERCE_TEMPLATES_PATH', dirname( __DIR__ ) . '/src/templates/' );
}

if ( ! defined( 'PAGBANK_WOOCOMMERCE_VERSION' ) ) {
	define( 'PAGBANK_WOOCOMMERCE_VERSION', '0.0.0' );
}

if ( ! function_exists( 'plugin_dir_path' ) ) {
	function plugin_dir_path( $file ) {
		return dirname( $file ) . '/';
	}
}

if ( ! function_exists( 'plugins_url' ) ) {
	function plugins_url( $path = '', $plugin = '' ) {
		return 'https://shop.test/wp-content/plugins/pagbank-for-woocommerce/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( 'wp_enqueue_style' ) ) {
	function wp_enqueue_style( $handle ) {
		$GLOBALS['pagbank_test_enqueued_styles'][] = $handle;
	}
}

if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
	function woocommerce_register_additional_checkout_field( $options ) {
		$GLOBALS['pagbank_test_checkout_fields'][ $options['id'] ] = $options;
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( $option, $default_value = false ) {
		return $GLOBALS['pagbank_test_options'][ $option ] ?? $default_value;
	}
}

foreach ( array(
	'KB_IN_BYTES'       => 1024,
	'MINUTE_IN_SECONDS' => 60,
	'HOUR_IN_SECONDS'   => 3600,
	'DAY_IN_SECONDS'    => 86400,
) as $pagbank_test_name => $pagbank_test_value ) {
	if ( ! defined( $pagbank_test_name ) ) {
		define( $pagbank_test_name, $pagbank_test_value );
	}
}

if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $transient ) {
		return $GLOBALS['pagbank_test_transients'][ $transient ] ?? false;
	}
}

if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $transient, $value, $expiration = 0 ) {
		$GLOBALS['pagbank_test_transients'][ $transient ] = $value;

		return true;
	}
}

if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $transient ) {
		unset( $GLOBALS['pagbank_test_transients'][ $transient ] );

		return true;
	}
}

if ( ! function_exists( 'get_userdata' ) ) {
	function get_userdata( $user_id ) {
		$name = $GLOBALS['pagbank_test_users'][ $user_id ] ?? null;

		return null === $name ? false : (object) array(
			'ID'           => $user_id,
			'display_name' => $name,
		);
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'get_woocommerce_currency_symbol' ) ) {
	function get_woocommerce_currency_symbol() {
		return 'R$';
	}

	function wc_get_price_decimal_separator() {
		return ',';
	}

	function wc_get_price_thousand_separator() {
		return '.';
	}

	function wc_get_price_decimals() {
		return 2;
	}

	function get_woocommerce_price_format() {
		return '%1$s&nbsp;%2$s';
	}
}

if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) {
		return 'https://shop.test/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) {
		return 'https://shop.test/wp-admin/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( $key, $value = null, $url = null ) {
		$args = is_array( $key ) ? $key : array( $key => $value );
		$url  = is_array( $key ) ? (string) $value : (string) $url;

		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args );
	}
}

if ( ! interface_exists( 'WC_Logger_Interface' ) ) {
	interface WC_Logger_Interface {
	}
}

if ( ! function_exists( 'wc_get_logger' ) ) {
	function wc_get_logger() {
		return new class() implements WC_Logger_Interface {
			public function __call( $name, $arguments ) {
				$GLOBALS['pagbank_test_logs'][] = array( $name, $arguments );
			}
		};
	}
}

if ( ! function_exists( 'wp_parse_args' ) ) {
	function wp_parse_args( $args, $defaults = array() ) {
		return array_merge( $defaults, (array) $args );
	}
}

// HTTP calls answer from `pagbank_test_http_responses` ([status, body] in order) and are recorded.
if ( ! function_exists( 'wp_remote_request' ) ) {
	function wp_remote_request( $url, $args = array() ) {
		$GLOBALS['pagbank_test_http_requests'][] = array( $url, $args );
		$response                                = array_shift( $GLOBALS['pagbank_test_http_responses'] ) ?? array( 500, '' );

		return array(
			'response' => array( 'code' => $response[0] ),
			'body'     => $response[1],
		);
	}

	function wp_remote_retrieve_response_code( $response ) {
		return $response['response']['code'] ?? 0;
	}

	function wp_remote_retrieve_body( $response ) {
		return $response['body'] ?? '';
	}
}

if ( ! function_exists( 'wp_remote_get' ) ) {
	// Answers with the next of $GLOBALS['pagbank_test_http'], array( status, body ) or null for a timeout.
	function wp_remote_get( $url, $args = array() ) {
		$GLOBALS['pagbank_test_http_urls'][] = $url;
		$response                            = array_shift( $GLOBALS['pagbank_test_http'] );

		return null === $response ? new WP_Error( 'http_request_failed', 'Timeout' ) : array(
			'response' => array( 'code' => $response[0] ),
			'body'     => $response[1],
		);
	}
}

if ( ! class_exists( 'WC_Payment_Gateway_CC' ) ) {
	class WC_Payment_Gateway_CC {

		public $id = '';
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}

if ( ! function_exists( 'get_query_var' ) ) {
	function get_query_var( $query_var, $default_value = '' ) {
		return $GLOBALS['pagbank_test_query_vars'][ $query_var ] ?? $default_value;
	}
}

if ( ! function_exists( 'is_checkout' ) ) {
	function is_checkout() {
		return true;
	}
}

if ( ! function_exists( 'is_add_payment_method_page' ) ) {
	function is_add_payment_method_page() {
		return false;
	}
}

// Marketplace-specific shims (WCFM, Dokan, ...) live in their own files.
foreach ( glob( __DIR__ . '/stubs/*.php' ) as $pagbank_test_stub ) {
	require_once $pagbank_test_stub;
}
