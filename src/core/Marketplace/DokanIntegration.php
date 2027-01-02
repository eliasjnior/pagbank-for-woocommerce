<?php
/**
 * Dokan integration.
 *
 * @package PagBank_WooCommerce\Marketplace
 */

namespace PagBank_WooCommerce\Marketplace;

use PagBank_WooCommerce\Presentation\ChargeRefund;
use PagBank_WooCommerce\Presentation\Helpers;
use PagBank_WooCommerce\Presentation\InstallmentInterest;
use WC_Order;
use WC_Order_Refund;
use WP_Error;
use WP_User;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Splits PagBank charges between the store and its Dokan vendors.
 *
 * Dokan keeps a ledger (`dokan_vendor_balance`) of what the store owes each vendor.
 * PagBank pays the vendors directly, so every payout is booked there as an approved
 * withdrawal; what the vendors keep as withdrawable balance is whatever PagBank did not pay.
 */
class DokanIntegration extends MarketplaceIntegration {

	/**
	 * Withdraw method key; it only exists to hold the vendor's account id and label ledger rows.
	 */
	public const WITHDRAW_METHOD = 'pagbank';

	/**
	 * Order meta (on the paid order) with the ledger rows written for it.
	 */
	public const LEDGER_META = '_pagbank_dokan_payouts';

	/**
	 * Refund meta set once the payouts were adjusted for it.
	 */
	public const REFUND_ADJUSTED_META = '_pagbank_dokan_payout_adjusted';

	/**
	 * Refund meta of a sub-order with the PagBank charge the refund was asked on.
	 */
	public const REFUND_CHARGE_META = '_pagbank_dokan_refund_charge_id';

	/**
	 * Action Scheduler hooks that settle a refund or a cancelled charge another request kept locked.
	 */
	public const REFUND_RETRY_HOOK = 'pagbank_woocommerce_retry_dokan_refund';
	public const CANCEL_RETRY_HOOK = 'pagbank_woocommerce_retry_dokan_cancellation';

	/**
	 * Order meta Dokan uses to tell a sub-order or single-vendor order's seller.
	 */
	private const VENDOR_ID_META = '_dokan_vendor_id';

	/**
	 * Instance.
	 */
	private static ?DokanIntegration $instance = null;

	/**
	 * Whether the admin user profile was sent with an invalid account id.
	 */
	private bool $profile_error = false;

	/**
	 * Constructor.
	 */
	protected function __construct() {
		$this->register_hooks();
	}

	/**
	 * Get instance.
	 */
	public static function get_instance(): DokanIntegration {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Register the shared hooks and the Dokan ones.
	 */
	protected function register_hooks(): void {
		parent::register_hooks();

		add_filter( 'pagbank_should_process_order_refund', array( $this, 'filter_should_process_order_refund' ), 10, 3 );
		add_filter( 'pagbank_order_refunded_cents', array( $this, 'add_sub_order_refunds' ), 10, 3 );
		add_action( 'woocommerce_order_refunded', array( $this, 'handle_order_refunded' ), 10, 2 );
		add_action( 'pagbank_order_cancelled', array( $this, 'handle_charge_cancelled' ) );
		add_action( self::REFUND_RETRY_HOOK, array( $this, 'handle_order_refunded' ), 10, 2 );
		add_action( self::CANCEL_RETRY_HOOK, array( $this, 'retry_charge_cancelled' ), 10, 2 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'retry_vendor_payouts' ) );

		add_filter( 'dokan_withdraw_methods', array( $this, 'register_withdraw_method' ) );
		add_filter( 'dokan_get_active_withdraw_methods', array( $this, 'activate_withdraw_method' ) );
		add_filter( 'dokan_is_seller_connected_to_payment_method', array( $this, 'filter_seller_connected' ), 10, 3 );
		add_filter( 'dokan_bank_payment_validation_error', array( $this, 'validate_payment_settings' ) );
		add_action( 'dokan_store_profile_saved', array( $this, 'save_payment_settings' ) );

		add_action( 'dokan_seller_meta_fields', array( $this, 'render_admin_profile_field' ) );
		add_action( 'edit_user_profile_update', array( $this, 'save_admin_profile_field' ), 20 );
		add_action( 'user_profile_update_errors', array( $this, 'add_admin_profile_error' ) );
	}

	/**
	 * Vendor selling the product, or 0 for the store's own products.
	 *
	 * @param int $product_id Product or variation id.
	 */
	public function get_product_vendor_id( int $product_id ): int {
		if ( ! function_exists( 'dokan_get_vendor_by_product' ) ) {
			return 0;
		}

		return $this->get_vendor_id( (int) dokan_get_vendor_by_product( $product_id, true ) );
	}

	/**
	 * What each vendor earns on the order, as Dokan's commission math stores it.
	 *
	 * @param WC_Order $order Order being paid.
	 *
	 * @return array<int, float> Earnings per vendor id.
	 */
	public function get_vendor_earnings( WC_Order $order ): array {
		$this->ensure_dokan_order_state( $order );

		$earnings = array();

		foreach ( $this->get_vendor_orders( $order ) as $vendor_id => $vendor_order ) {
			$earnings[ $vendor_id ] = ( $earnings[ $vendor_id ] ?? 0.0 ) + $this->get_order_earning( $vendor_order );
		}

		return $earnings;
	}

	/**
	 * What each vendor would earn with the products. Shipping and taxes, which Dokan may also give them, are left out.
	 *
	 * @param WC_Order $purchase Order being paid, or the cart as an order that is not saved.
	 */
	public function estimate_vendor_earnings( WC_Order $purchase ): ?array {
		$dokan    = $this->dokan();
		$earnings = array();

		if ( null === $dokan ) {
			return null;
		}

		/**
		 * Line items.
		 *
		 * @var \WC_Order_Item_Product $item
		 */
		foreach ( $purchase->get_items() as $item ) {
			$product_id = (int) $item->get_product_id();
			$vendor_id  = $this->get_product_vendor_id( $product_id );
			$quantity   = (float) $item->get_quantity();
			$total      = (float) $item->get_total();

			// Dokan takes a zero as "use the price of the product".
			if ( $vendor_id <= 0 || $quantity <= 0 || $total <= 0 ) {
				continue;
			}

			$earning = $dokan->commission->get_earning_by_product( $product_id, 'seller', $total / $quantity );

			if ( ! is_numeric( $earning ) ) {
				return null;
			}

			$earnings[ $vendor_id ] = ( $earnings[ $vendor_id ] ?? 0.0 ) + (float) $earning * $quantity;
		}

		return $earnings;
	}

