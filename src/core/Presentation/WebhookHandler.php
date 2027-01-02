<?php
/**
 * Handle webhooks.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Exception;
use WooCommerce;

/**
 * Class WebhookHandler.
 *
 * Webhook bodies are not trusted. Each event is treated as a hint to reconcile;
 * the canonical status is fetched from the PagBank API via Api::get_charge(),
 * falling back to Api::get_order() when the charge lookup fails.
 */
class WebhookHandler {

	/**
	 * Order meta with the charges of earlier attempts to pay the order.
	 */
	public const PREVIOUS_CHARGES_META = '_pagbank_previous_charge_ids';

	/**
	 * Order meta with the declined charges that already failed the order.
	 */
	private const FAILED_CHARGES_META = '_pagbank_failed_charge_ids';

	/**
	 * Order meta with the cents that a filter made PagBank's page charge above the order total, negative when below.
	 *
	 * Orders sent to PagBank by a version that did not record it lack the meta.
	 */
	private const PAGE_DIFFERENCE_META = '_pagbank_page_amount_difference';

	/**
	 * Methods whose charge PagBank only creates later, on its own page or app.
	 */
	private const PAGE_METHODS = array( 'pagbank_checkout', 'pagbank_pay_with_pagbank' );

	/**
	 * Instance.
	 */
	private static ?WebhookHandler $instance = null;

	/**
	 * Logger.
	 */
	private \WC_Logger_Interface $logger;

	/**
	 * Initialize webhook handler.
	 */
	public function __construct() {
		add_action( 'woocommerce_api_pagbank_woocommerce_handler', array( $this, 'handle' ) );
		add_action( 'init', array( $this, 'init_logs' ) );
	}

	/**
	 * Initialize logs.
	 */
	public function init_logs(): void {
		$this->logger = wc_get_logger();
	}

