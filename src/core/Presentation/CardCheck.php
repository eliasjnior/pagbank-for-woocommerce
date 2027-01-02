<?php
/**
 * Refund of the charge that checks a card added in My Account.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WC_Customer;
use WC_Order;

/**
 * Class CardCheck.
 *
 * The charge belongs to no order, so nothing in WooCommerce shows a refund that failed:
 * it is retried in the background and, when every attempt fails, reported to the admin by e-mail.
 */
class CardCheck {

	/**
	 * Amount charged to check a card, in BRL.
	 */
	public const AMOUNT = 1.0;

	private const RETRY_HOOK = 'pagbank_woocommerce_retry_card_check_refund';

	/**
	 * Seconds before each retry. PagBank refuses to refund a charge in its first minute.
	 */
	private const RETRY_DELAYS = array( 60, 120, 300, 900, 3600, 21600 );

	/**
	 * Instance.
	 *
	 * @var CardCheck|null
	 */
	private static $instance = null;

	/**
	 * CardCheck constructor.
	 */
	private function __construct() {
		add_action( self::RETRY_HOOK, array( $this, 'retry_refund' ), 10, 4 );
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
	 * Refund the charge now, or leave it scheduled when PagBank does not confirm.
	 *
	 * @param Api    $api         API client of the environment that charged.
	 * @param string $environment PagBank environment.
	 * @param string $order_id    PagBank order id.
	 * @param string $charge_id   PagBank charge id.
	 */
	public static function refund( Api $api, string $environment, string $order_id, string $charge_id ): void {
		// Scheduled first, so a request that dies midway still gives the money back.
		self::schedule( $environment, $order_id, $charge_id, 0 );

		if ( self::try_refund( $api, $order_id, $charge_id, 0 ) ) {
			as_unschedule_action( self::RETRY_HOOK, array( $environment, $order_id, $charge_id, 0 ), 'pagbank-for-woocommerce' );
		}
	}

	/**
	 * Action Scheduler callback: try a pending refund again.
	 *
	 * @param mixed $environment PagBank environment.
	 * @param mixed $order_id    PagBank order id.
	 * @param mixed $charge_id   PagBank charge id.
	 * @param mixed $retry       Retries already made.
	 */
	public function retry_refund( $environment = '', $order_id = '', $charge_id = '', $retry = 0 ): void {
		self::run_retry( new Api( (string) $environment, 'pagbank_credit_card' ), (string) $environment, (string) $order_id, (string) $charge_id, (int) $retry );
	}

	/**
	 * Try a refund again, scheduling the next retry or telling the admin that they are over.
	 *
	 * @param Api    $api         API client.
	 * @param string $environment PagBank environment.
	 * @param string $order_id    PagBank order id.
	 * @param string $charge_id   PagBank charge id.
	 * @param int    $retry       Retries already made.
	 */
	public static function run_retry( Api $api, string $environment, string $order_id, string $charge_id, int $retry ): void {
		if ( self::try_refund( $api, $order_id, $charge_id, $retry + 1 ) ) {
			return;
		}

		if ( isset( self::RETRY_DELAYS[ $retry + 1 ] ) ) {
			self::schedule( $environment, $order_id, $charge_id, $retry + 1 );

			return;
		}

		wc_get_logger()->error(
			sprintf( 'The charge %s, which verified a card added in My Account, could not be refunded. Refund it in the PagBank dashboard', $charge_id ),
			array(
				'source'      => 'pagbank_credit_card',
				'environment' => $environment,
				'charge_id'   => $charge_id,
			)
		);

		// phpcs:disable Generic.Files.LineLength -- Translation strings cannot be split.
		MerchantEmail::send(
			static fn(): array => array(
				__( 'Refund a card verification charge in PagBank', 'pagbank-for-woocommerce' ),
				array(
					sprintf(
						/* translators: 1: charge amount, 2: PagBank charge id. */
						__( 'A customer added a card in My Account and the %1$s charge that verifies it could not be refunded automatically. Refund charge %2$s in the PagBank dashboard.', 'pagbank-for-woocommerce' ),
						Helpers::format_money( self::AMOUNT ),
						$charge_id
					),
				),
			)
		);
		// phpcs:enable Generic.Files.LineLength
	}

	/**
	 * Schedule a retry.
	 *
	 * @param string $environment PagBank environment.
	 * @param string $order_id    PagBank order id.
	 * @param string $charge_id   PagBank charge id.
	 * @param int    $retry       Retries already made.
	 */
	private static function schedule( string $environment, string $order_id, string $charge_id, int $retry ): void {
		as_schedule_single_action(
			time() + self::RETRY_DELAYS[ $retry ],
			self::RETRY_HOOK,
			array( $environment, $order_id, $charge_id, $retry ),
			'pagbank-for-woocommerce'
		);
	}

	/**
	 * Ask PagBank for the refund.
	 *
	 * PagBank never accepts the idempotency key of a refused refund again, so each attempt has its own.
	 * The whole charge is refunded, so it cannot happen twice.
	 *
	 * @param Api    $api       API client.
	 * @param string $order_id  PagBank order id.
	 * @param string $charge_id PagBank charge id.
	 * @param int    $attempt   Attempt number, starting at 0.
	 */
	private static function try_refund( Api $api, string $order_id, string $charge_id, int $attempt ): bool {
		$response = $api->refund( $charge_id, self::AMOUNT, ApiHelpers::get_refund_idempotency_key( $charge_id, self::AMOUNT, 'card-check|' . $attempt ) );

		if ( ApiHelpers::is_refund_successful( $response, self::AMOUNT ) ) {
			return true;
		}

		// An earlier attempt that timed out, or the merchant, may have refunded it.
		$order = $api->get_order( $order_id );

		foreach ( is_array( $order ) ? ( $order['charges'] ?? array() ) : array() as $charge ) {
			if ( ( $charge['id'] ?? '' ) === $charge_id ) {
				return ApiHelpers::is_refund_successful( $charge, self::AMOUNT );
			}
		}

		return false;
	}

	/**
	 * Billing data of a customer as an order that is never saved, the shape the API helpers read.
	 *
	 * @param WC_Customer $customer Customer.
	 */
	public static function get_billing_order( WC_Customer $customer ): WC_Order {
		$order = new WC_Order();

		$order->set_billing_first_name( $customer->get_billing_first_name() );
		$order->set_billing_last_name( $customer->get_billing_last_name() );
		$order->set_billing_company( $customer->get_billing_company() );
		$order->set_billing_email( $customer->get_billing_email() );

		foreach ( array( 'billing_persontype', 'billing_cpf', 'billing_cnpj' ) as $key ) {
			$order->update_meta_data( '_' . $key, (string) $customer->get_meta( $key ) );
		}

		return $order;
	}
}
