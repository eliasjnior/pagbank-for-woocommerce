<?php
/**
 * WCFM Marketplace integration.
 *
 * @package PagBank_WooCommerce\Marketplace
 */

namespace PagBank_WooCommerce\Marketplace;

use PagBank_WooCommerce\Presentation\Helpers;
use Throwable;
use WC_Order;
use WC_Order_Item_Product;
use WC_Order_Refund;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Splits PagBank charges between the store and WCFM Marketplace vendors.
 */
class WcfmIntegration extends MarketplaceIntegration {

	/**
	 * Order meta with the WCFM withdrawal created for each vendor: vendor id => withdrawal id.
	 */
	public const WITHDRAWALS_META = '_pagbank_wcfm_withdrawals';

	/**
	 * Option with when this version first ran; older orders were split without `_pagbank_split`.
	 */
	public const SPLIT_META_SINCE_OPTION = 'pagbank_wcfm_split_meta_since';

	/**
	 * Order meta WCFM sets, followed by the vendor id, once it adjusted the cents of the transaction charge.
	 */
	private const CHARGE_ADJUSTED_META_PREFIX = '_wcfmmp_vendor_transacton_charge_adjusted_';

	/**
	 * Order meta with what the repair of the old renewals did to the order, one of the OUTCOME_* values.
	 */
	public const REPAIR_META = '_pagbank_wcfm_renewal_repair';

	/**
	 * The repair started to write in WCFM, and has to finish if the request ended halfway.
	 */
	public const REPAIR_WRITING = 'writing';

	/**
	 * Orders whose payouts wait while WCFM handles their failure: order id => whether this request holds the lock.
	 *
	 * @var array<int, bool>
	 */
	private array $failing_orders = array();

	/**
	 * Orders whose commissions WCFM is writing again: order id => true.
	 *
	 * @var array<int, bool>
	 */
	private array $restoring_orders = array();

	/**
	 * Instance.
	 */
	private static ?WcfmIntegration $instance = null;

	/**
	 * Constructor.
	 */
	protected function __construct() {
		add_option( self::SPLIT_META_SINCE_OPTION, time(), '', false );

		$this->register_hooks();

		add_action( 'wcfm_vendor_end_settings_payment', array( $this, 'payments_settings' ), 100 );
		add_action( 'wcfm_vendor_settings_after_payment', array( $this, 'standalone_payments_settings' ), 100 );
		add_filter( 'wcfm_form_custom_validation', array( $this, 'validate_vendor_settings' ), 10, 2 );
		add_action( 'wcfm_vendor_settings_update', array( $this, 'save_vendor_settings' ), 10, 2 );
		add_action( 'wcfmmp_order_processed', array( $this, 'retry_vendor_payouts' ), 20 );
		// Around WCFM, which deletes the commissions of a failed order at priority 30.
		add_action( 'woocommerce_order_status_changed', array( $this, 'hold_payouts_of_failed_order' ), 29, 3 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'recheck_payouts_of_failed_order' ), 31, 3 );
		add_action( 'woocommerce_order_refunded', array( $this, 'note_split_refund' ), 10, 2 );
		add_filter( 'wc_subscriptions_renewal_order_data', array( $this, 'keep_wcfm_flags_off_renewals' ) );
		// Before the items exist: without HPOS, WCFM writes the commissions as soon as a renewal with items is saved.
		add_filter( 'wcs_renewal_order_items', array( $this, 'set_renewal_payment_method' ), 10, 3 );