	/**
	 * Get instance.
	 */
	public static function get_instance(): WebhookHandler {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Get webhook url.
	 */
	public static function get_webhook_url(): string {
		$custom_site_url = Helpers::get_constant_value( 'PAGBANK_WEBHOOK_SITE_URL' );

		if ( $custom_site_url ) {
			return $custom_site_url . '/wc-api/pagbank_woocommerce_handler';
		}

		return WooCommerce::instance()->api_request_url( 'pagbank_woocommerce_handler' );
	}

	/**
	 * Parse the reference_id sent on the webhook payload.
	 *
	 * Two formats are accepted:
	 *
	 *  - Legacy JSON `{ id, password }` issued before the signature refactor.
	 *    Returns `[ 'kind' => 'json', 'order_id' => int, 'password' => string ]`.
	 *    Both fields are required; missing password rejects the payload.
	 *  - Signed form `{order_id}:{hash}` where hash is 32 chars hex. Returns
	 *    `[ 'kind' => 'signed', 'order_id' => int, 'hash' => string ]`.
	 *
	 * Returns null for any other shape (plain integers, malformed JSON, etc).
	 *
	 * @param string|null $raw The raw reference_id from the webhook payload.
	 * @return array{kind:string,order_id:int,password?:string,hash?:string}|null
	 */
	public static function parse_reference_id( ?string $raw ): ?array {
		if ( null === $raw || '' === $raw ) {
			return null;
		}

		$decoded = json_decode( $raw, true );

		if ( is_array( $decoded ) ) {
			if ( ! isset( $decoded['id'] ) || ! is_numeric( $decoded['id'] ) ) {
				return null;
			}

			$password = isset( $decoded['password'] ) ? $decoded['password'] : null;

			if ( ! is_string( $password ) || '' === $password ) {
				return null;
			}

			$id = (int) $decoded['id'];

			if ( $id <= 0 ) {
				return null;
			}

			return array(
				'kind'     => 'json',
				'order_id' => $id,
				'password' => $password,
			);
		}

		if ( 1 === preg_match( '/^(\d+):([a-f0-9]{32})$/', $raw, $matches ) ) {
			$id = (int) $matches[1];

			if ( $id <= 0 ) {
				return null;
			}

			return array(
				'kind'     => 'signed',
				'order_id' => $id,
				'hash'     => $matches[2],
			);
		}

		return null;
	}

	/**
	 * Resolve the WC order from a parsed reference_id payload.
	 *
	 * Both kinds load the order by primary key and then verify a secret
	 * persisted on the order meta with `hash_equals`. JSON-legacy checks
	 * `_pagbank_password`, written by older plugin versions; signed checks
	 * `_pagbank_reference_signature`. Missing or mismatched secrets reject.
	 *
	 * Returns null on any mismatch; the caller turns that into a 400.
	 *
	 * @param array $parsed Parsed reference_id from parse_reference_id().
	 */
	private static function resolve_order_from_reference( array $parsed ): ?\WC_Order {
		$order = wc_get_order( $parsed['order_id'] );

		if ( ! $order ) {
			return null;
		}

		if ( 'json' === $parsed['kind'] ) {
			$stored = (string) $order->get_meta( '_pagbank_password' );

			if ( '' === $stored || ! hash_equals( $stored, $parsed['password'] ) ) {
				return null;
			}

			return $order;
		}

		if ( 'signed' === $parsed['kind'] ) {
			$stored = (string) $order->get_meta( '_pagbank_reference_signature' );

			if ( '' === $stored || ! hash_equals( $stored, $parsed['hash'] ) ) {
				return null;
			}

			return $order;
		}

		return null;
	}

	/**
	 * Whether a reference_id is the one the plugin gave to an order.
	 *
	 * @param \WC_Order $order        WC order.
	 * @param string    $reference_id Raw reference_id.
	 */
	public static function is_reference_of( \WC_Order $order, string $reference_id ): bool {
		$parsed   = self::parse_reference_id( $reference_id );
		$resolved = null !== $parsed ? self::resolve_order_from_reference( $parsed ) : null;

		return null !== $resolved && $resolved->get_id() === $order->get_id();
	}

	/**
	 * Map a PagBank charge status to the WooCommerce action the handler should take.
	 *
	 * Returns one of: 'on-hold', 'failed', 'cancelled', 'completed', or null when
	 * the status is unknown / should be ignored.
	 *
	 * @param string $charge_status The status string from the PagBank charge payload.
	 */
	public static function map_charge_status( string $charge_status ): ?string {
		switch ( $charge_status ) {
			case 'IN_ANALYSIS':
			case 'WAITING':
				return 'on-hold';
			case 'DECLINED':
				return 'failed';
			case 'CANCELED':
				return 'cancelled';
			case 'PAID':
				return 'completed';
			default:
				return null;
		}
	}

	/**
	 * Pick the charge from a PagBank order returned by Api::get_order(), checking it belongs to the WC order.
	 *
	 * @param array    $pagbank_order    Decoded GET /orders/{id} response.
	 * @param string   $pagbank_order_id PagBank order id that was requested.
	 * @param string   $reference_id     Raw reference_id that passed the webhook signature check.
	 * @param string   $charge_id        Expected charge id.
	 * @param int|null $amount_cents     Amount charged when the order was paid, or null to skip the check.
	 * @param string   $currency         WC order currency.
	 * @return array|string The charge, or the reason it was rejected.
	 */
	public static function verify_order_charge(
		array $pagbank_order,
		string $pagbank_order_id,
		string $reference_id,
		string $charge_id,
		?int $amount_cents,
		string $currency
	) {
		if ( ( $pagbank_order['id'] ?? null ) !== $pagbank_order_id ) {
			return 'order_id_mismatch';
		}

		if ( ( $pagbank_order['reference_id'] ?? null ) !== $reference_id ) {
			return 'reference_id_mismatch';
		}

		$charge = null;

		foreach ( (array) ( $pagbank_order['charges'] ?? array() ) as $candidate ) {
			if ( is_array( $candidate ) && ( $candidate['id'] ?? null ) === $charge_id ) {
				$charge = $candidate;
				break;
			}
		}

		if ( null === $charge ) {
			return 'charge_not_found';
		}

		if ( null !== $amount_cents && ( $charge['amount']['value'] ?? null ) !== $amount_cents ) {
			return 'amount_mismatch';
		}

		if ( ( $charge['amount']['currency'] ?? null ) !== $currency ) {
			return 'currency_mismatch';
		}

		return $charge;
	}

	/**
	 * Amount of the given charge in a PagBank order, for logging.
	 *
	 * @param array  $pagbank_order Decoded GET /orders/{id} response.
	 * @param string $charge_id     Charge id.
	 * @return mixed
	 */
	private static function find_charge_amount( array $pagbank_order, string $charge_id ) {
		foreach ( (array) ( $pagbank_order['charges'] ?? array() ) as $candidate ) {
			if ( is_array( $candidate ) && ( $candidate['id'] ?? null ) === $charge_id ) {
				return $candidate['amount']['value'] ?? null;
			}
		}

		return null;
	}

	/**
	 * Log.
	 *
	 * @param string $message Message.
	 * @param array  $context Additional context data.
	 * @param string $level   One of the WC_Log_Levels.
	 */
	private function log( string $message, array $context = array(), string $level = 'info' ): void {
		if ( ! $this->logger ) {
			return;
		}

		$log_context = array_merge( array( 'source' => 'pagbank_webhook' ), LogPrivacy::mask( $context ) );
		$this->logger->log( $level, $message, $log_context );
	}

	/**
	 * Whether the content type is JSON, with or without parameters such as the charset.
	 *
	 * @param string $content_type Content-Type header.
	 */
	public static function is_json( string $content_type ): bool {
		return 'application/json' === strtolower( trim( explode( ';', $content_type )[0] ) );
	}

	/**
	 * Read the notification of PagBank's older API, which it also sends to the address of the webhooks.
	 *
	 * @param string $input Request body.
	 * @return array{notification_type: string, notification_code: string}|null Null when it is not one.
	 */
	public static function parse_legacy_notification( string $input ): ?array {
		if ( 1 !== preg_match( '/^[A-Za-z0-9=&-]{1,200}$/', $input ) ) {
			return null;
		}

		parse_str( $input, $fields );

		$type = $fields['notificationType'] ?? '';
		$code = $fields['notificationCode'] ?? '';

		if ( ! is_string( $type ) || ! is_string( $code ) || '' === $type || '' === $code ) {
			return null;
		}

		return array(
			'notification_type' => $type,
			'notification_code' => $code,
		);
	}

	/**
	 * Say in words what apply_charge() did, for the logs.
	 *
	 * @param string $outcome Value returned by apply_charge().
	 */
	public static function describe_outcome( string $outcome ): string {
		$descriptions = array(
			'on-hold'                      => 'the order is on hold until PagBank confirms the payment',
			'failed'                       => 'the payment was declined and the order failed',
			'completed'                    => 'the payment was confirmed',
			'cancelled'                    => 'the payment was cancelled and so was the order',
			'already-paid'                 => 'nothing changed, the order was already paid',
			'already-failed'               => 'nothing changed, this declined charge had already failed the order',
			'refunded-kept'                => 'nothing changed, the refund was already on the order',
			'card-check-ignored'           => 'ignored as expected, this charge only verified the card',
			'previous-charge-ignored'      => 'ignored as expected, this charge is of an earlier attempt to pay the order',
			'other-charge-ignored'         => 'ignored as expected, this charge does not change the payment of the order',
			'ignored'                      => 'ignored, the plugin does not use this status',
			'threeds-rejected-cancelled'   => 'the charge refused for lacking 3DS authentication is now cancelled',
			'threeds-rejected-rescheduled' => 'the charge refused for lacking 3DS authentication will be refunded',
			'threeds-rejected-ignored'     => 'ignored as expected, this charge was refused for lacking 3DS authentication',
			'threeds-unauthenticated-kept' => 'the order was not marked as paid, the payment lacks the 3DS authentication the store requires',
			'second-payment-reported'      => 'the order was already paid by another charge, and the store was told to check it',
			'second-payment-known'         => 'the order was already paid by another charge, and the store already knows',
			'amount-mismatch-reported'     => 'the order was not marked as paid, the amount is not the one it owes, and the store was told to check it',
			'amount-mismatch-known'        => 'the order was not marked as paid, the amount is not the one it owes, and the store already knows',
			'other-method-reported'        => 'the order now has a payment method of another plugin, and the store was told to check it',
			'other-method-known'           => 'the order now has a payment method of another plugin, and the store already knows',
		);

		return $descriptions[ $outcome ] ?? $outcome;
	}

	/**
	 * PagBank order id of the webhook, or an empty string when malformed.
	 *
	 * @param array $payload Decoded webhook payload.
	 */
	private static function get_payload_order_id( array $payload ): string {
		$id = $payload['id'] ?? null;

		return is_string( $id ) && 1 === preg_match( '/^ORDE_[A-Za-z0-9-]+$/', $id ) ? $id : '';
	}

	/**
	 * Fetch the charge through GET /orders/{id} and check it against the WC order.
	 *
	 * @param Api       $api               API client.
	 * @param \WC_Order $order             WC order resolved from the webhook.
	 * @param array     $payload           Decoded webhook payload.
	 * @param string    $reference_id      Raw reference_id that passed the signature check.
	 * @param string    $charge_id         Expected charge id.
	 * @param bool      $is_current_charge Whether the ids and the amount stored on the order are of this charge.
	 */
	private function get_charge_from_order(
		Api $api,
		\WC_Order $order,
		array $payload,
		string $reference_id,
		string $charge_id,
		bool $is_current_charge = true
	): ?array {
		$pagbank_order_id = $is_current_charge ? (string) $order->get_meta( '_pagbank_order_id' ) : '';

		// Checkout PagBank stores no order id; the payload id is safe because the response is re-validated.
		if ( '' === $pagbank_order_id ) {
			$pagbank_order_id = self::get_payload_order_id( $payload );
		}

		$context = array(
			'order_id'         => $order->get_id(),
			'pagbank_order_id' => $pagbank_order_id,
			'charge_id'        => $charge_id,
		);

		if ( '' === $pagbank_order_id ) {
			$this->log( sprintf( 'Webhook of order %d not verified: it has no PagBank order id to look up', $order->get_id() ), $context, 'error' );

			return null;
		}

		$pagbank_order = $api->get_order( $pagbank_order_id );

		if ( is_wp_error( $pagbank_order ) ) {
			$context['error_code'] = $pagbank_order->get_error_code();
			$this->log( sprintf( 'Webhook of order %d not verified: PagBank did not return its order', $order->get_id() ), $context, 'error' );

			return null;
		}

		// No stored amount (older orders, Checkout PagBank): the order total can't stand in for it, as interest,
		// the 1-cent card check and cent truncation make them differ; the signed reference already binds the charge.
		$stored_amount = $is_current_charge ? $order->get_meta( '_pagbank_charge_amount' ) : '';
		$amount_cents  = is_numeric( $stored_amount ) ? (int) $stored_amount : null;

		$charge = self::verify_order_charge(
			$pagbank_order,
			$pagbank_order_id,
			$reference_id,
			$charge_id,
			$amount_cents,
			$order->get_currency()
		);

		if ( is_string( $charge ) ) {
			$context['reason'] = $charge;

			if ( 'amount_mismatch' === $charge ) {
				$context['expected_amount'] = $amount_cents;
				$context['received_amount'] = self::find_charge_amount( $pagbank_order, $charge_id );
			}
			$this->log( sprintf( 'Webhook of order %d not verified: the order in PagBank is different (%s)', $order->get_id(), $context['reason'] ), $context, 'error' );

			return null;
		}

		$this->log( sprintf( 'Webhook of order %d verified through its order in PagBank', $order->get_id() ), $context, 'debug' );

		return $charge;
	}

	/**
	 * Whether the charge is the card check of a zero-amount subscription sign-up.
	 *
	 * @param \WC_Order $order     WC order.
	 * @param string    $charge_id Charge id.
	 */
	public static function is_card_check_charge( \WC_Order $order, string $charge_id ): bool {
		$card_check_charge_id = (string) $order->get_meta( '_pagbank_card_check_charge_id' );

		return '' !== $card_check_charge_id && $card_check_charge_id === $charge_id;
	}

	/**
	 * Prepare the order for a payment whose charge PagBank only creates later, on its own page or app.
	 *
	 * The caller saves the order.
	 *
	 * @param \WC_Order $order           WC order.
	 * @param int       $requested_cents Amount the customer will be asked for.
	 */
	public static function forget_current_charge( \WC_Order $order, int $requested_cents ): void {
		// A card declined at the checkout is only known by its decline note.
		self::add_previous_charges(
			$order,
			array(
				(string) $order->get_meta( '_pagbank_charge_id' ),
				(string) $order->get_meta( DeclineReasons::NOTE_META_KEY ),
			)
		);
		$order->delete_meta_data( '_pagbank_charge_id' );
		$order->delete_meta_data( '_pagbank_charge_amount' );
		PaymentDetails::forget( $order );
		ChargeRefund::forget_refunds( $order );
		$order->delete_meta_data( '_pagbank_order_id' );
		$order->update_meta_data( self::PAGE_DIFFERENCE_META, $requested_cents - Helpers::format_money_cents( (float) $order->get_total() ) );
	}

	/**
	 * Remember charges whose webhooks only matter to the order when they are paid.
	 *
	 * The caller saves the order.
	 *
	 * @param \WC_Order     $order      WC order.
	 * @param array<string> $charge_ids Charge ids, empty ones are left out.
	 */
	public static function add_previous_charges( \WC_Order $order, array $charge_ids ): void {
		$charge_ids = array_merge( self::get_previous_charge_ids( $order ), $charge_ids );

		$order->update_meta_data( self::PREVIOUS_CHARGES_META, array_values( array_unique( array_filter( $charge_ids ) ) ) );
	}

	/**
	 * Charges of earlier attempts to pay the order.
	 *
	 * @param \WC_Order $order WC order.
	 * @return array<string>
	 */
	private static function get_previous_charge_ids( \WC_Order $order ): array {
		$charge_ids = $order->get_meta( self::PREVIOUS_CHARGES_META );

		return is_array( $charge_ids ) ? $charge_ids : array();
	}

	/**
	 * Declined charges that already failed the order.
	 *
	 * @param \WC_Order $order WC order.
	 * @return array<string>
	 */
	private static function get_failed_charge_ids( \WC_Order $order ): array {
		$charge_ids = $order->get_meta( self::FAILED_CHARGES_META );

		return is_array( $charge_ids ) ? $charge_ids : array();
	}

	/**
	 * Remember that a declined charge failed the order. The caller saves it with the status.
	 *
	 * @param \WC_Order $order     WC order.
	 * @param string    $charge_id Charge id.
	 */
	public static function add_failed_charge( \WC_Order $order, string $charge_id ): void {
		$order->update_meta_data(
			self::FAILED_CHARGES_META,
			array_values( array_unique( array( ...self::get_failed_charge_ids( $order ), $charge_id ) ) )
		);
	}

	/**
	 * Whether a CANCELED charge only reflects refunds of it already recorded on the order.
	 *
	 * @param \WC_Order $order  WC order.
	 * @param array     $charge Verified charge.
	 */
	public static function is_cancel_covered_by_refunds( \WC_Order $order, array $charge ): bool {
		if ( $order->has_status( 'refunded' ) ) {
			return true;
		}

		$refunded_cents = Helpers::format_money_cents( (float) $order->get_total_refunded() ) - (int) $order->get_meta( ChargeRefund::REFUNDED_BEFORE_META );
		$charge_id      = (string) ( $charge['id'] ?? $order->get_meta( '_pagbank_charge_id' ) );
		$refunded_cents = (int) apply_filters( 'pagbank_order_refunded_cents', $refunded_cents, $order, $charge_id );

		if ( $refunded_cents <= 0 ) {
			return false;
		}

		$to_cover = $charge['amount']['summary']['refunded'] ?? null;

		if ( ! is_int( $to_cover ) || $to_cover <= 0 ) {
			$to_cover = $charge['amount']['value'] ?? null;
		}

		if ( ! is_int( $to_cover ) ) {
			$to_cover = (int) round( (float) $order->get_total() * 100 );
		}

		return $refunded_cents >= $to_cover;
	}

	/**
	 * PagBank environment the order was created in.
	 *
	 * @param \WC_Order $order WC order.
	 */
	private static function get_order_environment( \WC_Order $order ): string {
		$environment = $order->get_meta( '_pagbank_environment' );

		return is_string( $environment ) && '' !== $environment ? $environment : 'production';
	}

	/**
	 * Apply a verified charge status to the WC order.
	 *
	 * @param \WC_Order $order     WC order resolved from the webhook.
	 * @param array     $charge    Charge verified through the PagBank API.
	 * @param string    $charge_id Charge id the webhook was verified against.
	 * @param bool      $is_check  Whether the plugin asked for the charge, without a webhook.
	 * @return string What was done, for logging.
	 */
	public static function apply_charge_status( \WC_Order $order, array $charge, string $charge_id, bool $is_check = false ): string {
		$canonical_status    = isset( $charge['status'] ) ? (string) $charge['status'] : '';
		$canonical_charge_id = isset( $charge['id'] ) ? (string) $charge['id'] : $charge_id;

		// The card check is refunded right after it is paid, so its webhooks never describe the order's payment.
		if ( self::is_card_check_charge( $order, $canonical_charge_id ) ) {
			return 'card-check-ignored';
		}

		// The checkout already refused this charge for lacking 3DS authentication and failed the order.
		if ( ThreeDSAuthentication::is_rejected_charge( $order->get_meta( ThreeDSAuthentication::REJECTED_CHARGE_META ), $canonical_charge_id ) ) {
			return ChargeRefund::handle_rejected_charge_webhook( $order, $canonical_charge_id, $charge, self::get_order_environment( $order ) );
		}

		// Only a payment still counts, such as a Pix whose code the customer kept. A refunded charge also reports PAID.
		$is_payment = 'PAID' === $canonical_status && empty( $charge['amount']['summary']['refunded'] );

		if (
			! $is_payment
			&& (string) $order->get_meta( '_pagbank_charge_id' ) !== $canonical_charge_id
			&& in_array( $canonical_charge_id, self::get_previous_charge_ids( $order ), true )
		) {
			return 'previous-charge-ignored';
		}

		// WooCommerce Subscriptions puts a failed renewal back to pending, and stops a retry whose order fails meanwhile.
		if ( 'DECLINED' === $canonical_status && in_array( $canonical_charge_id, self::get_failed_charge_ids( $order ), true ) ) {
			return 'already-failed';
		}

		PaymentDetails::record( $order, array( 'id' => $canonical_charge_id ) + $charge );

		/* translators: 1: charge status from API, 2: charge ID. */
		$note = __( 'PagBank webhook received. Status verified via API: %1$s. Charge: %2$s.', 'pagbank-for-woocommerce' );

		if ( $is_check ) {
			/* translators: 1: charge status from API, 2: charge ID. */
			$note = __( 'Payment checked in PagBank, without waiting for its webhook. Status: %1$s. Charge: %2$s.', 'pagbank-for-woocommerce' );
		}

		$order->add_order_note( sprintf( $note, $canonical_status, $canonical_charge_id ) );

		switch ( self::map_charge_status( $canonical_status ) ) {
			case 'on-hold':
				$order->update_status( 'on-hold', __( 'PagBank is reviewing the transaction.', 'pagbank-for-woocommerce' ) );

				// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Default order status.
				do_action( 'pagbank_order_on-hold', $order );

				return 'on-hold';
			case 'failed':
				OrderErrorAlerts::handle_declined_charge( self::get_order_environment( $order ), $order, $charge );
				InstallmentInterest::remove_unpaid( $order );
				self::add_failed_charge( $order, $canonical_charge_id );
				$order->update_status( 'failed', __( 'The payment was declined.', 'pagbank-for-woocommerce' ) );

				do_action( 'pagbank_order_failed', $order );

				return 'failed';
			case 'completed':
				// A partial refund keeps the charge PAID; completing again repeats notes and pagbank_order_completed.
				if ( $order->is_paid() ) {
					// Marked as paid by hand before this webhook.
					InstallmentInterest::restore_paid( $order, $canonical_charge_id );

					if ( $is_payment ) {
						SellerFeeQuote::schedule( $order, $canonical_charge_id );
					}

					return 'already-paid';
				}

				$can_complete = ThreeDSAuthentication::can_complete_from_webhook(
					$order->get_payment_method(),
					(string) $order->get_meta( ThreeDSAuthentication::REQUIRED_META ),
					(string) $order->get_meta( ThreeDSAuthentication::STATUS_META ),
					$charge
				);

				if ( ! $can_complete ) {
					return OrderErrorAlerts::handle_unauthenticated_payment( $order, array( 'id' => $canonical_charge_id ) + $charge );
				}

				InstallmentInterest::restore_paid( $order, $canonical_charge_id );

				if ( ! self::complete_payment( $order, $canonical_charge_id ) ) {
					return 'already-paid';
				}

				ChargeRefund::set_charge( $order, $canonical_charge_id );
				$order->save_meta_data();

				do_action( 'pagbank_order_completed', $order );

				return 'completed';
			case 'cancelled':
				if ( self::is_cancel_covered_by_refunds( $order, $charge ) ) {
					$order->add_order_note(
						__( 'PagBank reported the charge as cancelled after the order was refunded. The order status was not changed.', 'pagbank-for-woocommerce' )
					);

					return 'refunded-kept';
				}

				InstallmentInterest::remove_unpaid( $order );
				$order->update_status( 'cancelled', __( 'The payment was cancelled.', 'pagbank-for-woocommerce' ) );

				do_action( 'pagbank_order_cancelled', $order );

				return 'cancelled';
			default:
				return 'ignored';
		}
	}

	/**
	 * Whether the order is now to be paid with a method that is not from PagBank.
	 *
	 * A PagBank method that was turned off is not one: its webhooks say nothing about another payment.
	 *
	 * @param \WC_Order $order WC order.
	 */
	private static function has_method_of_another_plugin( \WC_Order $order ): bool {
		return ! str_starts_with( $order->get_payment_method(), 'pagbank_' );
	}

	/**
	 * Whether the order still waits for a payment.
	 *
	 * @param \WC_Order $order WC order.
	 */
	public static function is_unpaid( \WC_Order $order ): bool {
		return self::can_be_completed( $order ) && ! ( $order->has_status( 'cancelled' ) && $order->get_date_paid() );
	}

	/**
	 * Whether payment_complete() takes the status of the order.
	 *
	 * @param \WC_Order $order WC order.
	 */
	private static function can_be_completed( \WC_Order $order ): bool {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
		$statuses = apply_filters( 'woocommerce_valid_order_statuses_for_payment_complete', array( 'on-hold', 'pending', 'failed', 'cancelled' ), $order );

		return $order->has_status( $statuses );
	}

	/**
	 * Whether this charge already paid the order.
	 *
	 * Not for an order cancelled after the payment, which the charge pays again when a chargeback is reversed.
	 *
	 * @param \WC_Order $order     WC order.
	 * @param string    $charge_id Charge id.
	 */
	public static function is_paid_by( \WC_Order $order, string $charge_id ): bool {
		return ! self::can_be_completed( $order ) && (string) $order->get_transaction_id() === $charge_id;
	}

	/**
	 * Complete the payment of an order, unless another request already completed it with this charge.
	 *
	 * The checkout and the webhook of the same charge may both get here, each with its own copy of the order, and
	 * WooCommerce would repeat the notes, the e-mails and the hooks for a copy that still looks unpaid.
	 *
	 * @param \WC_Order $order     WC order.
	 * @param string    $charge_id Charge id.
	 * @return bool Whether this request completed the payment.
	 */
	public static function complete_payment( \WC_Order $order, string $charge_id ): bool {
		global $wpdb;

		$lock = null;

		// Reading the order again is not enough: both requests may read it before either one saves it. WooCommerce saves
		// the status before the e-mails, so a request that gives up waiting still finds the order paid.
		if ( $wpdb instanceof \wpdb ) {
			// Hashed because locks are shared by the whole database server and limited to 64 characters.
			$lock = 'pagbank_complete_' . md5( DB_NAME . '|' . $wpdb->prefix . '|' . $order->get_id() );

			$wpdb->query( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) );
		}

		try {
			$fresh_order = Helpers::get_fresh_order( $order->get_id() );

			if ( null !== $fresh_order && self::is_paid_by( $fresh_order, $charge_id ) ) {
				return false;
			}

			$order->payment_complete( $charge_id );

			return true;
		} finally {
			if ( null !== $lock ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}
	}

	/**
	 * Whether a charge found by its id may belong to another order.
	 *
	 * PagBank repeats the reference the plugin gave to a charge, but its documentation shows another one on the
	 * charges of Checkout PagBank. So a difference asks for the PagBank order of the charge instead of refusing it.
	 *
	 * @param array  $charge       Charge returned by Api::get_charge().
	 * @param string $reference_id Raw reference_id that passed the webhook signature check.
	 */
	public static function has_other_reference( array $charge, string $reference_id ): bool {
		return ! in_array( (string) ( $charge['reference_id'] ?? '' ), array( '', $reference_id ), true );
	}

	/**
	 * Interest the customer paid in a charge, or null when its amount does not pay the order.
	 *
	 * @param \WC_Order $order WC order.
	 * @param array     $charge Verified charge.
	 * @param int       $due    What the order owes, in cents and without the interest of a charge that did not pay it.
	 * @param int       $known  Interest of this charge that the order already has, in cents and part of what it owes.
	 */
	private static function get_paid_interest( \WC_Order $order, array $charge, int $due, int $known ): ?int {
		$value = (int) $charge['amount']['value'];

		if ( $known > 0 ) {
			// The page of an older version is not held to the amount.
			$is_older_page = in_array( $order->get_payment_method(), self::PAGE_METHODS, true ) && '' === $order->get_meta( self::PAGE_DIFFERENCE_META );

			return $value === $due || $is_older_page ? $known : null;
		}

		$interest = (int) ( $charge['amount']['fees']['buyer']['interest']['total'] ?? 0 );

		if ( $value === $due + $interest ) {
			return $interest;
		}

		if ( ! in_array( $order->get_payment_method(), self::PAGE_METHODS, true ) ) {
			return null;
		}

		if ( $value === $due ) {
			return 0;
		}

		// The charges of PagBank's page tell their interest in production, but its documentation does not promise it.
		if ( $value > $due && 0 === $interest && 1 < (int) ( $charge['payment_method']['installments'] ?? 1 ) ) {
			return $value - $due;
		}

		return '' === $order->get_meta( self::PAGE_DIFFERENCE_META ) ? 0 : null;
	}

	/**
	 * Apply a verified charge, whether or not the order has it.
	 *
	 * @param \WC_Order $order            WC order resolved from the webhook.
	 * @param array     $charge           Charge verified through the PagBank API.
	 * @param string    $charge_id        Charge id the webhook was verified against.
	 * @param string    $pagbank_order_id PagBank order of the charge.
	 * @param bool      $is_check         Whether the plugin asked for the charge, without a webhook.
	 * @return string What was done, for logging.
	 */
	public static function apply_charge( \WC_Order $order, array $charge, string $charge_id, string $pagbank_order_id, bool $is_check = false ): string {
		$stored_charge_id = (string) $order->get_meta( '_pagbank_charge_id' );

		if (
			! self::has_method_of_another_plugin( $order )
			&& ( $stored_charge_id === $charge_id || ( '' === $stored_charge_id && 'PAID' !== ( $charge['status'] ?? '' ) ) )
		) {
			return self::apply_charge_status( $order, $charge, $charge_id, $is_check );
		}

		return self::apply_other_charge( $order, array( 'id' => $charge_id ) + $charge, $pagbank_order_id, $is_check );
	}

	/**
	 * Apply the payment of a charge the order does not know.
	 *
	 * It happens when PagBank creates the charge on its page, when its answer to the checkout was lost, or when an
	 * earlier attempt is paid late.
	 *
	 * @param \WC_Order $order            WC order resolved from the webhook.
	 * @param array     $charge           Charge verified through the PagBank API.
	 * @param string    $pagbank_order_id PagBank order of the charge.
	 * @param bool      $is_check         Whether the plugin asked for the charge, without a webhook.
	 * @return string What was done, for logging.
	 */
	public static function apply_other_charge( \WC_Order $order, array $charge, string $pagbank_order_id, bool $is_check = false ): string {
		$charge_id = (string) $charge['id'];

		if (
			'PAID' !== $charge['status']
			|| ! empty( $charge['amount']['summary']['refunded'] )
			|| self::is_card_check_charge( $order, $charge_id )
			|| ThreeDSAuthentication::is_rejected_charge( $order->get_meta( ThreeDSAuthentication::REJECTED_CHARGE_META ), $charge_id )
		) {
			return 'other-charge-ignored';
		}

		if ( self::has_method_of_another_plugin( $order ) ) {
			// The merchant may have only edited the method of an order this charge had paid.
			return (string) $order->get_transaction_id() === $charge_id
				? 'other-charge-ignored'
				: OrderErrorAlerts::handle_payment_of_another_method( $order, $charge );
		}

		if ( ! self::is_unpaid( $order ) ) {
			$paid_by = (string) $order->get_transaction_id();

			// Without one, the merchant marked the order as paid by hand and this may be its only payment.
			return '' !== $paid_by && $paid_by !== $charge_id
				? OrderErrorAlerts::handle_second_payment( $order, $charge, $paid_by )
				: 'other-charge-ignored';
		}

		// A free order owes nothing: this is its card check, whose id the checkout has not saved yet.
		if ( Helpers::format_money_cents( (float) $order->get_total() ) <= 0 ) {
			return 'other-charge-ignored';
		}

		// Each side may carry the installment interest of its own charge. The one already paid stays on the order.
		$unpaid_interest = InstallmentInterest::get_unpaid_total( $order );
		$due             = Helpers::format_money_cents( (float) $order->get_total() - $unpaid_interest );
		$is_page_method  = in_array( $order->get_payment_method(), self::PAGE_METHODS, true );

		if ( $is_page_method ) {
			$due += (int) $order->get_meta( self::PAGE_DIFFERENCE_META );
		}

		// The charge may have paid the order before, as when a chargeback is won.
		$known_interest = Helpers::format_money_cents( InstallmentInterest::get_paid_total( $order, $charge_id ) );
		$interest       = self::get_paid_interest( $order, $charge, $due, $known_interest );

		if ( null === $interest ) {
			$missing_interest = $known_interest > 0 ? 0 : (int) ( $charge['amount']['fees']['buyer']['interest']['total'] ?? 0 );

			return OrderErrorAlerts::handle_amount_mismatch( $order, $charge, $due + $missing_interest );
		}

		// The page of PagBank takes cards without 3DS, and the requirement on the order is of an earlier card.
		$is_page_charge = $is_page_method && '' === (string) $order->get_meta( '_pagbank_charge_id' );

		// Whatever method the order has now, and without the stored status, which is of another charge.
		$payment_method = 'CREDIT_CARD' === ( $charge['payment_method']['type'] ?? '' ) && ! $is_page_charge ? 'pagbank_credit_card' : $order->get_payment_method();

		if ( ! ThreeDSAuthentication::can_complete_from_webhook( $payment_method, (string) $order->get_meta( ThreeDSAuthentication::REQUIRED_META ), '', $charge ) ) {
			return OrderErrorAlerts::handle_unauthenticated_payment( $order, $charge );
		}

		$order->delete_meta_data( ThreeDSAuthentication::STATUS_META );

		InstallmentInterest::replace( $order, $charge_id, InstallmentInterest::get_fee_name( $charge ), $interest );
		if ( '' !== $pagbank_order_id ) {
			$order->update_meta_data( '_pagbank_order_id', $pagbank_order_id );
		}
		$order->update_meta_data( '_pagbank_charge_amount', (int) $charge['amount']['value'] );
		ChargeRefund::set_charge( $order, $charge_id );
		$order->save_meta_data();

		/**
		 * Fires before the payment of a charge that only the webhook told about.
		 *
		 * It is not pagbank_order_created: the request is lost, and the charge of an earlier attempt was already announced.
		 *
		 * @param \WC_Order $order  WC order.
		 * @param array     $charge Verified charge.
		 */
		do_action( 'pagbank_order_charge_replaced', $order, $charge );

		return self::apply_charge_status( $order, $charge, $charge_id, $is_check );
	}

	/**
	 * Answer a request that is not a JSON webhook. The same payment always comes in a JSON one too.
	 *
	 * @param string $input        Request body.
	 * @param string $content_type Content-Type header.
	 * @param string $user_agent   User-Agent header.
	 */
	private function ignore_other_format( string $input, string $content_type, string $user_agent ): void {
		$notification = self::parse_legacy_notification( $input );

		if ( null !== $notification ) {
			$this->log(
				'Notification of the older PagBank API ignored, as expected: the plugin uses the JSON webhook that PagBank sends for the same payment. Nothing to fix',
				$notification
			);

			wp_send_json_success( array( 'message' => 'Notification of the older API ignored. The JSON webhook is used instead.' ), 200 );
		}

		// Anyone can post here, so the body and the other headers are left out.
		$this->log(
			'Request ignored: it is not a webhook of PagBank, which are in JSON',
			array(
				'content_type' => substr( $content_type, 0, 200 ),
				'user_agent'   => substr( $user_agent, 0, 200 ),
				'body_length'  => strlen( $input ),
			),
			'warning'
		);

		wp_send_json_error( array( 'message' => 'Invalid content type. Webhook will not be processed.' ), 200 );
	}

	/**
	 * Handle webhook.
	 */
	public function handle(): void {
		try {
			$input   = (string) file_get_contents( 'php://input' );
			$headers = array_change_key_case( getallheaders(), CASE_LOWER );

			$content_type = $headers['content-type'] ?? '';

			if ( ! self::is_json( $content_type ) ) {
				$this->ignore_other_format( $input, $content_type, (string) ( $headers['user-agent'] ?? '' ) );
			}

			$payload     = json_decode( $input, true );
			$test_answer = WebhookTest::get_answer( $payload );

			if ( null !== $test_answer ) {
				$this->log( 'Webhook test received: the requests sent to the store reach the plugin' );
				wp_send_json( $test_answer, 200 );
			}

			$this->log( 'Webhook received from PagBank', is_array( $payload ) ? array( 'payload' => $payload ) : array( 'invalid_json_length' => strlen( $input ) ) );

			$raw_reference_id = isset( $payload['reference_id'] ) ? $payload['reference_id'] : null;
			$parsed           = self::parse_reference_id( $raw_reference_id );

			if ( null === $parsed ) {
				$this->log(
					'Webhook refused: its reference_id is not one the plugin creates, so the payment may be of another system',
					array(
						'reference_id' => $raw_reference_id,
					),
					'warning'
				);
				wp_send_json_error(
					array(
						'message' => __( 'Order not found.', 'pagbank-for-woocommerce' ),
					),
					400
				);
			}

			$order = self::resolve_order_from_reference( $parsed );

			if ( ! $order ) {
				$this->log(
					sprintf( 'Webhook refused: the store has no order %d with this reference, so the payment may be of another store', $parsed['order_id'] ),
					array(
						'order_id'       => $parsed['order_id'],
						'reference_kind' => $parsed['kind'],
					),
					'warning'
				);
				wp_send_json_error(
					array(
						'message' => __( 'Order not found.', 'pagbank-for-woocommerce' ),
					),
					400
				);
			}

			$order_id = $order->get_id();
			// A Pix or boleto paid after the customer chose another method: the merchant must know.
			$is_late_payment = self::has_method_of_another_plugin( $order ) && 'PAID' === ( $payload['charges'][0]['status'] ?? '' );

			if ( ! $is_late_payment && ! in_array( $order->get_payment_method(), PaymentGateways::get_gateway_ids(), true ) ) {
				$this->log(
					sprintf( 'Webhook of order %d refused: the payment method of the order is not from PagBank', $order_id ),
					array(
						'order_id'       => $order_id,
						'payment_method' => $order->get_payment_method(),
					),
					'warning'
				);
				wp_send_json_error(
					array(
						'message' => __( 'Invalid order.', 'pagbank-for-woocommerce' ),
					),
					400
				);
			}

			$webhook_charge_id = isset( $payload['charges'][0]['id'] ) ? (string) $payload['charges'][0]['id'] : '';
			$stored_charge_id  = (string) $order->get_meta( '_pagbank_charge_id' );

			if ( '' === $webhook_charge_id ) {
				$this->log(
					sprintf( 'Webhook of order %d refused: it has no charge', $order_id ),
					array(
						'order_id' => $order_id,
					),
					'warning'
				);
				wp_send_json_error(
					array(
						'message' => __( 'Charge not found in the webhook.', 'pagbank-for-woocommerce' ),
					),
					400
				);
			}

			$is_other_charge = $is_late_payment || ( '' !== $stored_charge_id && $stored_charge_id !== $webhook_charge_id );

			// Only a payment matters from a charge the order does not know.
			if ( $is_other_charge && 'PAID' !== ( $payload['charges'][0]['status'] ?? '' ) ) {
				$this->log(
					sprintf( 'Webhook of order %d ignored as expected: it is not a payment, and its charge is not the current one of the order', $order_id ),
					array(
						'order_id'          => $order_id,
						'status'            => $payload['charges'][0]['status'] ?? '',
						'webhook_charge_id' => $webhook_charge_id,
						'stored_charge_id'  => $stored_charge_id,
					)
				);
				wp_send_json_error(
					array(
						'message' => __( 'Mismatched charge.', 'pagbank-for-woocommerce' ),
					),
					400
				);
			}

			$charge_id   = $webhook_charge_id;
			$environment = self::get_order_environment( $order );

			// Same source as this handler's own entries, so a failed verification
			// shows the HTTP status and body next to it.
			$api = new Api( $environment, 'pagbank_webhook' );
			// Of an unknown charge, only its PagBank order proves that it belongs to this WC order.
			$charge = $is_other_charge
				? $this->get_charge_from_order( $api, $order, $payload, (string) $raw_reference_id, $charge_id, false )
				: $api->get_charge( $charge_id );

			if ( '' === $stored_charge_id && is_array( $charge ) && self::has_other_reference( $charge, (string) $raw_reference_id ) ) {
				$this->log(
					sprintf( 'Webhook of order %d: the charge has another reference, checking its order in PagBank', $order_id ),
					array(
						'order_id'  => $order_id,
						'charge_id' => $charge_id,
					),
					'debug'
				);

				$charge = $this->get_charge_from_order( $api, $order, $payload, (string) $raw_reference_id, $charge_id, false );
			}

			if ( is_wp_error( $charge ) ) {
				$this->log(
					sprintf( 'Webhook of order %d: PagBank did not return the charge, checking its order instead', $order_id ),
					array(
						'order_id'   => $order_id,
						'charge_id'  => $charge_id,
						'error_code' => $charge->get_error_code(),
					),
					Api::ERROR_SANDBOX_CHARGE === $charge->get_error_code() ? 'debug' : 'warning'
				);

				$charge = $this->get_charge_from_order(
					$api,
					$order,
					$payload,
					(string) $raw_reference_id,
					$charge_id,
					'' !== $stored_charge_id
				);
			}

			if ( null === $charge ) {
				// Fail-closed: 5xx tells PagBank to retry the webhook later.
				wp_send_json_error(
					array(
						'message' => __( 'Failed to verify the charge with the PagBank API. Please try again later.', 'pagbank-for-woocommerce' ),
					),
					503
				);
			}

			$canonical_status = isset( $charge['status'] ) ? (string) $charge['status'] : '';

			// The checkout may have stored the charge meanwhile.
			if ( $stored_charge_id !== $charge_id ) {
				$order = Helpers::get_fresh_order( $order_id ) ?? $order;
			}

			$outcome = self::apply_charge( $order, $charge, $charge_id, self::get_payload_order_id( $payload ) );

			$this->log(
				sprintf( 'Webhook of order %d processed, status %s: %s', $order_id, $canonical_status, self::describe_outcome( $outcome ) ),
				array(
					'order_id'  => $order_id,
					'charge_id' => $charge_id,
					'status'    => $canonical_status,
					'outcome'   => $outcome,
				)
			);

			wp_send_json_success(
				array(
					'message' => 'Webhook processed successfully',
				),
				200
			);
		} catch ( Exception $e ) {
			$this->log( 'Webhook not processed: ' . $e->getMessage(), array( 'exception' => $e::class ), 'error' );

			wp_send_json_error(
				array(
					'message' => 'Error while processing the webhook.',
				),
				400
			);
		}

		wp_die();
	}
}
