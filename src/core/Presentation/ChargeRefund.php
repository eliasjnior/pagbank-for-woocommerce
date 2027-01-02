<?php
/**
 * Refunds PagBank charges, and retries in the background the refunds the plugin itself owes the customer.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WC_Order;
use WP_Error;

/**
 * Class ChargeRefund.
 */
class ChargeRefund {

	public const RETRY_HOOK = 'pagbank_woocommerce_retry_charge_refund';

	/**
	 * The charge was cancelled for lacking 3DS authentication.
	 */
	public const REASON_THREEDS = 'threeds';

	/**
	 * The charge only validated the card of a subscription that starts free.
	 */
	public const REASON_CARD_CHECK = 'card_check';

	/**
	 * How many refunds of the order PagBank already answered.
	 */
	public const ATTEMPT_META = '_pagbank_refund_attempt';

	/**
	 * Cents PagBank already refunded from the current charge of the order.
	 */
	public const REFUNDED_META = '_pagbank_refunded_amount';

	/**
	 * Cents WooCommerce had refunded on the order before the current charge.
	 */
	public const REFUNDED_BEFORE_META = '_pagbank_refunded_before_charge';

	/**
	 * Charges of the order whose exhausted refund was already emailed to the merchant.
	 */
	private const REPORTED_META = '_pagbank_refund_failure_charge_ids';

	/**
	 * Seconds before each retry. PagBank refuses to refund a charge in its first minute.
	 */
	private const RETRY_DELAYS = array( 60, 120, 300, 900, 3600, 21600 );

	/**
	 * Instance.
	 *
	 * @var ChargeRefund|null
	 */
	private static $instance = null;

	/**
	 * Init.
	 */
	private function __construct() {
		add_action( self::RETRY_HOOK, array( $this, 'retry' ), 10, 6 );
	}

	/**
	 * Get instance.
	 */
	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Set the charge that pays the order, forgetting what was refunded from another one.
	 *
	 * The caller saves the order.
	 *
	 * @param WC_Order $order     Order.
	 * @param string   $charge_id Charge ID.
	 */
	public static function set_charge( WC_Order $order, string $charge_id ): void {
		if ( (string) $order->get_meta( '_pagbank_charge_id' ) !== $charge_id ) {
			self::forget_refunds( $order );
		}

		$order->update_meta_data( '_pagbank_charge_id', $charge_id );
	}

	/**
	 * Leave the refunds made so far out of the next charge of the order.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function forget_refunds( WC_Order $order ): void {
		$order->delete_meta_data( self::REFUNDED_META );
		$order->update_meta_data( self::REFUNDED_BEFORE_META, Helpers::format_money_cents( (float) $order->get_total_refunded() ) );
	}

	/**
	 * Refund a charge.
	 *
	 * PagBank keeps the idempotency key of a refused refund, so each answer moves the order on to a new
	 * key. Without an answer the key stays, since the refund may have gone through.
	 *
	 * @param Api        $api       API client.
	 * @param WC_Order   $order     Order the charge belongs to.
	 * @param string     $charge_id Charge ID.
	 * @param float      $amount    Amount in reais.
	 * @param array|null $debits    Cents to debit from each account of a split, null to leave it to PagBank.
	 *
	 * @return array|WP_Error The refunded charge.
	 */
	public static function refund( Api $api, WC_Order $order, string $charge_id, float $amount, ?array $debits = null ) {
		$attempt  = (int) $order->get_meta( self::ATTEMPT_META );
		$response = $api->refund( $charge_id, $amount, ApiHelpers::get_refund_idempotency_key( $charge_id, $amount, $order->get_id() . '|' . $attempt ), $debits );

		if ( ! self::is_answered( $response ) ) {
			return $response;
		}

		if ( self::is_key_in_use( $response ) ) {
			// The orders of a marketplace share one charge, so its total says nothing about this one.
			$shared  = $order->get_parent_id() || $order->get_meta( 'has_sub_order' );
			$charge  = $shared ? null : self::find_charge( $api, $order, $charge_id );
			$settled = null !== $charge ? self::settle( $order, $charge, $amount ) : null;

			// The key stays, so the same refund cannot be made twice.
			if ( null === $settled ) {
				return new WP_Error(
					'pagbank_charge_refund_failed',
					__( 'PagBank may have already refunded this amount in an earlier attempt. Check the charge in the PagBank dashboard before refunding again.', 'pagbank-for-woocommerce' )
				);
			}

			$response = $settled;
		}

		$order->update_meta_data( self::ATTEMPT_META, $attempt + 1 );
		$order->save_meta_data();

		return $response;
	}

