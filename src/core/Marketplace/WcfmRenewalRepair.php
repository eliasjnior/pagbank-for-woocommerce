<?php
/**
 * Repair of the subscription renewals that earlier versions left out of WCFM Marketplace.
 *
 * @package PagBank_WooCommerce\Marketplace
 */

namespace PagBank_WooCommerce\Marketplace;

use Automattic\WooCommerce\Utilities\OrderUtil;
use PagBank_WooCommerce\Presentation\Api;
use PagBank_WooCommerce\Presentation\Helpers;
use PagBank_WooCommerce\Presentation\WebhookHandler;
use Throwable;
use WC_Order;
use WC_Order_Item;
use WC_Order_Item_Product;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WcfmRenewalRepair.
 *
 * Versions 2.0.0 to 2.0.3 split the renewals, but WCFM skipped them and nothing says what each vendor received.
 * PagBank does: only what it answers is recorded as paid, and an order it says nothing about is not touched.
 */
class WcfmRenewalRepair {

	/**
	 * Action Scheduler hook that goes through the renewals.
	 */
	public const BATCH_HOOK = 'pagbank_woocommerce_repair_wcfm_renewals';

	/**
	 * Action Scheduler hook that tries a renewal again.
	 */
	public const ORDER_HOOK = 'pagbank_woocommerce_repair_wcfm_renewal';

	/**
	 * Option with the progress: `after` (last order seen), `current` and `tries` (order being repaired) and `done`.
	 */
	public const STATE_OPTION = 'pagbank_wcfm_renewal_repair';

	/**
	 * The commissions and the payouts were recorded.
	 */
	public const OUTCOME_REPAIRED = 'repaired';

	/**
	 * Left for the merchant to check.
	 */
	public const OUTCOME_LEFT_OUT = 'left_out';

	/**
	 * Nothing to repair.
	 */
	public const OUTCOME_SKIPPED = 'skipped';

	/**
	 * PagBank did not answer, or another request is working on the order.
	 */
	public const OUTCOME_RETRY = 'retry';

	private const GROUP      = 'pagbank-for-woocommerce';
	private const BATCH_SIZE = 25;

	/**
	 * Seconds after which a batch leaves the rest for the next one.
	 */
	private const TIME_LIMIT = 20;

	/**
	 * Times an order may end the request before the batches skip it.
	 */
	private const MAX_TRIES = 2;

	/**
	 * Seconds before each new attempt to ask PagBank.
	 */
	private const RETRY_DELAYS = array( 300, 3600, 21600, 86400 );

	/**
	 * WCFM integration.
	 */
	private WcfmIntegration $wcfm;

	/**
	 * Constructor.
	 *
	 * @param WcfmIntegration $wcfm WCFM integration.
	 */
	public function __construct( WcfmIntegration $wcfm ) {
		$this->wcfm = $wcfm;
	}

	/**
	 * Register the hooks. Only runs in stores with WCFM Marketplace.
	 */
	public function register_hooks(): void {
		// Action Scheduler is ready at priority 1.
		add_action( 'init', array( $this, 'maybe_schedule' ), 20 );
		add_action( self::BATCH_HOOK, array( $this, 'run_batch' ) );
		add_action( self::ORDER_HOOK, array( $this, 'handle_order' ), 10, 2 );
	}

	/**
	 * Schedule the repair until it is done, also after a batch that ended in a fatal error.
	 */
	public function maybe_schedule(): void {
		if (
			! empty( $this->get_state()['done'] )
			|| ! ( is_admin() || wp_doing_cron() )
			|| ! $this->has_subscriptions()
			|| as_has_scheduled_action( self::BATCH_HOOK, array(), self::GROUP )
		) {
			return;
		}

		$this->schedule_batch();
	}

