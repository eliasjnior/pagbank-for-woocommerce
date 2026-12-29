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
	 * Item meta of the interest added to an order paid before, until its charge is paid. The paid date is of the
	 * first payment, and the transaction id is missing or old when the merchant marks the order as paid by hand.
	 */
	private const UNPAID_META = '_pagbank_interest_unpaid';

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
	 * Name of the fee, which the customer reads in the order and in the e-mails.
	 *
	 * @param array $charge PagBank charge.
	 */
	public static function get_fee_name( array $charge ): string {
		$installments = (int) ( $charge['payment_method']['installments'] ?? 0 );

		return $installments > 1
			/* translators: %d: number of installments. */
			? sprintf( __( 'Installment interest (%dx)', 'pagbank-for-woocommerce' ), $installments )
			: __( 'Installment interest', 'pagbank-for-woocommerce' );
	}

	/**
	 * Add to the order the interest of a charge, once.
	 *
	 * The checkout and the webhook of the same charge may both get here, each with its own copy of the order.
	 *
	 * @param WC_Order $order     Order.
	 * @param string   $charge_id Charge id.
	 * @param string   $name      Name of the fee.
	 * @param float    $amount    Interest in reais.
	 */
	public static function add( WC_Order $order, string $charge_id, string $name, float $amount ): void {
		self::lock( $order );

		try {
			if ( ! self::reload_fees( $order, $charge_id ) ) {
				$fee = new WC_Order_Item_Fee();

				$fee->set_name( $name );
				$fee->set_amount( (string) $amount );
				$fee->set_tax_class( '' );
				$fee->set_tax_status( 'none' );
				$fee->set_total( (string) $amount );
				$fee->add_meta_data( self::CHARGE_ID_META, $charge_id, true );

				if ( $order->get_date_paid() ) {
					$fee->add_meta_data( self::UNPAID_META, 'yes', true );
				}

				$order->add_item( $fee );
			}

			// The interest is not taxed, and today's rates may not be the ones of the order. Also saves the order.
			$order->calculate_totals( false );
		} finally {
			self::unlock( $order );
		}
	}

	/**
	 * Bring to this copy of the order the interest fees another request added or removed.
	 *
	 * @param WC_Order $order     Order.
	 * @param string   $charge_id Charge id.
	 * @return bool Whether the order already has the interest of the charge.
	 */
	private static function reload_fees( WC_Order $order, string $charge_id ): bool {
		wp_cache_delete( 'order-items-' . $order->get_id(), 'orders' );

		/**
		 * Data store of the order, which the stubs of WooCommerce leave untyped.
		 *
		 * @var \WC_Order_Data_Store_CPT $data_store
		 */
		$data_store = $order->get_data_store();
		$stored     = array_filter( $data_store->read_items( $order, 'fee' ) );
		$loaded     = $order->get_items( 'fee' );
		$is_added   = false;

		foreach ( $loaded as $item_id => $fee ) {
			if ( $fee->get_meta( self::CHARGE_ID_META ) && ! isset( $stored[ $item_id ] ) ) {
				$order->remove_item( $item_id );
			}
		}

		foreach ( $stored as $item_id => $fee ) {
			$fee_charge_id = $fee->get_meta( self::CHARGE_ID_META );

			if ( $fee_charge_id && ! isset( $loaded[ $item_id ] ) ) {
				$order->add_item( $fee );
			}

			$is_added = $is_added || $fee_charge_id === $charge_id;
		}

		return $is_added;
	}

	/**
	 * Wait for another request that is adding interest to the order. Without the lock, go on.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function lock( WC_Order $order ): void {
		global $wpdb;

		if ( $wpdb instanceof \wpdb ) {
			$wpdb->query( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', self::get_lock_name( $order ) ) );
		}
	}

	/**
	 * Release the lock taken by lock().
	 *
	 * @param WC_Order $order Order.
	 */
	private static function unlock( WC_Order $order ): void {
		global $wpdb;

		if ( $wpdb instanceof \wpdb ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::get_lock_name( $order ) ) );
		}
	}

	/**
	 * Lock name, hashed because locks are shared by the whole database server and limited to 64 characters.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function get_lock_name( WC_Order $order ): string {
		global $wpdb;

		return 'pagbank_interest_' . md5( DB_NAME . '|' . $wpdb->prefix . '|' . $order->get_id() );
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
	 * Interest in the total of the order that no payment covered.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function get_unpaid_total( WC_Order $order ): float {
		$total = 0.0;

		foreach ( self::get_unpaid_fees( $order ) as $fee ) {
			$total += (float) $fee->get_total();
		}

		return $total;
	}

	/**
	 * Interest a charge left in the total of the order when it paid the order before, as before a chargeback.
	 *
	 * @param WC_Order $order     Order.
	 * @param string   $charge_id Charge id.
	 */
	public static function get_paid_total( WC_Order $order, string $charge_id ): float {
		$total = 0.0;

		/**
		 * Fees that some payment covered.
		 *
		 * @var WC_Order_Item_Fee $fee
		 */
		foreach ( array_diff_key( $order->get_items( 'fee' ), self::get_unpaid_fees( $order ) ) as $fee ) {
			if ( $fee->get_meta( self::CHARGE_ID_META ) === $charge_id ) {
				$total += (float) $fee->get_total();
			}
		}

		return $total;
	}

	/**
	 * Interest fees of a charge that was not paid.
	 *
	 * After a refund or a chargeback, the interest the customer did pay stays on the order.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Order_Item_Fee[]
	 */
	private static function get_unpaid_fees( WC_Order $order ): array {
		/**
		 * Fees of the order.
		 *
		 * @var WC_Order_Item_Fee[] $fees
		 */
		$fees = array_filter( $order->get_items( 'fee' ), static fn( $fee ) => (bool) $fee->get_meta( self::CHARGE_ID_META ) );

		if ( ! $order->get_date_paid() ) {
			return $fees;
		}

		$current_charge_id = (string) $order->get_meta( '_pagbank_charge_id' );

		// The checkout may complete the order without the webhook that clears the mark.
		if ( (string) $order->get_transaction_id() === $current_charge_id ) {
			return array();
		}

		return array_filter(
			$fees,
			static fn( $fee ) => $fee->get_meta( self::UNPAID_META ) && $fee->get_meta( self::CHARGE_ID_META ) === $current_charge_id
		);
	}

	/**
	 * Remove from the order the interest of a charge that was not paid.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function remove_unpaid( WC_Order $order ): void {
		$fees = self::get_unpaid_fees( $order );

		foreach ( $fees as $item_id => $fee ) {
			$order->update_meta_data(
				self::REMOVED_META,
				array(
					'charge_id' => $fee->get_meta( self::CHARGE_ID_META ),
					'name'      => $fee->get_name(),
					'amount'    => $fee->get_total(),
				)
			);
			$order->remove_item( $item_id );
		}

		if ( $fees ) {
			$order->calculate_totals( false );
		}
	}

	/**
	 * Keep on the order the interest of a charge that was paid, giving it back if it had been removed.
	 *
	 * @param WC_Order $order     Order.
	 * @param string   $charge_id Paid charge.
	 */
	public static function restore_paid( WC_Order $order, string $charge_id ): void {
		$removed = $order->get_meta( self::REMOVED_META );

		if ( is_array( $removed ) && $removed['charge_id'] === $charge_id ) {
			// PagBank may repeat the webhook.
			$order->delete_meta_data( self::REMOVED_META );
			self::add( $order, $charge_id, $removed['name'], (float) $removed['amount'] );
		}

		/**
		 * Fees of the order.
		 *
		 * @var WC_Order_Item_Fee $fee
		 */
		foreach ( $order->get_items( 'fee' ) as $fee ) {
			if ( $fee->get_meta( self::UNPAID_META ) && $fee->get_meta( self::CHARGE_ID_META ) === $charge_id ) {
				$fee->delete_meta_data( self::UNPAID_META );
				$fee->save_meta_data();
			}
		}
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