	/**
	 * Book each payout as an approved withdrawal, so PagBank's payment is not withdrawn again.
	 *
	 * @param WC_Order $order   Paid order.
	 * @param array    $payouts Per vendor id: `account` and `amount` in cents.
	 */
	protected function record_vendor_payouts( WC_Order $order, array $payouts ): void {
		$ledger        = $this->read_ledger( $order );
		$vendor_orders = $this->get_vendor_orders( $order );
		$waiting       = false;

		foreach ( $payouts as $vendor_id => $payout ) {
			$vendor_id = (int) $vendor_id;
			$cents     = (int) ( $payout['amount'] ?? 0 );
			$previous  = $ledger['vendors'][ $vendor_id ] ?? null;

			if ( $cents <= 0 || ( null !== $previous && empty( $previous['previous_charge'] ) ) ) {
				continue;
			}

			$target = $vendor_orders[ $vendor_id ] ?? $order;

			// Dokan counts the earning only once the order reaches a withdrawable status; a payout
			// booked earlier would leave the vendor with a negative balance meanwhile.
			if ( ! $this->counts_towards_balance( $target ) ) {
				$waiting = true;
				continue;
			}

			// Refunds made before the payout was booked were already debited by PagBank.
			$proportional = max( 0, $ledger['refunded'] - $ledger['debits']['refunded'] );
			$returned    = min( $cents, ( $ledger['debits']['vendors'][ $vendor_id ] ?? 0 ) + intdiv( $proportional * $cents, max( 1, $ledger['charge'] ) ) );
			$withdraw_id = $cents > $returned ? $this->insert_payout( $vendor_id, $target, $cents - $returned, (string) ( $payout['account'] ?? '' ) ) : 0;

			if ( $withdraw_id <= 0 && $cents > $returned ) {
				$this->log_payout_failure( $order, $vendor_id );
				continue;
			}

			if ( null !== $previous && (int) $previous['withdraw_id'] > 0 ) {
				$this->reduce_payout_rows( $vendor_id, (int) $previous['withdraw_id'], 0 );
			}

			$ledger['vendors'][ $vendor_id ] = array(
				'withdraw_id' => $withdraw_id,
				'order_id'    => $target->get_id(),
				'amount'      => $cents,
				'returned'    => $returned,
			);

			// Saved per vendor, so a later failure never loses the rows already written.
			$order->update_meta_data( self::LEDGER_META, $ledger );
			$order->save_meta_data();

			if ( $withdraw_id <= 0 ) {
				continue;
			}

			$order->add_order_note(
				sprintf(
					/* translators: 1: vendor user id, 2: amount, 3: order number. */
					__( 'PagBank: payout of %2$s to vendor %1$d recorded in Dokan (order #%3$s).', 'pagbank-for-woocommerce' ),
					$vendor_id,
					Helpers::format_money( ( $cents - $returned ) / 100 ),
					$target->get_id()
				)
			);
		}

		if ( $waiting ) {
			$order->delete_meta_data( self::PAYOUTS_RECORDED_META );
			$order->save_meta_data();
		}
	}

	/**
	 * Start a new ledger when PagBank already took the previous charge back.
	 *
	 * A payout still booked offsets the earning of a sub-order Dokan kept, so it stays,
	 * marked, until the payout of the new charge replaces it.
	 *
	 * @param WC_Order $order Order with a new split charge.
	 */
	protected function forget_previous_payouts( WC_Order $order ): bool {
		$ledger = $this->read_ledger( $order );
		$booked = array_filter( $ledger['vendors'], static fn( array $row ): bool => (int) $row['returned'] < (int) $row['amount'] );

		if ( ! empty( $booked ) && $ledger['refunded'] < $ledger['charge'] ) {
			return false;
		}

		// Without `charge`, read_ledger() takes the total of the new charge.
		$order->update_meta_data(
			self::LEDGER_META,
			array(
				'refunded_before' => SplitPayment::to_cents( (float) $order->get_total_refunded() ),
				'vendors'         => array_map( static fn( array $row ): array => array( 'previous_charge' => true ) + $row, $booked ),
			)
		);

		// It would cap the refunds of the new charge.
		$order->delete_meta_data( '_pagbank_refunded_amount' );

		return true;
	}

	/**
	 * Book the payouts still waiting for their order to count in the vendor's balance.
	 *
	 * @param int $order_id Order whose status changed: the paid order or one of its sub-orders.
	 */
	public function retry_vendor_payouts( int $order_id ): void {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$this->maybe_record_vendor_payouts( $order->get_parent_id() ? (int) $order->get_parent_id() : $order_id );
	}

	/**
	 * Whether Dokan counts the order's earning in the vendor's withdrawable balance.
	 *
	 * @param WC_Order $order Sub-order or single-vendor order.
	 */
	protected function counts_towards_balance( WC_Order $order ): bool {
		$statuses = function_exists( 'dokan_withdraw_get_active_order_status' ) ? (array) dokan_withdraw_get_active_order_status() : array( 'wc-completed' );

		return in_array( 'wc-' . $order->get_status(), $statuses, true );
	}

