<?php
/**
 * What PagBank answered about the last charge of an order, kept for the merchant.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Throwable;
use WC_Order;
use WC_Order_Item_Fee;

/**
 * Class PaymentDetails.
 */
class PaymentDetails {

	/**
	 * Order meta with the details of the last charge, declined ones included.
	 */
	public const META = '_pagbank_payment_details';

	/**
	 * Instance.
	 */
	private static ?PaymentDetails $instance = null;

	/**
	 * Get instance.
	 */
	public static function get_instance(): PaymentDetails {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Initialize hooks.
	 */
	public function __construct() {
		add_filter( 'wc_subscriptions_object_data', array( $this, 'exclude_from_copy' ) );
	}

	/**
	 * Keep the charge of an order out of its subscription, whose meta goes to every renewal.
	 *
	 * @param mixed $data Data WooCommerce Subscriptions copies between an order and a subscription.
	 * @return mixed
	 */
	public function exclude_from_copy( $data = array() ) {
		return is_array( $data ) ? array_diff_key( $data, array_flip( array( self::META, SellerFeeQuote::META ) ) ) : $data;
	}

	/**
	 * Read from a charge what the merchant may need, leaving out the BIN, the holder and any token.
	 *
	 * @param array $charge Charge returned by PagBank.
	 */
	public static function from_charge( array $charge ): array {
		$method   = is_array( $charge['payment_method'] ?? null ) ? $charge['payment_method'] : array();
		$raw_data = $charge['payment_response']['raw_data'] ?? array();
		$interest = $charge['amount']['fees']['buyer']['interest'] ?? array();
		$status   = strtoupper( self::to_text( $charge['status'] ?? '' ) );
		$threeds  = ThreeDSAuthentication::classify( $charge, false );
		$digits   = self::to_text( $method['card']['last_digits'] ?? '' );

		$details = array(
			'charge_id'             => self::to_text( $charge['id'] ?? '' ),
			'pagbank_order_id'      => self::to_text( $charge['metadata']['ps_order_id'] ?? '' ),
			'status'                => $status,
			'type'                  => strtoupper( self::to_text( $method['type'] ?? '' ) ),
			'value'                 => self::to_cents( $charge['amount']['value'] ?? null ),
			'refunded'              => self::to_cents( $charge['amount']['summary']['refunded'] ?? null ),
			'paid_at'               => self::to_text( $charge['paid_at'] ?? '' ),
			'brand'                 => self::to_text( $method['card']['brand'] ?? '' ),
			'last_digits'           => 1 === preg_match( '/^\d{4}$/', $digits ) ? $digits : null,
			'installments'          => self::to_cents( $method['installments'] ?? null ),
			'interest'              => self::to_cents( $interest['total'] ?? null ),
			'interest_installments' => self::to_cents( $interest['installments'] ?? null ),
			'threeds'               => ThreeDSAuthentication::UNKNOWN === $threeds ? null : $threeds,
			'nsu'                   => self::to_text( $raw_data['nsu'] ?? '' ),
			'authorization_code'    => self::to_text( $raw_data['authorization_code'] ?? '' ),
			'end_to_end_id'         => self::to_text( $method['pix']['end_to_end_id'] ?? '' ),
		);

		if ( 'DECLINED' === $status ) {
			$details['decline_code']        = self::to_text( $charge['payment_response']['code'] ?? '' );
			$details['decline_reason_code'] = self::to_text( $raw_data['reason_code'] ?? '' );
		}

		return array_filter( $details, static fn( $value ) => null !== $value && '' !== $value );
	}

	/**
	 * Keep the details of a charge on its order, replacing those of any earlier charge.
	 *
	 * The order is read again, since the caller's copy may be older than what another request saved. A failure
	 * here must never reach the payment.
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $charge Charge returned by PagBank.
	 */
	public static function record( WC_Order $order, array $charge ): void {
		try {
			$details = self::from_charge( $charge );
			$fresh   = Helpers::get_fresh_order( $order->get_id() );

			if ( null === $fresh || ! isset( $details['charge_id'] ) || WebhookHandler::is_card_check_charge( $order, $details['charge_id'] ) ) {
				return;
			}

			$previous = self::get( $fresh );

			// The answer to the checkout may be saved after the webhook that confirmed the payment.
			if (
				( $previous['charge_id'] ?? '' ) === $details['charge_id']
				&& in_array( $previous['status'] ?? '', array( 'PAID', 'CANCELED' ), true )
				&& in_array( $details['status'] ?? '', array( 'WAITING', 'IN_ANALYSIS' ), true )
			) {
				return;
			}

			// Bound to the order, so a copy of the meta on another one is ignored.
			$fresh->update_meta_data( self::META, array( 'order_id' => $fresh->get_id() ) + $details );

			if ( null === SellerFeeQuote::get( $fresh, $details['charge_id'] ) ) {
				$fresh->delete_meta_data( SellerFeeQuote::META );
			}

			$fresh->save_meta_data();
		} catch ( Throwable $e ) {
			wc_get_logger()->warning(
				sprintf( 'The payment details of order %d could not be saved: %s', $order->get_id(), $e->getMessage() ),
				array(
					'source'   => 'pagbank_payment_details',
					'order_id' => $order->get_id(),
				)
			);
		}
	}

	/**
	 * Details of the last charge of the order, empty when unknown.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function get( WC_Order $order ): array {
		$details = $order->get_meta( self::META );

		if ( ! is_array( $details ) || ( $details['order_id'] ?? null ) !== $order->get_id() ) {
			return array();
		}

		$current = (string) $order->get_meta( '_pagbank_charge_id' );

		// The order only stores a declined charge here, so another id means that a version without this meta charged it.
		$is_last = 'DECLINED' === ( $details['status'] ?? '' ) || in_array( $current, array( '', $details['charge_id'] ?? '' ), true );

		return $is_last ? $details : array();
	}

	/**
	 * Forget the last charge, when the next one is only created on PagBank's page. The caller saves the order.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function forget( WC_Order $order ): void {
		$order->delete_meta_data( self::META );
		$order->delete_meta_data( SellerFeeQuote::META );
	}

	/**
	 * Interest of a charge in the fees of the order, in cents, or null when it has none.
	 *
	 * @param WC_Order $order     Order.
	 * @param string   $charge_id Charge ID.
	 */
	public static function get_order_interest( WC_Order $order, string $charge_id ): ?int {
		/**
		 * Fees of the order.
		 *
		 * @var WC_Order_Item_Fee $fee
		 */
		foreach ( $order->get_items( 'fee' ) as $fee ) {
			if ( $fee->get_meta( InstallmentInterest::CHARGE_ID_META ) === $charge_id ) {
				return Helpers::format_money_cents( (float) $fee->get_total() );
			}
		}

		return null;
	}

	/**
	 * Read a text of the API.
	 *
	 * @param mixed $value Value.
	 */
	private static function to_text( $value ): string {
		return is_scalar( $value ) ? substr( sanitize_text_field( (string) $value ), 0, 100 ) : '';
	}

	/**
	 * Read an amount or a count of the API. Anything else is unknown, not zero.
	 *
	 * @param mixed $value Value.
	 */
	private static function to_cents( $value ): ?int {
		return is_int( $value ) && $value >= 0 ? $value : null;
	}
}
