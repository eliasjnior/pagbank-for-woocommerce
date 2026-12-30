<?php
/**
 * Refunds of split charges.
 *
 * @package PagBank_WooCommerce\Marketplace
 */

namespace PagBank_WooCommerce\Marketplace;

use PagBank_WooCommerce\Presentation\Helpers;
use WC_Order;
use WC_Order_Refund;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tells PagBank who to debit for a refund.
 *
 * Without receivers, PagBank debits all of them in proportion to what each one received, so the refund of
 * one vendor's product would also take money from the others.
 */
class SplitRefund {

	/**
	 * Meta with what PagBank was told to debit from each vendor, in cents: the sum of a charge on the order the
	 * buyer paid (`charge`, `refunded` and `vendors`), and vendor => cents on each refund.
	 */
	public const DEBITS_META = '_pagbank_split_debits';

	/**
	 * Marketplace of the site.
	 */
	private MarketplaceIntegration $marketplace;

	/**
	 * Vendor => cents of the refund in progress, by order id.
	 *
	 * @var array<int, array<int, int>>
	 */
	private array $in_progress = array();

	/**
	 * Constructor.
	 *
	 * @param MarketplaceIntegration $marketplace Marketplace of the site.
	 */
	public function __construct( MarketplaceIntegration $marketplace ) {
		$this->marketplace = $marketplace;
	}

	/**
	 * Register the hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'pagbank_refund_debits', array( $this, 'filter_debits' ), 10, 3 );
		add_action( 'pagbank_order_refund_made', array( $this, 'record' ), 10, 3 );
	}

	/**
	 * Cents to debit from each vendor account, the store paying the rest.
	 *
	 * @param array<string, int>|null $debits Debits so far.
	 * @param WC_Order                $order  Order being refunded: the one the buyer paid or a sub-order.
	 * @param int                     $cents  Amount being refunded.
	 *
	 * @return array<string, int>|WP_Error|null Null leaves it to PagBank, which debits everyone in proportion.
	 */
	public function filter_debits( ?array $debits, WC_Order $order, int $cents ) {
		unset( $this->in_progress[ $order->get_id() ] );

		$root    = $order->get_parent_id() ? wc_get_order( $order->get_parent_id() ) : $order;
		$payouts = $root instanceof WC_Order ? $root->get_meta( MarketplaceIntegration::SPLIT_META ) : array();

		if ( ! is_array( $payouts ) || empty( $payouts ) || ! in_array( $order->get_payment_method(), MarketplaceIntegration::SPLIT_GATEWAYS, true ) ) {
			return $debits;
		}

		$refund  = self::find_refund_in_progress( $order, $cents );
		$parts   = null !== $refund ? $this->marketplace->get_refund_parts( $root, $order, $refund, $cents ) : null;
		$charge  = (int) $root->get_meta( '_pagbank_charge_amount' );
		$charge  = $charge > 0 ? $charge : SplitPayment::to_cents( (float) $root->get_total() );
		$before  = $this->marketplace->get_refunded_cents( $root );
		$tracked = self::get_tracked( $root );

		if ( null === $parts && $before + $cents < $charge ) {
			return new WP_Error(
				'pagbank_split_refund_without_items',
				__( 'This order was split between vendors, and the total alone does not say who to debit. Enter the quantity or the amount of each refunded item. Nobody was debited.', 'pagbank-for-woocommerce' ) // phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
			);
		}

		$vendors = self::share(
			array_map( static fn( array $payout ): int => (int) $payout['amount'], $payouts ),
			$charge,
			$cents,
			$before,
			$tracked,
			$parts
		);

		if ( null === $vendors ) {
			return $debits;
		}

		$this->in_progress[ $order->get_id() ] = $vendors;

		$debits = array();

		foreach ( array_filter( $vendors ) as $vendor_id => $amount ) {
			$account_id            = (string) $payouts[ $vendor_id ]['account'];
			$debits[ $account_id ] = ( $debits[ $account_id ] ?? 0 ) + $amount;
		}

		return $debits;
	}

	/**
	 * Share a refund between the vendors.
	 *
	 * @param array<int, int>                                              $payouts Cents each vendor received.
	 * @param int                                                          $charge  Charge amount in cents.
	 * @param int                                                          $cents   Amount being refunded.
	 * @param int                                                          $before  Cents of the charge refunded before.
	 * @param array{refunded: int, vendors: array<int, int>}               $tracked The part of it that named who to debit.
	 * @param array<int, array{part: int, whole: int, is_last: bool}>|null $parts   How much of each vendor's sale is being
	 *                                                                              refunded. Null when nobody can tell.
	 *
	 * @return array<int, int>|null Cents by vendor, or null when PagBank's own proportion is the right one.
	 */
	public static function share( array $payouts, int $charge, int $cents, int $before, array $tracked, ?array $parts ): ?array {
		$is_tracked = $tracked['refunded'] > 0;
		$is_whole   = $before + $cents >= $charge;

		// PagBank refuses its own proportion once a refund of the charge named who to debit.
		if ( $charge <= 0 || ( $is_whole ? ! $is_tracked : null === $parts ) ) {
			return null;
		}

		$debits       = array();
		$proportional = true;

		foreach ( $payouts as $vendor_id => $payout ) {
			$done = ( $tracked['vendors'][ $vendor_id ] ?? 0 ) + intdiv( max( 0, $before - $tracked['refunded'] ) * $payout, $charge );
			$left = max( 0, $payout - $done );

			if ( $is_whole ) {
				$debit = $left;
			} else {
				$part  = $parts[ $vendor_id ] ?? null;
				$debit = null === $part || $part['whole'] <= 0 ? 0 : (int) round( $payout * $part['part'] / $part['whole'] );
				$debit = null !== $part && $part['is_last'] ? $left : min( $left, $debit );
			}

			$debits[ $vendor_id ] = $debit;
			$proportional         = $proportional && abs( $debit - intdiv( $cents * $payout, $charge ) ) <= 1;
		}

		if ( $proportional && ! $is_tracked ) {
			return null;
		}

		// A vendor can earn more than the customer paid for the product, when the store pays for the discount.
		return SplitPayment::fit( $debits, $cents + 1 );
	}

