<?php
/**
 * Payment methods whose fee the store's commission does not cover.
 *
 * @package PagBank_WooCommerce\Marketplace
 */

namespace PagBank_WooCommerce\Marketplace;

use PagBank_WooCommerce\Gateways\CreditCardPaymentGateway;
use PagBank_WooCommerce\Presentation\Api;
use PagBank_WooCommerce\Presentation\OrderErrorAlerts;
use PagBank_WooCommerce\Presentation\SellerFeeQuote;
use Throwable;
use WC_Order;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps the customer from choosing a payment PagBank would refuse.
 *
 * PagBank takes the fee of the whole charge from the store and refuses the split when its share is smaller.
 * Whatever cannot be known here is let through, since that refusal charges nobody.
 */
class SplitFeeGate {

	/**
	 * Methods with one fee per amount. The one of a card also depends on its number and on the installments.
	 */
	private const CHARGE_TYPES = array(
		'pagbank_pix'    => 'PIX',
		'pagbank_boleto' => 'BOLETO',
	);

	/**
	 * Above this share the fee always fits, so the checkout does not wait for PagBank: a part of the charge plus some cents.
	 */
	private const SAFE_RATE  = 0.1;
	private const SAFE_CENTS = 500;

	/**
	 * Seconds to wait for PagBank, with the customer at the checkout.
	 */
	private const TIMEOUT = 5;

	/**
	 * Marketplace of the site.
	 */
	private MarketplaceIntegration $marketplace;

	/**
	 * Constructor.
	 *
	 * @param MarketplaceIntegration $marketplace Marketplace of the site.
	 */
	public function __construct( MarketplaceIntegration $marketplace ) {
		$this->marketplace = $marketplace;
	}

	/**
	 * Register the hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'woocommerce_available_payment_gateways', array( $this, 'filter_available_payment_gateways' ), 20 );
		add_filter( 'pagbank_installment_plans', array( $this, 'filter_installment_plans' ), 10, 4 );
	}

	/**
	 * Hide Pix and boleto when the store's share does not cover their fee.
	 *
	 * @param array $gateways Available gateways by id.
	 */
	public function filter_available_payment_gateways( array $gateways ): array {
		$methods  = array_intersect_key( self::CHARGE_TYPES, $gateways );
		$purchase = empty( $methods ) ? null : $this->marketplace->get_current_purchase();
		$total    = null === $purchase ? 0 : SplitPayment::to_cents( (float) $purchase->get_total() );

		if ( $total <= 0 ) {
			return $gateways;
		}

		foreach ( $methods as $gateway_id => $type ) {
			$gateway = $gateways[ $gateway_id ];
			$share   = $this->get_store_share( $purchase, $total, (string) ( $gateway->connect->get_data()['account_id'] ?? '' ) );

			if ( null === $share || $share >= $total * self::SAFE_RATE + self::SAFE_CENTS ) {
				continue;
			}

			$quote = self::get_quote(
				$gateway->environment,
				array(
					'payment_methods' => $type,
					'value'           => $total,
				)
			);
			$fee   = SellerFeeQuote::find_fee( $quote, self::charge( $type, $total ) );

			if ( null !== $fee && $fee > $share ) {
				unset( $gateways[ $gateway_id ] );

				OrderErrorAlerts::report_hidden_method( $gateway->environment, $gateway_id, $total, $share, $fee );
			}
		}

		return $gateways;
	}