	/**
	 * Let refunds on a Dokan sub-order reach the parent's PagBank charge, and keep the
	 * parent of a multi-vendor split from being refunded beyond its installment interest.
	 *
	 * Dokan Lite writes no vendor ledger row for a parent order's refund, so the products
	 * must be refunded on the sub-orders, which lower the vendors' earnings. The interest is
	 * on no sub-order and in no earning: taking back the payouts settles it.
	 *
	 * @param bool|WP_Error         $should_process Whether PagBank processes the refund.
	 * @param WC_Order|bool         $order          Order being refunded.
	 * @param float|int|string|null $amount         Amount being refunded, when the gateway tells it.
	 *
	 * @return bool|WP_Error
	 */
	public function filter_should_process_order_refund( $should_process, $order, $amount = null ) {
		if ( true !== $should_process || ! $order instanceof WC_Order || ! in_array( $order->get_payment_method(), self::SPLIT_GATEWAYS, true ) ) {
			return $should_process;
		}

		$parent_id = (int) $order->get_parent_id();

		if ( $parent_id > 0 ) {
			$parent = wc_get_order( $parent_id );

			// The charge belongs to the order the buyer paid, not to its sub-orders. A refund saves the
			// parent's charge on the sub-order, so only a PagBank order id tells one paid on its own.
			if ( $parent instanceof WC_Order && '' === (string) $order->get_meta( '_pagbank_order_id' ) ) {
				ChargeRefund::set_charge( $order, (string) $parent->get_meta( '_pagbank_charge_id' ) );
			}

			$this->mark_refund_charge( $order, SplitPayment::to_cents( (float) $amount ) );

			return $should_process;
		}

		$payouts = $order->get_meta( self::SPLIT_META );

		if ( is_array( $payouts ) && ! empty( $payouts ) && ! empty( $this->get_child_orders( $order ) ) ) {
			$cents     = SplitPayment::to_cents( (float) $amount );
			$remaining = $this->get_refundable_interest( $order, $cents );

			if ( $cents > 0 && $cents <= $remaining ) {
				return $should_process;
			}

			// phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
			$message = __( 'This order was split between vendors. Refund each vendor\'s order instead, so their Dokan balance follows the amount PagBank returns.', 'pagbank-for-woocommerce' );

			if ( $remaining > 0 ) {
				$message .= ' ' . sprintf(
					/* translators: %s: amount. */
					__( 'Only the installment interest can be refunded on this order: up to %s.', 'pagbank-for-woocommerce' ),
					Helpers::format_money( $remaining / 100 )
				);
			}

			return new WP_Error( 'pagbank_dokan_parent_refund', $message );
		}

		return $should_process;
	}

	/**
	 * Keep on the refund in progress the charge it returns.
	 *
	 * Done before PagBank is called, since the webhook may arrive before the refund ends.
	 * WooCommerce deletes the refund when PagBank refuses it.
	 *
	 * @param WC_Order $order Sub-order being refunded.
	 * @param int      $cents Amount being refunded.
	 */
	private function mark_refund_charge( WC_Order $order, int $cents ): void {
		foreach ( $order->get_refunds() as $refund ) {
			if ( $refund->get_refunded_payment() || SplitPayment::to_cents( (float) $refund->get_amount() ) !== $cents ) {
				continue;
			}

			$refund->update_meta_data( self::REFUND_CHARGE_META, (string) $order->get_meta( '_pagbank_charge_id' ) );
			$refund->save_meta_data();

			return;
		}
	}

	/**
	 * Count what the sub-orders returned of a charge as refunded on the parent.
	 *
	 * @param int      $cents     Refunded on the parent, in cents.
	 * @param WC_Order $order     Order the buyer paid.
	 * @param string   $charge_id Charge ID.
	 */
	public function add_sub_order_refunds( int $cents, WC_Order $order, string $charge_id ): int {
		if ( '' === $charge_id ) {
			return $cents;
		}

		foreach ( $this->get_child_orders( $order ) as $child ) {
			foreach ( $child->get_refunds() as $refund ) {
				if ( $refund->get_meta( self::REFUND_CHARGE_META ) === $charge_id ) {
					$cents += SplitPayment::to_cents( (float) $refund->get_amount() );
				}
			}
		}

		return $cents;
	}

	/**
	 * How much of the vendor's sale a refund returns.
	 *
	 * The order of a vendor has only their items. The interest, all that the parent of sub-orders refunds, is the store's.
	 *
	 * @param WC_Order        $root   Order the buyer paid.
	 * @param WC_Order        $order  Order being refunded: that one or a sub-order.
	 * @param WC_Order_Refund $refund Refund in progress.
	 * @param int             $cents  Amount being refunded.
	 */
	public function get_refund_parts( WC_Order $root, WC_Order $order, WC_Order_Refund $refund, int $cents ): ?array {
		$is_root   = $order->get_id() === $root->get_id();
		$vendor_id = $is_root && ! empty( $this->get_child_orders( $root ) ) ? 0 : $this->get_order_vendor_id( $order );

		if ( $vendor_id <= 0 ) {
			return array();
		}

		$whole  = SplitPayment::to_cents( (float) $order->get_total() - InstallmentInterest::get_total( $order ) );
		$before = $is_root ? parent::get_refunded_cents( $root ) : self::sum_refunds( self::filter_charge_refunds( $order, (string) $root->get_meta( '_pagbank_charge_id' ) ) );

		return array(
			$vendor_id => array(
				'part'    => max( 0, min( $cents, $whole - $before ) ),
				'whole'   => $whole,
				'is_last' => $before + $cents >= $whole,
			),
		);
	}

	/**
	 * Cents of the current charge refunded on the order and on its sub-orders.
	 *
	 * @param WC_Order $root Order the buyer paid.
	 */
	public function get_refunded_cents( WC_Order $root ): int {
		$cents = parent::get_refunded_cents( $root );

		foreach ( $this->get_child_orders( $root ) as $child ) {
			$cents += self::sum_refunds( self::filter_charge_refunds( $child, (string) $root->get_meta( '_pagbank_charge_id' ) ) );
		}

		return $cents;
	}