	/**
	 * Keep who was debited for a refund PagBank made.
	 *
	 * @param WC_Order   $order  Refunded order.
	 * @param int        $cents  Refunded amount.
	 * @param array|null $debits What PagBank was told to debit, null when it decided by itself.
	 */
	public function record( WC_Order $order, int $cents, ?array $debits ): void {
		$vendors = $this->in_progress[ $order->get_id() ] ?? null;

		unset( $this->in_progress[ $order->get_id() ] );

		$root = null === $debits || null === $vendors ? null : Helpers::get_fresh_order( $order->get_parent_id() ? $order->get_parent_id() : $order->get_id() );

		if ( null === $root ) {
			return;
		}

		$tracked              = self::get_tracked( $root );
		$tracked['refunded'] += $cents;

		foreach ( $vendors as $vendor_id => $amount ) {
			$tracked['vendors'][ $vendor_id ] = ( $tracked['vendors'][ $vendor_id ] ?? 0 ) + $amount;
		}

		$root->update_meta_data( self::DEBITS_META, $tracked );
		$root->save_meta_data();

		$refund = self::find_refund_in_progress( $order, $cents );

		if ( null !== $refund ) {
			$refund->update_meta_data( self::DEBITS_META, $vendors );
			$refund->save_meta_data();
		}

		$order->add_order_note( $this->describe( $vendors, $cents ) );
	}

	/**
	 * What a refund debited from each vendor, or null when PagBank debited everyone in proportion.
	 *
	 * @param object $refund Refund.
	 *
	 * @return array<int, int>|null
	 */
	public static function get_debits( object $refund ): ?array {
		$debits = $refund->get_meta( self::DEBITS_META );

		return is_array( $debits ) ? $debits : null;
	}

	/**
	 * Say who was debited.
	 *
	 * @param array<int, int> $vendors Cents by vendor.
	 * @param int             $cents   Refunded amount.
	 */
	private function describe( array $vendors, int $cents ): string {
		$lines = array();

		foreach ( array_filter( $vendors ) as $vendor_id => $amount ) {
			$lines[] = sprintf( '%s: %s', $this->marketplace->get_vendor_label( (int) $vendor_id ), Helpers::format_money( $amount / 100 ) );
		}

		/* translators: %s: amount debited from the store. */
		$lines[] = sprintf( __( 'Store: %s', 'pagbank-for-woocommerce' ), Helpers::format_money( ( $cents - array_sum( $vendors ) ) / 100 ) );

		return __( 'PagBank: who the refund was debited from.', 'pagbank-for-woocommerce' ) . '<br>' . implode( '<br>', array_map( 'esc_html', $lines ) );
	}

	/**
	 * What the refunds of the current charge that named who to debit add up to.
	 *
	 * @param WC_Order $root Order the buyer paid.
	 *
	 * @return array{charge: string, refunded: int, vendors: array<int, int>}
	 */
	private static function get_tracked( WC_Order $root ): array {
		$charge_id = (string) $root->get_meta( '_pagbank_charge_id' );
		$tracked   = $root->get_meta( self::DEBITS_META );

		if ( is_array( $tracked ) && ( $tracked['charge'] ?? null ) === $charge_id ) {
			return $tracked;
		}

		return array(
			'charge'   => $charge_id,
			'refunded' => 0,
			'vendors'  => array(),
		);
	}

	/**
	 * The refund WooCommerce saved before asking the gateway for it.
	 *
	 * @param WC_Order $order Order being refunded.
	 * @param int      $cents Amount being refunded, which can be a cent less than what was typed.
	 */
	private static function find_refund_in_progress( WC_Order $order, int $cents ): ?WC_Order_Refund {
		foreach ( $order->get_refunds() as $refund ) {
			if (
				$refund instanceof WC_Order_Refund
				&& ! $refund->get_refunded_payment()
				&& null === self::get_debits( $refund )
				&& abs( SplitPayment::to_cents( (float) $refund->get_amount() ) - $cents ) <= 1
			) {
				return $refund;
			}
		}

		return null;
	}
}