	/**
	 * Repair some renewals and schedule the next batch.
	 */
	public function run_batch(): void {
		$state = $this->get_state();

		if ( ! empty( $state['done'] ) || ! $this->has_subscriptions() ) {
			return;
		}

		$started = time();
		$orders  = $this->find_renewals( $state['after'], self::BATCH_SIZE );

		// The renewal of a request that ended halfway may already have commissions, which the search leaves out.
		if ( $state['current'] > 0 ) {
			$orders = array_values( array_unique( array( $state['current'], ...$orders ) ) );
		}

		foreach ( $orders as $order_id ) {
			$tries = $order_id === $state['current'] ? $state['tries'] + 1 : 1;

			$state['current'] = $order_id;
			$state['tries']   = $tries;
			$this->save_state( $state );

			if ( $tries <= self::MAX_TRIES ) {
				$this->handle_order( $order_id );
			} else {
				$this->log( $order_id, 'the repair keeps failing, so it was skipped' );
			}

			$state['after']   = max( $state['after'], $order_id );
			$state['current'] = 0;
			$state['tries']   = 0;
			$this->save_state( $state );

			if ( time() - $started >= self::TIME_LIMIT ) {
				break;
			}
		}

		if ( empty( $orders ) ) {
			$state['done'] = true;
			$this->save_state( $state );

			return;
		}

		$this->schedule_batch();
	}

	/**
	 * Repair a renewal, and try again later when PagBank does not answer.
	 *
	 * @param mixed $order_id Order id.
	 * @param mixed $attempt  Attempts already made.
	 */
	public function handle_order( $order_id = 0, $attempt = 0 ): void {
		$order_id = (int) $order_id;
		$attempt  = (int) $attempt;

		try {
			$outcome = $this->repair( $order_id );
		} catch ( Throwable $e ) {
			$this->log( $order_id, $e->getMessage() );
			$outcome = self::OUTCOME_RETRY;
		}

		if ( self::OUTCOME_RETRY !== $outcome ) {
			return;
		}

		if ( isset( self::RETRY_DELAYS[ $attempt ] ) ) {
			$args = array( $order_id, $attempt + 1 );

			if ( ! as_has_scheduled_action( self::ORDER_HOOK, $args, self::GROUP ) ) {
				as_schedule_single_action( time() + self::RETRY_DELAYS[ $attempt ], self::ORDER_HOOK, $args, self::GROUP );
			}

			return;
		}

		$order = Helpers::get_fresh_order( $order_id );

		if ( null !== $order && $this->wcfm->is_repairable_renewal( $order ) ) {
			$this->leave_out(
				$order,
				// phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
				__( 'PagBank: WCFM has no commission of this renewal, charged by an earlier version of the plugin, and PagBank did not say whether the vendors received their share. Nothing was recorded: check it in PagBank before paying the vendors.', 'pagbank-for-woocommerce' )
			);

			return;
		}

		$this->log( $order_id, 'the repair was given up' );
	}

