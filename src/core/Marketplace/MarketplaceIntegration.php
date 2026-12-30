<?php
/**
 * Shared behaviour of the marketplace split integrations.
 *
 * @package PagBank_WooCommerce\Marketplace
 */

namespace PagBank_WooCommerce\Marketplace;

use Exception;
use PagBank_WooCommerce\Gateways\BoletoPaymentGateway;
use PagBank_WooCommerce\Gateways\CreditCardPaymentGateway;
use PagBank_WooCommerce\Gateways\PixPaymentGateway;
use PagBank_WooCommerce\Presentation\ChargeRefund;
use PagBank_WooCommerce\Presentation\Helpers;
use WC_Order;
use WC_Order_Item_Product;
use WC_Order_Refund;
use WC_Product;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Splits PagBank charges between the store and its vendors.
 *
 * Subclasses only answer marketplace questions: who sells a product, how much a
 * vendor earns on an order, and how to record that PagBank already paid them.
 */
abstract class MarketplaceIntegration {

	/**
	 * User meta holding the vendor's PagBank account id, shared by every marketplace.
	 */
	public const ACCOUNT_ID_META = 'pagbank_account_id';

	/**
	 * Order meta with what was sent to PagBank: vendor => account and cents.
	 */
	public const SPLIT_META = '_pagbank_split';

	/**
	 * Order meta with the PagBank split id (`SPLI_...`).
	 */
	public const SPLIT_ID_META = '_pagbank_split_id';

	/**
	 * Order meta set once the marketplace ledger recorded the vendor payouts.
	 */
	public const PAYOUTS_RECORDED_META = '_pagbank_split_payouts_recorded';

	/**
	 * Order meta set once the payouts note was added; ledger writes may be retried.
	 */
	public const PAYOUTS_NOTED_META = '_pagbank_split_payouts_noted';

	/**
	 * Gateways whose charges PagBank documents as splittable.
	 */
	public const SPLIT_GATEWAYS = array( 'pagbank_credit_card', 'pagbank_pix', 'pagbank_boleto' );

	/**
	 * Action Scheduler hook that books the payouts another request kept locked.
	 */
	public const PAYOUTS_RETRY_HOOK = 'pagbank_woocommerce_retry_vendor_payouts';

	/**
	 * Fills vendor account ids from a PagBank login.
	 */
	private ?VendorConnect $vendor_connect = null;

	/**
	 * Register the hooks shared by every marketplace.
	 */
	protected function register_hooks(): void {
		add_filter( 'pagbank_card_payment_data', array( $this, 'filter_card_payment_data' ), 10, 3 );
		add_filter( 'pagbank_pix_payment_data', array( $this, 'filter_payment_data' ), 10, 3 );
		add_filter( 'pagbank_boleto_payment_data', array( $this, 'filter_payment_data' ), 10, 3 );

		$unsplittable_hooks = array(
			'pagbank_google_pay_payment_data',
			'pagbank_apple_pay_payment_data',
			'pagbank_pay_with_pagbank_payment_data',
			'pagbank_checkout_data',
		);

		foreach ( $unsplittable_hooks as $hook ) {
			add_filter( $hook, array( $this, 'refuse_unsplittable_payment_data' ), 10, 2 );
		}

		add_action( 'pagbank_order_created', array( $this, 'save_split_id' ), 10, 2 );
		add_action( 'pagbank_order_created', array( $this, 'reopen_vendor_payouts' ) );
		add_action( 'pagbank_order_charge_replaced', array( $this, 'handle_charge_replaced' ), 10, 2 );
		add_filter( 'woocommerce_is_purchasable', array( $this, 'filter_is_purchasable' ), 10, 2 );
		add_filter( 'woocommerce_available_payment_gateways', array( $this, 'filter_available_payment_gateways' ) );
		add_action( 'woocommerce_payment_complete', array( $this, 'maybe_record_vendor_payouts' ) );
		add_action( 'woocommerce_order_status_processing', array( $this, 'maybe_record_vendor_payouts' ) );
		add_action( 'woocommerce_order_status_completed', array( $this, 'maybe_record_vendor_payouts' ) );
		add_action( self::PAYOUTS_RETRY_HOOK, array( $this, 'maybe_record_vendor_payouts' ) );

		$this->vendor_connect()->register_hooks();

		( new SplitRefund( $this ) )->register_hooks();

		( new SplitFeeGate( $this ) )->register_hooks();
	}

