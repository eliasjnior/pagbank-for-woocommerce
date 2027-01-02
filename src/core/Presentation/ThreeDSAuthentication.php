<?php
/**
 * 3DS authentication outcome of credit card payments and the liability shift it implies.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WC_Order;

/**
 * Class ThreeDSAuthentication.
 *
 * Only a charge PagBank reports as AUTHENTICATED shifts fraud chargeback liability
 * to the issuer. A completed 3DS flow is not enough: PagBank may still process the
 * charge as plain e-commerce and answer NOT_AUTHENTICATED.
 */
class ThreeDSAuthentication {

	public const AUTHENTICATED      = 'AUTHENTICATED';
	public const NOT_AUTHENTICATED  = 'NOT_AUTHENTICATED';
	public const AUTH_NOT_SUPPORTED = 'AUTH_NOT_SUPPORTED';
	public const UNKNOWN            = 'UNKNOWN';

	/**
	 * Order meta with the classified 3DS status of the charge.
	 */
	public const STATUS_META = '_pagbank_threeds_status';

	/**
	 * Order meta set to 'yes' when the store refused payments without 3DS authentication at checkout.
	 */
	public const REQUIRED_META = '_pagbank_threeds_required';

	/**
	 * Order meta with the charges the checkout cancelled for lacking 3DS authentication.
	 */
	public const REJECTED_CHARGE_META = '_pagbank_threeds_rejected_charge_id';

	/**
	 * Credit card setting that accepts payments without 3DS authentication.
	 */
	public const OPTION = 'threeds_allow_unauthenticated';

	/**
	 * Earlier key of the same setting, which only covered AUTH_NOT_SUPPORTED.
	 */
	public const LEGACY_OPTION = 'threeds_allow_unsupported';

	/**
	 * Credit card setting with how often a saved card goes through 3DS.
	 */
	public const SAVED_CARDS_OPTION = 'threeds_saved_cards';

	public const SAVED_CARDS_EVERY_PURCHASE = 'every_purchase';
	public const SAVED_CARDS_ONCE           = 'once';

	/**
	 * Gateway whose payments carry the 3DS outcome.
	 */
	private const GATEWAY_ID = 'pagbank_credit_card';

	/**
	 * Instance.
	 */
	private static ?ThreeDSAuthentication $instance = null;

