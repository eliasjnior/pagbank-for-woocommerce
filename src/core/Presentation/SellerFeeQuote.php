<?php
/**
 * Quote of the fee PagBank takes from the store on a paid charge.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Throwable;
use WC_Order;
use WP_Error;

/**
 * Class SellerFeeQuote.
 *
 * Asked in the background, so it can neither delay nor fail a payment. It is a simulation, not the settled
 * deduction, which PagBank does not tell in the charge.
 */
class SellerFeeQuote {

	/**
	 * Order meta with the quote.
	 */
	public const META = '_pagbank_seller_fee_quote';

	/**
	 * Action Scheduler hook that asks for the quote.
	 */
	public const HOOK = 'pagbank_woocommerce_quote_seller_fee';

	/**
	 * Seconds before each attempt. The first one lets the payment finish saving the order.
	 */
	private const DELAYS = array( 30, 300, 3600, 21600 );

	/**
	 * Charge types with a quote. PagBank answers none for debit cards.
	 */
	private const TYPES = array( 'CREDIT_CARD', 'PIX', 'BOLETO' );

	/**
	 * Instance.
	 */
	private static ?SellerFeeQuote $instance = null;

	/**
	 * Get instance.
	 */
	public static function get_instance(): SellerFeeQuote {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Initialize hooks.
	 */
	public function __construct() {
		// The checkout, the renewals and the webhook all pay the order through it.
		add_action( 'woocommerce_payment_complete', array( $this, 'handle_payment_complete' ), 10, 2 );
		add_action( self::HOOK, array( $this, 'handle_action' ), 10, 3 );
	}

	/**
	 * Schedule the quote of an order that was just paid.
	 *
	 * @param mixed $order_id       Order ID.
	 * @param mixed $transaction_id Charge that paid the order.
	 */
	public function handle_payment_complete( $order_id = 0, $transaction_id = '' ): void {
		$order = Hooks::resolve_order( $order_id );

		if ( null !== $order && is_string( $transaction_id ) ) {
			self::schedule( $order, $transaction_id );
		}
	}

	/**
	 * Schedule the quote of a paid charge, once.
	 *
	 * @param WC_Order $order     Order.
	 * @param string   $charge_id Charge ID.
	 */
	public static function schedule( WC_Order $order, string $charge_id ): void {
		if (
			! str_starts_with( $charge_id, 'CHAR_' )
			|| ! str_starts_with( $order->get_payment_method(), 'pagbank_' )
			|| 'pagbank_debit_card' === $order->get_payment_method()
			|| WebhookHandler::is_card_check_charge( $order, $charge_id )
			|| null !== self::get( $order, $charge_id )
		) {
			return;
		}

		try {
			self::schedule_attempt( $order->get_id(), $charge_id, 0 );
		} catch ( Throwable $e ) {
			// The payment that called this goes on without a quote.
			wc_get_logger()->warning(
				sprintf( 'The PagBank fee of order %d could not be scheduled to be read: %s', $order->get_id(), $e->getMessage() ),
				array(
					'source'   => 'pagbank_seller_fee',
					'order_id' => $order->get_id(),
				)
			);
		}
	}

	/**
	 * Schedule an attempt.
	 *
	 * @param int    $order_id  Order ID.
	 * @param string $charge_id Charge ID.
	 * @param int    $attempt   Attempts already made.
	 */
	private static function schedule_attempt( int $order_id, string $charge_id, int $attempt ): void {
		$args = array( $order_id, $charge_id, $attempt );

		if ( ! as_has_scheduled_action( self::HOOK, $args, 'pagbank-for-woocommerce' ) ) {
			as_schedule_single_action( time() + self::DELAYS[ $attempt ], self::HOOK, $args, 'pagbank-for-woocommerce' );
		}
	}

	/**
	 * Action Scheduler callback.
	 *
	 * @param mixed $order_id  Order ID.
	 * @param mixed $charge_id Charge ID.
	 * @param mixed $attempt   Attempts already made.
	 */
	public function handle_action( $order_id = 0, $charge_id = '', $attempt = 0 ): void {
		$order = Helpers::get_fresh_order( (int) $order_id );

		if ( null === $order ) {
			return;
		}

		$environment = (string) $order->get_meta( '_pagbank_environment' );

		self::run( new Api( '' !== $environment ? $environment : 'production', 'pagbank_seller_fee' ), $order, (string) $charge_id, (int) $attempt );
	}

	/**
	 * Ask for the quote and save it, trying again later when PagBank does not answer.
	 *
	 * @param Api      $api       API client.
	 * @param WC_Order $order     Order.
	 * @param string   $charge_id Charge ID.
	 * @param int      $attempt   Attempts already made.
	 */
	public static function run( Api $api, WC_Order $order, string $charge_id, int $attempt ): void {
		if ( ! self::is_current( $order, $charge_id ) || null !== self::get( $order, $charge_id ) ) {
			return;
		}

		// Read again instead of kept since the payment: the BIN must not be stored, not even in the scheduled action.
		$charge = ChargeRefund::find_charge( $api, $order, $charge_id );
		$fee    = null === $charge ? new WP_Error( 'http_request_failed' ) : self::quote( $api, $order, $charge );

		if ( is_wp_error( $fee ) ) {
			if ( self::is_temporary( $fee ) && isset( self::DELAYS[ $attempt + 1 ] ) ) {
				self::schedule_attempt( $order->get_id(), $charge_id, $attempt + 1 );
			}

			return;
		}

		// The order may have changed while PagBank answered.
		$order = Helpers::get_fresh_order( $order->get_id() );

		if ( null === $fee || null === $order || ! self::is_current( $order, $charge_id ) ) {
			return;
		}

		$order->update_meta_data(
			self::META,
			array(
				'order_id'  => $order->get_id(),
				'charge_id' => $charge_id,
				'amount'    => $charge['amount']['value'],
				'fee'       => $fee,
				'currency'  => 'BRL',
				'quoted_at' => gmdate( 'c' ),
			)
		);
		$order->save_meta_data();
	}

	/**
	 * Quote of a charge of the order, or null when there is none.
	 *
	 * @param WC_Order $order     Order.
	 * @param string   $charge_id Charge ID.
	 * @return array{amount: int, fee: int}|null
	 */
	public static function get( WC_Order $order, string $charge_id ): ?array {
		$quote = $order->get_meta( self::META );

		$is_valid = is_array( $quote )
			&& ( $quote['order_id'] ?? null ) === $order->get_id()
			&& ( $quote['charge_id'] ?? null ) === $charge_id
			&& is_int( $quote['fee'] ?? null )
			&& is_int( $quote['amount'] ?? null );

		return $is_valid ? $quote : null;
	}

	/**
	 * Whether the order still holds the charge.
	 *
	 * @param WC_Order $order     Order.
	 * @param string   $charge_id Charge ID.
	 */
	private static function is_current( WC_Order $order, string $charge_id ): bool {
		return '' !== $charge_id
			&& (string) $order->get_meta( '_pagbank_charge_id' ) === $charge_id
			&& ! ThreeDSAuthentication::is_rejected_charge( $order->get_meta( ThreeDSAuthentication::REJECTED_CHARGE_META ), $charge_id );
	}

	/**
	 * Fee of a charge.
	 *
	 * @param Api      $api    API client.
	 * @param WC_Order $order  Order.
	 * @param array    $charge Charge.
	 * @return int|WP_Error|null Cents, or null when PagBank cannot tell it.
	 */
	private static function quote( Api $api, WC_Order $order, array $charge ) {
		$query = self::get_query( $charge, PaymentDetails::get_order_interest( $order, (string) $charge['id'] ) );

		if ( null === $query ) {
			return null;
		}

		$response = $api->seller_fees( $query );

		return is_wp_error( $response ) ? $response : self::find_fee( $response, $charge );
	}

	/**
	 * Parameters that make the calculator repeat a paid charge, or null when the charge does not tell them all.
	 *
	 * @param array    $charge         Charge.
	 * @param int|null $order_interest Interest of the charge on the order, in cents.
	 */
	public static function get_query( array $charge, ?int $order_interest = null ): ?array {
		$type  = $charge['payment_method']['type'] ?? '';
		$value = $charge['amount']['value'] ?? null;

		if (
			! in_array( $type, self::TYPES, true )
			|| 'PAID' !== ( $charge['status'] ?? '' )
			|| 'BRL' !== ( $charge['amount']['currency'] ?? '' )
			|| ! is_int( $value )
			|| $value <= 0
		) {
			return null;
		}

		$query = array(
			'payment_methods'  => $type,
			'value'            => $value,
			'show_seller_fees' => 'true',
		);
		$bin   = $charge['payment_method']['card']['first_digits'] ?? '';

		if ( is_string( $bin ) && 1 === preg_match( '/^\d{6}/', $bin, $matches ) ) {
			$query['credit_card_bin'] = $matches[0];
		}

		return 'CREDIT_CARD' === $type ? self::add_plan( $query, $charge, $order_interest ) : $query;
	}

	/**
	 * Add the installment plan of a credit card charge.
	 *
	 * @param array    $query          Parameters.
	 * @param array    $charge         Charge.
	 * @param int|null $order_interest Interest of the charge on the order, in cents.
	 */
	private static function add_plan( array $query, array $charge, ?int $order_interest ): ?array {
		$installments = $charge['payment_method']['installments'] ?? null;
		$interest     = $charge['amount']['fees']['buyer']['interest'] ?? array(
			'total'        => 0,
			'installments' => 0,
		);
		$total        = $interest['total'] ?? null;
		$with         = $interest['installments'] ?? null;

		if (
			! isset( $query['credit_card_bin'] )
			|| ! is_int( $installments ) || $installments < 1
			|| ! is_int( $total ) || $total < 0 || $total >= $query['value']
			|| ! is_int( $with ) || $with < 0 || $with > $installments
			// When the order and the charge disagree, the plan is not known.
			|| ( null !== $order_interest && $order_interest !== $total )
		) {
			return null;
		}

		$free = $installments - $with;

		$query['value']           -= $total;
		$query['max_installments'] = $installments;
		// PagBank refuses 1, which means the same as 0.
		$query['max_installments_no_interest'] = 1 === $free ? 0 : $free;

		return $query;
	}

	/**
	 * Fee of the plan that matches the charge.
	 *
	 * @param array $response Answer of the calculator.
	 * @param array $charge   Charge.
	 * @return int|null Cents, or null when PagBank did not tell it.
	 */
	public static function find_fee( array $response, array $charge ): ?int {
		$type   = (string) $charge['payment_method']['type'];
		$method = $response['payment_methods'][ strtolower( $type ) ] ?? array();

		if ( 'CREDIT_CARD' !== $type ) {
			return self::read_fee( $method['amount'] ?? null, $charge );
		}

		$brand = strtolower( (string) ( $charge['payment_method']['card']['brand'] ?? '' ) );

		foreach ( (array) ( $method[ $brand ]['installment_plans'] ?? array() ) as $plan ) {
			if ( ( $plan['installments'] ?? null ) === $charge['payment_method']['installments'] ) {
				return self::read_fee( $plan['amount'] ?? null, $charge );
			}
		}

		return null;
	}

	/**
	 * Fee in an amount of PagBank, when it is of the same payment.
	 *
	 * Zero counts as unknown: PagBank has answered it to accounts that do pay a fee.
	 *
	 * @param mixed $amount Amount with its fees.
	 * @param array $charge Charge.
	 */
	private static function read_fee( $amount, array $charge ): ?int {
		$fee   = is_array( $amount ) ? ( $amount['fees']['seller']['total'] ?? null ) : null;
		$value = $charge['amount']['value'] ?? null;

		return is_int( $fee ) && $fee > 0 && $fee < $value && ( $amount['value'] ?? null ) === $value ? $fee : null;
	}

	/**
	 * Whether the same request may work later.
	 *
	 * @param WP_Error $error Error of the API client.
	 */
	private static function is_temporary( WP_Error $error ): bool {
		$data   = $error->get_error_data();
		$status = is_array( $data ) ? (int) ( $data['http_status'] ?? 0 ) : 0;

		return 0 === $status || in_array( $status, array( 408, 429 ), true ) || $status >= 500;
	}
}