	/**
	 * Vendor account id capture through a PagBank login.
	 */
	public function vendor_connect(): VendorConnect {
		if ( null === $this->vendor_connect ) {
			$this->vendor_connect = new VendorConnect( $this );
		}

		return $this->vendor_connect;
	}

	/**
	 * Vendor (user id) selling the product, or 0 when the store sells it.
	 *
	 * @param int $product_id Product or variation id.
	 */
	abstract public function get_product_vendor_id( int $product_id ): int;

	/**
	 * What each vendor earns on the order, in currency units.
	 *
	 * Must already exclude the marketplace commission and include whatever the
	 * marketplace pays the vendor (shipping, tax) under its own settings.
	 *
	 * @param WC_Order $order Order being paid.
	 *
	 * @return array<int, float> Earnings per vendor id.
	 */
	abstract public function get_vendor_earnings( WC_Order $order ): array;

	/**
	 * Record in the marketplace ledger that PagBank paid the vendors directly.
	 *
	 * Called once per order, after the payment is confirmed.
	 *
	 * @param WC_Order $order   Paid order.
	 * @param array    $payouts Per vendor id: `account` and `amount` in cents.
	 */
	abstract protected function record_vendor_payouts( WC_Order $order, array $payouts ): void;

	/**
	 * How much of what each vendor sold a refund returns, in cents: `part` of the `whole`, and whether it `is_last`.
	 *
	 * @param WC_Order        $root   Order the buyer paid.
	 * @param WC_Order        $order  Order being refunded: that one or a sub-order.
	 * @param WC_Order_Refund $refund Refund in progress.
	 * @param int             $cents  Amount being refunded.
	 *
	 * @return array<int, array{part: int, whole: int, is_last: bool}>|null Vendors left out are not debited. Null when the
	 *                                                                      refund does not tell what it returns.
	 */
	abstract public function get_refund_parts( WC_Order $root, WC_Order $order, WC_Order_Refund $refund, int $cents ): ?array;

	/**
	 * Cents of the current charge that PagBank already refunded through WooCommerce.
	 *
	 * @param WC_Order $root Order the buyer paid.
	 */
	public function get_refunded_cents( WC_Order $root ): int {
		return max( 0, self::sum_refunds( $root->get_refunds() ) - (int) $root->get_meta( ChargeRefund::REFUNDED_BEFORE_META ) );
	}

	/**
	 * Add up the refunds a gateway made.
	 *
	 * @param array $refunds Refunds.
	 */
	protected static function sum_refunds( array $refunds ): int {
		$cents = 0;

		foreach ( $refunds as $refund ) {
			$cents += $refund->get_refunded_payment() ? SplitPayment::to_cents( (float) $refund->get_amount() ) : 0;
		}

		return $cents;
	}

	/**
	 * Whether the user is one of the marketplace's vendors.
	 *
	 * @param int $user_id User id.
	 */
	abstract public function is_vendor( int $user_id ): bool;

	/**
	 * Read a vendor's PagBank account id.
	 *
	 * @param int $vendor_id Vendor user id.
	 */
	public function get_vendor_account_id( int $vendor_id ): string {
		$account_id = SplitPayment::normalize_account_id( (string) get_user_meta( $vendor_id, self::ACCOUNT_ID_META, true ) );

		return SplitPayment::is_valid_account_id( $account_id ) ? $account_id : '';
	}

	/**
	 * Save a vendor's PagBank account id, rejecting anything that is not one.
	 *
	 * @param int    $vendor_id  Vendor user id.
	 * @param string $account_id Account id as typed; empty clears it.
	 *
	 * @return bool False when the value is not a valid account id.
	 */
	public function save_vendor_account_id( int $vendor_id, string $account_id ): bool {
		$account_id = SplitPayment::normalize_account_id( $account_id );

		if ( '' === $account_id ) {
			delete_user_meta( $vendor_id, self::ACCOUNT_ID_META );

			return true;
		}

		if ( ! SplitPayment::is_valid_account_id( $account_id ) ) {
			return false;
		}

		update_user_meta( $vendor_id, self::ACCOUNT_ID_META, $account_id );

		return true;
	}

