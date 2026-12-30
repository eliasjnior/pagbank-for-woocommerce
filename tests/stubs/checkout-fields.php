<?php
/**
 * The additional checkout fields of the WooCommerce Blocks, as an order being placed uses them.
 *
 * @package PagBank_WooCommerce
 */

namespace Automattic\WooCommerce\Blocks\Domain\Services {
	class CheckoutFields {

		public function is_field( $key ) {
			return isset( $GLOBALS['pagbank_test_checkout_fields'][ $key ] );
		}

		public function persist_field_for_order( $key, $value, $order, $group = 'other', $set_customer = true ) {
			$order->update_meta_data( "_wc_{$group}/{$key}", $value );
		}
	}
}

namespace Automattic\WooCommerce\Blocks {
	class Package {

		public static function container() {
			return new self();
		}

		public function get( $service ) {
			return new $service();
		}
	}
}

namespace {
	class WP_REST_Request {

		private $method;

		public function __construct( $method = '' ) {
			$this->method = $method;
		}

		public function get_method() {
			return $this->method;
		}
	}
}