		( new WcfmRenewalRepair( $this ) )->register_hooks();
	}

	/**
	 * Get instance.
	 */
	public static function get_instance(): WcfmIntegration {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Let WCFM write the commissions of a subscription renewal as it does for a first payment.
	 *
	 * WooCommerce Subscriptions copies the metadata of the first order to its subscription and from
	 * there to every renewal. With the flag of an order WCFM already processed, it skips the renewal,
	 * and with the one of the transaction charge, it leaves out the cents lost by dividing it by the items.
	 *
	 * @param mixed $data Data copied to the renewal, by meta key.
	 *
	 * @return mixed Data without the flags, or the same value when it is not an array.
	 */
	public function keep_wcfm_flags_off_renewals( $data = array() ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}

		unset( $data['_wcfmmp_order_processed'] );

		return array_filter(
			$data,
			static fn( $key ) => ! str_starts_with( (string) $key, self::CHARGE_ADJUSTED_META_PREFIX ),
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Tell WCFM how an automatic renewal will be paid before it writes the commissions.
	 *
	 * WooCommerce Subscriptions only sets the payment method after creating the renewal, and WCFM
	 * needs it to deduct the transaction charge of the method.
	 *
	 * @param mixed $items         Items that will be copied to the renewal.
	 * @param mixed $renewal_order Renewal order.
	 * @param mixed $subscription  Subscription.
	 *
	 * @return mixed The same items.
	 */
	public function set_renewal_payment_method( $items = array(), $renewal_order = null, $subscription = null ) {
		if (
			$renewal_order instanceof WC_Order
			&& '' === (string) $renewal_order->get_payment_method()
			&& $subscription instanceof WC_Order
			&& (float) $subscription->get_total() > 0
			&& is_callable( array( $subscription, 'is_manual' ) )
			&& ! $subscription->is_manual()
			&& in_array( $subscription->get_payment_method(), self::SPLIT_GATEWAYS, true )
		) {
			$renewal_order->set_payment_method( $subscription->get_payment_method() );
			$renewal_order->save();
		}

		return $items;
	}

	/**
	 * Vendor selling the product, or 0 when the store sells it.
	 *
	 * @param int $product_id Product or variation id.
	 */
	public function get_product_vendor_id( int $product_id ): int {
		if ( $product_id <= 0 || null === $this->wcfm() || ! function_exists( 'wcfm_get_vendor_id_by_post' ) ) {
			return 0;
		}

		$vendor_id = absint( wcfm_get_vendor_id_by_post( $product_id ) );

		return $vendor_id > 0 && $this->is_vendor( $vendor_id ) ? $vendor_id : 0;
	}

	/**
	 * What each vendor earns on the order.
	 *
	 * WCFM writes its commission rows before the gateway runs (classic checkout, Blocks
	 * and renewal orders alike), so their sum is what its ledger will show. Recalculating
	 * can differ for sales-based commission rules, which count the vendor's rows. Without
	 * rows, WCFM's own calculation is used, as its split gateways do.
	 *
	 * @param WC_Order $order Order being paid.
	 *
	 * @return array<int, float> Earnings per vendor id.
	 */
	public function get_vendor_earnings( WC_Order $order ): array {
		$wcfm = $this->wcfm();

		if ( null === $wcfm ) {
			return array();
		}

		$earnings = array();

		foreach ( array_keys( (array) $wcfm->wcfmmp_commission->wcfmmp_split_pay_vendor_wise_gross_sales( $order ) ) as $vendor_id ) {
			$vendor_id = (int) $vendor_id;

			if ( $vendor_id <= 0 || ! $this->is_vendor( $vendor_id ) ) {
				continue;
			}

			$rows = $this->find_commissions( $order->get_id(), $vendor_id );

			if ( ! empty( $rows ) ) {
				$earnings[ $vendor_id ] = round( array_sum( array_map( array( $this, 'row_cents' ), $rows ) ) / 100, 2 );
				continue;
			}

			$calculated             = $wcfm->wcfmmp_commission->wcfmmp_calculate_vendor_order_commission( $vendor_id, $order->get_id(), $order );
			$earnings[ $vendor_id ] = round( (float) ( $calculated['commission_amount'] ?? 0 ), 2 );
		}

		return $earnings;
	}

	/**
	 * What each vendor would earn with the products, by the commission rules of WCFM.
	 *
	 * Shipping and taxes, which WCFM may also give them, are left out.
	 *
	 * @param WC_Order $purchase Order being paid, or the cart as an order that is not saved.
	 */
	public function estimate_vendor_earnings( WC_Order $purchase ): ?array {
		$wcfm = $this->wcfm();

		// The charge of each payment method, often there to cover this very fee, is only calculated on a saved order.
		if ( null === $wcfm || 'no' !== ( $wcfm->wcfmmp_withdrawal_options['transaction_charge_type'] ?? 'no' ) ) {
			return null;
		}

		$earnings = array();

		/**
		 * Line items.
		 *
		 * @var WC_Order_Item_Product $item
		 */
		foreach ( $purchase->get_items() as $item ) {
			$product_id = (int) $item->get_product_id();
			$vendor_id  = $this->get_product_vendor_id( $product_id );
			$total      = (float) $item->get_total();

			// WCFM takes a zero as "use the price of the product".
			if ( $vendor_id <= 0 || $total <= 0 ) {
				continue;
			}

			$settings = get_user_meta( $vendor_id, 'wcfmmp_profile_settings', true );

			if ( 'global' !== ( $settings['withdrawal']['transaction_mode'] ?? 'global' ) ) {
				return null;
			}

			$variation_id = (int) $item->get_variation_id();
			$quantity     = $item->get_quantity();
			$rule         = $wcfm->wcfmmp_product->wcfmmp_get_product_commission_rule( $product_id, $variation_id, $vendor_id, $total, $quantity );
			$earning      = (float) $wcfm->wcfmmp_commission->wcfmmp_get_order_item_commission( 0, $vendor_id, $product_id, $variation_id, $total, $quantity, $rule );

			if ( 'yes' === ( $rule['tax_enable'] ?? 'no' ) ) {
				$earning -= $earning * (float) $rule['tax_percent'] / 100;
			}

			$earnings[ $vendor_id ] = ( $earnings[ $vendor_id ] ?? 0.0 ) + $earning;
		}

		return $earnings;
	}

	/**
	 * Record in WCFM that PagBank paid each vendor directly.
	 *
	 * Each vendor gets one completed withdrawal linked to their commission rows, the
	 * way WCFM's own split gateways do. Vendors recorded by an earlier run are skipped.
	 *
	 * @param WC_Order $order   Paid order.
	 * @param array    $payouts Per vendor id: `account` and `amount` in cents.
	 */
	protected function record_vendor_payouts( WC_Order $order, array $payouts ): void {
		$wcfm = $this->wcfm();

		if ( null === $wcfm ) {
			$this->allow_payouts_retry( $order );

			return;
		}

		$recorded = $order->get_meta( self::WITHDRAWALS_META );
		$recorded = is_array( $recorded ) ? $recorded : array();
		$pending  = false;

		foreach ( $payouts as $vendor_id => $payout ) {
			$vendor_id = (int) $vendor_id;
			$paid      = (int) ( $payout['amount'] ?? 0 );

			if ( isset( $recorded[ $vendor_id ] ) || $paid <= 0 ) {
				continue;
			}

			$withdrawal_id = $this->record_vendor_payout( $order, $vendor_id, $paid );

			if ( null === $withdrawal_id ) {
				$pending = true;
			} elseif ( $withdrawal_id > 0 ) {
				$recorded[ $vendor_id ] = $withdrawal_id;
			}
		}

		$order->update_meta_data( self::WITHDRAWALS_META, $recorded );

		if ( $pending ) {
			$order->delete_meta_data( self::PAYOUTS_RECORDED_META );
		}

		$order->save_meta_data();
	}

	/**
	 * Forget the withdrawals of the previous charge.
	 *
	 * WCFM writes new commission rows for an order that failed and is paid again. The rows
	 * it kept are still settled, and a settled row never gets a second withdrawal.
	 *
	 * @param WC_Order $order Order with a new split charge.
	 */
	protected function forget_previous_payouts( WC_Order $order ): bool {
		$order->delete_meta_data( self::WITHDRAWALS_META );

		return true;
	}

	/**
	 * Payouts of the order, rebuilt for orders split by version 2.0.3 and earlier.
	 *
	 * Those versions sent the split without storing it and booked the payouts when the
	 * payment was confirmed; a Pix or boleto created before the upgrade and paid after it
	 * would otherwise leave the commissions withdrawable although PagBank paid them.
	 *
	 * @param WC_Order $order Paid order.
	 */
	protected function get_order_payouts( WC_Order $order ): array {
		$payouts = parent::get_order_payouts( $order );

		if ( ! empty( $payouts ) || ! $this->is_legacy_split_order( $order ) || $this->is_left_to_repair( $order ) ) {
			return $payouts;
		}

		foreach ( $this->get_vendor_earnings( $order ) as $vendor_id => $earning ) {
			$account_id = $this->get_vendor_account_id( (int) $vendor_id );
			$cents      = SplitPayment::to_cents( (float) $earning );

			if ( '' !== $account_id && $cents > 0 ) {
				$payouts[ (int) $vendor_id ] = array(
					'account' => $account_id,
					'amount'  => $cents,
				);
			}
		}

		return $payouts;
	}

	/**
	 * Whether a version that split without storing it created the PagBank charge.
	 *
	 * @param WC_Order $order Order.
	 */
	protected function is_legacy_split_order( WC_Order $order ): bool {
		$created = $order->get_date_created();
		$since   = (int) get_option( self::SPLIT_META_SINCE_OPTION, 0 );

		return '' !== (string) $order->get_meta( '_pagbank_charge_id' ) && null !== $created && $created->getTimestamp() < $since;
	}

	/**
	 * Try again once WCFM wrote the commission rows of an order already paid.
	 *
	 * @param int $order_id Order id.
	 */
	public function retry_vendor_payouts( int $order_id ): void {
		// Without HPOS, WCFM writes the commissions again halfway through deleting everything else of the order.
		if ( isset( $this->failing_orders[ $order_id ] ) ) {
			return;
		}

		$this->maybe_record_vendor_payouts( $order_id );
	}

	/**
	 * Keep another request from booking the payouts while WCFM deletes the commissions of a failed order.
	 *
	 * @param int    $order_id    Order id.
	 * @param string $status_from Previous status.
	 * @param string $status_to   New status.
	 */
	public function hold_payouts_of_failed_order( int $order_id, string $status_from, string $status_to ): void {
		if ( 'failed' === $status_to ) {
			$this->failing_orders[ $order_id ] = $this->lock_payouts( $order_id );
		}
	}

	/**
	 * Book again what WCFM deleted when the customer paid the order while this request failed it.
	 *
	 * @param int    $order_id    Order id.
	 * @param string $status_from Previous status.
	 * @param string $status_to   New status.
	 */
	public function recheck_payouts_of_failed_order( int $order_id, string $status_from, string $status_to ): void {
		if ( 'failed' !== $status_to ) {
			return;
		}

		if ( ! empty( $this->failing_orders[ $order_id ] ) ) {
			$this->unlock_payouts( $order_id );
		}

		unset( $this->failing_orders[ $order_id ] );

		Helpers::clear_order_cache( $order_id );
		$this->maybe_record_vendor_payouts( $order_id );
	}

	/**
	 * Write the commissions, and forget the payouts, that WCFM deleted of an order that ended up paid.
	 *
	 * WCFM deletes them when the order fails and only writes them at the checkout. A decline
	 * that arrives while the customer pays again fails the order after that moment.
	 *
	 * @param WC_Order $order Paid order.
	 */
	protected function restore_commissions( WC_Order $order ): ?WC_Order {
		$wcfm     = $this->wcfm();
		$order_id = $order->get_id();
		$item_ids = array();

		// WCFM leaves the vendor on the items whose commission it wrote, even after deleting it.
		foreach ( $order->get_items() as $item ) {
			// WCFM reads the price of the product, and breaks when it was deleted.
			if ( ! is_callable( array( $item, 'get_product' ) ) || ! $item->get_product() ) {
				return $order;
			}

			if ( (int) $item->get_meta( '_vendor_id' ) > 0 ) {
				$item_ids[] = $item->get_id();
			}
		}

		if ( $this->is_left_to_repair( $order ) ) {
			return $order;
		}

		// WCFM fires wcfmmp_order_processed, which leads back here, even when it wrote no commission.
		if ( null === $wcfm || empty( $item_ids ) || isset( $this->restoring_orders[ $order_id ] ) ) {
			return $order;
		}

		$has_commissions = ! empty( $this->get_commission_ids( $order_id ) );

		if ( $has_commissions && ! $this->has_lost_withdrawals( $order ) ) {
			return $order;
		}

		// WCFM deletes the withdrawals along with the commissions.
		$this->forget_previous_payouts( $order );
		$order->delete_meta_data( self::PAYOUTS_RECORDED_META );

		if ( $has_commissions ) {
			$order->save_meta_data();

			return $order;
		}

		// The flags survive when they were written while WCFM was deleting, and make it skip the order.
		foreach ( $item_ids as $item_id ) {
			wc_delete_order_item_meta( $item_id, '_wcfmmp_order_item_processed' );
		}

		$order->delete_meta_data( '_wcfmmp_order_processed' );
		$order->save_meta_data();

		$this->write_commissions( $wcfm, $order );

		// The payouts may already be booked, by wcfmmp_order_processed.
		return Helpers::get_fresh_order( $order_id );
	}

	/**
	 * Make WCFM write the commissions of an order, whose flags the caller already removed.
	 *
	 * @param object   $wcfm  WCFM Marketplace.
	 * @param WC_Order $order Paid order.
	 */
	private function write_commissions( object $wcfm, WC_Order $order ): void {
		$order_id = $order->get_id();

		$this->restoring_orders[ $order_id ] = true;

		try {
			$wcfm->wcfmmp_commission->wcfmmp_checkout_order_processed( $order_id, null, $order );
		} finally {
			unset( $this->restoring_orders[ $order_id ] );
		}

		// WCFM writes the ledger line as pending and only updates it when the status of the order changes.
		foreach ( $this->get_commission_ids( $order_id ) as $commission_id ) {
			$wcfm->wcfmmp_ledger->wcfmmp_ledger_status_update( $commission_id, $order->get_status() );
		}
	}

	/**
	 * Whether the order is a renewal an earlier version charged, which did not store what it split.
	 *
	 * @param WC_Order $order Order.
	 */
	private function is_old_renewal( WC_Order $order ): bool {
		$paid = $order->get_date_paid();

		return '' !== (string) $order->get_meta( '_subscription_renewal' )
			&& null !== $paid
			&& $paid->getTimestamp() < (int) get_option( self::SPLIT_META_SINCE_OPTION, 0 )
			&& ! $order->get_meta( self::SPLIT_META );
	}

	/**
	 * Whether only WcfmRenewalRepair may record the order, since what PagBank paid the vendors is not known here.
	 *
	 * @param WC_Order $order Order.
	 */
	private function is_left_to_repair( WC_Order $order ): bool {
		return $this->is_old_renewal( $order ) && empty( $this->get_commission_ids( $order->get_id() ) );
	}

	/**
	 * Whether the order is a paid renewal of an earlier version that WCFM knows nothing about.
	 *
	 * @param WC_Order $order Order.
	 */
	public function is_repairable_renewal( WC_Order $order ): bool {
		return $order->is_paid()
			&& in_array( $order->get_payment_method(), self::SPLIT_GATEWAYS, true )
			&& '' === (string) $order->get_meta( self::REPAIR_META )
			&& (float) $order->get_total_refunded() <= 0
			&& empty( $order->get_refunds() )
			&& $this->is_left_to_repair( $order );
	}

	/**
	 * Record an old renewal in WCFM with what PagBank confirmed it sent to the vendors.
	 *
	 * Without the messages, e-mails and dates of a sale made today. Called again after a request that
	 * ended halfway, it finishes the work.
	 *
	 * @param int    $order_id Order id.
	 * @param array  $payouts  Per vendor id: `account` and `amount` in cents.
	 * @param string $split_id PagBank split id.
	 *
	 * @return bool|null Whether it was recorded, null when another request is working on the order.
	 *
	 * @throws Throwable When WCFM fails, to try again later.
	 */
	public function record_old_renewal( int $order_id, array $payouts, string $split_id ): ?bool {
		if ( ! $this->lock_payouts( $order_id ) ) {
			return null;
		}

		$order = null;

		try {
			$wcfm  = $this->wcfm();
			$order = Helpers::get_fresh_order( $order_id );

			if ( null === $wcfm || null === $order ) {
				return false;
			}

			if ( self::REPAIR_WRITING !== $order->get_meta( self::REPAIR_META ) ) {
				if ( ! $this->is_repairable_renewal( $order ) || ! $this->can_settle( $wcfm, $order, $payouts ) ) {
					return false;
				}

				$this->start_repair( $order, $payouts, $split_id );
			}

			if ( empty( $this->get_commission_ids( $order_id ) ) ) {
				$this->write_commissions( $wcfm, $order );
			}

			// WCFM saved its own copy of the metadata.
			$order   = Helpers::get_fresh_order( $order_id ) ?? $order;
			$payouts = (array) $order->get_meta( self::SPLIT_META );

			if ( empty( $this->get_commission_ids( $order_id ) ) ) {
				$this->undo_repair( $order );

				return false;
			}

			$recorded = array();
			$created  = array();

			foreach ( $payouts as $vendor_id => $payout ) {
				$existing = $this->get_withdrawals( $order_id, (int) $vendor_id );
				$rows     = array_map( 'intval', array_column( $this->find_commissions( $order_id, (int) $vendor_id ), 'ID' ) );

				$recorded[ $vendor_id ] = empty( $existing )
					? $this->insert_settled_withdrawal( $wcfm, $order, (int) $vendor_id, $rows, (int) $payout['amount'] )
					: (int) $existing[0]['ID'];

				if ( empty( $existing ) ) {
					$created[] = $recorded[ $vendor_id ];
				}

				$this->link_commissions( $recorded[ $vendor_id ], $rows );

				foreach ( $rows as $commission_id ) {
					$wcfm->wcfmmp_commission->wcfmmp_commission_withdrawal_id_update( $recorded[ $vendor_id ], $commission_id );
				}
			}

			$this->backdate( $order, $created );

			$order->update_meta_data( self::WITHDRAWALS_META, $recorded );
			$order->update_meta_data( self::REPAIR_META, WcfmRenewalRepair::OUTCOME_REPAIRED );
			$order->save_meta_data();

			return true;
		} catch ( Throwable $e ) {
			// Without commissions the whole repair can start again.
			if ( null !== $order && self::REPAIR_WRITING === $order->get_meta( self::REPAIR_META ) && empty( $this->get_commission_ids( $order_id ) ) ) {
				$this->undo_repair( $order );
			}

			throw $e;
		} finally {
			$this->unlock_payouts( $order_id );
		}
	}

	/**
	 * Whether the payouts can be recorded without paying a vendor twice in WCFM.
	 *
	 * Version 2.0 recorded a withdrawal without commissions when the webhook of the renewal arrived. A single
	 * one of the same amount is used, and any other case is left for the merchant.
	 *
	 * @param object   $wcfm    WCFM Marketplace.
	 * @param WC_Order $order   Renewal.
	 * @param array    $payouts Per vendor id: `account` and `amount` in cents.
	 */
	private function can_settle( object $wcfm, WC_Order $order, array $payouts ): bool {
		// WCFM settles the orders of these methods by itself, as money the vendor received from the customer.
		if (
			! empty( $wcfm->wcfmmp_withdrawal_options['withdrawal_reverse'] )
			&& function_exists( 'get_wcfm_marketplace_disallow_active_order_payment_methods' )
			&& array_key_exists( $order->get_payment_method(), (array) get_wcfm_marketplace_disallow_active_order_payment_methods() )
		) {
			return false;
		}

		foreach ( $payouts as $vendor_id => $payout ) {
			$withdrawals = $this->get_withdrawals( $order->get_id(), (int) $vendor_id );

			if ( empty( $withdrawals ) ) {
				continue;
			}

			if (
				count( $withdrawals ) > 1
				|| '' !== (string) $withdrawals[0]['commission_ids']
				|| 'completed' !== $withdrawals[0]['withdraw_status']
				|| abs( SplitPayment::to_cents( (float) $withdrawals[0]['withdraw_amount'] ) - (int) $payout['amount'] ) > 1
			) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Store what the repair will record, before WCFM writes anything.
	 *
	 * @param WC_Order $order    Renewal.
	 * @param array    $payouts  Per vendor id: `account` and `amount` in cents.
	 * @param string   $split_id PagBank split id.
	 */
	private function start_repair( WC_Order $order, array $payouts, string $split_id ): void {
		foreach ( $order->get_items() as $item ) {
			wc_delete_order_item_meta( $item->get_id(), '_wcfmmp_order_item_processed' );
		}

		foreach ( array_keys( $payouts ) as $vendor_id ) {
			$order->delete_meta_data( self::CHARGE_ADJUSTED_META_PREFIX . $vendor_id );
		}

		$order->delete_meta_data( '_wcfmmp_order_processed' );
		// WCFM would tell the vendors about a new order.
		$order->update_meta_data( '_wcfmmp_order_email_triggered', 'yes' );
		$order->update_meta_data( self::SPLIT_META, $payouts );
		$order->update_meta_data( self::SPLIT_ID_META, $split_id );
		// The hooks of WCFM must not book these payouts the usual way, with messages to the vendors.
		$order->update_meta_data( self::PAYOUTS_RECORDED_META, time() );
		$order->update_meta_data( self::PAYOUTS_NOTED_META, time() );
		$order->update_meta_data( self::REPAIR_META, self::REPAIR_WRITING );
		$order->save_meta_data();
	}

	/**
	 * Forget a repair for which WCFM wrote no commission.
	 *
	 * @param WC_Order $order Renewal.
	 */
	private function undo_repair( WC_Order $order ): void {
		foreach ( array( self::SPLIT_META, self::SPLIT_ID_META, self::PAYOUTS_RECORDED_META, self::PAYOUTS_NOTED_META, self::REPAIR_META ) as $key ) {
			$order->delete_meta_data( $key );
		}

		$order->save_meta_data();
	}

	/**
	 * Create a withdrawal that is already completed, without the message WCFM sends when one changes to it.
	 *
	 * @param object   $wcfm      WCFM Marketplace.
	 * @param WC_Order $order     Renewal.
	 * @param int      $vendor_id Vendor user id.
	 * @param int[]    $rows      Commission row ids.
	 * @param int      $paid      Amount PagBank sent the vendor, in cents.
	 *
	 * @return int Withdrawal id.
	 */
	private function insert_settled_withdrawal( object $wcfm, WC_Order $order, int $vendor_id, array $rows, int $paid ): int {
		$amount        = number_format( $paid / 100, 2, '.', '' );
		$withdrawal_id = (int) $wcfm->wcfmmp_withdraw->wcfmmp_withdrawal_processed(
			$vendor_id,
			$order->get_id(),
			implode( ',', $rows ),
			$order->get_payment_method(),
			$amount,
			$amount,
			0,
			'completed',
			'by_split_pay',
			0
		);

		$wcfm->wcfmmp_ledger->wcfmmp_ledger_status_update( $withdrawal_id, 'completed', 'withdraw' );
		$this->describe_withdrawal( $wcfm, $withdrawal_id, $order, $amount );

		return $withdrawal_id;
	}

	/**
	 * How much of each vendor's items a refund returns, or null when only a total was typed and more than one could have sold it.
	 *
	 * @param WC_Order        $root   Order the buyer paid.
	 * @param WC_Order        $order  Order being refunded, the same one: WCFM has no sub-orders.
	 * @param WC_Order_Refund $refund Refund in progress.
	 * @param int             $cents  Amount being refunded.
	 */
	public function get_refund_parts( WC_Order $root, WC_Order $order, WC_Order_Refund $refund, int $cents ): ?array {
		$owners = array();
		$wholes = array();

		foreach ( $order->get_items( array( 'line_item', 'shipping' ) ) as $item_id => $item ) {
			$vendor_id = $item instanceof WC_Order_Item_Product ? $this->get_product_vendor_id( (int) $item->get_product_id() ) : absint( $item->get_meta( 'vendor_id' ) );

			$owners[ $item_id ]   = $vendor_id;
			$wholes[ $vendor_id ] = ( $wholes[ $vendor_id ] ?? 0 ) + self::item_cents( $item );
		}

		$sum_items = static function ( WC_Order_Refund $refund ) use ( $owners ): array {
			$sums = array();

			foreach ( $refund->get_items( array( 'line_item', 'shipping' ) ) as $item ) {
				$vendor_id          = $owners[ absint( $item->get_meta( '_refunded_item_id' ) ) ] ?? 0;
				$sums[ $vendor_id ] = ( $sums[ $vendor_id ] ?? 0 ) + self::item_cents( $item );
			}

			return $sums;
		};
		$returned  = $sum_items( $refund );
		$total     = array_sum( $returned );

		if ( $total <= 0 && ! empty( $refund->get_items( 'fee' ) ) ) {
			// The interest and the other fees are the store's.
			return array();
		}

		if ( $total <= 0 ) {
			if ( 1 !== count( $wholes ) ) {
				return null;
			}

			$returned = array( array_key_first( $wholes ) => $cents );
			$total    = $cents;
		}

		$before = array();

		foreach ( $order->get_refunds() as $previous ) {
			if ( $previous->get_refunded_payment() ) {
				foreach ( $sum_items( $previous ) as $vendor_id => $amount ) {
					$before[ $vendor_id ] = ( $before[ $vendor_id ] ?? 0 ) + $amount;
				}
			}
		}

		$parts = array();

		foreach ( $returned as $vendor_id => $amount ) {
			if ( $vendor_id <= 0 || $amount <= 0 ) {
				continue;
			}

			$parts[ $vendor_id ] = array(
				// The total can be typed over, below what the items add up to.
				'part'    => $cents < $total ? intdiv( $amount * $cents, $total ) : $amount,
				'whole'   => $wholes[ $vendor_id ],
				'is_last' => $cents >= $total && $amount + ( $before[ $vendor_id ] ?? 0 ) >= $wholes[ $vendor_id ],
			);
		}

		return $parts;
	}

	/**
	 * What the customer pays or gets back for an item, taxes included, in cents.
	 *
	 * @param WC_Order_Item_Product|\WC_Order_Item_Shipping $item Item of an order, or of a refund, whose totals are negative.
	 */
	private static function item_cents( object $item ): int {
		return SplitPayment::to_cents( abs( (float) $item->get_total() + (float) $item->get_total_tax() ) );
	}

	/**
	 * Say on the order who PagBank debited for a refund.
	 *
	 * SplitRefund notes the refunds that named who to debit; the others are taken from every
	 * receiver in proportion to what each one received. WCFM never claws back a commission
	 * it marked as paid, so nothing is debited twice.
	 *
	 * @param int $order_id  Order id.
	 * @param int $refund_id Refund id.
	 */
	public function note_split_refund( int $order_id, int $refund_id ): void {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order || empty( $order->get_meta( self::SPLIT_META ) ) ) {
			return;
		}

		$refund = wc_get_order( $refund_id );

		if ( ! is_object( $refund ) || ! method_exists( $refund, 'get_refunded_payment' ) || ! $refund->get_refunded_payment() || null !== SplitRefund::get_debits( $refund ) ) {
			return;
		}

		$order->add_order_note(
			__( 'PagBank: the refund was debited from every split receiver, the store and the vendors alike, in proportion to what each one received.', 'pagbank-for-woocommerce' )
		);
	}

	/**
	 * Display the vendor settings in the WCFM dashboard payment section.
	 *
	 * @param int $user_id The user ID.
	 */
	public function payments_settings( int $user_id ): void {
		$this->render_settings( $user_id, false );
	}

	/**
	 * Display the vendor settings on their own when WCFM hides its payment section.
	 *
	 * The section disappears when the store turns withdrawals off, which is what a
	 * store paying vendors through PagBank is likely to do.
	 *
	 * @param int $user_id The user ID.
	 */
	public function standalone_payments_settings( int $user_id ): void {
		if ( apply_filters( 'wcfm_is_pref_withdrawal', true ) && apply_filters( 'wcfm_is_allow_billing_settings', true ) ) {
			return;
		}

		$this->render_settings( $user_id, true );
	}

	/**
	 * Reject an invalid PagBank account id before WCFM saves the form.
	 *
	 * WCFM prints the message inside a JSON string without escaping it.
	 *
	 * @param mixed $form    Submitted form.
	 * @param mixed $context Form being validated.
	 *
	 * @return mixed Form, with `has_error` and `message` when invalid.
	 */
	public function validate_vendor_settings( $form = array(), $context = '' ) {
		if ( 'vendor_setting_manage' !== $context || ! is_array( $form ) ) {
			return $form;
		}

		$account_id = SplitPayment::normalize_account_id( sanitize_text_field( (string) ( $form['payment']['pagbank']['account_id'] ?? '' ) ) );

		if ( '' !== $account_id && ! SplitPayment::is_valid_account_id( $account_id ) ) {
			$form['has_error'] = true;
			$form['message']   = esc_html( self::invalid_account_id_message() );
		}

		return $form;
	}

	/**
	 * Save the vendor settings in the WCFM dashboard.
	 *
	 * @param int   $user_id The user ID.
	 * @param array $form    The form data.
	 */
	public function save_vendor_settings( int $user_id, array $form ): void {
		if ( ! isset( $form['payment']['pagbank']['account_id'] ) ) {
			return;
		}

		$this->save_vendor_account_id( $user_id, sanitize_text_field( (string) $form['payment']['pagbank']['account_id'] ) );
	}

	/**
	 * WCFM Marketplace, or null when only WCFM Core is active.
	 *
	 * WCFM Core resolves vendors of Dokan and other marketplaces too, which are not
	 * this integration's to split.
	 */
	protected function wcfm(): ?object {
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- WCFM global.
		global $WCFMmp;

		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- WCFM global.
		return is_object( $WCFMmp ) && isset( $WCFMmp->wcfmmp_commission, $WCFMmp->wcfmmp_withdraw ) ? $WCFMmp : null;
	}

	/**
	 * Whether the user is a WCFM Marketplace vendor.
	 *
	 * @param int $vendor_id User id.
	 */
	public function is_vendor( int $vendor_id ): bool {
		return function_exists( 'wcfm_is_vendor' ) && wcfm_is_vendor( $vendor_id );
	}

	/**
	 * Commission rows WCFM wrote for a vendor on an order, refunded and trashed ones left out.
	 *
	 * @param int $order_id  Order id.
	 * @param int $vendor_id Vendor user id.
	 *
	 * @return array[] Rows with `ID`, `total_commission`, `withdraw_status` and `is_auto_withdrawal`.
	 */
	protected function find_commissions( int $order_id, int $vendor_id ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, total_commission, withdraw_status, is_auto_withdrawal FROM `{$wpdb->prefix}wcfm_marketplace_orders`
				WHERE order_id = %d AND vendor_id = %d AND is_refunded = 0 AND is_trashed = 0 ORDER BY ID ASC",
				$order_id,
				$vendor_id
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Every commission row WCFM has of the order, refunded and trashed ones included.
	 *
	 * @param int $order_id Order id.
	 *
	 * @return int[]
	 */
	protected function get_commission_ids( int $order_id ): array {
		global $wpdb;

		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM `{$wpdb->prefix}wcfm_marketplace_orders` WHERE order_id = %d", $order_id ) ) );
	}

	/**
	 * Withdrawals WCFM has of a vendor for the order alone.
	 *
	 * @param int $order_id  Order id.
	 * @param int $vendor_id Vendor user id.
	 *
	 * @return array[] Rows with `ID`, `commission_ids`, `withdraw_amount` and `withdraw_status`.
	 */
	protected function get_withdrawals( int $order_id, int $vendor_id ): array {
		global $wpdb;

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, commission_ids, withdraw_amount, withdraw_status FROM `{$wpdb->prefix}wcfm_marketplace_withdraw_request`
				WHERE order_ids = %s AND vendor_id = %d ORDER BY ID ASC",
				(string) $order_id,
				$vendor_id
			),
			ARRAY_A
		);
	}

	/**
	 * Say in a withdrawal which commissions it paid.
	 *
	 * @param int   $withdrawal_id Withdrawal id.
	 * @param int[] $rows          Commission row ids.
	 */
	protected function link_commissions( int $withdrawal_id, array $rows ): void {
		global $wpdb;

		$wpdb->update(
			"{$wpdb->prefix}wcfm_marketplace_withdraw_request",
			array(
				'commission_ids' => implode( ',', $rows ),
				'withdraw_note'  => __( 'PagBank', 'pagbank-for-woocommerce' ),
			),
			array( 'ID' => $withdrawal_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Give what the repair wrote the dates of the renewal, since WCFM counts it as a sale of today.
	 *
	 * @param WC_Order $order       Renewal.
	 * @param int[]    $withdrawals Withdrawals the repair created.
	 */
	protected function backdate( WC_Order $order, array $withdrawals ): void {
		global $wpdb;

		$date_paid = $order->get_date_paid();
		$paid      = $date_paid->date( 'Y-m-d H:i:s' );
		$sold      = ( $order->get_date_created() ?? $date_paid )->date( 'Y-m-d H:i:s' );
		$ledger    = "{$wpdb->prefix}wcfm_marketplace_vendor_ledger";

		$wpdb->update(
			"{$wpdb->prefix}wcfm_marketplace_orders",
			array(
				'created'              => $sold,
				'commission_paid_date' => $paid,
			),
			array( 'order_id' => $order->get_id() )
		);

		foreach ( $this->get_commission_ids( $order->get_id() ) as $commission_id ) {
			$wpdb->update(
				$ledger,
				array(
					'created'               => $sold,
					'reference_update_date' => $paid,
				),
				array(
					'reference_id' => $commission_id,
					'reference'    => 'order',
				)
			);
		}

		foreach ( $withdrawals as $withdrawal_id ) {
			$wpdb->update(
				"{$wpdb->prefix}wcfm_marketplace_withdraw_request",
				array(
					'created'            => $paid,
					'withdraw_paid_date' => $paid,
				),
				array( 'ID' => $withdrawal_id )
			);
			$wpdb->update(
				$ledger,
				array(
					'created'               => $paid,
					'reference_update_date' => $paid,
				),
				array(
					'reference_id' => $withdrawal_id,
					'reference'    => 'withdraw',
				)
			);
		}
	}

	/**
	 * Whether WCFM no longer has the withdrawals recorded for the order.
	 *
	 * @param WC_Order $order Order.
	 */
	private function has_lost_withdrawals( WC_Order $order ): bool {
		$recorded = $order->get_meta( self::WITHDRAWALS_META );

		return is_array( $recorded ) && ! empty( $recorded ) && ! $this->has_withdrawals( $order->get_id() );
	}

	/**
	 * Whether WCFM has a withdrawal of the order.
	 *
	 * @param int $order_id Order id.
	 */
	protected function has_withdrawals( int $order_id ): bool {
		global $wpdb;

		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM `{$wpdb->prefix}wcfm_marketplace_withdraw_request` WHERE order_ids = %s LIMIT 1", (string) $order_id ) );
	}

	/**
	 * Point the withdrawal's ledger line at PagBank.
	 *
	 * WCFM words every split-pay withdrawal as a Stripe one.
	 *
	 * @param int      $withdrawal_id Withdrawal id.
	 * @param WC_Order $order         Order.
	 */
	protected function describe_withdrawal_in_ledger( int $withdrawal_id, WC_Order $order ): void {
		global $wpdb;

		$wpdb->update(
			"{$wpdb->prefix}wcfm_marketplace_vendor_ledger",
			array(
				/* translators: %s: order number. */
				'reference_details' => sprintf( __( 'Paid directly by PagBank for order #%s.', 'pagbank-for-woocommerce' ), '<b>' . $order->get_order_number() . '</b>' ),
			),
			array(
				'reference_id' => $withdrawal_id,
				'reference'    => 'withdraw',
			),
			array( '%s' ),
			array( '%d', '%s' )
		);
	}

	/**
	 * Record one vendor's payout.
	 *
	 * @param WC_Order $order     Paid order.
	 * @param int      $vendor_id Vendor user id.
	 * @param int      $paid      Amount PagBank sent the vendor, in cents.
	 *
	 * @return int|null Withdrawal id, 0 when there is nothing to record, null when WCFM has no commission rows yet.
	 */
	private function record_vendor_payout( WC_Order $order, int $vendor_id, int $paid ): ?int {
		$all_rows = $this->find_commissions( $order->get_id(), $vendor_id );

		if ( empty( $all_rows ) ) {
			return null;
		}

		$rows = array_filter( $all_rows, array( $this, 'is_payable_row' ) );

		if ( empty( $rows ) ) {
			return 0;
		}

		// WCFM settles a commission row whole. Left pending, a row the split covered in part
		// would be withdrawn in full, so every row is settled and any shortfall reported.
		$shortfall = array_sum( array_map( array( $this, 'row_cents' ), $rows ) ) - $paid;

		if ( $shortfall > count( $rows ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: vendor user id, 2: amount. */
					__( 'PagBank: vendor %1$d received %2$s less through the split than their WCFM commission. Pay the difference outside PagBank.', 'pagbank-for-woocommerce' ),
					$vendor_id,
					Helpers::format_money( $shortfall / 100 )
				)
			);
		}

		return $this->create_withdrawal( $order, $vendor_id, array_map( 'intval', array_column( $rows, 'ID' ) ), $paid );
	}

	/**
	 * Create the completed withdrawal that stands for the PagBank payout.
	 *
	 * @param WC_Order $order     Paid order.
	 * @param int      $vendor_id Vendor user id.
	 * @param int[]    $covered   Commission row ids the payout settles.
	 * @param int      $paid      Amount PagBank sent the vendor, in cents.
	 *
	 * @return int Withdrawal id.
	 */
	private function create_withdrawal( WC_Order $order, int $vendor_id, array $covered, int $paid ): int {
		$wcfm   = $this->wcfm();
		$amount = number_format( $paid / 100, 2, '.', '' );

		// The `by_split_pay` mode is the one WCFM labels as such on its withdrawal screens.
		$withdrawal_id = (int) $wcfm->wcfmmp_withdraw->wcfmmp_withdrawal_processed(
			$vendor_id,
			$order->get_id(),
			implode( ',', $covered ),
			$order->get_payment_method(),
			$amount,
			$amount,
			0,
			'pending',
			'by_split_pay',
			0
		);

		$wcfm->wcfmmp_withdraw->wcfmmp_withdraw_status_update_by_withdrawal( $withdrawal_id, 'completed', __( 'PagBank', 'pagbank-for-woocommerce' ) );
		$this->describe_withdrawal( $wcfm, $withdrawal_id, $order, $amount );

		do_action( 'wcfmmp_withdrawal_request_approved', $withdrawal_id );

		return $withdrawal_id;
	}

	/**
	 * Say in WCFM what the withdrawal is.
	 *
	 * @param object   $wcfm          WCFM Marketplace.
	 * @param int      $withdrawal_id Withdrawal id.
	 * @param WC_Order $order         Order.
	 * @param string   $amount        Amount PagBank sent the vendor.
	 */
	private function describe_withdrawal( object $wcfm, int $withdrawal_id, WC_Order $order, string $amount ): void {
		$wcfm->wcfmmp_withdraw->wcfmmp_update_withdrawal_meta( $withdrawal_id, 'withdraw_amount', $amount );
		$wcfm->wcfmmp_withdraw->wcfmmp_update_withdrawal_meta( $withdrawal_id, 'currency', $order->get_currency() );
		$wcfm->wcfmmp_withdraw->wcfmmp_update_withdrawal_meta( $withdrawal_id, 'transaction_id', (string) $order->get_meta( '_pagbank_charge_id' ) );

		$this->describe_withdrawal_in_ledger( $withdrawal_id, $order );
	}


	/**
	 * Commission of a row in cents.
	 *
	 * @param array $row Commission row.
	 */
	private function row_cents( array $row ): int {
		return SplitPayment::to_cents( (float) ( $row['total_commission'] ?? 0 ) );
	}

	/**
	 * Whether WCFM still owes the commission row to the vendor.
	 *
	 * Rows WCFM settles through the order's payment method (auto withdrawal) are left
	 * to it, or the vendor would be paid twice.
	 *
	 * @param array $row Commission row.
	 */
	private function is_payable_row( array $row ): bool {
		return 'pending' === ( $row['withdraw_status'] ?? '' ) && empty( $row['is_auto_withdrawal'] );
	}

	/**
	 * Let the payouts be recorded again later.
	 *
	 * @param WC_Order $order Order.
	 */
	private function allow_payouts_retry( WC_Order $order ): void {
		$order->delete_meta_data( self::PAYOUTS_RECORDED_META );
		$order->save_meta_data();
	}

	/**
	 * Render the vendor settings template.
	 *
	 * @param int  $user_id    Vendor user id.
	 * @param bool $standalone Whether to draw the collapsible section around the field.
	 */
	private function render_settings( int $user_id, bool $standalone ): void {
		$connect_available = $this->vendor_connect()->is_available( $user_id );

		if ( $connect_available ) {
			$this->vendor_connect()->enqueue_script();
		}

		wc_get_template(
			'my-account/legacy/wcfm-payment-settings.php',
			array(
				'user_id'           => $user_id,
				'account_id'        => $this->get_vendor_account_id( $user_id ),
				'standalone'        => $standalone,
				'connect_available' => $connect_available,
			),
			'woocommerce/pagbank/',
			PAGBANK_WOOCOMMERCE_TEMPLATES_PATH
		);
	}
}