	/**
	 * Message shown to whoever typed an invalid account id.
	 */
	public static function invalid_account_id_message(): string {
		return __(
			'The PagBank account identifier is invalid. It starts with ACCO_ and is shown in PagBank under Venda online > Integrações > Identificador para Marketplace.',
			'pagbank-for-woocommerce'
		);
	}

	/**
	 * Hide products of vendors that cannot receive their share.
	 *
	 * @param bool       $is_purchasable Whether the product is purchasable.
	 * @param WC_Product $product        Product.
	 */
	public function filter_is_purchasable( bool $is_purchasable, WC_Product $product ): bool {
		if ( ! $is_purchasable ) {
			return false;
		}

		$vendor_id = $this->get_product_vendor_id( $product->get_parent_id() ? $product->get_parent_id() : $product->get_id() );

		return 0 === $vendor_id || '' !== $this->get_vendor_account_id( $vendor_id );
	}

	/**
	 * Offer only the splittable PagBank gateways when vendors take part.
	 *
	 * @param array $gateways Available gateways by id.
	 */
	public function filter_available_payment_gateways( array $gateways ): array {
		if ( ! $this->current_purchase_has_vendor_items() ) {
			return $gateways;
		}

		foreach ( array_keys( $gateways ) as $gateway_id ) {
			if ( 0 === strpos( (string) $gateway_id, 'pagbank_' ) && ! in_array( $gateway_id, self::SPLIT_GATEWAYS, true ) ) {
				unset( $gateways[ $gateway_id ] );
			}
		}

		return $gateways;
	}

	/**
	 * Add the split to a card charge. Debit cards cannot be split.
	 *
	 * @param array                    $data    Order request.
	 * @param WC_Order                 $order   Order.
	 * @param CreditCardPaymentGateway $gateway Card gateway.
	 *
	 * @throws Exception When the order needs a split this charge cannot carry.
	 */
	public function filter_card_payment_data( array $data, WC_Order $order, CreditCardPaymentGateway $gateway ): array {
		if ( 'CREDIT_CARD' !== $gateway->card_type ) {
			return $this->refuse_unsplittable_payment_data( $data, $order );
		}

		return $this->filter_payment_data( $data, $order, $gateway );
	}

	/**
	 * Add the split to a Pix, boleto or credit card charge.
	 *
	 * @param array                                                           $data    Order request.
	 * @param WC_Order                                                        $order   Order.
	 * @param CreditCardPaymentGateway|PixPaymentGateway|BoletoPaymentGateway $gateway Gateway.
	 *
	 * @throws Exception When a vendor cannot receive their share.
	 */
	public function filter_payment_data( array $data, WC_Order $order, object $gateway ): array {
		$order->delete_meta_data( self::SPLIT_META );

		$charge_amount = (int) ( $data['charges'][0]['amount']['value'] ?? 0 );
		$connect_data  = $gateway->connect->get_data();
		$primary       = (string) ( $connect_data['account_id'] ?? '' );
		$plan          = $charge_amount > 0 && '' !== $primary ? $this->plan_split( $order, $charge_amount, $primary ) : null;

		if ( null === $plan ) {
			$order->save_meta_data();

			return $data;
		}

		$data['charges'][0]['splits'] = $plan['splits'];

		$order->update_meta_data( self::SPLIT_META, $plan['payouts'] );
		$order->save_meta_data();

		return $data;
	}

	/**
	 * Refuse a gateway PagBank cannot split when the order has vendor items.
	 *
	 * Gateways are already hidden at checkout; this covers a cart that changed after
	 * the Blocks checkout loaded and orders paid from "Pay for order".
	 *
	 * @param array    $data  Request data.
	 * @param WC_Order $order Order.
	 *
	 * @throws Exception When the order has vendor items.
	 */
	public function refuse_unsplittable_payment_data( array $data, WC_Order $order ): array {
		if ( $this->order_has_vendor_items( $order ) ) {
			// phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
			throw new Exception( esc_html__( 'This payment method is not available for products sold by partner vendors. Choose credit card, Pix or boleto.', 'pagbank-for-woocommerce' ) );
		}

		return $data;
	}