	/**
	 * Refunds of a sub-order asked on a charge.
	 *
	 * @param WC_Order $order     Sub-order.
	 * @param string   $charge_id Charge ID.
	 */
	private static function filter_charge_refunds( WC_Order $order, string $charge_id ): array {
		return array_filter( $order->get_refunds(), static fn( $refund ): bool => $refund->get_meta( self::REFUND_CHARGE_META ) === $charge_id );
	}

	/**
	 * Installment interest of a split parent that was not refunded yet, in cents.
	 *
	 * @param WC_Order $order           Parent order.
	 * @param int      $requested_cents Refund in progress, which WooCommerce already counts as refunded.
	 */
	private function get_refundable_interest( WC_Order $order, int $requested_cents ): int {
		$ledger   = $this->read_ledger( $order );
		$interest = InstallmentInterest::get_total( $order );
		$refunded = max( 0, SplitPayment::to_cents( (float) $order->get_total_refunded() ) - $requested_cents - $ledger['refunded_before'] );

		return max( 0, min( SplitPayment::to_cents( $interest ) - $refunded, $ledger['charge'] - $ledger['refunded'] ) );
	}

	/**
	 * Adjust the payouts once WooCommerce recorded a refund PagBank processed.
	 *
	 * @param mixed $order_id  Refunded order id.
	 * @param mixed $refund_id Refund id.
	 */
	public function handle_order_refunded( $order_id = 0, $refund_id = 0 ): void {
		unset( $order_id );

		$refund = wc_get_order( absint( $refund_id ) );

		if ( ! is_object( $refund ) || ! is_callable( array( $refund, 'get_refunded_payment' ) ) ) {
			return;
		}

		$this->adjust_payouts_for_refund( $refund, (bool) $refund->get_refunded_payment() );
	}

	/**
	 * Settle the payouts when PagBank reports the whole charge cancelled.
	 *
	 * A refund made in PagBank's panel, or a chargeback, never goes through WooCommerce's
	 * refunds. Dokan cancels the sub-orders that were not completed yet and drops their
	 * earnings, so those payouts are taken back; a completed sub-order keeps its earning,
	 * which the payout still offsets.
	 *
	 * @param WC_Order $order Order the webhook cancelled.
	 */
	public function handle_charge_cancelled( WC_Order $order ): void {
		if ( empty( $order->get_meta( self::SPLIT_META ) ) ) {
			return;
		}

		$order_id = $order->get_id();

		if ( ! $this->lock_payouts( $order_id ) ) {
			$this->retry_later( self::CANCEL_RETRY_HOOK, array( $order_id, (string) $order->get_meta( '_pagbank_charge_id' ) ) );

			return;
		}

		try {
			$order = Helpers::get_fresh_order( $order_id );

			if ( null !== $order ) {
				$this->take_back_cancelled_payouts( $order );
			}
		} finally {
			$this->unlock_payouts( $order_id );
		}
	}

	/**
	 * Action Scheduler callback: settle a cancelled charge, unless the order was charged again meanwhile.
	 *
	 * @param mixed $order_id  Order id.
	 * @param mixed $charge_id Cancelled charge.
	 */
	public function retry_charge_cancelled( $order_id = 0, $charge_id = '' ): void {
		$order = wc_get_order( absint( $order_id ) );

		if ( $order instanceof WC_Order && (string) $order->get_meta( '_pagbank_charge_id' ) === $charge_id ) {
			$this->handle_charge_cancelled( $order );
		}
	}

	/**
	 * Take back the payouts of a cancelled charge. The caller holds the lock.
	 *
	 * @param WC_Order $order Order read under the lock.
	 */
	private function take_back_cancelled_payouts( WC_Order $order ): void {
		$ledger = $this->read_ledger( $order );

		foreach ( $ledger['vendors'] as $vendor_id => $row ) {
			$target = Helpers::get_fresh_order( (int) $row['order_id'] );

			if ( null !== $target && $this->counts_towards_balance( $target ) ) {
				continue;
			}

			$ledger['vendors'][ $vendor_id ]['returned'] = (int) $row['amount'];

			if ( (int) $row['withdraw_id'] > 0 ) {
				$this->reduce_payout_rows( (int) $vendor_id, (int) $row['withdraw_id'], 0 );
			}
		}

		// Payouts still waiting for their sub-order are booked net of the whole charge: nothing.
		$ledger['refunded'] = $ledger['charge'];

		$order->update_meta_data( self::LEDGER_META, $ledger );
		$order->save_meta_data();
	}

	/**
	 * Take back from the recorded payouts what PagBank debited from the vendors.
	 *
	 * That is what SplitRefund told it to, or else a pro rata share of every vendor. Dokan's own
	 * refund row already lowers the vendor's earnings, so without this the vendor pays twice.
	 *
	 * @param mixed $refund Refund (WC_Order_Refund).
	 * @param mixed $result Result of the gateway's refund: true only when PagBank refunded.
	 */
	public function adjust_payouts_for_refund( $refund = null, $result = null ): void {
		if ( true !== $result || ! is_object( $refund ) || ! is_callable( array( $refund, 'get_parent_id' ) ) || $refund->get_meta( self::REFUND_ADJUSTED_META ) ) {
			return;
		}

		$refunded = wc_get_order( (int) $refund->get_parent_id() );

		if ( ! $refunded instanceof WC_Order || ! in_array( $refunded->get_payment_method(), self::SPLIT_GATEWAYS, true ) ) {
			return;
		}

		$root = $refunded->get_parent_id() ? wc_get_order( (int) $refunded->get_parent_id() ) : $refunded;

		if ( ! $root instanceof WC_Order || empty( $root->get_meta( self::SPLIT_META ) ) ) {
			return;
		}

		$root_id   = $root->get_id();
		$refund_id = $refund->get_id();

		if ( ! $this->lock_payouts( $root_id ) ) {
			$this->retry_later( self::REFUND_RETRY_HOOK, array( $refunded->get_id(), $refund_id ) );

			return;
		}

		try {
			Helpers::clear_order_cache( $refund_id );

			$root   = Helpers::get_fresh_order( $root_id );
			$refund = wc_get_order( $refund_id );

			// Another request may have adjusted this same refund.
			if ( null !== $root && $refund instanceof WC_Order_Refund && ! $refund->get_meta( self::REFUND_ADJUSTED_META ) ) {
				$this->take_back_refunded_payouts( $root, $refund );
			}
		} finally {
			$this->unlock_payouts( $root_id );
		}
	}