	/**
	 * Repair a renewal.
	 *
	 * @param int $order_id Order id.
	 *
	 * @return string One of the OUTCOME_* values.
	 */
	public function repair( int $order_id ): string {
		$order = Helpers::get_fresh_order( $order_id );

		if ( null === $order ) {
			return self::OUTCOME_SKIPPED;
		}

		if ( WcfmIntegration::REPAIR_WRITING === $order->get_meta( WcfmIntegration::REPAIR_META ) ) {
			return $this->record( $order, (array) $order->get_meta( WcfmIntegration::SPLIT_META ), (string) $order->get_meta( WcfmIntegration::SPLIT_ID_META ) );
		}

		if ( ! $this->wcfm->is_repairable_renewal( $order ) || ! $this->may_have_vendors( $order ) ) {
			return self::OUTCOME_SKIPPED;
		}

		$charge_id = (string) $order->get_meta( '_pagbank_charge_id' );

		// Version 2.0.0 did not store the transaction. Any other one is of a payment made elsewhere.
		if ( '' === $charge_id || ! in_array( (string) $order->get_transaction_id(), array( '', $charge_id ), true ) ) {
			return self::OUTCOME_SKIPPED;
		}

		$api    = $this->get_api( $order );
		$charge = $this->get_charge( $api, $order, $charge_id );

		if ( null === $charge ) {
			return self::OUTCOME_RETRY;
		}

		// A renewal marked as paid by hand keeps the charge copied from the first payment.
		if ( $order_id !== ( WebhookHandler::parse_reference_id( $charge['reference_id'] ?? null )['order_id'] ?? 0 ) ) {
			$this->log( $order_id, 'the charge belongs to another order' );

			return self::OUTCOME_SKIPPED;
		}

		// Refunded or cancelled in PagBank without the store knowing.
		if ( 'PAID' !== ( $charge['status'] ?? '' ) || ! empty( $charge['amount']['summary']['refunded'] ) ) {
			$this->log( $order_id, 'the charge is no longer paid in full' );

			return self::OUTCOME_SKIPPED;
		}

		$split_id = SplitPayment::find_split_id( $charge );

		if ( null === $split_id ) {
			$this->log( $order_id, 'PagBank shows no split in the charge' );

			return self::OUTCOME_SKIPPED;
		}

		$split = $api->get_split( $split_id );

		if ( is_wp_error( $split ) ) {
			return self::OUTCOME_RETRY;
		}

		$sent    = SplitPayment::get_sent_amounts( $split, (int) ( $charge['amount']['value'] ?? 0 ) );
		$payouts = null !== $sent ? $this->match_vendors( $order, $sent ) : null;

		return null !== $payouts ? $this->record( $order, $payouts, $split_id ) : $this->leave_out_unmatched( $order, $sent ?? array() );
	}

	/**
	 * Record the renewal in WCFM and say it on the order.
	 *
	 * @param WC_Order $order    Renewal.
	 * @param array    $payouts  Per vendor id: `account` and `amount` in cents.
	 * @param string   $split_id PagBank split id.
	 */
	private function record( WC_Order $order, array $payouts, string $split_id ): string {
		$is_recorded = $this->wcfm->record_old_renewal( $order->get_id(), $payouts, $split_id );

		if ( null === $is_recorded ) {
			return self::OUTCOME_RETRY;
		}

		$sent = array_column( $payouts, 'amount', 'account' );

		if ( ! $is_recorded ) {
			$order = Helpers::get_fresh_order( $order->get_id() );

			// A payment or a refund may have changed it meanwhile.
			return null !== $order && $this->wcfm->is_repairable_renewal( $order ) ? $this->leave_out_unmatched( $order, $sent ) : self::OUTCOME_SKIPPED;
		}

		$order->add_order_note(
			sprintf(
				/* translators: %s: one "account: amount" entry per line. */
				__( 'PagBank: WCFM had no commission of this renewal, charged by an earlier version of the plugin. It was recorded now as already paid, with what PagBank confirmed it sent to the vendors through the split:<br>%s', 'pagbank-for-woocommerce' ), // phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
				self::format_sent( $sent )
			)
		);

		return self::OUTCOME_REPAIRED;
	}

	/**
	 * Tell which vendor received each amount.
	 *
	 * The commission WCFM calculates today must be the one that was sent: with another rule, vendor or account
	 * since then, nobody can tell what the commission was.
	 *
	 * @param WC_Order $order Renewal.
	 * @param array    $sent  Cents by PagBank account, without the one of the store.
	 *
	 * @return array|null Per vendor id: `account` and `amount` in cents. Null when it cannot be told.
	 */
	private function match_vendors( WC_Order $order, array $sent ): ?array {
		$items   = array();
		$payouts = array();

		foreach ( $order->get_items() as $item ) {
			$vendor_id = $this->get_item_vendor_id( $item );

			if ( null === $vendor_id ) {
				return null;
			}

			$items[ $vendor_id ] = ( $items[ $vendor_id ] ?? 0 ) + 1;
		}

		foreach ( $this->wcfm->get_vendor_earnings( $order ) as $vendor_id => $earning ) {
			$cents = SplitPayment::to_cents( (float) $earning );

			if ( $cents <= 0 ) {
				continue;
			}

			$account_id = $this->wcfm->get_vendor_account_id( $vendor_id );

			// Earlier versions truncated the cents, and WCFM rounds them on each item.
			if ( ! isset( $sent[ $account_id ], $items[ $vendor_id ] ) || abs( $sent[ $account_id ] - $cents ) > $items[ $vendor_id ] ) {
				return null;
			}

			$payouts[ $vendor_id ] = array(
				'account' => $account_id,
				'amount'  => $sent[ $account_id ],
			);

			unset( $sent[ $account_id ] );
		}

		return empty( $sent ) && ! empty( $payouts ) ? $payouts : null;
	}

