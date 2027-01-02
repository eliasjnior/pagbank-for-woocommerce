<?php
/**
 * WCFM Marketplace stand-ins for the unit tests.
 *
 * @package PagBank_WooCommerce\Tests
 */

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $value ) {
		return trim( strip_tags( (string) $value ) );
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES );
	}
}

if ( ! function_exists( 'wc_delete_order_item_meta' ) ) {
	function wc_delete_order_item_meta( $item_id, $meta_key ) {
		$GLOBALS['pagbank_test_deleted_item_meta'][] = array( $item_id, $meta_key );

		return true;
	}
}

if ( ! function_exists( 'wcfm_get_vendor_id_by_post' ) ) {
	function wcfm_get_vendor_id_by_post( $product_id = '' ) {
		return $GLOBALS['pagbank_test_wcfm_product_vendors'][ $product_id ] ?? '';
	}
}

if ( ! function_exists( 'wcfm_is_vendor' ) ) {
	function wcfm_is_vendor( $vendor_id = '' ) {
		return in_array( $vendor_id, $GLOBALS['pagbank_test_wcfm_vendors'] ?? array(), true );
	}
}

if ( ! class_exists( 'PagBank_Test_Wcfm_Commission' ) ) {
	/**
	 * Fake `$WCFMmp->wcfmmp_commission` with canned answers.
	 */
	class PagBank_Test_Wcfm_Commission {

		public $gross_sales = array();
		public $commissions = array();
		public $calculated  = array();

		/** Order ids whose commissions were written, and what writing them does. */
		public $processed  = array();
		public $on_process = null;

		/** Withdrawal ids linked to each commission. */
		public $withdrawal_ids = array();

		public function wcfmmp_commission_withdrawal_id_update( $withdrawal_id, $commission_id ) {
			$this->withdrawal_ids[ $commission_id ] = $withdrawal_id;
		}

		public function wcfmmp_checkout_order_processed( $order_id, $order_posted, $order = '' ) {
			if ( $order->get_meta( '_wcfmmp_order_processed' ) ) {
				return;
			}

			$this->processed[] = $order_id;
			$order->update_meta_data( '_wcfmmp_order_processed', 'yes' );

			if ( $this->on_process ) {
				( $this->on_process )( $order_id );
			}
		}

		public function wcfmmp_split_pay_vendor_wise_gross_sales( $order ) {
			return $this->gross_sales;
		}

		public function wcfmmp_calculate_vendor_order_commission( $vendor_id, $order_id, $order, $deduct_transaction_charge = true ) {
			$this->calculated[] = $vendor_id;

			return array(
				'commission_amount' => $this->commissions[ $vendor_id ] ?? 0,
				'item_count'        => 1,
				'gross_amount'      => 0,
			);
		}
	}
}

if ( ! class_exists( 'PagBank_Test_Wcfm_Withdraw' ) ) {
	/**
	 * Fake `$WCFMmp->wcfmmp_withdraw` recording what the ledger was asked to do.
	 */
	class PagBank_Test_Wcfm_Withdraw {

		public $calls   = array();
		public $next_id = 100;

		public function wcfmmp_withdrawal_processed( ...$args ) {
			$this->calls[] = array_merge( array( 'processed' ), $args );

			return ++$this->next_id;
		}

		public function wcfmmp_withdraw_status_update_by_withdrawal( ...$args ) {
			$this->calls[] = array_merge( array( 'status' ), $args );
		}

		public function wcfmmp_update_withdrawal_meta( ...$args ) {
			$this->calls[] = array_merge( array( 'meta' ), $args );
		}
	}
}

if ( ! class_exists( 'PagBank_Test_Wcfm_Ledger' ) ) {
	/**
	 * Fake `$WCFMmp->wcfmmp_ledger` recording the status of each line.
	 */
	class PagBank_Test_Wcfm_Ledger {

		public $statuses = array();

		public function wcfmmp_ledger_status_update( $reference_id, $reference_status = 'completed', $reference = 'order' ) {
			$this->statuses[ $reference_id ] = $reference_status;
		}
	}
}

if ( ! class_exists( 'PagBank_Test_Wcfm' ) ) {
	/**
	 * Fake `$WCFMmp` global.
	 */
	class PagBank_Test_Wcfm {

		public $wcfmmp_commission;
		public $wcfmmp_withdraw;
		public $wcfmmp_ledger;

		public $wcfmmp_withdrawal_options = array();

		public function __construct() {
			$this->wcfmmp_ledger     = new PagBank_Test_Wcfm_Ledger();
			$this->wcfmmp_commission = new PagBank_Test_Wcfm_Commission();
			$this->wcfmmp_withdraw   = new PagBank_Test_Wcfm_Withdraw();
		}
	}
}

if ( ! class_exists( 'PagBank_Test_Wcfm_Order' ) ) {
	/**
	 * Order with the few extra getters the WCFM integration reads.
	 */
	class PagBank_Test_Wcfm_Order extends WC_Order {

		public function get_order_number() {
			return (string) $this->id;
		}

		public function get_currency() {
			return 'BRL';
		}
	}
}

if ( ! class_exists( 'WC_Order_Item' ) ) {
	class WC_Order_Item extends PagBank_Test_Order_Item {}
	class WC_Order_Item_Product extends WC_Order_Item {}
}

if ( ! function_exists( 'get_wcfm_marketplace_disallow_active_order_payment_methods' ) ) {
	function get_wcfm_marketplace_disallow_active_order_payment_methods() {
		return $GLOBALS['pagbank_test_wcfm_reverse_methods'] ?? array();
	}
}

if ( ! function_exists( 'is_admin' ) ) {
	function is_admin() {
		return $GLOBALS['pagbank_test_is_admin'] ?? false;
	}
}

if ( ! function_exists( 'wp_doing_cron' ) ) {
	function wp_doing_cron() {
		return $GLOBALS['pagbank_test_doing_cron'] ?? false;
	}
}

if ( ! class_exists( 'PagBank_Test_Refund' ) ) {
	/**
	 * Stand-in for a WC_Order_Refund.
	 */
	class PagBank_Test_Refund {

		public $refunded_payment;

		public function __construct( $refunded_payment ) {
			$this->refunded_payment = $refunded_payment;
		}

		public function get_refunded_payment() {
			return $this->refunded_payment;
		}

		public function get_meta( $key ) {
			return '';
		}
	}
}
