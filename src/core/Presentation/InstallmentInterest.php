<?php
/**
 * Installment interest charged to the customer as an order fee.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WC_Order;
use WC_Order_Item_Fee;

/**
 * Class InstallmentInterest.
 */
class InstallmentInterest {

	/**
	 * Item meta with the charge whose interest the fee holds. The name of the fee is translated and editable.
	 */
	public const CHARGE_ID_META = '_pagbank_interest_charge_id';

	/**
	 * Order meta with the interest taken off the order, to give it back if its charge is paid after all.
	 */
	private const REMOVED_META = '_pagbank_removed_interest';

	/**
	 * Instance.
	 */
	private static ?InstallmentInterest $instance = null;

	/**
	 * Get instance.
	 */
	public static function get_instance(): InstallmentInterest {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Initialize hooks.
	 */
	public function __construct() {
		// Before the e-mails, which show the total.
		foreach ( array( 'pending', 'failed', 'cancelled' ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( $this, 'handle_unpaid_status' ), 5, 2 );
		}
	}

	/**
	 * Remove the interest of an order that left the review without being paid, whoever moved it.
	 *
	 * @param mixed $order_id Order id.
	 * @param mixed $order    Order.
	 */
	public function handle_unpaid_status( $order_id = 0, $order = null ): void {
		$order = Hooks::resolve_order( $order ) ?? Hooks::resolve_order( $order_id );

		if ( null !== $order ) {
			self::remove_unpaid( $order );
		}
	}

	/**
	 * Add to the order the interest of a charge.
	 *
	 * @param WC_Order $order     Order.
	 * @param string   $charge_id Charge id.
	 * @param string   $name      Name of the fee.
	 * @param float    $amount    Interest in reais.
	 */
	public static function add( WC_Order $order, string $charge_id, string $name, float $amount ): void {
		$fee = new WC_Order_Item_Fee();

		$fee->set_name( $name );
		$fee->set_amount( (string) $amount );
		$fee->set_tax_class( '' );
		$fee->set_tax_status( 'none' );
		$fee->set_total( (string) $amount );
		$fee->add_meta_data( self::CHARGE_ID_META, $charge_id, true );

		$order->add_item( $fee );
		// The interest is not taxed, and today's rates may not be the ones of the order. Also saves the order.
		$order->calculate_totals( false );
	}

	/**
	 * Interest in the total of the order.
	 *
	 * An order charged again keeps the interest of the earlier charge, and the new one includes it.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function get_total( WC_Order $order ): float {
		$total = 0.0;

		/**
		 * Fees.
		 *
		 * @var WC_Order_Item_Fee $fee
		 */
		foreach ( $order->get_items( 'fee' ) as $fee ) {
			if ( $fee->get_meta( self::CHARGE_ID_META ) ) {
				$total += (float) $fee->get_total();
			}
		}

		return $total;
	}

	/**
	 * Remove from the order the interest of a charge that was not paid.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function remove_unpaid( WC_Order $order ): void {
		// Kept after a refund or a chargeback: the customer did pay it.
		if ( $order->get_date_paid() ) {
			return;
		}

		$removed = false;

		/**
		 * Fees of the order.
		 *
		 * @var WC_Order_Item_Fee[] $fees
		 */
		$fees = $order->get_items( 'fee' );

		foreach ( $fees as $item_id => $fee ) {
			$charge_id = $fee->get_meta( self::CHARGE_ID_META );

			if ( $charge_id ) {
				$order->update_meta_data(
					self::REMOVED_META,
					array(
						'charge_id' => $charge_id,
						'name'      => $fee->get_name(),
						'amount'    => $fee->get_total(),
					)
				);
				$order->remove_item( $item_id );
				$removed = true;
			}
		}

		if ( $removed ) {
			$order->calculate_totals( false );
		}
	}

	/**
	 * Give back to the order the interest of a charge that was paid after it had been removed.
	 *
	 * @param WC_Order $order     Order.
	 * @param string   $charge_id Paid charge.
	 */
	public static function restore_paid( WC_Order $order, string $charge_id ): void {
		$removed = $order->get_meta( self::REMOVED_META );

		if ( ! is_array( $removed ) || $removed['charge_id'] !== $charge_id ) {
			return;
		}

		// PagBank may repeat the webhook.
		$order->delete_meta_data( self::REMOVED_META );
		self::add( $order, $charge_id, $removed['name'], (float) $removed['amount'] );
	}

	/**
	 * Leave on an order the interest of the charge that pays it, instead of the one of an unpaid charge.
	 *
	 * @param WC_Order $order     Order.
	 * @param string   $charge_id Paid charge.
	 * @param string   $name      Name of the fee.
	 * @param int      $cents     Interest of the charge, in cents.
	 */
	public static function replace( WC_Order $order, string $charge_id, string $name, int $cents ): void {
		self::remove_unpaid( $order );

		$removed = $order->get_meta( self::REMOVED_META );

		// Added below, so the webhook must not restore it too.
		if ( is_array( $removed ) && $removed['charge_id'] === $charge_id ) {
			$order->delete_meta_data( self::REMOVED_META );
		}

		if ( $cents > 0 ) {
			self::add( $order, $charge_id, $name, Helpers::format_money_from_cents( $cents ) );
		}
	}
}