	/**
	 * Get instance.
	 */
	public static function get_instance(): ThreeDSAuthentication {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * ThreeDSAuthentication constructor.
	 */
	public function __construct() {
		add_action( 'woocommerce_admin_order_data_after_order_details', array( $this, 'render_admin_order_status' ) );

		// After WooCommerce prints the order status (priority 10), with HPOS and with the posts-based list.
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'render_order_list_badge' ), 20, 2 );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_order_list_badge' ), 20, 2 );
	}

	/**
	 * Fill the setting from its legacy key when the store never saved the new one.
	 *
	 * @param array $settings Gateway settings.
	 */
	public static function migrate_legacy_option( array $settings ): array {
		if ( ! isset( $settings[ self::OPTION ] ) && isset( $settings[ self::LEGACY_OPTION ] ) ) {
			$settings[ self::OPTION ] = $settings[ self::LEGACY_OPTION ];
		}

		return $settings;
	}

	/**
	 * Whether the credit card settings accept payments without 3DS authentication.
	 *
	 * @param array $settings Gateway settings.
	 */
	public static function is_unauthenticated_allowed( array $settings ): bool {
		$settings = self::migrate_legacy_option( $settings );

		return 'yes' === ( $settings['threeds_enabled'] ?? 'no' )
			&& 'yes' === ( $settings[ self::OPTION ] ?? 'no' );
	}

	/**
	 * Whether a purchase with a saved card must go through 3DS.
	 *
	 * Cards saved before 3DS was enabled carry no status, so they always authenticate.
	 *
	 * @param bool   $threeds_enabled Whether the gateway uses 3DS.
	 * @param string $mode            Value of SAVED_CARDS_OPTION.
	 * @param string $card_status     3DS status stored on the card.
	 */
	public static function saved_card_requires_authentication( bool $threeds_enabled, string $mode, string $card_status ): bool {
		if ( ! $threeds_enabled ) {
			return false;
		}

		return self::SAVED_CARDS_ONCE !== $mode || ! self::is_liability_shifted( $card_status );
	}

	/**
	 * Classify the 3DS outcome of a charge returned by PagBank.
	 *
	 * @param array $charge                      Charge from the /orders or /charges response.
	 * @param bool  $sent_without_authentication Whether the checkout reported AUTH_NOT_SUPPORTED and no id was sent.
	 */
	public static function classify( array $charge, bool $sent_without_authentication ): string {
		if ( $sent_without_authentication ) {
			return self::AUTH_NOT_SUPPORTED;
		}

		$status = $charge['payment_method']['authentication_method']['status'] ?? null;
		$status = is_string( $status ) ? (string) preg_replace( '/[^A-Z0-9_]/', '', strtoupper( $status ) ) : '';

		return '' !== $status ? substr( $status, 0, 40 ) : self::UNKNOWN;
	}

	/**
	 * Whether the status moves fraud chargeback liability to the issuer.
	 *
	 * @param string $status Classified status.
	 */
	public static function is_liability_shifted( string $status ): bool {
		return self::AUTHENTICATED === $status;
	}

	/**
	 * Whether a 3DS charge must be refused under the store's setting.
	 *
	 * Anything other than AUTHENTICATED, including a missing status, is refused:
	 * without it there is no proof of the liability shift.
	 *
	 * @param bool   $allow_unauthenticated Whether the store accepts payments without 3DS authentication.
	 * @param string $status                Classified status.
	 */
	public static function should_reject( bool $allow_unauthenticated, string $status ): bool {
		return ! $allow_unauthenticated && ! self::is_liability_shifted( $status );
	}

	/**
	 * Whether a webhook may mark the order paid for this charge.
	 *
	 * @param string $payment_method Payment method of the order.
	 * @param string $required       Value of REQUIRED_META.
	 * @param string $stored_status  Value of STATUS_META, used when the charge carries no status.
	 * @param array  $charge         Canonical charge fetched from PagBank.
	 */
	public static function can_complete_from_webhook( string $payment_method, string $required, string $stored_status, array $charge ): bool {
		// A declined card leaves its requirement behind when the customer then pays with another method.
		if ( self::GATEWAY_ID !== $payment_method || 'yes' !== $required ) {
			return true;
		}

		// The order may have been paid with something else in another tab. A charge without a type may be a card.
		if ( ! in_array( $charge['payment_method']['type'] ?? '', array( '', 'CREDIT_CARD' ), true ) ) {
			return true;
		}

		// A wallet never goes through the 3DS of the card form. The requirement stays, for a late charge of the earlier card.
		if ( Wallets::is_wallet_charge( $charge ) ) {
			return true;
		}

		$status = self::classify( $charge, false );

		if ( self::UNKNOWN === $status ) {
			$status = $stored_status;
		}

		return self::is_liability_shifted( $status );
	}

	/**
	 * Whether the checkout cancelled the charge for lacking 3DS authentication.
	 *
	 * @param mixed  $rejected_charge_ids Value of REJECTED_CHARGE_META.
	 * @param string $charge_id           Charge id.
	 */
	public static function is_rejected_charge( $rejected_charge_ids, string $charge_id ): bool {
		return '' !== $charge_id && in_array( $charge_id, (array) $rejected_charge_ids, true );
	}

	/**
	 * Whether the merchant should review the order for lacking the liability shift.
	 *
	 * @param string $payment_method Payment method of the order.
	 * @param string $threeds_status Value of STATUS_META.
	 * @param string $order_status   Order status, without the wc- prefix.
	 */
	public static function should_flag_order( string $payment_method, string $threeds_status, string $order_status ): bool {
		// A refused card leaves its status behind when the customer then pays with another method.
		return self::GATEWAY_ID === $payment_method
			&& '' !== $threeds_status
			&& ! self::is_liability_shifted( $threeds_status )
			&& ! in_array( $order_status, array( 'failed', 'cancelled', 'refunded' ), true );
	}

	/**
	 * Merchant-facing description of a status. The raw status stays in STATUS_META only.
	 *
	 * @param string $status Classified status.
	 */
	public static function describe( string $status ): string {
		if ( self::AUTHENTICATED === $status ) {
			return __( 'Authenticated by the card issuer, which is responsible in case of a fraud chargeback.', 'pagbank-for-woocommerce' );
		}

		if ( self::AUTH_NOT_SUPPORTED === $status ) {
			// phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
			return __( 'This card does not support 3DS authentication. In case of a fraud chargeback, the store is responsible.', 'pagbank-for-woocommerce' );
		}

		if ( self::UNKNOWN === $status ) {
			// phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
			return __( 'PagBank did not confirm the 3DS authentication of this payment. In case of a fraud chargeback, the store is responsible.', 'pagbank-for-woocommerce' );
		}

		return __( 'The card issuer did not authenticate this payment. In case of a fraud chargeback, the store is responsible.', 'pagbank-for-woocommerce' );
	}

	/**
	 * Show the 3DS outcome on the order edit screen.
	 *
	 * @param WC_Order $order Order being edited.
	 */
	public function render_admin_order_status( WC_Order $order ): void {
		$status = (string) $order->get_meta( self::STATUS_META );

		if ( '' === $status || self::GATEWAY_ID !== $order->get_payment_method() ) {
			return;
		}

		$is_flagged = self::should_flag_order( $order->get_payment_method(), $status, $order->get_status() );
		$color      = self::is_liability_shifted( $status ) ? '#007017' : '#b32d2e';

		printf(
			'<p class="form-field form-field-wide pagbank-threeds-status"><span style="%1$s"><strong>%2$s</strong><br><span style="color:%3$s">%4$s</span>%5$s</span></p>',
			esc_attr( $is_flagged ? 'display:block;padding:8px 12px;border-left:4px solid #b32d2e;background:#fcf0f1' : '' ),
			esc_html__( '3DS authentication (PagBank):', 'pagbank-for-woocommerce' ),
			esc_attr( $color ),
			esc_html( self::describe( $status ) ),
			$is_flagged ? '<br><strong>' . esc_html__( 'Review this order before shipping it.', 'pagbank-for-woocommerce' ) . '</strong>' : ''
		);
	}

	/**
	 * Flag orders without the liability shift next to their status in the order list.
	 *
	 * @param mixed $column Column being rendered.
	 * @param mixed $order  Order, or its ID in the posts-based list.
	 */
	public function render_order_list_badge( $column = '', $order = null ): void {
		if ( 'order_status' !== $column ) {
			return;
		}

		$order = Hooks::resolve_order( $order );

		if ( null === $order ) {
			return;
		}

		$status = (string) $order->get_meta( self::STATUS_META );

		if ( ! self::should_flag_order( $order->get_payment_method(), $status, $order->get_status() ) ) {
			return;
		}

		printf(
			' <mark class="order-status tips pagbank-threeds-badge" style="background:#facfd2;color:#8a2424" data-tip="%1$s"><span>%2$s</span></mark>',
			esc_attr( self::describe( $status ) ),
			esc_html__( 'No 3DS', 'pagbank-for-woocommerce' )
		);
	}
}