	/**
	 * Whether a vendor may have a part in the order. The vendor of a deleted product is not known.
	 *
	 * @param WC_Order $order Renewal.
	 */
	private function may_have_vendors( WC_Order $order ): bool {
		foreach ( $order->get_items() as $item ) {
			if ( 0 !== $this->get_item_vendor_id( $item ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Vendor of an item, 0 for the store, or null when the product was deleted.
	 *
	 * @param WC_Order_Item $item Order item.
	 */
	private function get_item_vendor_id( WC_Order_Item $item ): ?int {
		return $item instanceof WC_Order_Item_Product && $item->get_product() ? $this->wcfm->get_product_vendor_id( $item->get_product_id() ) : null;
	}

	/**
	 * Charge of the renewal, with its links.
	 *
	 * @param Api      $api       API client.
	 * @param WC_Order $order     Renewal.
	 * @param string   $charge_id Charge id.
	 *
	 * @return array|null Null when PagBank did not answer it.
	 */
	private function get_charge( Api $api, WC_Order $order, string $charge_id ): ?array {
		$pagbank_order_id = (string) $order->get_meta( '_pagbank_order_id' );
		$pagbank_order    = '' !== $pagbank_order_id ? $api->get_order( $pagbank_order_id ) : null;

		foreach ( is_array( $pagbank_order ) ? ( $pagbank_order['charges'] ?? array() ) : array() as $charge ) {
			if ( $charge_id === ( $charge['id'] ?? '' ) ) {
				return $charge;
			}
		}

		$charge = $api->get_charge( $charge_id );

		return is_array( $charge ) && $charge_id === ( $charge['id'] ?? '' ) ? $charge : null;
	}

	/**
	 * Leave a renewal whose split does not match the vendors of today.
	 *
	 * @param WC_Order $order Renewal.
	 * @param array    $sent  Cents by PagBank account.
	 */
	private function leave_out_unmatched( WC_Order $order, array $sent ): string {
		return $this->leave_out(
			$order,
			sprintf(
				/* translators: %s: one "account: amount" entry per line. */
				__( 'PagBank: WCFM has no commission of this renewal, charged by an earlier version of the plugin. Nothing was recorded, because the split PagBank made does not match what WCFM has or calculates for the vendors now. Check it before paying them. Sent by PagBank:<br>%s', 'pagbank-for-woocommerce' ), // phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
				self::format_sent( $sent )
			)
		);
	}

	/**
	 * Leave a renewal for the merchant, once.
	 *
	 * @param WC_Order $order Renewal.
	 * @param string   $note  Order note.
	 */
	private function leave_out( WC_Order $order, string $note ): string {
		$order->update_meta_data( WcfmIntegration::REPAIR_META, self::OUTCOME_LEFT_OUT );
		$order->save_meta_data();
		$order->add_order_note( $note );

		return self::OUTCOME_LEFT_OUT;
	}

	/**
	 * List what each account received.
	 *
	 * @param array $sent Cents by PagBank account.
	 */
	private static function format_sent( array $sent ): string {
		$lines = array();

		foreach ( $sent as $account_id => $cents ) {
			$lines[] = esc_html( $account_id . ': ' . Helpers::format_money( $cents / 100 ) );
		}

		return empty( $lines ) ? '-' : implode( '<br>', $lines );
	}

	/**
	 * Paid renewals older than this version, of the methods that are split and without rows in WCFM, by ascending id.
	 *
	 * @param int $after Last id seen.
	 * @param int $limit Number of orders.
	 *
	 * @return int[]
	 */
	protected function find_renewals( int $after, int $limit ): array {
		global $wpdb;

		$statuses = array_map( static fn( $status ) => 'wc-' . $status, wc_get_is_paid_statuses() );
		$gateways = WcfmIntegration::SPLIT_GATEWAYS;
		$in       = static fn( array $values ) => implode( ',', array_fill( 0, count( $values ), '%s' ) );
		$before   = gmdate( 'Y-m-d H:i:s', (int) get_option( WcfmIntegration::SPLIT_META_SINCE_OPTION, 0 ) );
		$values   = array( $after, $before, ...$statuses, ...$gateways, $limit );

		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$sql = "SELECT DISTINCT o.id FROM {$wpdb->prefix}wc_orders o
				INNER JOIN {$wpdb->prefix}wc_orders_meta renewal ON renewal.order_id = o.id AND renewal.meta_key = '_subscription_renewal'
				LEFT JOIN {$wpdb->prefix}wcfm_marketplace_orders commission ON commission.order_id = o.id
				WHERE o.id > %d AND o.date_created_gmt < %s AND o.type = 'shop_order' AND commission.ID IS NULL
				AND o.status IN ({$in( $statuses )}) AND o.payment_method IN ({$in( $gateways )})
				ORDER BY o.id ASC LIMIT %d";
		} else {
			$sql = "SELECT DISTINCT o.ID FROM {$wpdb->posts} o
				INNER JOIN {$wpdb->postmeta} renewal ON renewal.post_id = o.ID AND renewal.meta_key = '_subscription_renewal'
				INNER JOIN {$wpdb->postmeta} gateway ON gateway.post_id = o.ID AND gateway.meta_key = '_payment_method'
				LEFT JOIN {$wpdb->prefix}wcfm_marketplace_orders commission ON commission.order_id = o.ID
				WHERE o.ID > %d AND o.post_date_gmt < %s AND o.post_type = 'shop_order' AND commission.ID IS NULL
				AND o.post_status IN ({$in( $statuses )}) AND gateway.meta_value IN ({$in( $gateways )})
				ORDER BY o.ID ASC LIMIT %d";
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only table names and placeholders are interpolated.
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( $sql, $values ) ) );
	}

	/**
	 * API client of the environment the order was paid in.
	 *
	 * @param WC_Order $order Renewal.
	 */
	protected function get_api( WC_Order $order ): Api {
		$environment = (string) $order->get_meta( '_pagbank_environment' );

		return new Api( '' !== $environment ? $environment : 'production', 'pagbank_wcfm_renewals' );
	}

	/**
	 * Whether WooCommerce Subscriptions is active. The repair waits for it.
	 */
	protected function has_subscriptions(): bool {
		return class_exists( 'WC_Subscriptions' );
	}

	/**
	 * Schedule the next batch.
	 */
	private function schedule_batch(): void {
		as_schedule_single_action( time(), self::BATCH_HOOK, array(), self::GROUP );
	}

	/**
	 * Progress of the repair.
	 *
	 * @return array{after: int, current: int, tries: int, done: bool}
	 */
	private function get_state(): array {
		$state = get_option( self::STATE_OPTION, array() );

		return array_merge(
			array(
				'after'   => 0,
				'current' => 0,
				'tries'   => 0,
				'done'    => false,
			),
			is_array( $state ) ? $state : array()
		);
	}

	/**
	 * Save the progress. It is read on every request, so it is loaded with the other options.
	 *
	 * @param array $state Progress.
	 */
	private function save_state( array $state ): void {
		update_option( self::STATE_OPTION, $state, true );
	}

	/**
	 * Log why a renewal was not repaired.
	 *
	 * @param int    $order_id Order id.
	 * @param string $message  Reason.
	 */
	private function log( int $order_id, string $message ): void {
		wc_get_logger()->warning(
			sprintf( 'WCFM commissions of renewal %d not repaired: %s', $order_id, $message ),
			array(
				'source'   => 'pagbank_wcfm_renewals',
				'order_id' => $order_id,
			)
		);
	}
}
