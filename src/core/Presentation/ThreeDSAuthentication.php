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
	 * Order meta with the charge the checkout cancelled for lacking 3DS authentication.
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
	 * @param string $required      Value of REQUIRED_META.
	 * @param string $stored_status Value of STATUS_META, used when the charge carries no status.
	 * @param array  $charge        Canonical charge fetched from PagBank.
	 */
	public static function can_complete_from_webhook( string $required, string $stored_status, array $charge ): bool {
		if ( 'yes' !== $required ) {
			return true;
		}

		$status = self::classify( $charge, false );

		if ( self::UNKNOWN === $status ) {
			$status = $stored_status;
		}

		return self::is_liability_shifted( $status );
	}

	/**
	 * Whether the charge is the one the checkout cancelled for lacking 3DS authentication.
	 *
	 * @param string $rejected_charge_id Value of REJECTED_CHARGE_META.
	 * @param string $charge_id          Charge id.
	 */
	public static function is_rejected_charge( string $rejected_charge_id, string $charge_id ): bool {
		return '' !== $rejected_charge_id && $rejected_charge_id === $charge_id;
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
	 * Merchant-facing description of a status.
	 *
	 * @param string $status Classified status.
	 */
	public static function describe( string $status ): string {
		if ( self::AUTHENTICATED === $status ) {
			return __( 'Authenticated by the issuer (AUTHENTICATED). The issuer bears fraud chargebacks.', 'pagbank-for-woocommerce' );
		}

		if ( self::AUTH_NOT_SUPPORTED === $status ) {
			// phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
			return __( 'Not authenticated: the card is not eligible for 3DS (AUTH_NOT_SUPPORTED). No liability shift: the store bears fraud chargebacks.', 'pagbank-for-woocommerce' );
		}

		if ( self::UNKNOWN === $status ) {
			// phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
			return __( 'Authentication not confirmed: PagBank did not report the 3DS status of the charge. No liability shift: the store bears fraud chargebacks.', 'pagbank-for-woocommerce' );
		}

		return sprintf(
			/* translators: %s: 3DS status returned by PagBank, e.g. NOT_AUTHENTICATED. */
			__( 'Not authenticated: PagBank returned status %s. No liability shift: the store bears fraud chargebacks.', 'pagbank-for-woocommerce' ),
			$status
		);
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
