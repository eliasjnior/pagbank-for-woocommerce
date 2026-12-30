<?php
/**
 * WCFM Marketplace integration.
 *
 * @package PagBank_WooCommerce\Marketplace
 */

namespace PagBank_WooCommerce\Marketplace;

use PagBank_WooCommerce\Presentation\Helpers;
use WC_Order;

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
		add_action( 'woocommerce_order_refunded', array( $this, 'note_split_refund' ), 10, 2 );
		// Before WCFM, which writes the commission rows of the renewal at 20.
		add_filter( 'wcs_renewal_order_created', array( $this, 'forget_copied_processed_flag' ), 5 );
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
	 * Let WCFM write the commissions of a subscription renewal.
	 *
	 * WooCommerce Subscriptions copies WCFM's processed flag of the first order to every renewal.
	 * WCFM clears it on another instance of the order, then skips this one as already processed.
	 *
	 * @param mixed $renewal_order Renewal order (WC_Order).
	 *
	 * @return mixed The same value.
	 */
	public function forget_copied_processed_flag( $renewal_order = null ) {
		if ( $renewal_order instanceof WC_Order ) {
			$renewal_order->delete_meta_data( '_wcfmmp_order_processed' );
		}

		return $renewal_order;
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

		if ( ! empty( $payouts ) || ! $this->is_legacy_split_order( $order ) ) {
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
		$this->maybe_record_vendor_payouts( $order_id );
	}

	/**
	 * Say on the order who PagBank debited for a refund.
	 *
	 * PagBank takes a refund from every receiver of the split in proportion to what
	 * each one received and gives no way to pick one, so the refund cannot be charged
	 * to a single vendor. WCFM never claws back a commission it marked as paid, so
	 * nothing is debited twice.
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

		if ( ! is_object( $refund ) || ! method_exists( $refund, 'get_refunded_payment' ) || ! $refund->get_refunded_payment() ) {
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
		$wcfm->wcfmmp_withdraw->wcfmmp_update_withdrawal_meta( $withdrawal_id, 'withdraw_amount', $amount );
		$wcfm->wcfmmp_withdraw->wcfmmp_update_withdrawal_meta( $withdrawal_id, 'currency', $order->get_currency() );
		$wcfm->wcfmmp_withdraw->wcfmmp_update_withdrawal_meta( $withdrawal_id, 'transaction_id', (string) $order->get_meta( '_pagbank_charge_id' ) );

		$this->describe_withdrawal_in_ledger( $withdrawal_id, $order );

		do_action( 'wcfmmp_withdrawal_request_approved', $withdrawal_id );

		return $withdrawal_id;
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