	/**
	 * Refund a charge the store must not keep, retrying in the background when PagBank refuses.
	 *
	 * @param Api      $api         API client.
	 * @param WC_Order $order       Order the charge belongs to.
	 * @param string   $charge_id   Charge ID.
	 * @param int      $cents       Charged amount in cents.
	 * @param string   $reason      One of the REASON_* constants.
	 * @param string   $environment PagBank environment of the charge.
	 *
	 * @return bool Whether the charge is already refunded.
	 */
	public static function refund_or_schedule( Api $api, WC_Order $order, string $charge_id, int $cents, string $reason, string $environment ): bool {
		if ( self::is_refunded( self::refund( $api, $order, $charge_id, Helpers::format_money_from_cents( $cents ) ), $cents ) ) {
			return true;
		}

		self::schedule( $order->get_id(), $charge_id, $cents, $reason, $environment, 0 );

		return false;
	}

	/**
	 * Action Scheduler callback: try a refund again.
	 *
	 * @param mixed $order_id    Order ID.
	 * @param mixed $charge_id   Charge ID.
	 * @param mixed $cents       Charged amount in cents.
	 * @param mixed $reason      One of the REASON_* constants.
	 * @param mixed $environment PagBank environment of the charge.
	 * @param mixed $retry       Retries already made.
	 */
	public function retry( $order_id = 0, $charge_id = '', $cents = 0, $reason = '', $environment = 'production', $retry = 0 ): void {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		self::run_retry( new Api( (string) $environment, 'pagbank_refund' ), $order, (string) $charge_id, (int) $cents, (string) $reason, (string) $environment, (int) $retry );
	}

	/**
	 * Try a refund again, scheduling the next retry or recording how it ended.
	 *
	 * @param Api      $api         API client.
	 * @param WC_Order $order       Order the charge belongs to.
	 * @param string   $charge_id   Charge ID.
	 * @param int      $cents       Charged amount in cents.
	 * @param string   $reason      One of the REASON_* constants.
	 * @param string   $environment PagBank environment of the charge.
	 * @param int      $retry       Retries already made.
	 */
	public static function run_retry( Api $api, WC_Order $order, string $charge_id, int $cents, string $reason, string $environment, int $retry ): void {
		$is_current_charge = $order->get_meta( '_pagbank_charge_id' ) === $charge_id;

		if ( self::REASON_THREEDS === $reason && $is_current_charge && $order->is_paid() ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: charge ID. */
					__( 'The plugin stopped trying to cancel charge %s, because the order was accepted without 3DS authentication.', 'pagbank-for-woocommerce' ),
					$charge_id
				)
			);

