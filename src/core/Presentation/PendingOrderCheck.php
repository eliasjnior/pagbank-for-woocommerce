<?php
/**
 * Checks of the unpaid orders in PagBank, for when its webhooks do not arrive.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use WC_Order;
use WP_Error;

/**
 * Class PendingOrderCheck.
 *
 * Each order has its own Action Scheduler action, which schedules the next one while the payment may still arrive.
 */
class PendingOrderCheck {

	/**
	 * Option that turns the checks off.
	 */
	public const OPTION = 'woocommerce_pagbank_pending_order_check';

	/**
	 * Action Scheduler hook that checks an order.
	 */
	public const HOOK = 'pagbank_woocommerce_check_pending_order';

	/**
	 * Action Scheduler hook that looks for the orders without a check.
	 */
	private const SWEEP_HOOK = 'pagbank_woocommerce_sweep_pending_orders';

	/**
	 * Action Scheduler group.
	 */
	private const GROUP = 'pagbank-for-woocommerce';

	/**
	 * Order meta with when the order started to wait for the payment.
	 */
	private const SINCE_META = '_pagbank_check_since';

	/**
	 * Order meta that tells that the last check already ran.
	 */
	private const DONE_META = '_pagbank_check_done';

	/**
	 * Order meta with how the customer paid on the page of PagBank, for when PagBank does not answer later.
	 */
	private const RULE_META = '_pagbank_check_rule';

	/**
	 * Order meta with the expiration of each method that is paid with a code or on a page.
	 */
	private const EXPIRATION_META = array(
		'pagbank_pix'              => '_pagbank_pix_expiration_date',
		'pagbank_pay_with_pagbank' => '_pagbank_qrcode_expiration_date',
		'pagbank_checkout'         => '_pagbank_checkout_expiration_date',
	);

	/**
	 * Seconds after the expiration when the last check runs.
	 */
	private const EXPIRATION_GRACE = 600;

	/**
	 * Seconds between the checks of a payment made with a code or on a page.
	 */
	private const CODE_INTERVAL = 1200;

	/**
	 * Most orders that a sweep starts to check.
	 */
	private const SWEEP_LIMIT = 500;

	/**
	 * National holidays with a fixed date, when boletos do not clear.
	 */
	private const HOLIDAYS = array( '01-01', '04-21', '05-01', '09-07', '10-12', '11-02', '11-15', '11-20', '12-25' );

	/**
	 * Instance.
	 */
	private static ?PendingOrderCheck $instance = null;

