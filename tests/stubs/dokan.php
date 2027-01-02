<?php
/**
 * Dokan and WordPress shims for the Dokan integration tests.
 *
 * State lives in `$GLOBALS['pagbank_test_dokan']`; call `pagbank_test_dokan_reset()` in setUp.
 *
 * @package PagBank_WooCommerce\Tests
 */

if ( ! class_exists( 'WP_Error' ) ) {
	/**
	 * Stand-in for WP_Error.
	 */
	class WP_Error {

		public $errors = array();

		public function __construct( $code = '', $message = '' ) {
			if ( '' !== $code ) {
				$this->add( $code, $message );
			}
		}

		public function add( $code, $message ) {
			$this->errors[ $code ][] = $message;
		}

		public function get_error_codes() {
			return array_keys( $this->errors );
		}

		public function get_error_code() {
			return $this->get_error_codes()[0] ?? '';
		}

		public function get_error_message( $code = '' ) {
			$code = '' === $code ? $this->get_error_code() : $code;

			return $this->errors[ $code ][0] ?? '';
		}
	}
}

if ( ! class_exists( 'WP_User' ) ) {
	/**
	 * Stand-in for WP_User.
	 */
	class WP_User {

		public $ID;

		public function __construct( $id = 0 ) {
			$this->ID = $id;
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $value ) {
		return trim( strip_tags( (string) $value ) );
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $value ) {
		return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $value ) );
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}

if ( ! function_exists( 'wp_verify_nonce' ) ) {
	function wp_verify_nonce( $nonce, $action = -1 ) {
		return $GLOBALS['pagbank_test_dokan']['nonce_valid'] ?? true;
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $capability ) {
		return $GLOBALS['pagbank_test_dokan']['can_manage'] ?? true;
	}
}

if ( ! function_exists( 'current_time' ) ) {
	function current_time( $type ) {
		return '2026-01-02 10:00:00';
	}
}

if ( ! function_exists( 'maybe_serialize' ) ) {
	function maybe_serialize( $data ) {
		return is_array( $data ) || is_object( $data ) ? serialize( $data ) : $data;
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return $GLOBALS['pagbank_test_dokan']['current_user'] ?? 0;
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES );
	}
}

if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES );
	}
}

if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $text, $domain = 'default' ) {
		echo esc_html( $text );
	}
}

/**
 * Reset the Dokan fakes: sellers, products, orders, sync rows and the database.
 */
function pagbank_test_dokan_reset(): void {
	$GLOBALS['pagbank_test_dokan'] = array(
		'sellers'         => array(),
		'product_authors' => array(),
		'children'        => array(),
		'rows'            => array(),
		'earnings'        => array(),
		'split_calls'     => array(),
		'sync_calls'      => array(),
		'on_split'        => null,
		'on_sync'         => null,
		'dashboard'       => true,
		'current_user'    => 0,
		'threshold'       => array(),
		'nonce_valid'     => true,
		'can_manage'      => true,
	);

	$GLOBALS['wpdb'] = new PagBank_Test_Dokan_Wpdb();
}

if ( ! class_exists( 'PagBank_Test_Dokan_Wpdb' ) ) {
	/**
	 * In-memory $wpdb: insert, update and delete by equality, keyed by table name.
	 */
	class PagBank_Test_Dokan_Wpdb {

		public $prefix    = 'wp_';
		public $insert_id = 0;
		public $tables    = array();
		public $fail_on   = array();

		public function insert( $table, $data, $format = null ) {
			if ( in_array( $table, $this->fail_on, true ) ) {
				return false;
			}

			$this->insert_id        = count( $this->tables[ $table ] ?? array() ) + 1;
			$this->tables[ $table ][ $this->insert_id ] = array( 'id' => $this->insert_id ) + $data;

			return 1;
		}

		public function update( $table, $data, $where, $format = null, $where_format = null ) {
			$updated = 0;

			foreach ( $this->tables[ $table ] ?? array() as $id => $row ) {
				if ( array_intersect_assoc( $where, $row ) === $where ) {
					$this->tables[ $table ][ $id ] = $data + $row;
					++$updated;
				}
			}

			return $updated;
		}

		public function delete( $table, $where, $format = null ) {
			$deleted = 0;

			foreach ( $this->tables[ $table ] ?? array() as $id => $row ) {
				if ( array_intersect_assoc( $where, $row ) === $where ) {
					unset( $this->tables[ $table ][ $id ] );
					++$deleted;
				}
			}

			return $deleted;
		}

		public function rows( $table ) {
			return array_values( $this->tables[ $table ] ?? array() );
		}
	}
}

if ( ! class_exists( 'PagBank_Test_Dokan_Order' ) ) {
	/**
	 * WC_Order with the parent and meta handling the Dokan code reads.
	 */
	class PagBank_Test_Dokan_Order extends WC_Order {

		public $parent_id = 0;
		public $status    = 'completed';
		public $refunds   = array();

		public function get_parent_id() {
			return $this->parent_id;
		}

		public function get_refunds() {
			return $this->refunds;
		}
	}
}

if ( ! class_exists( 'WC_Order_Refund' ) ) {
	class WC_Order_Refund {}
}

