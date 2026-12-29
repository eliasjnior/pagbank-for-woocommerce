<?php
/**
 * PagBank panel of the order screen: how the order was paid, for how much and what is left for the store.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use DateTimeImmutable;
use Exception;
use PagBank_WooCommerce\Marketplace\MarketplaceIntegration;
use WC_Order;

/**
 * Class OrderPaymentPanel.
 *
 * Only reads what is on the order: opening the screen never calls PagBank. What is not known has no row.
 */
class OrderPaymentPanel {

	/**
	 * Orders whose methods create the charge on PagBank's page or app.
	 */
	private const PAGE_METHODS = array( 'pagbank_checkout', 'pagbank_pay_with_pagbank' );

	/**
	 * Instance.
	 */
	private static ?OrderPaymentPanel $instance = null;

	/**
	 * Get instance.
	 */
	public static function get_instance(): OrderPaymentPanel {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Initialize hooks.
	 */
	public function __construct() {
		// After WooCommerce, which adds its own at 30 when orders are posts: the order actions stay on top.
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ), 40, 2 );
	}

	/**
	 * Id of the order screen, with HPOS or with posts.
	 */
	private static function get_screen_id(): string {
		return function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
	}

	/**
	 * Add the panel to the orders that have something to show.
	 *
	 * @param mixed $screen_id     Screen, or post type with orders stored as posts.
	 * @param mixed $post_or_order Order being edited, or its post.
	 */
	public function add_meta_box( $screen_id = '', $post_or_order = null ): void {
		if ( self::get_screen_id() !== $screen_id || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}

		$order = Hooks::resolve_order( $post_or_order->ID ?? $post_or_order );

		if ( null === $order || null === self::get_data( $order ) ) {
			return;
		}

		wp_enqueue_style(
			'pagbank-order-payment-panel',
			plugins_url( 'dist/styles/admin/order-payment-panel.css', PAGBANK_WOOCOMMERCE_FILE_PATH ),
			array(),
			PAGBANK_WOOCOMMERCE_VERSION
		);

		add_meta_box(
			'pagbank-order-payment',
			__( 'PagBank', 'pagbank-for-woocommerce' ),
			array( $this, 'render' ),
			$screen_id,
			'side',
			'high'
		);
	}

	/**
	 * Print the panel.
	 *
	 * @param mixed $post_or_order Order being edited, or its post.
	 */
	public function render( $post_or_order = null ): void {
		$order = Hooks::resolve_order( $post_or_order->ID ?? $post_or_order );
		$panel = null !== $order ? self::get_data( $order ) : null;

		if ( null !== $panel ) {
			self::render_template( $panel );
		}
	}

	/**
	 * Print the template.
	 *
	 * @param array $panel Data of the panel.
	 */
	public static function render_template( array $panel ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Read by the template.
		require PAGBANK_WOOCOMMERCE_TEMPLATES_PATH . 'admin/order-payment-panel.php';
	}

	/**
	 * Everything the panel shows, or null when the order has nothing from PagBank.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function get_data( WC_Order $order ): ?array {
		$payment = self::get_payment( $order );

		if ( null === $payment ) {
			return null;
		}

		$ids     = self::get_identifiers( $order, $payment );
		$sandbox = ! in_array( $order->get_meta( '_pagbank_environment' ), array( '', 'production' ), true );
		$url     = ! $sandbox && '' !== $payment['charge_id']
			? 'https://minhaconta.pagbank.com.br/transacao/detalhes/' . str_replace( 'CHAR_', '', $payment['charge_id'] )
			: '';

		if ( WebhookHandler::is_card_check_charge( $order, $payment['charge_id'] ) ) {
			return array(
				'status'      => array( __( 'Card check', 'pagbank-for-woocommerce' ), 'neutral' ),
				'sandbox'     => $sandbox,
				'headline'    => null,
				'message'     => __( 'This order was free: the charge only validated the card, and it is refunded.', 'pagbank-for-woocommerce' ),
				'payment'     => array(),
				'sections'    => array(),
				'identifiers' => $ids,
				'url'         => $url,
			);
		}

		$amounts = self::get_amounts( $order, $payment );

		return array(
			'status'      => self::get_status( $order, $payment ),
			'sandbox'     => $sandbox,
			'headline'    => $amounts['headline'],
			'message'     => self::get_message( $payment, $amounts ),
			'payment'     => self::get_payment_rows( $order, $payment ),
			'sections'    => array_filter(
				array(
					__( 'Installments', 'pagbank-for-woocommerce' ) => self::get_installment_rows( $payment ),
					__( 'Amounts', 'pagbank-for-woocommerce' )      => $amounts['rows'],
				)
			),
			'identifiers' => $ids,
			'url'         => $url,
		);
	}

	/**
	 * Last charge of the order, from its details or, in orders of earlier versions, from what they stored.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function get_payment( WC_Order $order ): ?array {
		$details = PaymentDetails::get( $order );

		if ( ! $details ) {
			$details = self::get_legacy_details( $order );
		}

		if ( null === $details ) {
			return null;
		}

		$payment = $details + array(
			'charge_id' => '',
			'status'    => '',
			'type'      => '',
			'value'     => null,
			'refunded'  => 0,
		);

		$payment['is_current']  = '' !== $payment['charge_id'] && (string) $order->get_meta( '_pagbank_charge_id' ) === $payment['charge_id'];
		$payment['is_rejected'] = ThreeDSAuthentication::is_rejected_charge(
			$order->get_meta( ThreeDSAuthentication::REJECTED_CHARGE_META ),
			$payment['charge_id']
		);

		if ( $payment['is_current'] ) {
			$payment['refunded'] = max( $payment['refunded'], (int) $order->get_meta( ChargeRefund::REFUNDED_META ) );

			// What the checkout knew about the authentication, which the charge may not tell.
			if ( 'pagbank_credit_card' === $order->get_payment_method() ) {
				$payment['threeds'] = (string) $order->get_meta( ThreeDSAuthentication::STATUS_META );
			}
		}

		$payment['interest'] ??= '' !== $payment['charge_id'] ? PaymentDetails::get_order_interest( $order, $payment['charge_id'] ) : null;

		return $payment;
	}

	/**
	 * What versions without the payment details left on the order.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function get_legacy_details( WC_Order $order ): ?array {
		$method    = $order->get_payment_method();
		$charge_id = (string) $order->get_meta( '_pagbank_charge_id' );
		$is_paid   = '' !== $charge_id && (string) $order->get_transaction_id() === $charge_id;

		if ( ! str_starts_with( $method, 'pagbank_' ) || self::has_ids_of_another_order( $order, $is_paid ) ) {
			return null;
		}

		if ( '' === $charge_id ) {
			$has_page = in_array( $method, self::PAGE_METHODS, true )
				&& ( $order->get_meta( '_pagbank_checkout_id' ) || $order->get_meta( '_pagbank_order_id' ) );

			return $has_page ? array( 'status' => $order->has_status( array( 'pending', 'on-hold' ) ) ? 'WAITING' : '' ) : null;
		}

		$types   = array(
			'pagbank_credit_card' => 'CREDIT_CARD',
			'pagbank_debit_card'  => 'DEBIT_CARD',
			'pagbank_pix'         => 'PIX',
			'pagbank_boleto'      => 'BOLETO',
		);
		$type    = $types[ $method ] ?? '';
		$value   = $order->get_meta( '_pagbank_charge_amount' );
		$details = array(
			'charge_id' => $charge_id,
			'type'      => $type,
			'value'     => is_numeric( $value ) && $value > 0 ? (int) $value : null,
			'is_legacy' => true,
		);

		if ( $is_paid ) {
			$details['paid_at']  = $order->get_date_paid() ? $order->get_date_paid()->format( DATE_ATOM ) : '';
			$details['refunded'] = self::get_online_refunds( $order );
			// PagBank may have cancelled the charge of an order that ended without a refund through it.
			$details['status'] = $order->has_status( array( 'refunded', 'cancelled', 'failed' ) ) ? '' : 'PAID';
		} elseif ( in_array( $type, array( 'PIX', 'BOLETO' ), true ) && $order->has_status( 'on-hold' ) ) {
			$details['status'] = 'WAITING';
		}

		if ( str_ends_with( $type, '_CARD' ) ) {
			$details['brand']        = (string) $order->get_meta( "_{$method}_brand" );
			$details['installments'] = (int) $order->get_meta( "_{$method}_installments" );
		}

		return $details;
	}

	/**
	 * Whether the PagBank meta of the order came from another one.
	 *
	 * WooCommerce Subscriptions copies the first order to the renewals, and a refund on Dokan leaves the charge of the
	 * order the customer paid on the order of the vendor.
	 *
	 * @param WC_Order $order   Order.
	 * @param bool     $is_paid Whether the stored charge is the one that paid the order.
	 */
	private static function has_ids_of_another_order( WC_Order $order, bool $is_paid ): bool {
		if ( $order->get_parent_id() && '' === (string) $order->get_meta( '_pagbank_order_id' ) ) {
			return true;
		}

		return ! $is_paid && function_exists( 'wcs_order_contains_renewal' ) && wcs_order_contains_renewal( $order );
	}

	/**
	 * Refunds of the order made through PagBank, in cents.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function get_online_refunds( WC_Order $order ): int {
		$cents = 0;

		foreach ( $order->get_refunds() as $refund ) {
			if ( $refund->get_refunded_payment() ) {
				$cents += Helpers::format_money_cents( (float) $refund->get_amount() );
			}
		}

		return $cents;
	}

	/**
	 * Status in plain words, with the tone of its badge.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $payment Payment.
	 * @return array{0: string, 1: string}|null
	 */
	private static function get_status( WC_Order $order, array $payment ): ?array {
		if ( $payment['is_rejected'] ) {
			return array( __( 'Refused without 3DS', 'pagbank-for-woocommerce' ), 'error' );
		}

		if ( $payment['refunded'] > 0 ) {
			$is_total = 'CANCELED' === $payment['status']
				|| ( null !== $payment['value'] && $payment['refunded'] >= $payment['value'] );

			return $is_total
				? array( __( 'Refunded', 'pagbank-for-woocommerce' ), 'neutral' )
				: array( __( 'Partially refunded', 'pagbank-for-woocommerce' ), 'warning' );
		}

		switch ( $payment['status'] ) {
			case 'PAID':
				return array( __( 'Paid', 'pagbank-for-woocommerce' ), 'success' );
			case 'AUTHORIZED':
				return array( __( 'Authorized, not captured', 'pagbank-for-woocommerce' ), 'warning' );
			case 'IN_ANALYSIS':
				return array( __( 'Under review', 'pagbank-for-woocommerce' ), 'warning' );
			case 'WAITING':
				// An order that was cancelled by hand no longer waits, although the charge does.
				return $order->has_status( array( 'cancelled', 'failed' ) ) ? null : array( __( 'Awaiting payment', 'pagbank-for-woocommerce' ), 'warning' );
			case 'DECLINED':
				return array( __( 'Declined', 'pagbank-for-woocommerce' ), 'error' );
			case 'CANCELED':
				return array( __( 'Cancelled', 'pagbank-for-woocommerce' ), 'neutral' );
			default:
				return null;
		}
	}

	/**
	 * Amounts of the payment and the one that matters most.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $payment Payment.
	 * @return array{headline: array{0: string, 1: string}|null, rows: array<string, string>, net: int|null, fee: int|null, interest: int}
	 */
	private static function get_amounts( WC_Order $order, array $payment ): array {
		$value    = $payment['value'];
		$interest = (int) $payment['interest'];
		$is_paid  = 'PAID' === $payment['status'] || $payment['refunded'] > 0;
		$split    = 'DECLINED' === $payment['status'] ? 0 : self::get_vendor_share( $order );
		$quote    = $is_paid ? SellerFeeQuote::get( $order, $payment['charge_id'] ) : null;
		$fee      = null !== $quote && $quote['amount'] === $value ? $quote['fee'] : null;
		$net      = self::get_net( $order, $payment, $split, $fee );
		$total    = $is_paid ? __( 'Total charged', 'pagbank-for-woocommerce' ) : __( 'Amount', 'pagbank-for-woocommerce' );
		$rows     = array();

		if ( null === $value ) {
			return array(
				'headline' => null,
				'rows'     => array(),
				'net'      => null,
				'fee'      => null,
				'interest' => 0,
			);
		}

		if ( $interest > 0 && $interest < $value ) {
			$rows[ __( 'Order value', 'pagbank-for-woocommerce' ) ]       = self::format( $value - $interest );
			$rows[ __( 'Customer interest', 'pagbank-for-woocommerce' ) ] = self::format( $interest );
		}

		$rows[ $total ] = self::format( $value );

		if ( $payment['refunded'] > 0 ) {
			$rows[ __( 'Refunded', 'pagbank-for-woocommerce' ) ] = self::format( -$payment['refunded'] );
		}

		if ( $split > 0 ) {
			$rows[ __( 'Share of the vendors', 'pagbank-for-woocommerce' ) ] = self::format( $split );
		}

		if ( null !== $fee ) {
			$rows[ __( 'Estimated PagBank fee', 'pagbank-for-woocommerce' ) ] = self::format( null !== $net ? -$fee : $fee );
		}

		return array(
			'headline' => null !== $net
				? array( __( 'Estimated net', 'pagbank-for-woocommerce' ), self::format( $net ) )
				: array( $total, self::format( $value ) ),
			// Alone, it only repeats the headline.
			'rows'     => 1 === count( $rows ) ? array() : $rows,
			'net'      => $net,
			'fee'      => $fee,
			'interest' => $interest,
		);
	}

	/**
	 * What the store should receive, in cents, or null when PagBank's answers do not tell it.
	 *
	 * The quoted fee falls as the customer pays more of the installments, so their interest is PagBank's too. After a
	 * refund, PagBank does not tell how much of the fee it gives back, nor in a split who pays it.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $payment Payment.
	 * @param int      $split   Share of the vendors, in cents.
	 * @param int|null $fee     Quoted fee, in cents.
	 */
	private static function get_net( WC_Order $order, array $payment, int $split, ?int $fee ): ?int {
		if (
			null === $fee
			|| 'PAID' !== $payment['status']
			|| $payment['is_rejected']
			|| $payment['refunded'] > 0
			|| (float) $order->get_total_refunded() > 0
			|| $split > 0
		) {
			return null;
		}

		$net = $payment['value'] - (int) $payment['interest'] - $fee;

		return $net > 0 ? $net : null;
	}

	/**
	 * What the split sends to the vendors, in cents.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function get_vendor_share( WC_Order $order ): int {
		$payouts = $order->get_meta( MarketplaceIntegration::SPLIT_META );

		return is_array( $payouts ) ? (int) array_sum( array_column( $payouts, 'amount' ) ) : 0;
	}

	/**
	 * Explanation below the headline.
	 *
	 * @param array $payment Payment.
	 * @param array $amounts Amounts.
	 */
	private static function get_message( array $payment, array $amounts ): string {
		if ( $payment['is_rejected'] ) {
			return __( 'The store requires 3DS. The order notes tell whether PagBank already cancelled the charge.', 'pagbank-for-woocommerce' );
		}

		if ( 'DECLINED' === $payment['status'] && isset( $payment['decline_code'] ) ) {
			return DeclineReasons::describe(
				array(
					'payment_response' => array(
						'code'     => $payment['decline_code'],
						'raw_data' => array( 'reason_code' => $payment['decline_reason_code'] ?? '' ),
					),
				)
			)['admin_explanation'];
		}

		if ( null !== $amounts['net'] ) {
			if ( $amounts['interest'] > 0 ) {
				return __( 'Order value minus the estimated fee. The interest goes to PagBank.', 'pagbank-for-woocommerce' );
			}

			return ( $payment['installments'] ?? 0 ) > 1
				? __( 'Total charged minus the estimated fee, which includes the cost of the installments.', 'pagbank-for-woocommerce' )
				: __( 'Total charged minus the estimated fee.', 'pagbank-for-woocommerce' );
		}

		return null !== $amounts['fee'] ? __( 'The net amount is not estimated for payments that were split or refunded.', 'pagbank-for-woocommerce' ) : '';
	}

	/**
	 * How and when the order was paid.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $payment Payment.
	 * @return array<string, string>
	 */
	private static function get_payment_rows( WC_Order $order, array $payment ): array {
		$rows  = array( __( 'Method', 'pagbank-for-woocommerce' ) => self::get_method( $order, $payment['type'] ) );
		$brand = (string) ( $payment['brand'] ?? '' );

		if ( '' !== $brand ) {
			$label = wc_get_credit_card_type_label( $brand );

			$rows[ __( 'Card', 'pagbank-for-woocommerce' ) ] = isset( $payment['last_digits'] )
				/* translators: 1: card brand, 2: last 4 digits. */
				? sprintf( __( '%1$s ending in %2$s', 'pagbank-for-woocommerce' ), $label, $payment['last_digits'] )
				: $label;
		}

		if ( '' !== (string) ( $payment['paid_at'] ?? '' ) ) {
			// PagBank only tells the day a boleto was paid.
			$rows[ __( 'Paid on', 'pagbank-for-woocommerce' ) ] = self::format_date( $payment['paid_at'], 'BOLETO' !== $payment['type'] );
		}

		if ( 'WAITING' === $payment['status'] ) {
			$rows += self::get_expiration_row( $order, $payment );
		}

		if ( '' !== (string) ( $payment['threeds'] ?? '' ) ) {
			$rows[ __( '3DS', 'pagbank-for-woocommerce' ) ] = self::get_threeds_label( $payment['threeds'] );
		}

		return array_filter( $rows );
	}

	/**
	 * Until when the customer can pay.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $payment Payment.
	 * @return array<string, string>
	 */
	private static function get_expiration_row( WC_Order $order, array $payment ): array {
		if ( 'BOLETO' === $payment['type'] && $payment['is_current'] ) {
			return array( __( 'Due date', 'pagbank-for-woocommerce' ) => self::format_date( (string) $order->get_meta( '_pagbank_boleto_expiration_date' ), false ) );
		}

		$keys = array(
			'pagbank_pix'              => '_pagbank_pix_expiration_date',
			'pagbank_pay_with_pagbank' => '_pagbank_qrcode_expiration_date',
			'pagbank_checkout'         => '_pagbank_checkout_expiration_date',
		);
		$key  = $keys[ $order->get_payment_method() ] ?? '';

		return '' !== $key
			? array( __( 'Expires on', 'pagbank-for-woocommerce' ) => self::format_date( (string) $order->get_meta( $key ), true ) )
			: array();
	}

	/**
	 * Name of the method, with the wallet or the page of PagBank it was used in.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $type  Type of the charge.
	 */
	private static function get_method( WC_Order $order, string $type ): string {
		$types    = array(
			'CREDIT_CARD' => __( 'Credit card', 'pagbank-for-woocommerce' ),
			'DEBIT_CARD'  => __( 'Debit card', 'pagbank-for-woocommerce' ),
			'PIX'         => __( 'Pix', 'pagbank-for-woocommerce' ),
			'BOLETO'      => __( 'Boleto', 'pagbank-for-woocommerce' ),
		);
		$gateways = array(
			'pagbank_google_pay'       => __( 'Google Pay', 'pagbank-for-woocommerce' ),
			'pagbank_apple_pay'        => __( 'Apple Pay', 'pagbank-for-woocommerce' ),
			'pagbank_pay_with_pagbank' => __( 'Pay with PagBank', 'pagbank-for-woocommerce' ),
			'pagbank_checkout'         => __( 'Checkout PagBank', 'pagbank-for-woocommerce' ),
		);
		$method   = $types[ $type ] ?? '';
		$gateway  = $gateways[ $order->get_payment_method() ] ?? '';

		return '' !== $method && '' !== $gateway ? "$method ($gateway)" : $method . $gateway;
	}

	/**
	 * Short result of the 3DS authentication. The order details explain what it means.
	 *
	 * @param string $status Classified status.
	 */
	private static function get_threeds_label( string $status ): string {
		switch ( $status ) {
			case ThreeDSAuthentication::AUTHENTICATED:
				return __( 'Authenticated', 'pagbank-for-woocommerce' );
			case ThreeDSAuthentication::AUTH_NOT_SUPPORTED:
				return __( 'Not supported by the card', 'pagbank-for-woocommerce' );
			case ThreeDSAuthentication::UNKNOWN:
				return __( 'Not confirmed', 'pagbank-for-woocommerce' );
			default:
				return __( 'Not authenticated', 'pagbank-for-woocommerce' );
		}
	}

	/**
	 * Installments and who pays for them.
	 *
	 * @param array $payment Payment.
	 * @return array<string, string>
	 */
	private static function get_installment_rows( array $payment ): array {
		$installments = (int) ( $payment['installments'] ?? 0 );

		if ( $installments < 2 ) {
			return array();
		}

		$rows = array(
			__( 'Installment plan', 'pagbank-for-woocommerce' ) => null !== $payment['value']
				/* translators: 1: number of installments, 2: installment amount. */
				? sprintf( __( '%1$dx of %2$s', 'pagbank-for-woocommerce' ), $installments, self::format( (int) round( $payment['value'] / $installments ) ) )
				: $installments . 'x',
		);

		if ( $payment['interest'] > 0 ) {
			$rows[ __( 'Interest', 'pagbank-for-woocommerce' ) ] = __( 'Passed on to the customer', 'pagbank-for-woocommerce' );

			if ( isset( $payment['interest_installments'] ) && $payment['interest_installments'] <= $installments ) {
				$free = $installments - $payment['interest_installments'];

				$rows[ __( 'Interest-free installments', 'pagbank-for-woocommerce' ) ] = $free > 0
					/* translators: 1: interest-free installments, 2: number of installments. */
					? sprintf( __( '%1$d of %2$d', 'pagbank-for-woocommerce' ), $free, $installments )
					: __( 'None', 'pagbank-for-woocommerce' );
			}
		} elseif ( ! isset( $payment['is_legacy'] ) ) {
			$rows[ __( 'Interest', 'pagbank-for-woocommerce' ) ] = __( 'Not charged to the customer', 'pagbank-for-woocommerce' );
		}

		return $rows;
	}

	/**
	 * What PagBank's support asks for.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $payment Payment.
	 * @return array<string, string>
	 */
	private static function get_identifiers( WC_Order $order, array $payment ): array {
		// Without a charge, the order waits for one of this PagBank order.
		$is_order_known   = $payment['is_current'] || '' === $payment['charge_id'];
		$pagbank_order_id = $payment['pagbank_order_id'] ?? ( $is_order_known ? (string) $order->get_meta( '_pagbank_order_id' ) : '' );

		return array_filter(
			array(
				__( 'Charge', 'pagbank-for-woocommerce' ) => $payment['charge_id'],
				__( 'PagBank order', 'pagbank-for-woocommerce' ) => $pagbank_order_id,
				__( 'PagBank checkout', 'pagbank-for-woocommerce' ) => 'pagbank_checkout' === $order->get_payment_method() ? (string) $order->get_meta( '_pagbank_checkout_id' ) : '',
				__( 'NSU', 'pagbank-for-woocommerce' )    => $payment['nsu'] ?? '',
				__( 'Authorization code', 'pagbank-for-woocommerce' ) => $payment['authorization_code'] ?? '',
				__( 'Pix end-to-end ID', 'pagbank-for-woocommerce' ) => $payment['end_to_end_id'] ?? '',
			)
		);
	}

	/**
	 * Format cents, with a minus sign that does not wrap.
	 *
	 * @param int $cents Amount in cents.
	 */
	private static function format( int $cents ): string {
		return ( $cents < 0 ? "\u{2212}" : '' ) . Helpers::format_money( Helpers::format_money_from_cents( abs( $cents ) ) );
	}

	/**
	 * Format a date of PagBank in the timezone of the store, or as it is when it has no time.
	 *
	 * @param string $date      Date.
	 * @param bool   $with_time Whether to show the time.
	 */
	private static function format_date( string $date, bool $with_time ): string {
		if ( '' === $date ) {
			return '';
		}

		try {
			$value = new DateTimeImmutable( $date );
		} catch ( Exception $e ) {
			return '';
		}

		$format = (string) get_option( 'date_format' );

		// The day must not move with the timezone.
		return $with_time
			? (string) wp_date( $format . ' ' . get_option( 'time_format' ), $value->getTimestamp() )
			: (string) wp_date( $format, $value->getTimestamp(), $value->getTimezone() );
	}
}
