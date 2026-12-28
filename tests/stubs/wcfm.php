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

if ( ! class_exists( 'PagBank_Test_Wcfm' ) ) {
	/**
	 * Fake `$WCFMmp` global.
	 */
	class PagBank_Test_Wcfm {

		public $wcfmmp_commission;
		public $wcfmmp_withdraw;

		public function __construct() {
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
	}
}