if ( ! class_exists( 'PagBank_Test_Dokan_Refund' ) ) {
	/**
	 * Stand-in for WC_Order_Refund.
	 */
	class PagBank_Test_Dokan_Refund extends WC_Order_Refund {

		public $id;
		public $parent_id;
		public $amount;
		public $meta = array();

		public function __construct( $parent_id, $amount ) {
			$this->parent_id = $parent_id;
			$this->amount    = $amount;
			$this->id        = 1000 + count( $GLOBALS['pagbank_test_orders'] );

			$GLOBALS['pagbank_test_orders'][ $this->id ] = $this;
		}

		public function get_id() {
			return $this->id;
		}

		public function get_parent_id() {
			return $this->parent_id;
		}

		public function get_amount() {
			return $this->amount;
		}

		public $items = array();

		public function get_items( $types = 'line_item' ) {
			return array_filter( $this->items, static fn( $item ) => in_array( $item->type ?? 'line_item', (array) $types, true ) );
		}

		public $refunded_payment = true;

		public function get_refunded_payment() {
			return $this->refunded_payment;
		}

		public function get_meta( $key ) {
			return $this->meta[ $key ] ?? '';
		}

		public function update_meta_data( $key, $value ) {
			$this->meta[ $key ] = $value;
		}

		public function save_meta_data() {}
	}
}

if ( ! class_exists( 'PagBank_Test_Dokan_Orders_Service' ) ) {
	/**
	 * Fake of `dokan()->order`.
	 */
	class PagBank_Test_Dokan_Orders_Service {

		public function get_child_orders( $parent_id ) {
			return $GLOBALS['pagbank_test_dokan']['children'][ $parent_id ] ?? array();
		}

		public function maybe_split_orders( $order ) {
			$GLOBALS['pagbank_test_dokan']['split_calls'][] = $order->get_id();

			if ( is_callable( $GLOBALS['pagbank_test_dokan']['on_split'] ) ) {
				call_user_func( $GLOBALS['pagbank_test_dokan']['on_split'], $order );
			}
		}
	}
}

if ( ! class_exists( 'PagBank_Test_Dokan_Commission_Service' ) ) {
	/**
	 * Fake of `dokan()->commission`: the sync table first, the calculation otherwise.
	 */
	class PagBank_Test_Dokan_Commission_Service {

		public function get_earning_from_order_table( $order_id, $context = 'seller', $raw = false ) {
			$row = $GLOBALS['pagbank_test_dokan']['rows'][ $order_id ] ?? null;

			if ( null === $row ) {
				return null;
			}

			return $raw ? array( 'net_amount' => $row, 'order_total' => 0.0 ) : $row;
		}

		public function get_earning_by_order( $order, $context = 'seller' ) {
			if ( $order->get_meta( 'has_sub_order' ) ) {
				return null;
			}

			$stored = $this->get_earning_from_order_table( $order->get_id() );

			return $stored ?? ( $GLOBALS['pagbank_test_dokan']['earnings'][ $order->get_id() ] ?? new WP_Error( 'commission_calculation_failed', 'failed' ) );
		}
	}
}

if ( ! class_exists( 'PagBank_Test_Dokan' ) ) {
	/**
	 * Fake of the object `dokan()` returns.
	 */
	class PagBank_Test_Dokan {

		public $order;
		public $commission;

		public function __construct() {
			$this->order      = new PagBank_Test_Dokan_Orders_Service();
			$this->commission = new PagBank_Test_Dokan_Commission_Service();
		}
	}
}

if ( ! function_exists( 'dokan' ) ) {
	function dokan() {
		static $dokan = null;

		return $dokan ?? $dokan = new PagBank_Test_Dokan();
	}
}

if ( ! function_exists( 'dokan_is_user_seller' ) ) {
	function dokan_is_user_seller( $user_id, $exclude_staff = false ) {
		return in_array( $user_id, $GLOBALS['pagbank_test_dokan']['sellers'] ?? array(), true );
	}
}

if ( ! function_exists( 'user_can' ) ) {
	function user_can( $user_id, $capability ) {
		return in_array( $capability, $GLOBALS['pagbank_test_user_caps'][ $user_id ] ?? array(), true );
	}
}

if ( ! function_exists( 'dokan_get_vendor_by_product' ) ) {
	function dokan_get_vendor_by_product( $product, $get_vendor_id = false ) {
		return $GLOBALS['pagbank_test_dokan']['product_authors'][ $product ] ?? false;
	}
}

if ( ! function_exists( 'dokan_get_seller_id_by_order' ) ) {
	function dokan_get_seller_id_by_order( $order ) {
		return $order->get_meta( 'has_sub_order' ) ? 0 : (int) $order->get_meta( '_dokan_vendor_id' );
	}
}

if ( ! function_exists( 'dokan_sync_insert_order' ) ) {
	function dokan_sync_insert_order( $order ) {
		$GLOBALS['pagbank_test_dokan']['sync_calls'][] = $order->get_id();

		if ( is_callable( $GLOBALS['pagbank_test_dokan']['on_sync'] ) ) {
			call_user_func( $GLOBALS['pagbank_test_dokan']['on_sync'], $order );
		}
	}
}

if ( ! function_exists( 'dokan_get_withdraw_threshold' ) ) {
	function dokan_get_withdraw_threshold( $user_id ) {
		return $GLOBALS['pagbank_test_dokan']['threshold'][ $user_id ] ?? 0;
	}
}

if ( ! function_exists( 'dokan_current_datetime' ) ) {
	function dokan_current_datetime() {
		return new DateTimeImmutable( '2026-01-02 10:00:00' );
	}
}

if ( ! function_exists( 'dokan_is_seller_dashboard' ) ) {
	function dokan_is_seller_dashboard() {
		return $GLOBALS['pagbank_test_dokan']['dashboard'] ?? true;
	}
}

if ( ! function_exists( 'dokan_get_current_user_id' ) ) {
	function dokan_get_current_user_id() {
		return $GLOBALS['pagbank_test_dokan']['current_user'] ?? 0;
	}
}