	/**
	 * Work out who receives what on the order.
	 *
	 * @param WC_Order $order              Order.
	 * @param int      $charge_amount      Charge amount in cents.
	 * @param string   $primary_account_id Store PagBank account id.
	 *
	 * @return array|null `splits` for PagBank and `payouts` per vendor, or null without a split.
	 *
	 * @throws Exception When a vendor has no account and the buyer is at the checkout.
	 */
	public function plan_split( WC_Order $order, int $charge_amount, string $primary_account_id ): ?array {
		$accounts = array();
		$shares   = array();
		$skipped  = array();

		foreach ( $this->get_vendor_earnings( $order ) as $vendor_id => $earning ) {
			$vendor_id = (int) $vendor_id;
			$cents     = SplitPayment::to_cents( (float) $earning );

			if ( $cents <= 0 ) {
				continue;
			}

			$account_id = $this->get_vendor_account_id( $vendor_id );

			if ( '' === $account_id ) {
				$skipped[] = $vendor_id;
				continue;
			}

			// The store's own account keeps the money; the ledger still owes the vendor.
			if ( $account_id === $primary_account_id ) {
				continue;
			}

			$accounts[ $vendor_id ] = $account_id;
			$shares[ $vendor_id ]   = $cents;
		}

		if ( ! empty( $skipped ) ) {
			$this->handle_vendors_without_account( $order, $skipped );
		}

		$fitted = SplitPayment::fit( $shares, $charge_amount );

		if ( $fitted !== $shares ) {
			// phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
			$order->add_order_note( __( 'PagBank: the vendor commissions exceeded the charge amount and were reduced in the split.', 'pagbank-for-woocommerce' ) );
		}

		$by_account = array();
		$payouts    = array();

		foreach ( $fitted as $vendor_id => $cents ) {
			$account_id = $accounts[ $vendor_id ];

			$by_account[ $account_id ] = ( $by_account[ $account_id ] ?? 0 ) + $cents;
			$payouts[ $vendor_id ]     = array(
				'account' => $account_id,
				'amount'  => $cents,
			);
		}

		$splits = SplitPayment::build( $primary_account_id, $charge_amount, $by_account );

		if ( null === $splits ) {
			return null;
		}

		return array(
			'splits'  => $splits,
			'payouts' => $payouts,
		);
	}

	/**
	 * Keep the split id PagBank returned, so the split can be looked up later.
	 *
	 * @param WC_Order $order    Order.
	 * @param array    $response Order response.
	 */
	public function save_split_id( WC_Order $order, array $response ): void {
		if ( ! $order->get_meta( self::SPLIT_META ) ) {
			return;
		}

		$split_id = SplitPayment::find_split_id( is_array( $response['charges'][0] ?? null ) ? $response['charges'][0] : array() );

		if ( null === $split_id ) {
			// The one stored is of an earlier charge.
			$order->delete_meta_data( self::SPLIT_ID_META );
		} else {
			$order->update_meta_data( self::SPLIT_ID_META, $split_id );
		}

		$order->save_meta_data();
	}

	/**
	 * Follow the order to a charge only the webhook told about, which the gateways did not announce.
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $charge Charge that pays the order.
	 */
	public function handle_charge_replaced( WC_Order $order, array $charge ): void {
		$this->save_split_id( $order, array( 'charges' => array( $charge ) ) );
		$this->reopen_vendor_payouts( $order );
	}

	/**
	 * Let the payouts of a new split charge be recorded on an order that was paid before.
	 *
	 * The gateways only announce charges PagBank did not decline, so a declined attempt
	 * leaves the history of the previous charge alone.
	 *
	 * @param WC_Order $order Order.
	 */
	public function reopen_vendor_payouts( WC_Order $order ): void {
		if ( ! $order->get_meta( self::SPLIT_META ) ) {
			return;
		}

		$order_id = $order->get_id();

		// A webhook of the new charge must not see the flags and the ledger half reset.
		$locked = $this->lock_payouts( $order_id );

		try {
			$order = Helpers::get_fresh_order( $order_id );

			if ( null === $order || ! $this->forget_previous_payouts( $order ) ) {
				return;
			}

			$order->delete_meta_data( self::PAYOUTS_RECORDED_META );
			$order->delete_meta_data( self::PAYOUTS_NOTED_META );
			$order->save_meta_data();
		} finally {
			if ( $locked ) {
				$this->unlock_payouts( $order_id );
			}
		}
	}

	/**
	 * Drop what was recorded for the previous charge of the order. The caller saves the meta.
	 *
	 * @param WC_Order $order Order with a new split charge.
	 *
	 * @return bool False when the payouts of the previous charge still stand.
	 */
	abstract protected function forget_previous_payouts( WC_Order $order ): bool;