	/**
	 * Take back the payouts' share of a refund. The caller holds the lock.
	 *
	 * @param WC_Order        $root   Order the buyer paid, read under the lock.
	 * @param WC_Order_Refund $refund Refund of that order or of one of its sub-orders.
	 */
	private function take_back_refunded_payouts( WC_Order $root, WC_Order_Refund $refund ): void {
		$previous = $this->read_ledger( $root );
		$ledger   = $this->take_back_payouts( $previous, SplitPayment::to_cents( (float) $refund->get_amount() ), SplitRefund::get_debits( $refund ) );

		$root->update_meta_data( self::LEDGER_META, $ledger );
		$root->save_meta_data();

		$debited = array_sum( array_column( $ledger['vendors'], 'returned' ) ) - array_sum( array_column( $previous['vendors'], 'returned' ) );

		// The interest is in no vendor's earning, so the store now owes them what PagBank took.
		if ( $debited > 0 && (int) $refund->get_parent_id() === $root->get_id() && ! empty( $this->get_child_orders( $root ) ) ) {
			$root->add_order_note(
				sprintf(
					/* translators: %s: amount. */
					__( 'PagBank took %s of the refunded interest from the vendors. The amount is back in their Dokan balance, for the store to pay them.', 'pagbank-for-woocommerce' ),
					Helpers::format_money( $debited / 100 )
				)
			);
		}

		$refund->update_meta_data( self::REFUND_ADJUSTED_META, time() );
		$refund->save_meta_data();
	}

	/**
	 * Offer PagBank as a payment method on the vendor dashboard.
	 *
	 * @param array $methods Registered withdraw methods.
	 */
	public function register_withdraw_method( array $methods ): array {
		$methods[ self::WITHDRAW_METHOD ] = array(
			'title'        => __( 'PagBank', 'pagbank-for-woocommerce' ),
			'callback'     => array( $this, 'render_withdraw_method' ),
			'apply_charge' => false,
		);

		return $methods;
	}

	/**
	 * Keep the method active without the admin ticking it: the account id is mandatory.
	 *
	 * It never becomes a way to request a withdrawal: Dokan only offers methods the
	 * vendor has saved data for in its own list of payment profiles.
	 *
	 * @param array $methods Active withdraw methods.
	 */
	public function activate_withdraw_method( array $methods ): array {
		$methods[ self::WITHDRAW_METHOD ] = self::WITHDRAW_METHOD;

		return $methods;
	}

	/**
	 * Show the account id field in the vendor dashboard payment settings.
	 *
	 * @param mixed $store_settings Vendor profile settings.
	 */
	public function render_withdraw_method( $store_settings = array() ): void {
		unset( $store_settings );

		// The setup wizard has no validation step to report a wrong id.
		if ( function_exists( 'dokan_is_seller_dashboard' ) && ! dokan_is_seller_dashboard() ) {
			echo '<p>' . esc_html__( 'Enter your PagBank account identifier later, under Settings > Payment in the dashboard.', 'pagbank-for-woocommerce' ) . '</p>';

			return;
		}

		$vendor_id         = $this->get_current_vendor_id();
		$connect_available = $this->vendor_connect()->is_available( $vendor_id );

		$this->vendor_connect()->enqueue_style();

		if ( $connect_available ) {
			$this->vendor_connect()->enqueue_script();
		}

		wc_get_template(
			'my-account/legacy/dokan-payment-settings.php',
			array(
				'account_id'        => $this->get_vendor_account_id( $vendor_id ),
				'connect_available' => $connect_available,
			),
			'woocommerce/pagbank/',
			PAGBANK_WOOCOMMERCE_TEMPLATES_PATH
		);
	}

	/**
	 * Report PagBank as connected only when the vendor has a valid account id.
	 *
	 * @param bool   $is_connected Whether Dokan found the method configured.
	 * @param string $method_id    Payment method key.
	 * @param int    $seller_id    Vendor user id.
	 */
	public function filter_seller_connected( bool $is_connected, string $method_id, int $seller_id ): bool {
		if ( self::WITHDRAW_METHOD !== $method_id ) {
			return $is_connected;
		}

		return '' !== $this->get_vendor_account_id( $seller_id );
	}

	/**
	 * Refuse an account id that is not one, through Dokan's payment form validation.
	 *
	 * @param bool|WP_Error $result Dokan's validation result.
	 *
	 * @return bool|WP_Error
	 */
	public function validate_payment_settings( $result ) {
		// Dokan has verified the payment settings nonce by the time it runs this filter.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$account_id = isset( $_POST['settings']['pagbank']['account_id'] ) && is_string( $_POST['settings']['pagbank']['account_id'] )
			? sanitize_text_field( wp_unslash( $_POST['settings']['pagbank']['account_id'] ) )
			: null;
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( null === $account_id || $this->is_acceptable_account_id( $account_id ) ) {
			return $result;
		}

		$error = is_wp_error( $result ) ? $result : new WP_Error();
		$error->add( 'pagbank_account_id', self::invalid_account_id_message() );

		return $error;
	}