	/**
	 * Leave out the installment plans whose fee does not fit in the store's share.
	 *
	 * @param array                    $plans    Plans PagBank calculated.
	 * @param int                      $amount   Amount being paid, without interest, in cents.
	 * @param string                   $card_bin First digits of the card.
	 * @param CreditCardPaymentGateway $gateway  Card gateway.
	 */
	public function filter_installment_plans( array $plans, int $amount, string $card_bin, CreditCardPaymentGateway $gateway ): array {
		$purchase = $this->marketplace->get_current_purchase();

		// The request does not tell the order being paid, whose amount is hardly the one of the cart.
		if ( null === $purchase || SplitPayment::to_cents( (float) $purchase->get_total() ) !== $amount ) {
			return $plans;
		}

		$share = $this->get_store_share( $purchase, $amount, (string) ( $gateway->connect->get_data()['account_id'] ?? '' ) );

		if ( null === $share ) {
			return $plans;
		}

		$maximum = (int) $gateway->maximum_installments;
		$quote   = self::get_quote(
			$gateway->environment,
			array(
				'payment_methods'              => 'CREDIT_CARD',
				'value'                        => $amount,
				'max_installments'             => $maximum,
				'max_installments_no_interest' => min( $gateway->maximum_installments_interest_free, $maximum ),
				'credit_card_bin'              => $card_bin,
			)
		);
		$brand   = (string) array_key_first( (array) ( $quote['payment_methods']['credit_card'] ?? array() ) );

		$affordable = array_filter(
			$plans,
			static function ( array $plan ) use ( $quote, $brand, $share ): bool {
				$fee = SellerFeeQuote::find_fee( $quote, self::charge( 'CREDIT_CARD', (int) $plan['amount']['value'], (int) $plan['installments'], $brand ) );

				return null === $fee || $fee <= $share;
			}
		);

		// Without any plan the card form could not even tell why.
		return empty( $affordable ) ? $plans : array_values( $affordable );
	}

	/**
	 * What the store keeps of a payment, in cents.
	 *
	 * @param WC_Order $purchase Order being paid, or the cart as one.
	 * @param int      $total    Amount of the payment without interest, which PagBank keeps.
	 * @param string   $primary  PagBank account of the store.
	 *
	 * @return int|null Null when the payment is not split or the marketplace cannot tell it.
	 */
	private function get_store_share( WC_Order $purchase, int $total, string $primary ): ?int {
		try {
			$earnings = $this->marketplace->estimate_vendor_earnings( $purchase );
		} catch ( Throwable $e ) {
			// The marketplaces expect a saved order, which the cart is not.
			wc_get_logger()->warning( 'The vendor earnings could not be estimated: ' . $e->getMessage(), array( 'source' => 'pagbank_marketplace' ) );

			return null;
		}

		$shares = array();

		foreach ( $earnings ?? array() as $vendor_id => $earning ) {
			$account_id = $this->marketplace->get_vendor_account_id( (int) $vendor_id );

			if ( '' !== $account_id && $account_id !== $primary ) {
				$shares[ $vendor_id ] = SplitPayment::to_cents( (float) $earning );
			}
		}

		$shares = SplitPayment::fit( $shares, $total );

		return empty( $shares ) ? null : $total - array_sum( $shares );
	}

	/**
	 * Ask PagBank what the store pays, once for the same payment. The sandbox never answers.
	 *
	 * @param string $environment PagBank environment.
	 * @param array  $query       Parameters of the calculator.
	 *
	 * @return array Empty when PagBank did not answer.
	 */
	private static function get_quote( string $environment, array $query ): array {
		$key    = 'pagbank_split_fee_' . md5( $environment . wp_json_encode( $query ) );
		$cached = get_transient( $key );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$response = ( new Api( $environment, 'pagbank_seller_fee' ) )->seller_fees( $query + array( 'show_seller_fees' => 'true' ), self::TIMEOUT );
		$quote    = is_array( $response ) ? $response : array();

		set_transient( $key, $quote, 15 * MINUTE_IN_SECONDS );

		return $quote;
	}

	/**
	 * A charge as SellerFeeQuote::find_fee() reads it.
	 *
	 * @param string $type         Charge type.
	 * @param int    $value        Amount in cents, interest included.
	 * @param int    $installments Installments.
	 * @param string $brand        Card brand.
	 */
	private static function charge( string $type, int $value, int $installments = 1, string $brand = '' ): array {
		return array(
			'amount'         => array( 'value' => $value ),
			'payment_method' => array(
				'type'         => $type,
				'installments' => $installments,
				'card'         => array( 'brand' => $brand ),
			),
		);
	}
}