	/**
	 * Get instance.
	 */
	public static function get_instance(): PendingOrderCheck {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Initialize hooks.
	 */
	public function __construct() {
		add_action( 'woocommerce_order_status_on-hold', array( $this, 'handle_waiting_order' ) );
		add_action( self::HOOK, array( $this, 'handle_action' ) );
		add_action( self::SWEEP_HOOK, array( $this, 'sweep' ) );
		// Reaches the orders from before an update or from while the plugin was off.
		add_action( ConnectHealth::CRON_HOOK, array( $this, 'sweep' ) );
		add_filter( 'woocommerce_cancel_unpaid_order', array( $this, 'check_before_cancelling' ), 20, 2 );
	}

	/**
	 * Whether the store wants the checks.
	 */
	public static function is_enabled(): bool {
		return 'no' !== get_option( self::OPTION, 'yes' );
	}

	/**
	 * Turn the checks on or off.
	 *
	 * @param bool $enabled Whether to check the orders.
	 */
	public static function set_enabled( bool $enabled ): void {
		if ( self::is_enabled() === $enabled ) {
			return;
		}

		update_option( self::OPTION, $enabled ? 'yes' : 'no' );

		if ( $enabled ) {
			as_schedule_single_action( time(), self::SWEEP_HOOK, array(), self::GROUP );
		} else {
			self::unschedule();
		}
	}

	/**
	 * Remove every scheduled check, also on plugin deactivation.
	 */
	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK );
			as_unschedule_all_actions( self::SWEEP_HOOK );
		}
	}

	/**
	 * Start the checks of an order that now waits for the payment.
	 *
	 * @param mixed $order_id Order ID.
	 */
	public function handle_waiting_order( $order_id = 0 ): void {
		$order = Hooks::resolve_order( $order_id );

		if ( null !== $order ) {
			self::start( $order );
		}
	}

	/**
	 * Start the checks of an order, from now on.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function start( WC_Order $order ): void {
		if ( ! self::is_enabled() || ! self::is_checkable( $order ) ) {
			return;
		}

		try {
			$order->update_meta_data( self::SINCE_META, (string) time() );
			$order->delete_meta_data( self::DONE_META );
			$order->delete_meta_data( self::RULE_META );
			$order->save_meta_data();

			// The page of PagBank may have expired: only the first check tells that the customer chose a boleto there.
			self::schedule_at( $order, self::get_next_check( self::get_rule( $order, null ), time(), time() ) ?? time() + self::CODE_INTERVAL );
		} catch ( Throwable $e ) {
			// The payment that called this goes on without the checks.
			self::log( sprintf( 'The checks of order %d could not be scheduled: %s', $order->get_id(), $e->getMessage() ), $order, 'error' );
		}
	}

	/**
	 * Check the orders that should have a check and do not, which then goes on by itself.
	 */
	public function sweep(): void {
		if ( ! self::is_enabled() ) {
			return;
		}

		$started = 0;
		$queries = array(
			array(
				'status'         => array( 'pending', 'on-hold' ),
				'payment_method' => PaymentGateways::get_gateway_ids(),
			),
			array(
				'status'         => array( 'failed' ),
				'payment_method' => 'pagbank_checkout',
			),
		);

		foreach ( $queries as $query ) {
			$page = 1;

			do {
				$order_ids = wc_get_orders(
					$query + array(
						'date_created' => '>' . ( time() - 30 * DAY_IN_SECONDS ),
						'limit'        => 100,
						'paged'        => $page++,
						'return'       => 'ids',
					)
				);

				foreach ( $order_ids as $order_id ) {
					$started += self::resume( $order_id ) ? 1 : 0;

					if ( $started >= self::SWEEP_LIMIT ) {
						return;
					}
				}
			} while ( array() !== $order_ids );
		}
	}

	/**
	 * Check an order now, unless it has a check or already had the last one.
	 *
	 * @param mixed $order_id Order ID.
	 */
	private static function resume( $order_id ): bool {
		$order = wc_get_order( $order_id );

		if (
			! $order instanceof WC_Order
			|| ! self::is_checkable( $order )
			|| '' !== (string) $order->get_meta( self::DONE_META )
			|| as_has_scheduled_action( self::HOOK, array( $order->get_id() ), self::GROUP )
		) {
			return false;
		}

		if ( '' === (string) $order->get_meta( self::SINCE_META ) ) {
			$order->update_meta_data( self::SINCE_META, (string) ( $order->get_date_created()?->getTimestamp() ?? time() ) );
			$order->save_meta_data();
		}

		self::schedule_at( $order, time() );

		return true;
	}

	/**
	 * Action Scheduler callback.
	 *
	 * @param mixed $order_id Order ID.
	 */
	public function handle_action( $order_id = 0 ): void {
		$order = Helpers::get_fresh_order( (int) $order_id );

		if ( null === $order || ! self::is_enabled() || ! self::is_checkable( $order ) ) {
			return;
		}

		$charge = self::check( self::get_api( $order ), $order );
		$order  = Helpers::get_fresh_order( $order->get_id() );

		if ( null !== $order && self::is_checkable( $order ) ) {
			self::schedule_next( $order, $charge );
		}
	}

	/**
	 * Ask PagBank about an order before WooCommerce cancels it for not being paid in time.
	 *
	 * @param mixed $cancel Whether to cancel the order.
	 * @param mixed $order  Order.
	 * @return mixed
	 */
	public function check_before_cancelling( $cancel = false, $order = null ) {
		if ( ! $cancel || ! $order instanceof WC_Order || ! self::is_enabled() || ! self::is_checkable( $order ) ) {
			return $cancel;
		}

		self::check( self::get_api( $order ), $order );

		$fresh_order = Helpers::get_fresh_order( $order->get_id() );

		return null === $fresh_order || $fresh_order->has_status( 'pending' ) ? $cancel : false;
	}

	/**
	 * Read the payment of an order in PagBank and apply what changed.
	 *
	 * @param Api      $api   API client.
	 * @param WC_Order $order Order.
	 * @return array|WP_Error|null The charge of the order, null when there is none yet or an error when PagBank did not answer.
	 */
	public static function check( Api $api, WC_Order $order ) {
		$charge_id        = (string) $order->get_meta( '_pagbank_charge_id' );
		$pagbank_order_id = (string) $order->get_meta( '_pagbank_order_id' );

		if ( '' !== $charge_id ) {
			$charge = ChargeRefund::find_charge( $api, $order, $charge_id ) ?? new WP_Error( 'pagbank_check_unanswered' );
		} else {
			$charge = self::find_new_charge( $api, $order );
		}

		if ( ! is_array( $charge ) ) {
			return $charge;
		}

		$pagbank_order_id = (string) ( $charge['pagbank_order_id'] ?? $pagbank_order_id );
		unset( $charge['pagbank_order_id'] );

		// The checkout, the webhook or the merchant may have changed the order while PagBank answered.
		$order = Helpers::get_fresh_order( $order->get_id() );

		if ( null === $order || ! self::is_checkable( $order ) || (string) $order->get_meta( '_pagbank_charge_id' ) !== $charge_id ) {
			return $charge;
		}

		$new_status = WebhookHandler::map_charge_status( (string) $charge['status'] );

		// Only a payment matters to a cancelled order.
		if ( null !== $new_status && ! $order->has_status( $new_status ) && ( 'completed' === $new_status || ! $order->has_status( 'cancelled' ) ) ) {
			$outcome = WebhookHandler::apply_charge( $order, $charge, (string) ( $charge['id'] ?? $charge_id ), $pagbank_order_id, true );

			self::log( sprintf( 'Order %d checked in PagBank, status %s: %s', $order->get_id(), $charge['status'], WebhookHandler::describe_outcome( $outcome ) ), $order );
		}

		return $charge;
	}

	/**
	 * Find the charge that decides an order without one, in the PagBank orders that may have it.
	 *
	 * @param Api      $api   API client.
	 * @param WC_Order $order Order.
	 * @return array|WP_Error|null The charge with its `pagbank_order_id`, null when there is none or an error when PagBank did not answer.
	 */
	private static function find_new_charge( Api $api, WC_Order $order ) {
		$pagbank_order_ids = array_filter( array( (string) $order->get_meta( '_pagbank_order_id' ) ) );
		$checkout_id       = (string) $order->get_meta( '_pagbank_checkout_id' );

		if ( array() === $pagbank_order_ids && '' !== $checkout_id && 'pagbank_checkout' === $order->get_payment_method() ) {
			$checkout = $api->get_checkout( $checkout_id );

			if ( is_wp_error( $checkout ) ) {
				return $checkout;
			}

			// Missing until the customer chooses how to pay.
			$pagbank_order_ids = array_filter( array_column( (array) ( $checkout['orders'] ?? array() ), 'id' ), 'is_string' );
		}

		$charges = array();
		$error   = null;

		foreach ( $pagbank_order_ids as $pagbank_order_id ) {
			$pagbank_order = $api->get_order( $pagbank_order_id );

			if ( is_wp_error( $pagbank_order ) ) {
				$error = $pagbank_order;
			} elseif ( WebhookHandler::is_reference_of( $order, (string) ( $pagbank_order['reference_id'] ?? '' ) ) ) {
				foreach ( (array) ( $pagbank_order['charges'] ?? array() ) as $charge ) {
					if (
						is_array( $charge )
						&& isset( $charge['id'], $charge['status'], $charge['amount']['value'] )
						&& ( $charge['amount']['currency'] ?? '' ) === $order->get_currency()
					) {
						$charges[] = array( 'pagbank_order_id' => $pagbank_order_id ) + $charge;
					}
				}
			}
		}

		$charge = self::pick_charge( $charges );

		// The attempt that PagBank did not tell about may be the one that paid.
		return null !== $error && 'PAID' !== ( $charge['status'] ?? '' ) ? $error : $charge;
	}

	/**
	 * Charge that decides an order with several attempts: the paid one, then one still under way, then the newest.
	 *
	 * @param array<array> $charges Charges.
	 */
	private static function pick_charge( array $charges ): ?array {
		$rank = static fn( array $charge ): int => array(
			'completed' => 2,
			'on-hold'   => 1,
		)[ WebhookHandler::map_charge_status( (string) $charge['status'] ) ?? '' ] ?? 0;

		usort(
			$charges,
			static fn( array $a, array $b ): int => array( $rank( $b ), (int) strtotime( (string) ( $b['created_at'] ?? '' ) ) )
				<=> array( $rank( $a ), (int) strtotime( (string) ( $a['created_at'] ?? '' ) ) )
		);

		return $charges[0] ?? null;
	}

	/**
	 * Schedule the next check of an order, or record that there is none left.
	 *
	 * @param WC_Order            $order  Order.
	 * @param array|WP_Error|null $charge What the last check returned.
	 */
	private static function schedule_next( WC_Order $order, $charge ): void {
		$since = (int) $order->get_meta( self::SINCE_META );
		$rule  = self::get_rule( $order, is_array( $charge ) ? $charge : null );
		$next  = self::get_next_check( $rule, $since > 0 ? $since : time(), time(), is_wp_error( $charge ) );

		if ( null === $next ) {
			$order->update_meta_data( self::DONE_META, (string) time() );
			$order->save_meta_data();

			return;
		}

		if ( is_array( $charge ) && 'pagbank_checkout' === $order->get_payment_method() ) {
			$order->update_meta_data( self::RULE_META, $rule );
			$order->save_meta_data();
		}

		self::schedule_at( $order, $next );
	}

	/**
	 * Schedule a check of an order, in place of the scheduled one.
	 *
	 * @param WC_Order $order Order.
	 * @param int      $time  When to check it.
	 */
	private static function schedule_at( WC_Order $order, int $time ): void {
		$args = array( $order->get_id() );

		as_unschedule_action( self::HOOK, $args, self::GROUP );
		as_schedule_single_action( $time, self::HOOK, $args, self::GROUP );
	}

	/**
	 * How the payment of an order is confirmed.
	 *
	 * @param WC_Order   $order  Order.
	 * @param array|null $charge Charge of the order. On the page of PagBank, only it tells what the customer chose.
	 * @return array{type: string, expires: int|null}
	 */
	private static function get_rule( WC_Order $order, ?array $charge ): array {
		$saved = $order->get_meta( self::RULE_META );

		if ( null === $charge && is_array( $saved ) && isset( $saved['type'] ) ) {
			return $saved + array( 'expires' => null );
		}

		$method = $order->get_payment_method();
		$type   = $charge['payment_method']['type'] ?? '';

		if ( 'pagbank_boleto' === $method || 'BOLETO' === $type ) {
			$due_date = (string) ( $charge['payment_method']['boleto']['due_date'] ?? $order->get_meta( '_pagbank_boleto_expiration_date' ) );

			return array(
				'type'    => 'boleto',
				'expires' => self::get_boleto_last_check( $due_date ),
			);
		}

		if ( ! isset( self::EXPIRATION_META[ $method ] ) || in_array( $type, array( 'CREDIT_CARD', 'DEBIT_CARD' ), true ) ) {
			return array(
				'type'    => 'card',
				'expires' => null,
			);
		}

		// The code of a Pix made on the page of PagBank outlives the page.
		$expiration = strtotime( (string) ( $charge['payment_method']['pix']['expiration_date'] ?? $order->get_meta( self::EXPIRATION_META[ $method ] ) ) );

		return array(
			'type'    => 'code',
			'expires' => false !== $expiration ? $expiration + self::EXPIRATION_GRACE : null,
		);
	}

	/**
	 * When to check an order again, or null when its payment is no longer expected.
	 *
	 * @param array{type: string, expires: int|null} $rule  How the payment is confirmed, with the time of the last check.
	 * @param int                                    $since When the order started to wait for the payment.
	 * @param int                                    $now   Current time.
	 * @param bool                                   $retry Whether PagBank did not answer, so the last check goes on for one more day.
	 */
	public static function get_next_check( array $rule, int $since, int $now, bool $retry = false ): ?int {
		switch ( $rule['type'] ) {
			case 'boleto':
				$interval = DAY_IN_SECONDS;
				$last     = $rule['expires'] ?? $since + 10 * DAY_IN_SECONDS;
				break;
			case 'code':
				$interval = self::CODE_INTERVAL;
				// PagBank's default for its checkout page.
				$last = $rule['expires'] ?? $since + 2 * HOUR_IN_SECONDS + self::EXPIRATION_GRACE;
				break;
			default:
				// Most reviews end in the first two days.
				$interval = $now - $since < 2 * DAY_IN_SECONDS ? HOUR_IN_SECONDS : DAY_IN_SECONDS;
				$last     = $since + 10 * DAY_IN_SECONDS;
		}

		if ( $now < $last ) {
			return min( $now + $interval, $last );
		}

		return $retry && $now < $last + DAY_IN_SECONDS ? $now + HOUR_IN_SECONDS : null;
	}

	/**
	 * End of the second business day after the due date of a boleto, when a payment of the last day has cleared.
	 *
	 * @param string $due_date Due date.
	 */
	public static function get_boleto_last_check( string $due_date ): ?int {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', substr( $due_date, 0, 10 ), new DateTimeZone( 'America/Sao_Paulo' ) );

		if ( false === $date ) {
			return null;
		}

		// A boleto due on a weekend or holiday can be paid on the next business day.
		while ( ! self::is_business_day( $date ) ) {
			$date = $date->modify( '+1 day' );
		}

		for ( $days = 0; $days < 2; ) {
			$date  = $date->modify( '+1 day' );
			$days += self::is_business_day( $date ) ? 1 : 0;
		}

		return $date->setTime( 23, 0 )->getTimestamp();
	}

	/**
	 * Whether banks open on a day. The holidays without a fixed date are left out.
	 *
	 * @param DateTimeImmutable $date Day.
	 */
	private static function is_business_day( DateTimeImmutable $date ): bool {
		return (int) $date->format( 'N' ) < 6 && ! in_array( $date->format( 'm-d' ), self::HOLIDAYS, true );
	}

	/**
	 * Whether PagBank may still tell something about the payment of an order.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function is_checkable( WC_Order $order ): bool {
		$statuses = array( 'pending', 'on-hold' );

		// PagBank's page still takes payments after a decline, or after WooCommerce cancels the order to free the stock.
		if ( 'pagbank_checkout' === $order->get_payment_method() ) {
			array_push( $statuses, 'failed', 'cancelled' );
		}

		return $order->has_status( $statuses )
			&& in_array( $order->get_payment_method(), PaymentGateways::get_gateway_ids(), true )
			// The sub-orders of a marketplace lack it: their parent has the payment.
			&& '' !== (string) $order->get_meta( '_pagbank_environment' );
	}

	/**
	 * API client of the environment the order was created in.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function get_api( WC_Order $order ): Api {
		return new Api( (string) $order->get_meta( '_pagbank_environment' ), 'pagbank_order_check' );
	}

	/**
	 * Log.
	 *
	 * @param string   $message Message.
	 * @param WC_Order $order   Order.
	 * @param string   $level   One of the WC_Log_Levels.
	 */
	private static function log( string $message, WC_Order $order, string $level = 'info' ): void {
		wc_get_logger()->log(
			$level,
			$message,
			array(
				'source'   => 'pagbank_order_check',
				'order_id' => $order->get_id(),
			)
		);
	}
}
