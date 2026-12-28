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
		public $payment_method;
		public $paid;
		public $meta;
		public $status         = 'pending';
		public $total          = 0.0;
		public $total_refunded = 0.0;
		public $notes          = array();
		public $calls          = array();

		public function __construct( $id = 1, $payment_method = '', $paid = false, $meta = array() ) {
			$this->id             = $id;
			$this->payment_method = $payment_method;
			$this->paid           = $paid;
			$this->meta           = $meta;
		}

		public function get_id() {
			return $this->id;
		}

		public function get_payment_method() {
			return $this->payment_method;
		}

		public function is_paid() {
			return $this->paid;
		}

		public function get_meta( $key ) {
			return $this->meta[ $key ] ?? '';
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

		public function save_meta_data() {
		}
	}
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {

		private $code;
		private $message;
		private $data;

		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		public function get_error_code() {
			return $this->code;
		}

		public function get_error_message() {
			return $this->message;
		}

		public function get_error_data() {
			return $this->data;
		}
	}
}

if ( ! function_exists( 'do_action' ) ) {
	function do_action( $hook_name, ...$args ) {
		$GLOBALS['pagbank_test_actions'][] = $hook_name;
	}
}

if ( ! function_exists( 'wc_get_order' ) ) {
	function wc_get_order( $order_id ) {
		return $GLOBALS['pagbank_test_orders'][ $order_id ] ?? false;
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook_name, $value ) {
		return $value;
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

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook_name ) {
		return true;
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

if ( ! function_exists( 'get_option' ) ) {
	function get_option( $option, $default_value = false ) {
		return $GLOBALS['pagbank_test_options'][ $option ] ?? $default_value;
	}
}