			return;
		}

		$response = self::refund( $api, $order, $charge_id, Helpers::format_money_from_cents( $cents ) );
		$refunded = self::is_refunded( $response, $cents )
			// The merchant may have cancelled it in the PagBank dashboard meanwhile.
			|| self::is_refunded( self::find_charge( $api, $order, $charge_id ), $cents );

		if ( $refunded ) {
			self::record_refunded( $order, $charge_id, $reason );

			return;
		}

		if ( isset( self::RETRY_DELAYS[ $retry + 1 ] ) ) {
			self::schedule( $order->get_id(), $charge_id, $cents, $reason, $environment, $retry + 1 );

			return;
		}

		$last_error = is_wp_error( $response ) ? ' ' . $response->get_error_message() : '';

		// phpcs:disable Generic.Files.LineLength -- Translation strings cannot be split.
		if ( self::REASON_THREEDS === $reason ) {
			$note = sprintf(
				/* translators: 1: charge ID, 2: description of the 3DS outcome. */
				__( 'Payment refused for lacking 3DS authentication, but charge %1$s could not be cancelled at PagBank. Cancel it in the PagBank dashboard or refund this order. %2$s', 'pagbank-for-woocommerce' ),
				$charge_id,
				self::describe_threeds( $order )
			) . $last_error;

			// Out of "failed", so the merchant notices the money still held.
			if ( $is_current_charge && $order->has_status( 'failed' ) ) {
				$order->update_status( 'on-hold', $note );
			} else {
				$order->add_order_note( $note );
			}

			self::email_failure( $order, $charge_id, $cents, $reason, $last_error );

			return;
		}

		$order->add_order_note(
			sprintf(
				/* translators: %s: charge ID. */
				__( 'Charge %s, used only to validate the card, could not be refunded. Refund it in the PagBank dashboard.', 'pagbank-for-woocommerce' ),
				$charge_id
			) . $last_error
		);
		// phpcs:enable Generic.Files.LineLength

		self::email_failure( $order, $charge_id, $cents, $reason, $last_error );
	}

	/**
	 * Email the merchant that every attempt to refund a charge failed, once per charge.
	 *
	 * @param WC_Order $order      Order the charge belongs to.
	 * @param string   $charge_id  Charge ID.
	 * @param int      $cents      Charged amount in cents.
	 * @param string   $reason     One of the REASON_* constants.
	 * @param string   $last_error Error of the last attempt, when there is one.
	 */
	private static function email_failure( WC_Order $order, string $charge_id, int $cents, string $reason, string $last_error ): void {
		$reported = array_filter( (array) $order->get_meta( self::REPORTED_META ) );

		// A webhook may start the retries of the same charge again.
		if ( in_array( $charge_id, $reported, true ) ) {
			return;
		}

		$reported[] = $charge_id;
		$order->update_meta_data( self::REPORTED_META, $reported );
		$order->save_meta_data();

		MerchantEmail::send(
			static function () use ( $order, $charge_id, $cents, $reason, $last_error ): array {
				$amount = Helpers::format_money( Helpers::format_money_from_cents( $cents ) );

				// phpcs:disable Generic.Files.LineLength -- Translation strings cannot be split.
				if ( self::REASON_THREEDS === $reason ) {
					/* translators: %s: order number. */
					$title       = __( 'Cancel a PagBank charge of order #%s', 'pagbank-for-woocommerce' );
					$explanation = array(
						/* translators: 1: charge ID, 2: charge amount. */
						__( 'Charge %1$s of %2$s was refused for lacking 3DS authentication, but the plugin could not cancel it at PagBank after several attempts.', 'pagbank-for-woocommerce' ),
						__( 'The customer\'s money is still held. Cancel the charge in the PagBank dashboard.', 'pagbank-for-woocommerce' ),
					);
				} else {
					/* translators: %s: order number. */
					$title       = __( 'Refund the card validation charge of order #%s', 'pagbank-for-woocommerce' );
					$explanation = array(
						/* translators: 1: charge ID, 2: charge amount. */
						__( 'Charge %1$s of %2$s was only used to validate the customer\'s card, but the plugin could not refund it after several attempts.', 'pagbank-for-woocommerce' ),
						__( 'Refund the charge in the PagBank dashboard.', 'pagbank-for-woocommerce' ),
					);
				}
				// phpcs:enable Generic.Files.LineLength

				$paragraphs = array( sprintf( implode( ' ', $explanation ), $charge_id, $amount ) );

				if ( '' !== $last_error ) {
					/* translators: %s: error of the last attempt. */
					$paragraphs[] = sprintf( __( 'Last attempt: %s', 'pagbank-for-woocommerce' ), trim( $last_error ) );
				}

				$paragraphs[] = MerchantEmail::get_order_link( $order );

				return array( sprintf( $title, $order->get_order_number() ), $paragraphs );
			},
			$order
		);
	}

	/**
	 * Apply a webhook of a charge refused for lacking 3DS authentication.
	 *
	 * The checkout already failed the order, so it only matters once the retries gave up and left it on hold.
	 *
	 * @param WC_Order $order       Order the charge belongs to.
	 * @param string   $charge_id   Charge ID.
	 * @param array    $charge      Charge verified through the PagBank API.
	 * @param string   $environment PagBank environment of the charge.
	 *
	 * @return string What was done, for logging.
	 */
	public static function handle_rejected_charge_webhook( WC_Order $order, string $charge_id, array $charge, string $environment ): string {
		$status = $charge['status'] ?? '';

		if ( $order->has_status( 'on-hold' ) && 'CANCELED' === $status ) {
			self::record_refunded( $order, $charge_id, self::REASON_THREEDS );

			return 'threeds-rejected-cancelled';
		}

		// A charge under review cannot be refunded until PagBank approves it, which may outlast the retries.
		if ( $order->has_status( 'on-hold' ) && 'PAID' === $status ) {
			self::schedule( $order->get_id(), $charge_id, (int) $charge['amount']['value'], self::REASON_THREEDS, $environment, 0 );

			return 'threeds-rejected-rescheduled';
		}

		return 'threeds-rejected-ignored';
	}

	/**
	 * Schedule a retry.
	 *
	 * @param int    $order_id    Order ID.
	 * @param string $charge_id   Charge ID.
	 * @param int    $cents       Charged amount in cents.
	 * @param string $reason      One of the REASON_* constants.
	 * @param string $environment PagBank environment of the charge.
	 * @param int    $retry       Retries already made.
	 */
	private static function schedule( int $order_id, string $charge_id, int $cents, string $reason, string $environment, int $retry ): void {
		as_schedule_single_action(
			time() + self::RETRY_DELAYS[ $retry ],
			self::RETRY_HOOK,
			array( $order_id, $charge_id, $cents, $reason, $environment, $retry ),
			'pagbank-for-woocommerce'
		);
	}

	/**
	 * Record on the order that a retry refunded the charge.
	 *
	 * @param WC_Order $order     Order the charge belongs to.
	 * @param string   $charge_id Charge ID.
	 * @param string   $reason    One of the REASON_* constants.
	 */
	private static function record_refunded( WC_Order $order, string $charge_id, string $reason ): void {
		if ( self::REASON_THREEDS !== $reason ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: charge ID. */
					__( 'Charge %s, used only to validate the card, was refunded.', 'pagbank-for-woocommerce' ),
					$charge_id
				)
			);

			return;
		}

		$note = sprintf(
			/* translators: 1: charge ID, 2: description of the 3DS outcome. */
			__( 'Payment refused for lacking 3DS authentication; charge %1$s was cancelled at PagBank. %2$s', 'pagbank-for-woocommerce' ),
			$charge_id,
			self::describe_threeds( $order )
		);

		// The order may have moved on: paid with another card, cancelled or refunded by the merchant.
		if ( $order->has_status( 'on-hold' ) && $order->get_meta( '_pagbank_charge_id' ) === $charge_id ) {
			$order->update_status( 'failed', $note );
		} else {
			$order->add_order_note( $note );
		}
	}

	/**
	 * Describe the 3DS outcome stored on the order.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function describe_threeds( WC_Order $order ): string {
		return ThreeDSAuthentication::describe( (string) $order->get_meta( ThreeDSAuthentication::STATUS_META ) );
	}

	/**
	 * Whether the whole charge was refunded or cancelled.
	 *
	 * @param mixed $charge Charge, or the error of the request.
	 * @param int   $cents  Charged amount in cents.
	 */
	private static function is_refunded( $charge, int $cents ): bool {
		return ApiHelpers::is_refund_successful( $charge, Helpers::format_money_from_cents( $cents ) );
	}

	/**
	 * Whether PagBank settled the refund, instead of a timeout, an error page or an internal error.
	 *
	 * @param mixed $response Response of Api::refund().
	 */
	private static function is_answered( $response ): bool {
		if ( ! is_wp_error( $response ) ) {
			return true;
		}

		return str_starts_with( self::get_error_code( $response ), '4' );
	}

	/**
	 * Whether PagBank refused the refund because its idempotency key was already used.
	 *
	 * @param mixed $response Response of Api::refund().
	 */
	private static function is_key_in_use( $response ): bool {
		return is_wp_error( $response ) && '40005' === self::get_error_code( $response );
	}

	/**
	 * Read the PagBank code of a refused refund.
	 *
	 * @param WP_Error $error Error of Api::refund().
	 */
	private static function get_error_code( WP_Error $error ): string {
		$body = $error->get_error_data();

		return is_array( $body ) ? (string) ( $body['error_messages'][0]['code'] ?? '' ) : '';
	}

	/**
	 * Read the current state of a charge.
	 *
	 * @param Api      $api       API client.
	 * @param WC_Order $order     Order the charge belongs to.
	 * @param string   $charge_id Charge ID.
	 */
	public static function find_charge( Api $api, WC_Order $order, string $charge_id ): ?array {
		$charge = $api->get_charge( $charge_id );

		if ( is_array( $charge ) && isset( $charge['status'] ) ) {
			return $charge;
		}

		// The sandbox does not answer GET /charges/{id}.
		$pagbank_order_id = (string) $order->get_meta( '_pagbank_order_id' );
		$pagbank_order    = '' !== $pagbank_order_id ? $api->get_order( $pagbank_order_id ) : null;

		foreach ( is_array( $pagbank_order ) ? ( $pagbank_order['charges'] ?? array() ) : array() as $charge ) {
			if ( ( $charge['id'] ?? '' ) === $charge_id ) {
				return $charge;
			}
		}

		return null;
	}

	/**
	 * Find out whether the refund that used up the key went through.
	 *
	 * @param WC_Order $order  Order the charge belongs to.
	 * @param array    $charge Current charge.
	 * @param float    $amount Requested amount in reais.
	 *
	 * @return array|WP_Error|null The charge when the refund had gone through, an error when it had not, null when unknown.
	 */
	private static function settle( WC_Order $order, array $charge, float $amount ) {
		$refunded = (int) ( $charge['amount']['summary']['refunded'] ?? 0 );
		$known    = (int) $order->get_meta( self::REFUNDED_META );

		if ( $refunded - $known === Helpers::format_money_cents( $amount ) ) {
			return $charge;
		}

		// Refunds made in the PagBank dashboard are not in the order, so the difference proves nothing.
		if ( $refunded !== $known ) {
			return null;
		}

		return new WP_Error(
			'pagbank_charge_refund_failed',
			__( 'PagBank did not refund this amount because of an earlier attempt. Nothing was refunded now; try again.', 'pagbank-for-woocommerce' )
		);
	}
}