	/**
	 * Write the commissions the marketplace lost of a paid order, before its payouts are booked.
	 *
	 * @param WC_Order $order Paid order.
	 *
	 * @return WC_Order|null The order as it is afterwards.
	 */
	protected function restore_commissions( WC_Order $order ): ?WC_Order {
		return $order;
	}

	/**
	 * Record the vendor payouts once the split order is paid.
	 *
	 * @param int $order_id Order id.
	 */
	public function maybe_record_vendor_payouts( int $order_id ): void {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order || ! $order->is_paid() || ! in_array( $order->get_payment_method(), self::SPLIT_GATEWAYS, true ) ) {
			return;
		}

		// The webhook and the synchronous card flow can confirm the same payment at once.
		if ( ! $this->lock_payouts( $order_id ) ) {
			$this->retry_later( self::PAYOUTS_RETRY_HOOK, array( $order_id ) );

			return;
		}

		try {
			// Re-read under the lock: the request that held it may have just set the flags.
			$order   = Helpers::get_fresh_order( $order_id );
			$order   = null !== $order ? $this->restore_commissions( $order ) : null;
			$payouts = null !== $order ? $this->get_order_payouts( $order ) : array();

			if ( empty( $payouts ) || $order->get_meta( self::PAYOUTS_RECORDED_META ) ) {
				return;
			}

			$first_attempt = ! $order->get_meta( self::PAYOUTS_NOTED_META );

			// Flag first: the ledger write fires hooks that may land here again.
			$order->update_meta_data( self::PAYOUTS_RECORDED_META, time() );
			$order->update_meta_data( self::PAYOUTS_NOTED_META, time() );
			$order->save_meta_data();

			if ( $first_attempt ) {
				$this->add_payouts_note( $order, $payouts );
			}

			$this->record_vendor_payouts( $order, $payouts );
		} finally {
			$this->unlock_payouts( $order_id );
		}
	}

	/**
	 * What PagBank paid each vendor on the order: vendor id => `account` and `amount` in cents.
	 *
	 * @param WC_Order $order Paid order.
	 */
	protected function get_order_payouts( WC_Order $order ): array {
		$payouts = $order->get_meta( self::SPLIT_META );

		return is_array( $payouts ) ? $payouts : array();
	}

	/**
	 * Take a database lock for the order's payouts.
	 *
	 * @param int $order_id Order id.
	 *
	 * @return bool False when another request kept it past the timeout.
	 */
	protected function lock_payouts( int $order_id ): bool {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return true;
		}

		return '0' !== $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 15)', $this->payouts_lock_name( $order_id ) ) );
	}

	/**
	 * Release the lock taken by lock_payouts().
	 *
	 * @param int $order_id Order id.
	 */
	protected function unlock_payouts( int $order_id ): void {
		global $wpdb;

		if ( $wpdb instanceof \wpdb ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->payouts_lock_name( $order_id ) ) );
		}
	}

	/**
	 * Try again in the background what the lock did not let through, or the vendor's balance would stay wrong.
	 *
	 * There is no limit of retries: the lock ends with the request that holds it.
	 *
	 * @param string $hook Action Scheduler hook.
	 * @param array  $args Arguments of the hook.
	 */
	protected function retry_later( string $hook, array $args ): void {
		as_schedule_single_action( time() + MINUTE_IN_SECONDS, $hook, $args, 'pagbank-for-woocommerce' );
	}

	/**
	 * Lock name, scoped to the site's tables so sites sharing a server don't collide.
	 *
	 * @param int $order_id Order id.
	 */
	private function payouts_lock_name( int $order_id ): string {
		global $wpdb;

		return $wpdb->prefix . 'pagbank_payouts_' . $order_id;
	}

	/**
	 * Tell the admin what each vendor received through the split.
	 *
	 * @param WC_Order $order   Paid order.
	 * @param array    $payouts Per vendor id: `account` and `amount` in cents.
	 */
	private function add_payouts_note( WC_Order $order, array $payouts ): void {
		$lines = array();

		foreach ( $payouts as $vendor_id => $payout ) {
			$lines[] = sprintf(
				'%s (%s): %s',
				$this->get_vendor_label( (int) $vendor_id ),
				$payout['account'] ?? '',
				Helpers::format_money( ( (int) ( $payout['amount'] ?? 0 ) ) / 100 )
			);
		}

		$order->add_order_note(
			sprintf(
				/* translators: %s: one "vendor (account): amount" entry per line. */
				__( 'PagBank: the vendors received their share directly through the split.<br>%s', 'pagbank-for-woocommerce' ),
				implode( '<br>', array_map( 'esc_html', $lines ) )
			)
		);
	}

	/**
	 * Name to show for a vendor in order notes.
	 *
	 * @param int $vendor_id Vendor user id.
	 */
	public function get_vendor_label( int $vendor_id ): string {
		$user = get_userdata( $vendor_id );

		return $user ? sprintf( '%s #%d', $user->display_name, $vendor_id ) : sprintf( '#%d', $vendor_id );
	}

	/**
	 * Whether any line of the order is sold by a vendor.
	 *
	 * @param WC_Order $order Order.
	 */
	public function order_has_vendor_items( WC_Order $order ): bool {
		/**
		 * Line items.
		 *
		 * @var \WC_Order_Item_Product $item
		 */
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( $this->get_product_vendor_id( (int) $item->get_product_id() ) > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Refuse to charge without a vendor's share, unless no buyer is there to fix it.
	 *
	 * Renewals run on cron: failing them would suspend the subscription, so they go
	 * through without that vendor's share, which the marketplace keeps owing them.
	 *
	 * @param WC_Order $order      Order.
	 * @param int[]    $vendor_ids Vendors without a PagBank account.
	 *
	 * @throws Exception At the checkout.
	 */
	protected function handle_vendors_without_account( WC_Order $order, array $vendor_ids ): void {
		if ( function_exists( 'wcs_order_contains_renewal' ) && wcs_order_contains_renewal( $order ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: comma-separated vendor user ids. */
					__( 'PagBank: vendors %s have no PagBank account identifier and were left out of the split. Their share remains as balance in the marketplace.', 'pagbank-for-woocommerce' ),
					implode( ', ', $vendor_ids )
				)
			);

			return;
		}

		// phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
		throw new Exception( esc_html__( 'One of the vendors in your cart cannot receive payments through PagBank right now. Remove their products and try again.', 'pagbank-for-woocommerce' ) );
	}

	/**
	 * What each vendor would earn on a purchase that may have no order yet, or null when the marketplace cannot tell.
	 *
	 * Never more than the real earnings, or a method that works would be hidden.
	 *
	 * @param WC_Order $purchase Order being paid, or the cart as an order that is not saved.
	 *
	 * @return array<int, float>|null Earnings per vendor id.
	 */
	abstract public function estimate_vendor_earnings( WC_Order $purchase ): ?array;

	/**
	 * The order on the "Pay for order" page, or else the cart as an order that is not saved.
	 */
	public function get_current_purchase(): ?WC_Order {
		global $wp;

		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) && ! empty( $wp->query_vars['order-pay'] ) ) {
			$order = wc_get_order( absint( $wp->query_vars['order-pay'] ) );

			return $order instanceof WC_Order ? $order : null;
		}

		if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
			return null;
		}

		$purchase = new WC_Order();

		foreach ( WC()->cart->get_cart() as $cart_item ) {
			$item = new WC_Order_Item_Product();

			$item->set_product( $cart_item['data'] );
			$item->set_quantity( $cart_item['quantity'] );
			$item->set_subtotal( $cart_item['line_subtotal'] ?? 0 );
			$item->set_total( $cart_item['line_total'] ?? 0 );
			$purchase->add_item( $item );
		}

		$purchase->set_total( WC()->cart->get_total( 'edit' ) );

		return $purchase;
	}

	/**
	 * Whether the cart, or the order on the "Pay for order" page, has vendor items.
	 */
	protected function current_purchase_has_vendor_items(): bool {
		global $wp;

		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) && ! empty( $wp->query_vars['order-pay'] ) ) {
			$order = wc_get_order( absint( $wp->query_vars['order-pay'] ) );

			return $order instanceof WC_Order && $this->order_has_vendor_items( $order );
		}

		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return false;
		}

		foreach ( WC()->cart->get_cart() as $cart_item ) {
			if ( $this->get_product_vendor_id( (int) ( $cart_item['product_id'] ?? 0 ) ) > 0 ) {
				return true;
			}
		}

		return false;
	}
}
