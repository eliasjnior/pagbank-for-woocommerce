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

/**
 * Class InstallmentInterest.
 */
class InstallmentInterest {

	/**
	 * Item meta with the charge whose interest the fee holds. The name of the fee is translated and editable.
	 */
	public const CHARGE_ID_META = '_pagbank_interest_charge_id';

	/**
	 * Interest the customer pays for a charge of the order.
	 *
	 * @param WC_Order $order     Order.
	 * @param string   $charge_id Charge ID.
	 */
	public static function get_total( WC_Order $order, string $charge_id ): float {
		$total = 0.0;

		/**
		 * Fees.
		 *
		 * @var \WC_Order_Item_Fee $fee
		 */
		foreach ( $order->get_items( 'fee' ) as $fee ) {
			if ( '' !== $charge_id && $fee->get_meta( self::CHARGE_ID_META ) === $charge_id ) {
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

		foreach ( $order->get_items( 'fee' ) as $item_id => $fee ) {
			if ( $fee->get_meta( self::CHARGE_ID_META ) ) {
				$order->remove_item( $item_id );
				$removed = true;
			}
		}

		if ( $removed ) {
			// The interest is not taxed, and today's rates may not be the ones of the order.
			$order->calculate_totals( false );
		}
	}
}