	/**
	 * Save the account id sent with the vendor dashboard payment form.
	 *
	 * @param int $store_id Vendor user id.
	 */
	public function save_payment_settings( $store_id ): void {
		$store_id = (int) $store_id;
		$nonce    = isset( $_POST['_wpnonce'] ) ? sanitize_key( wp_unslash( $_POST['_wpnonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, 'dokan_payment_settings_nonce' ) || ! $this->is_vendor( $store_id ) ) {
			return;
		}

		$account_id = isset( $_POST['settings']['pagbank']['account_id'] ) && is_string( $_POST['settings']['pagbank']['account_id'] )
			? sanitize_text_field( wp_unslash( $_POST['settings']['pagbank']['account_id'] ) )
			: null;

		if ( null !== $account_id ) {
			$this->save_vendor_account_id( $store_id, $account_id );
		}
	}

	/**
	 * Show the account id on the vendor's user profile in the admin.
	 *
	 * @param WP_User $user User being edited.
	 */
	public function render_admin_profile_field( $user ): void {
		if ( ! $user instanceof WP_User || ! $this->is_vendor( (int) $user->ID ) ) {
			return;
		}

		// phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
		$description = __( 'The account that receives the vendor\'s share of payments split by PagBank. Without it, the vendor\'s products cannot be purchased.', 'pagbank-for-woocommerce' );

		?>
		<tr>
			<th>
				<label for="pagbank_account_id"><?php esc_html_e( 'PagBank account identifier', 'pagbank-for-woocommerce' ); ?></label>
			</th>
			<td>
				<input
					type="text"
					name="pagbank_account_id"
					id="pagbank_account_id"
					class="regular-text"
					maxlength="41"
					autocomplete="off"
					spellcheck="false"
					placeholder="ACCO_XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX"
					value="<?php echo esc_attr( $this->get_vendor_account_id( (int) $user->ID ) ); ?>"
				>
				<p class="description"><?php echo esc_html( $description ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Save the account id from the admin user profile.
	 *
	 * @param int $user_id User being edited.
	 */
	public function save_admin_profile_field( $user_id ): void {
		$user_id = (int) $user_id;
		$nonce   = isset( $_POST['dokan_update_user_profile_info_nonce'] ) ? sanitize_key( wp_unslash( $_POST['dokan_update_user_profile_info_nonce'] ) ) : '';

		if ( ! current_user_can( 'manage_woocommerce' ) || ! wp_verify_nonce( $nonce, 'dokan_update_user_profile_info' ) || ! $this->is_vendor( $user_id ) ) {
			return;
		}

		$account_id = isset( $_POST['pagbank_account_id'] ) && is_string( $_POST['pagbank_account_id'] )
			? sanitize_text_field( wp_unslash( $_POST['pagbank_account_id'] ) )
			: null;

		if ( null !== $account_id && ! $this->save_vendor_account_id( $user_id, $account_id ) ) {
			$this->profile_error = true;
		}
	}

	/**
	 * Tell the admin the account id was refused.
	 *
	 * @param WP_Error $errors Errors of the profile update.
	 */
	public function add_admin_profile_error( $errors ): void {
		if ( $this->profile_error && $errors instanceof WP_Error ) {
			$errors->add( 'pagbank_account_id', self::invalid_account_id_message() );
		}

		$this->profile_error = false;
	}

	/**
	 * Complete what Dokan's checkout hooks write when they did not run for the order.
	 *
	 * Dokan splits orders and fills its ledger on checkout, Store API checkout and REST
	 * orders only. Subscription renewals are created by cron, and copy the parent's
	 * `has_sub_order` / `_dokan_vendor_id`, so Dokan neither splits them nor records them.
	 *
	 * @param WC_Order $order Order about to be charged.
	 */
	protected function ensure_dokan_order_state( WC_Order $order ): void {
		$dokan = $this->dokan();

		if ( null === $dokan || ! $this->order_has_vendor_items( $order ) || ! empty( $this->get_child_orders( $order ) ) || $this->has_dokan_order_row( $order ) ) {
			return;
		}

		if ( function_exists( 'wcs_order_contains_renewal' ) && wcs_order_contains_renewal( $order ) ) {
			// Copied from a split parent: the sub-orders are not the renewal's.
			$order->delete_meta_data( 'has_sub_order' );
		}

		$dokan->order->maybe_split_orders( $order );

		if ( empty( $this->get_child_orders( $order ) ) && ! $this->has_dokan_order_row( $order ) && function_exists( 'dokan_sync_insert_order' ) ) {
			// A single-vendor renewal keeps the copied `_dokan_vendor_id`, which makes Dokan skip it.
			dokan_sync_insert_order( $order );
		}
	}

	/**
	 * The orders that belong to each vendor: sub-orders, or the order itself for one vendor.
	 *
	 * @param WC_Order $order Order the buyer paid.
	 *
	 * @return array<int, WC_Order> Order per vendor id.
	 */
	protected function get_vendor_orders( WC_Order $order ): array {
		$children = $this->get_child_orders( $order );

		if ( ! empty( $children ) ) {
			$vendor_orders = array();

			foreach ( $children as $child ) {
				$vendor_id = $this->get_order_vendor_id( $child );

				if ( $vendor_id > 0 ) {
					$vendor_orders[ $vendor_id ] = $child;
				}
			}

			return $vendor_orders;
		}

		$vendor_id = $this->get_order_vendor_id( $order );

		return $vendor_id > 0 ? array( $vendor_id => $order ) : array();
	}

	/**
	 * Vendor of a sub-order or single-vendor order, 0 for the store.
	 *
	 * @param WC_Order $order Order.
	 */
	protected function get_order_vendor_id( WC_Order $order ): int {
		$vendor_id = (int) $order->get_meta( self::VENDOR_ID_META );

		if ( $vendor_id <= 0 && function_exists( 'dokan_get_seller_id_by_order' ) ) {
			$vendor_id = (int) dokan_get_seller_id_by_order( $order );
		}

		return $this->get_vendor_id( $vendor_id );
	}

	/**
	 * The user id when it is a Dokan vendor, otherwise 0: the store's products belong to the admin.
	 *
	 * @param int $user_id User id.
	 */
	protected function get_vendor_id( int $user_id ): int {
		return $this->is_vendor( $user_id ) ? $user_id : 0;
	}

	/**
	 * Whether the user is a Dokan vendor.
	 *
	 * @param int $user_id User id.
	 */
	public function is_vendor( int $user_id ): bool {
		// Dokan grants `dokandar` to administrators too; their products are the store's.
		return $user_id > 0
			&& function_exists( 'dokan_is_user_seller' )
			&& dokan_is_user_seller( $user_id, true )
			&& ! user_can( $user_id, 'manage_woocommerce' );
	}

	/**
	 * Sub-orders Dokan created for the order.
	 *
	 * @param WC_Order $order Parent order.
	 *
	 * @return WC_Order[]
	 */
	protected function get_child_orders( WC_Order $order ): array {
		$dokan = $this->dokan();

		if ( null === $dokan ) {
			return array();
		}

		$children = $dokan->order->get_child_orders( $order->get_id() );

		return is_array( $children ) ? array_values( array_filter( $children, static fn( $child ): bool => $child instanceof WC_Order ) ) : array();
	}

	/**
	 * Whether Dokan has the order in its sync table, which the vendor ledger follows.
	 *
	 * @param WC_Order $order Order.
	 */
	protected function has_dokan_order_row( WC_Order $order ): bool {
		$dokan = $this->dokan();

		return null !== $dokan && null !== $dokan->commission->get_earning_from_order_table( $order->get_id(), 'seller', true );
	}

	/**
	 * Vendor earning Dokan stores for the order, or computes the way it will store it.
	 *
	 * @param WC_Order $order Sub-order or single-vendor order.
	 */
	protected function get_order_earning( WC_Order $order ): float {
		$dokan = $this->dokan();

		if ( null === $dokan ) {
			return 0.0;
		}

		$earning = $dokan->commission->get_earning_by_order( $order, 'seller' );

		return is_numeric( $earning ) ? max( 0.0, (float) $earning ) : 0.0;
	}

	/**
	 * Dokan's plugin object, when it is loaded.
	 */
	protected function dokan(): ?object {
		return function_exists( 'dokan' ) ? dokan() : null;
	}

	/**
	 * Write the approved withdrawal and the ledger row that offsets the order's earning.
	 *
	 * Mirrors what Dokan writes when it approves a withdrawal: a `dokan_withdraw` row and
	 * a `dokan_vendor_balance` credit that points at it.
	 *
	 * @param int      $vendor_id Vendor user id.
	 * @param WC_Order $order     Sub-order or single-vendor order paid by the split.
	 * @param int      $cents     Amount PagBank paid the vendor.
	 * @param string   $account   Vendor's PagBank account id.
	 *
	 * @return int Withdrawal id, 0 when the ledger could not be written.
	 */
	protected function insert_payout( int $vendor_id, WC_Order $order, int $cents, string $account ): int {
		global $wpdb;

		$amount = number_format( $cents / 100, 2, '.', '' );
		$now    = current_time( 'mysql' );

		$inserted = $wpdb->insert(
			$wpdb->prefix . 'dokan_withdraw',
			array(
				'user_id' => $vendor_id,
				'amount'  => $amount,
				'date'    => $now,
				'status'  => 1,
				'method'  => self::WITHDRAW_METHOD,
				/* translators: %s: order number. */
				'note'    => sprintf( __( 'Paid directly by PagBank for order #%s.', 'pagbank-for-woocommerce' ), $order->get_id() ),
				'details' => maybe_serialize(
					array(
						'account'     => $account,
						'order_id'    => $order->get_id(),
						'charge'      => 0,
						'receivable'  => $amount,
						'charge_data' => array(),
					)
				),
				'ip'      => '',
			),
			array( '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
		);

		$withdraw_id = $inserted ? (int) $wpdb->insert_id : 0;

		if ( $withdraw_id <= 0 ) {
			return 0;
		}

		$balanced = $wpdb->insert(
			$wpdb->prefix . 'dokan_vendor_balance',
			array(
				'vendor_id'    => $vendor_id,
				'trn_id'       => $withdraw_id,
				'trn_type'     => 'dokan_withdraw',
				'perticulars'  => 'PagBank split payment',
				'debit'        => 0,
				'credit'       => $amount,
				'status'       => 'approved',
				'trn_date'     => $now,
				'balance_date' => $this->get_balance_date( $vendor_id, $order ),
			),
			array( '%d', '%d', '%s', '%s', '%f', '%s', '%s', '%s', '%s' )
		);

		if ( ! $balanced ) {
			$wpdb->delete( $wpdb->prefix . 'dokan_withdraw', array( 'id' => $withdraw_id ), array( '%d' ) );

			return 0;
		}

		$order->update_meta_data( '_pagbank_split_withdraw_id', $withdraw_id );
		$order->save_meta_data();

		$this->clear_ledger_caches( $vendor_id );

		return $withdraw_id;
	}

	/**
	 * Lower a payout to what PagBank still left with the vendor.
	 *
	 * @param int $vendor_id   Vendor user id.
	 * @param int $withdraw_id Withdrawal written for the payout.
	 * @param int $net_cents   Payout minus what refunds took back.
	 */
	protected function reduce_payout_rows( int $vendor_id, int $withdraw_id, int $net_cents ): void {
		global $wpdb;

		$amount = number_format( $net_cents / 100, 2, '.', '' );

		$wpdb->update( $wpdb->prefix . 'dokan_withdraw', array( 'amount' => $amount ), array( 'id' => $withdraw_id ), array( '%s' ), array( '%d' ) );
		$wpdb->update(
			$wpdb->prefix . 'dokan_vendor_balance',
			array( 'credit' => $amount ),
			array(
				'trn_id'   => $withdraw_id,
				'trn_type' => 'dokan_withdraw',
			),
			array( '%s' ),
			array( '%d', '%s' )
		);

		$this->clear_ledger_caches( $vendor_id );
	}

	/**
	 * When the credit counts: the day the order's earning does, or the earning would be
	 * withdrawable on its own in between.
	 *
	 * @param int      $vendor_id Vendor user id.
	 * @param WC_Order $order     Order the payout is booked on.
	 */
	protected function get_balance_date( int $vendor_id, WC_Order $order ): string {
		$earning_date = $this->find_order_balance_date( $vendor_id, $order->get_id() );

		if ( null !== $earning_date ) {
			return $earning_date;
		}

		$days = function_exists( 'dokan_get_withdraw_threshold' ) ? (int) dokan_get_withdraw_threshold( $vendor_id ) : 0;

		return function_exists( 'dokan_current_datetime' )
			? dokan_current_datetime()->modify( "+ $days days" )->format( 'Y-m-d H:i:s' )
			: current_time( 'mysql' );
	}

	/**
	 * Date Dokan set for the order's earning to count in the vendor's balance.
	 *
	 * @param int $vendor_id Vendor user id.
	 * @param int $order_id  Order id.
	 */
	protected function find_order_balance_date( int $vendor_id, int $order_id ): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Dokan's ledger has no API to read one row.
		$date = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT balance_date FROM {$wpdb->prefix}dokan_vendor_balance WHERE vendor_id = %d AND trn_id = %d AND trn_type = 'dokan_orders' ORDER BY id DESC LIMIT 1",
				$vendor_id,
				$order_id
			)
		);

		return is_string( $date ) && '' !== $date ? $date : null;
	}

	/**
	 * Forget the vendor balance Dokan cached.
	 *
	 * @param int $vendor_id Vendor user id.
	 */
	protected function clear_ledger_caches( int $vendor_id ): void {
		if ( class_exists( '\WeDevs\Dokan\Withdraw\WithdrawCache' ) ) {
			\WeDevs\Dokan\Withdraw\WithdrawCache::delete( $vendor_id );
		}

		if ( class_exists( '\WeDevs\Dokan\Cache' ) ) {
			\WeDevs\Dokan\Cache::invalidate_group( 'dokan_vendor_balance' );
		}
	}

	/**
	 * Tell the admin a payout could not be booked, which leaves it withdrawable twice.
	 *
	 * @param WC_Order $order     Paid order.
	 * @param int      $vendor_id Vendor user id.
	 */
	private function log_payout_failure( WC_Order $order, int $vendor_id ): void {
		$order->add_order_note(
			sprintf(
				/* translators: %d: vendor user id. */
				__( 'PagBank: the payout to vendor %d could not be recorded in Dokan. Deduct the amount PagBank paid from their balance manually.', 'pagbank-for-woocommerce' ),
				$vendor_id
			)
		);
	}

	/**
	 * The ledger recorded for the order, with the charge amount the refunds are shared over.
	 *
	 * @param WC_Order $order Paid order.
	 *
	 * @return array{charge: int, refunded: int, refunded_before: int, vendors: array, debits: array{refunded: int, vendors: array<int, int>}}
	 */
	private function read_ledger( WC_Order $order ): array {
		$ledger = $order->get_meta( self::LEDGER_META );
		$ledger = is_array( $ledger ) ? $ledger : array();

		return array(
			'charge'          => (int) ( $ledger['charge'] ?? SplitPayment::to_cents( (float) $order->get_total() ) ),
			'refunded'        => (int) ( $ledger['refunded'] ?? 0 ),
			// What WooCommerce refunded on this order before the current charge.
			'refunded_before' => (int) ( $ledger['refunded_before'] ?? 0 ),
			'vendors'         => is_array( $ledger['vendors'] ?? null ) ? $ledger['vendors'] : array(),
			// The part of `refunded` that named who to debit, kept for the payouts still to be booked.
			'debits'          => $ledger['debits'] ?? array(
				'refunded' => 0,
				'vendors'  => array(),
			),
		);
	}

	/**
	 * Lower each payout by its share of a refund and write it to the ledger.
	 *
	 * @param array                $ledger       Ledger recorded for the paid order.
	 * @param int                  $refund_cents Refund amount in cents.
	 * @param array<int, int>|null $debits       Cents debited from each vendor, null when it was pro rata.
	 *
	 * @return array The ledger with what each vendor got back accounted for.
	 */
	private function take_back_payouts( array $ledger, int $refund_cents, ?array $debits = null ): array {
		$ledger['refunded'] += $refund_cents;

		if ( null !== $debits ) {
			$ledger['debits']['refunded'] += $refund_cents;

			foreach ( $debits as $vendor_id => $cents ) {
				$ledger['debits']['vendors'][ $vendor_id ] = ( $ledger['debits']['vendors'][ $vendor_id ] ?? 0 ) + $cents;
			}
		}

		foreach ( $ledger['vendors'] as $vendor_id => $row ) {
			if ( ! empty( $row['previous_charge'] ) ) {
				continue;
			}

			// PagBank rounds each receiver down and leaves the remainder to the store, until nothing is left.
			$debited = null === $debits ? intdiv( $refund_cents * (int) $row['amount'], (int) $ledger['charge'] ) : ( $debits[ $vendor_id ] ?? 0 );
			$left    = (int) $row['amount'] - (int) $row['returned'];
			$debited = $ledger['refunded'] >= $ledger['charge'] ? $left : min( $debited, $left );

			if ( $debited <= 0 ) {
				continue;
			}

			$returned = (int) $row['returned'] + $debited;

			$ledger['vendors'][ $vendor_id ]['returned'] = $returned;

			if ( (int) $row['withdraw_id'] <= 0 ) {
				continue;
			}

			$this->reduce_payout_rows( (int) $vendor_id, (int) $row['withdraw_id'], (int) $row['amount'] - $returned );
		}

		return $ledger;
	}

	/**
	 * Whether the id can be saved: empty clears it, anything else must be an account id.
	 *
	 * @param string $account_id Account id as typed.
	 */
	private function is_acceptable_account_id( string $account_id ): bool {
		$account_id = SplitPayment::normalize_account_id( $account_id );

		return '' === $account_id || SplitPayment::is_valid_account_id( $account_id );
	}


	/**
	 * Vendor whose settings the dashboard is showing; staff work on their vendor's.
	 */
	private function get_current_vendor_id(): int {
		return function_exists( 'dokan_get_current_user_id' ) ? (int) dokan_get_current_user_id() : (int) get_current_user_id();
	}
}
