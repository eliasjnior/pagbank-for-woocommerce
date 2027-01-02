<?php
/**
 * Explains PagBank order creation errors: what the customer can do, and what the store admin must fix.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WC_Order;
use WC_Payment_Gateway;
use WP_Error;

/**
 * Class OrderErrorAlerts.
 */
class OrderErrorAlerts {

	public const KEY_PIX_KEY_NOT_FOUND = 'pix_key_not_found';
	public const KEY_UNAUTHORIZED      = 'unauthorized';
	public const KEY_FORBIDDEN         = 'forbidden';
	public const KEY_BLOCKED           = 'blocked';
	public const KEY_SPLIT             = 'split';
	public const KEY_SPLIT_FEE         = 'split_fee';
	public const KEY_MERCHANT_DECLINE  = 'merchant_decline';

	private const OPTION = 'woocommerce_pagbank_order_error_alerts';

	/**
	 * Order meta with the charges the merchant was told the order did not take.
	 */
	private const REPORTED_PAYMENTS_META = '_pagbank_reported_charge_ids';

	private const DISMISS_ACTION = 'pagbank_dismiss_order_error_alert';

	/**
	 * An alert with no new occurrence for this long is considered gone, e.g. the payment method was turned off.
	 */
	private const ALERT_TTL = 7 * 86400;

	/**
	 * While the error keeps happening, the admin is emailed again at most this often.
	 */
	private const NOTIFY_INTERVAL = 86400;

	/**
	 * Split identifiers from the PagBank error table; generic ones like invalid_parameter are matched by parameter.
	 */
	private const SPLIT_ERRORS = array(
		'seller_account_required',
		'account_inactive',
		'invalid_receivers_list',
		'invalid_min_receivers',
		'invalid_max_receivers',
		'amount_too_large',
		'amount_too_small',
		'amount_too_smal',
	);

	/**
	 * Charge statuses that prove the card payments of a gateway work again.
	 */
	private const AUTHORIZED_STATUSES = array( 'PAID', 'AUTHORIZED' );

	/**
	 * Instance.
	 */
	private static ?OrderErrorAlerts $instance = null;

	/**
	 * Init.
	 */
	public function __construct() {
		add_action( 'admin_notices', array( $this, 'render_admin_notice' ) );
		add_action( 'admin_post_' . self::DISMISS_ACTION, array( $this, 'handle_dismiss' ) );
	}

	/**
	 * Get instance.
	 */
	public static function get_instance(): OrderErrorAlerts {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Normalise the `error_messages` of a PagBank error body.
	 *
	 * @param mixed $body Decoded response body.
	 *
	 * @return array<int, array{code: string, error: string, description: string, parameter_name: string}>
	 */
	public static function parse_errors( $body ): array {
		if ( ! is_array( $body ) || ! isset( $body['error_messages'] ) || ! is_array( $body['error_messages'] ) ) {
			return array();
		}

		$errors = array();

		foreach ( $body['error_messages'] as $message ) {
			if ( ! is_array( $message ) ) {
				continue;
			}

			$error = array();

			foreach ( array( 'code', 'error', 'description', 'parameter_name' ) as $key ) {
				$error[ $key ] = isset( $message[ $key ] ) && is_scalar( $message[ $key ] ) ? sanitize_text_field( (string) $message[ $key ] ) : '';
			}

			if ( '' === $error['error'] && isset( $message['message'] ) && is_scalar( $message['message'] ) ) {
				$error['error'] = sanitize_text_field( (string) $message['message'] );
			}

			$errors[] = $error;
		}

		return $errors;
	}

	/**
	 * Lowercase identifiers an error may carry: order errors put it in `error`, charge errors in `description`.
	 *
	 * @param array $error Parsed error.
	 *
	 * @return string[]
	 */
	private static function identifiers( array $error ): array {
		return array_filter(
			array(
				strtolower( $error['code'] ?? '' ),
				strtolower( $error['error'] ?? '' ),
				strtolower( $error['description'] ?? '' ),
			)
		);
	}

	/**
	 * Which admin alert an order creation error calls for, if any.
	 *
	 * @param int|null $http_status HTTP status, null when no response arrived.
	 * @param array    $errors      Parsed errors.
	 *
	 * @return string|null One of the KEY_* constants.
	 */
	public static function classify( ?int $http_status, array $errors ): ?string {
		foreach ( $errors as $error ) {
			$identifiers = self::identifiers( $error );
			$parameter   = strtolower( $error['parameter_name'] ?? '' );

			if ( in_array( 'pix_key_not_found', $identifiers, true ) || in_array( '40010', $identifiers, true ) ) {
				return self::KEY_PIX_KEY_NOT_FOUND;
			}

			// The same error also says that the shares do not add up.
			if ( str_contains( strtolower( $error['description'] ?? '' ), 'fees are charged from the primary receiver' ) ) {
				return self::KEY_SPLIT_FEE;
			}

			if ( array_intersect( self::SPLIT_ERRORS, $identifiers ) || str_starts_with( $parameter, 'splits' ) || str_contains( $parameter, 'receivers' ) ) {
				return self::KEY_SPLIT;
			}
		}

		if ( 401 === $http_status ) {
			return self::KEY_UNAUTHORIZED;
		}

		if ( 403 === $http_status ) {
			// PagBank's firewall answers without `error_messages`, unlike a missing permission.
			return $errors ? self::KEY_FORBIDDEN : self::KEY_BLOCKED;
		}

		return null;
	}

	/**
	 * Message for a customer who sent data PagBank rejected, when the field tells what to fix.
	 *
	 * @param array         $errors       Parsed errors.
	 * @param WC_Order|null $order_to_pay Order being paid on its own page, which cannot edit every address.
	 */
	public static function get_customer_fixable_message( array $errors, ?WC_Order $order_to_pay = null ): ?string {
		foreach ( $errors as $error ) {
			$parameter = strtolower( $error['parameter_name'] ?? '' );

			// The products are not something the customer can correct.
			if ( '' === $parameter || str_starts_with( $parameter, 'items' ) ) {
				continue;
			}

			if ( str_contains( $parameter, 'tax_id' ) ) {
				return __( 'PagBank did not accept the CPF/CNPJ provided. Check the document and try again.', 'pagbank-for-woocommerce' );
			}

			if ( str_contains( $parameter, 'email' ) ) {
				return __( 'PagBank did not accept the e-mail provided. Check the e-mail and try again.', 'pagbank-for-woocommerce' );
			}

			if ( str_contains( $parameter, 'phones' ) ) {
				return __( 'PagBank did not accept the phone number provided. Check the number with its area code and try again.', 'pagbank-for-woocommerce' );
			}

			if ( str_contains( $parameter, 'card.holder.name' ) ) {
				return __( 'PagBank did not accept the cardholder name. Check the name and try again.', 'pagbank-for-woocommerce' );
			}

			if ( str_contains( $parameter, 'name' ) ) {
				return __( 'PagBank did not accept the name provided. Check the full name and try again.', 'pagbank-for-woocommerce' );
			}

			if ( str_contains( $parameter, 'address' ) ) {
				if ( $order_to_pay && ! OrderPayFields::can_correct_address( $order_to_pay, $parameter ) ) {
					return __( 'PagBank did not accept the address of this order. Contact the store to correct it.', 'pagbank-for-woocommerce' );
				}

				return __( 'PagBank did not accept the address provided. Check the postcode, number and neighborhood and try again.', 'pagbank-for-woocommerce' );
			}
		}

		return null;
	}

	/**
	 * What the admin must do about an alert.
	 *
	 * @param string $key One of the KEY_* constants.
	 */
	public static function get_admin_message( string $key ): string {
		switch ( $key ) {
			case self::KEY_PIX_KEY_NOT_FOUND:
				return implode(
					' ',
					array(
						__( 'PagBank found no Pix key in the connected account, so it cannot generate the QR code and Pix payments are failing.', 'pagbank-for-woocommerce' ),
						__( 'Register a Pix key (a random key is enough) in the PagBank app or website, under Pix > My keys, and place a test order.', 'pagbank-for-woocommerce' ),
					)
				);
			case self::KEY_SPLIT:
				return implode(
					' ',
					array(
						__( 'PagBank refused to split the payment between the marketplace vendors.', 'pagbank-for-woocommerce' ),
						__( 'Check the Marketplace Identifier each vendor has configured.', 'pagbank-for-woocommerce' ),
						__( 'Also check that their PagBank accounts are active and enabled to receive split payments.', 'pagbank-for-woocommerce' ),
					)
				);
			case self::KEY_SPLIT_FEE:
				return implode(
					' ',
					array(
						__( 'The commission the store keeps on a sale of the marketplace vendors does not cover the PagBank fee, which comes only from the store.', 'pagbank-for-woocommerce' ),
						__( 'PagBank refuses these payments, so the customer has to choose another method or fewer installments.', 'pagbank-for-woocommerce' ),
						__( 'Raise the commission of the store in the marketplace, or offer fewer interest-free installments.', 'pagbank-for-woocommerce' ),
					)
				);
			case self::KEY_UNAUTHORIZED:
				return __( 'PagBank refused the connection credentials of the store. Reconnect your PagBank account in the plugin settings.', 'pagbank-for-woocommerce' );
			case self::KEY_BLOCKED:
				return implode(
					' ',
					array(
						__( 'PagBank\'s security filter blocked the payment.', 'pagbank-for-woocommerce' ),
						// phpcs:ignore Generic.Files.LineLength -- Translation string cannot be split.
						__( 'It usually happens when a product name or the customer\'s data looks like code, such as "drop table" or "script": rename the product or correct the order.', 'pagbank-for-woocommerce' ),
						__( 'If every order fails, contact PagBank support with the IP address of your server.', 'pagbank-for-woocommerce' ),
					)
				);
			case self::KEY_MERCHANT_DECLINE:
				return implode(
					' ',
					array(
						__( 'PagBank declined a card payment for a reason on the store\'s side, not the customer\'s card.', 'pagbank-for-woocommerce' ),
						__( 'Contact PagBank support with the decline code below and the last affected order.', 'pagbank-for-woocommerce' ),
					)
				);
			default:
				return implode(
					' ',
					array(
						__( 'PagBank reported that the connected account is not allowed to perform this operation.', 'pagbank-for-woocommerce' ),
						__( 'Check that the account is active and enabled for this payment method.', 'pagbank-for-woocommerce' ),
						__( 'If it is, contact PagBank support with the error below.', 'pagbank-for-woocommerce' ),
					)
				);
		}
	}

	/**
	 * Message for a customer hit by an error only the store can fix.
	 *
	 * @param string $method_title Payment method title shown at checkout.
	 */
	public static function get_unavailable_message( string $method_title ): string {
		/* translators: %s: payment method title */
		return sprintf( __( 'Payment via %s is unavailable at the moment. Choose another payment method or contact the store.', 'pagbank-for-woocommerce' ), $method_title );
	}

	/**
	 * Describe the PagBank errors in one line for order notes, emails and notices.
	 *
	 * @param int|null $http_status HTTP status, null when no response arrived.
	 * @param array    $errors      Parsed errors.
	 */
	public static function describe_errors( ?int $http_status, array $errors ): string {
		$parts = array();

		foreach ( $errors as $error ) {
			$text = '' !== $error['description'] ? $error['description'] : $error['error'];
			$meta = array_filter(
				array(
					/* translators: %s: PagBank error code */
					'' !== $error['code'] ? sprintf( __( 'code %s', 'pagbank-for-woocommerce' ), $error['code'] ) : '',
					'' !== $error['error'] && $error['error'] !== $text ? $error['error'] : '',
					/* translators: %s: request field PagBank rejected */
					'' !== $error['parameter_name'] ? sprintf( __( 'field %s', 'pagbank-for-woocommerce' ), $error['parameter_name'] ) : '',
				)
			);

			$parts[] = trim( $text . ( $meta ? ' (' . implode( ', ', $meta ) . ')' : '' ) );
		}

		if ( null !== $http_status ) {
			/* translators: %d: HTTP status code */
			$parts[] = sprintf( __( 'HTTP %d', 'pagbank-for-woocommerce' ), $http_status );
		}

		return implode( '; ', array_filter( $parts ) );
	}

	/**
	 * Describe a decline only the store can solve in one line, or null when the customer's card is the cause.
	 *
	 * @param array $charge Decoded PagBank charge.
	 */
	public static function describe_merchant_decline( array $charge ): ?string {
		$reason = DeclineReasons::describe( $charge );

		if ( ! $reason['requires_merchant_action'] ) {
			return null;
		}

		$meta = array_filter(
			array(
				/* translators: %s: PagBank error code */
				'' !== $reason['code'] ? sprintf( __( 'code %s', 'pagbank-for-woocommerce' ), $reason['code'] ) : '',
				'' !== $reason['reason_code'] ? 'reason_code ' . $reason['reason_code'] : '',
			)
		);

		return trim( $reason['message'] . ( $meta ? ' (' . implode( ', ', $meta ) . ')' : '' ) );
	}

	/**
	 * Add an occurrence to the stored alert, keeping when it started and when the admin was emailed.
	 *
	 * @param array|null $previous    Alert stored so far.
	 * @param string     $gateway_id  Gateway that hit the error.
	 * @param string     $details     Described PagBank error.
	 * @param int        $order_id    Order that hit the error.
	 * @param int        $now         Current Unix timestamp.
	 */
	public static function merge_alert( ?array $previous, string $gateway_id, string $details, int $order_id, int $now ): array {
		$is_live = null !== $previous && self::is_active( $previous, $now );

		return array(
			'gateway'     => $gateway_id,
			'details'     => $details,
			'order_id'    => $order_id,
			'first_at'    => $is_live ? (int) ( $previous['first_at'] ?? $now ) : $now,
			'last_at'     => $now,
			'count'       => $is_live ? (int) ( $previous['count'] ?? 0 ) + 1 : 1,
			'notified_at' => $is_live ? (int) ( $previous['notified_at'] ?? 0 ) : 0,
		);
	}

	/**
	 * Whether the alert still reflects a live problem.
	 *
	 * @param array $alert Stored alert.
	 * @param int   $now   Current Unix timestamp.
	 */
	public static function is_active( array $alert, int $now ): bool {
		return $now - (int) ( $alert['last_at'] ?? 0 ) < self::ALERT_TTL;
	}

	/**
	 * Whether the admin should be emailed about this occurrence.
	 *
	 * @param array $alert Stored alert.
	 * @param int   $now   Current Unix timestamp.
	 */
	public static function should_notify( array $alert, int $now ): bool {
		return $now - (int) ( $alert['notified_at'] ?? 0 ) >= self::NOTIFY_INTERVAL;
	}

	/**
	 * Whether a successful order from a gateway proves the alert is solved.
	 *
	 * Bad credentials break every gateway, so any success clears them; the rest are tied to the gateway.
	 * Creating the order is not enough for a decline, which comes back on a created order: it needs an authorized charge.
	 *
	 * @param string     $alert_id   Stored alert ID.
	 * @param array      $alert      Stored alert.
	 * @param string     $env        Environment of the successful order.
	 * @param string     $gateway_id Gateway of the successful order.
	 * @param array|null $charge     Charge of the order, when it has one.
	 */
	public static function is_resolved_by( string $alert_id, array $alert, string $env, string $gateway_id, ?array $charge = null ): bool {
		list( $alert_env, $key ) = array_pad( explode( ':', $alert_id, 2 ), 2, '' );

		if ( $alert_env !== $env ) {
			return false;
		}

		if ( self::KEY_UNAUTHORIZED === $key ) {
			return true;
		}

		// Another sale fitting its fee says nothing about the ones that do not.
		if ( self::KEY_SPLIT_FEE === $key ) {
			return false;
		}

		if ( self::KEY_MERCHANT_DECLINE === $key && ! in_array( $charge['status'] ?? '', self::AUTHORIZED_STATUSES, true ) ) {
			return false;
		}

		return ( $alert['gateway'] ?? '' ) === $gateway_id;
	}

	/**
	 * Stored alerts, keyed by `{environment}:{key}`.
	 */
	private static function get_alerts(): array {
		$alerts = get_option( self::OPTION, array() );

		return is_array( $alerts ) ? $alerts : array();
	}

	/**
	 * Save the alerts, removing the option once empty.
	 *
	 * @param array $alerts Alerts keyed by ID.
	 */
	private static function save_alerts( array $alerts ): void {
		if ( $alerts ) {
			update_option( self::OPTION, $alerts, false );
		} else {
			delete_option( self::OPTION );
		}
	}

	/**
	 * Handle a failed order creation: log it on the order, alert the admin when they must act, and pick the customer message.
	 *
	 * @param WC_Payment_Gateway $gateway     Gateway that created the order.
	 * @param string             $environment PagBank environment of the gateway.
	 * @param WC_Order           $order       The order.
	 * @param WP_Error           $error       Error returned by the API client.
	 * @param string             $fallback    Customer message when nothing more specific applies.
	 *
	 * @return string Customer-facing message.
	 */
	public static function handle_order_error( WC_Payment_Gateway $gateway, string $environment, WC_Order $order, WP_Error $error, string $fallback ): string {
		$data    = $error->get_error_data();
		$status  = is_array( $data ) && isset( $data['http_status'] ) ? (int) $data['http_status'] : null;
		$errors  = self::parse_errors( $data );
		$details = MerchantEmail::in_store_locale( static fn(): string => self::describe_errors( $status, $errors ) );
		$key     = self::classify( $status, $errors );

		if ( '' === $details ) {
			$details = $error->get_error_message();
		}

		if ( null === $key ) {
			$explanation = ErrorExplanations::explain_order( $status, $errors );

			$order->add_order_note(
				'' !== $explanation
					/* translators: 1: what went wrong and what to do, 2: PagBank error details */
					? sprintf( __( 'The payment could not be created in PagBank. %1$s PagBank error: %2$s', 'pagbank-for-woocommerce' ), $explanation, $details )
					/* translators: %s: PagBank error details */
					: sprintf( __( 'The payment could not be created in PagBank: %s', 'pagbank-for-woocommerce' ), $details )
			);

			OrderPayFields::remember_refused_fields( $order, $errors );
			RenewalCorrections::remember( $order, $errors );

			return self::get_customer_fixable_message( $errors, is_wc_endpoint_url( 'order-pay' ) ? $order : null ) ?? $fallback;
		}

		$order->add_order_note(
			/* translators: 1: what the admin must do, 2: PagBank error details */
			sprintf( __( '%1$s PagBank error: %2$s', 'pagbank-for-woocommerce' ), self::get_admin_message( $key ), $details )
		);

		self::record( $environment, $key, (string) $gateway->id, $details, $order );

		if ( self::KEY_SPLIT_FEE === $key && 'pagbank_credit_card' === $gateway->id ) {
			return __( 'This payment is not available for this order. Choose fewer installments or another payment method.', 'pagbank-for-woocommerce' );
		}

		return self::get_unavailable_message( (string) $gateway->get_title() );
	}

	/**
	 * Tell the merchant, at most daily, that a method is hidden because its fee is more than what the store keeps.
	 *
	 * @param string $environment PagBank environment.
	 * @param string $gateway_id  Hidden gateway.
	 * @param int    $total       Amount of the purchase, in cents.
	 * @param int    $share       What the store would keep, in cents.
	 * @param int    $fee         PagBank fee, in cents.
	 */
	public static function report_hidden_method( string $environment, string $gateway_id, int $total, int $share, int $fee ): void {
		$throttle = 'pagbank_hidden_method_' . $environment . '_' . $gateway_id;

		if ( get_transient( $throttle ) ) {
			return;
		}

		set_transient( $throttle, 1, self::NOTIFY_INTERVAL );

		$details = MerchantEmail::in_store_locale(
			static fn(): string => sprintf(
				/* translators: 1: payment method, 2: amount of the purchase, 3: PagBank fee, 4: what the store keeps. */
				__( '%1$s was hidden in a purchase of %2$s: the fee would be %3$s and the store would keep %4$s.', 'pagbank-for-woocommerce' ),
				PaymentGateways::get_method_title( $gateway_id ),
				self::format_cents( $total ),
				self::format_cents( $fee ),
				self::format_cents( $share )
			)
		);

		self::record( $environment, self::KEY_SPLIT_FEE, $gateway_id, $details );
	}

	/**
	 * Handle a declined charge: explain it on the order and alert the admin when only the store can solve it.
	 *
	 * @param string   $environment PagBank environment of the order.
	 * @param WC_Order $order       The order.
	 * @param array    $charge      Decoded PagBank charge.
	 */
	public static function handle_declined_charge( string $environment, WC_Order $order, array $charge ): void {
		// The checkout and the webhook both see the same decline; only the first one counts.
		if ( ! DeclineReasons::add_order_note( $order, $charge ) ) {
			return;
		}

		$details = MerchantEmail::in_store_locale( static fn(): ?string => self::describe_merchant_decline( $charge ) );

		if ( null !== $details ) {
			self::record( $environment, self::KEY_MERCHANT_DECLINE, (string) $order->get_payment_method(), $details, $order );
		}
	}

	/**
	 * Tell the merchant that the customer paid an order that another charge had already paid.
	 *
	 * @param WC_Order $order   The order.
	 * @param array    $charge  Verified charge.
	 * @param string   $paid_by Charge that paid the order.
	 *
	 * @return string What was done, for logging.
	 */
	public static function handle_second_payment( WC_Order $order, array $charge, string $paid_by ): string {
		// phpcs:disable Generic.Files.LineLength -- Translation string cannot be split.
		$message = sprintf(
			/* translators: 1: charge ID, 2: charge amount, 3: ID of the charge that paid the order. */
			__( 'The customer paid this order twice: PagBank confirmed charge %1$s of %2$s, but charge %3$s had already paid it. Refund charge %1$s in the PagBank dashboard: refunding the other one cancels the order.', 'pagbank-for-woocommerce' ),
			(string) $charge['id'],
			self::format_cents( (int) $charge['amount']['value'] ),
			$paid_by
		);
		// phpcs:enable Generic.Files.LineLength
		/* translators: %s: order number. */
		$title = __( 'Order #%s was paid twice in PagBank', 'pagbank-for-woocommerce' );

		return self::report_payment( $order, (string) $charge['id'], $title, $message ) ? 'second-payment-reported' : 'second-payment-known';
	}

	/**
	 * Whether another charge paid the order while the checkout created this one, which is then reported.
	 *
	 * It happens when the answer of the first charge was lost and the customer tried again.
	 *
	 * @param WC_Order $order  The order, as read before the charge.
	 * @param array    $charge Charge returned by create_order.
	 */
	public static function is_paid_by_another_charge( WC_Order $order, array $charge ): bool {
		$fresh_order = Helpers::get_fresh_order( $order->get_id() );

		if ( null === $fresh_order || WebhookHandler::is_unpaid( $fresh_order ) ) {
			return false;
		}

		$paid_by = (string) $fresh_order->get_transaction_id();

		if ( in_array( $paid_by, array( '', (string) $order->get_transaction_id(), (string) $charge['id'] ), true ) ) {
			return false;
		}

		// One under review is reported by its webhook, if it is paid.
		if ( 'PAID' === $charge['status'] ) {
			// Unlike the webhook, the checkout may be in the customer's language.
			MerchantEmail::in_store_locale( static fn(): string => self::handle_second_payment( $fresh_order, $charge, $paid_by ) );
		}

		return true;
	}

	/**
	 * Whether the order was paid while the checkout asked PagBank for a new code or link, which is then not offered.
	 *
	 * Unlike a card, nothing was charged yet, so any payment of the order wins, even one marked by hand.
	 *
	 * @param WC_Order $order  The order, as read before the request.
	 * @param array    $charge Charge returned by create_order, empty when PagBank only creates it on the payment.
	 */
	public static function is_paid_meanwhile( WC_Order $order, array $charge = array() ): bool {
		$fresh_order = Helpers::get_fresh_order( $order->get_id() );

		if ( null === $fresh_order || WebhookHandler::is_unpaid( $fresh_order ) ) {
			return false;
		}

		$paid_by = (string) $fresh_order->get_transaction_id();

		// Another plugin may let the customer pay an order in a status of its own, which it already had.
		if ( ! WebhookHandler::is_unpaid( $order ) && in_array( $paid_by, array( '', (string) $order->get_transaction_id() ), true ) ) {
			return false;
		}

		$charge_id = (string) ( $charge['id'] ?? '' );

		if ( '' === $charge_id ) {
			return true;
		}

		if ( 'PAID' === ( $charge['status'] ?? '' ) && ! in_array( $paid_by, array( '', $charge_id ), true ) ) {
			self::handle_second_payment( $fresh_order, $charge, $paid_by );
		}

		// Without a stored charge, the webhooks of this one, still waiting, would change the order.
		if ( '' === (string) $fresh_order->get_meta( '_pagbank_charge_id' ) ) {
			WebhookHandler::add_previous_charges( $fresh_order, array( $charge_id ) );
			$fresh_order->save_meta_data();
		}

		return true;
	}

	/**
	 * Tell the merchant that PagBank received another amount for an order, which stays unpaid.
	 *
	 * @param WC_Order $order          The order.
	 * @param array    $charge         Verified charge.
	 * @param int      $expected_cents Amount that would have paid the order.
	 *
	 * @return string What was done, for logging.
	 */
	public static function handle_amount_mismatch( WC_Order $order, array $charge, int $expected_cents ): string {
		// phpcs:disable Generic.Files.LineLength -- Translation string cannot be split.
		$message = sprintf(
			/* translators: 1: charge ID, 2: charge amount, 3: amount the order expected. */
			__( 'PagBank confirmed charge %1$s of %2$s for this order, but the expected amount was %3$s, so the order was not marked as paid. Check it, then refund the charge in the PagBank dashboard or mark the order as paid by hand.', 'pagbank-for-woocommerce' ),
			(string) $charge['id'],
			self::format_cents( (int) $charge['amount']['value'] ),
			self::format_cents( $expected_cents )
		);
		// phpcs:enable Generic.Files.LineLength

		return self::report_payment( $order, (string) $charge['id'], self::get_check_payment_title(), $message ) ? 'amount-mismatch-reported' : 'amount-mismatch-known';
	}

	/**
	 * Tell the merchant that PagBank received a payment for an order that now has a method of another plugin.
	 *
	 * @param WC_Order $order  The order.
	 * @param array    $charge Verified charge.
	 *
	 * @return string What was done, for logging.
	 */
	public static function handle_payment_of_another_method( WC_Order $order, array $charge ): string {
		// phpcs:disable Generic.Files.LineLength -- Translation string cannot be split.
		$message = sprintf(
			/* translators: 1: charge ID, 2: charge amount. */
			__( 'PagBank confirmed charge %1$s of %2$s for this order, which now has another payment method. The order was not changed. If the customer also paid with that method, refund the charge in the PagBank dashboard.', 'pagbank-for-woocommerce' ),
			(string) $charge['id'],
			self::format_cents( (int) $charge['amount']['value'] )
		);
		// phpcs:enable Generic.Files.LineLength

		return self::report_payment( $order, (string) $charge['id'], self::get_check_payment_title(), $message ) ? 'other-method-reported' : 'other-method-known';
	}

	/**
	 * Tell the merchant that PagBank received a card payment without the 3DS authentication the store requires.
	 *
	 * The webhook may arrive before the checkout cancels the charge, so the message cannot say that nobody will.
	 *
	 * @param WC_Order $order  The order.
	 * @param array    $charge Verified charge.
	 *
	 * @return string What was done, for logging.
	 */
	public static function handle_unauthenticated_payment( WC_Order $order, array $charge ): string {
		// phpcs:disable Generic.Files.LineLength -- Translation string cannot be split.
		$message = sprintf(
			/* translators: 1: charge ID, 2: charge amount. */
			__( 'PagBank confirmed charge %1$s of %2$s for this order without 3DS authentication, which the store requires for credit cards, so the order was not marked as paid. It happens, for example, when the customer uses a card on PagBank\'s own page. If the charge is not cancelled in a few minutes, refund it in the PagBank dashboard or mark the order as paid by hand.', 'pagbank-for-woocommerce' ),
			(string) $charge['id'],
			self::format_cents( (int) ( $charge['amount']['value'] ?? 0 ) )
		);
		// phpcs:enable Generic.Files.LineLength

		self::report_payment( $order, (string) $charge['id'], self::get_check_payment_title(), $message );

		return 'threeds-unauthenticated-kept';
	}

	/**
	 * Title of the e-mail about a payment that did not change its order.
	 */
	private static function get_check_payment_title(): string {
		/* translators: %s: order number. */
		return __( 'Check the PagBank payment of order #%s', 'pagbank-for-woocommerce' );
	}

	/**
	 * Format an amount in cents for a note or e-mail.
	 *
	 * @param int $cents Amount in cents.
	 */
	private static function format_cents( int $cents ): string {
		return Helpers::format_money( Helpers::format_money_from_cents( $cents ) );
	}

	/**
	 * Add a note and email the admin about a payment the order did not take, once per charge.
	 *
	 * @param WC_Order $order     The order.
	 * @param string   $charge_id Charge ID.
	 * @param string   $title     Title of the e-mail, with a placeholder for the order number.
	 * @param string   $message   What happened and what to do.
	 *
	 * @return bool Whether the merchant was told now.
	 */
	private static function report_payment( WC_Order $order, string $charge_id, string $title, string $message ): bool {
		$reported = array_filter( (array) $order->get_meta( self::REPORTED_PAYMENTS_META ) );

		if ( in_array( $charge_id, $reported, true ) ) {
			return false;
		}

		$reported[] = $charge_id;
		$order->update_meta_data( self::REPORTED_PAYMENTS_META, $reported );
		$order->save_meta_data();
		$order->add_order_note( $message );

		MerchantEmail::send(
			static fn(): array => array(
				sprintf( $title, $order->get_order_number() ),
				array( $message, MerchantEmail::get_order_link( $order ) ),
			),
			$order
		);

		return true;
	}

	/**
	 * Store an occurrence, log it and email the admin when due.
	 *
	 * @param string        $environment PagBank environment.
	 * @param string        $key         One of the KEY_* constants.
	 * @param string        $gateway_id  Gateway that hit the error.
	 * @param string        $details     Described PagBank error.
	 * @param WC_Order|null $order       The order, when there is one.
	 */
	private static function record( string $environment, string $key, string $gateway_id, string $details, ?WC_Order $order = null ): void {
		$now      = time();
		$order_id = null === $order ? 0 : $order->get_id();
		$alerts   = self::get_alerts();
		$alert_id = $environment . ':' . $key;
		$alert    = self::merge_alert( $alerts[ $alert_id ] ?? null, $gateway_id, $details, $order_id, $now );

		wc_get_logger()->error(
			sprintf( 'Payment%s refused for a reason the store has to solve (%s): %s', null === $order ? '' : ' of order ' . $order_id, $key, $details ),
			array(
				'source'      => 'pagbank_order_errors',
				'environment' => $environment,
				'alert'       => $key,
				'gateway'     => $gateway_id,
				'order_id'    => $order_id,
				'details'     => $details,
			)
		);

		if ( self::should_notify( $alert, $now ) && self::send_email( $environment, $key, $alert, $order ) ) {
			$alert['notified_at'] = $now;
		}

		$alerts[ $alert_id ] = $alert;

		self::save_alerts( $alerts );
	}

	/**
	 * Clear the alerts a successful order creation proves solved.
	 *
	 * @param string     $environment PagBank environment of the gateway.
	 * @param string     $gateway_id  Gateway that created the order.
	 * @param array|null $charge      Charge of the order, when it has one.
	 */
	public static function resolve( string $environment, string $gateway_id, ?array $charge = null ): void {
		$alerts = self::get_alerts();

		if ( ! $alerts ) {
			return;
		}

		$remaining = array();

		foreach ( $alerts as $alert_id => $alert ) {
			if ( ! is_array( $alert ) || ! self::is_resolved_by( (string) $alert_id, $alert, $environment, $gateway_id, $charge ) ) {
				$remaining[ $alert_id ] = $alert;
			}
		}

		if ( count( $remaining ) !== count( $alerts ) ) {
			self::save_alerts( $remaining );
		}
	}

	/**
	 * Translated environment name.
	 *
	 * @param string $environment The environment.
	 */
	private static function get_environment_label( string $environment ): string {
		return 'production' === $environment ? __( 'Production', 'pagbank-for-woocommerce' ) : __( 'Sandbox (testing)', 'pagbank-for-woocommerce' );
	}

	/**
	 * Title of the e-mail about an alert. A single payment is known to have failed, so it does not say that all of them do.
	 *
	 * @param string $key One of the KEY_* constants.
	 */
	private static function get_email_title( string $key ): string {
		switch ( $key ) {
			case self::KEY_PIX_KEY_NOT_FOUND:
				return __( 'Register a Pix key in PagBank to receive Pix payments', 'pagbank-for-woocommerce' );
			case self::KEY_SPLIT:
				return __( 'PagBank refused to split a payment between vendors', 'pagbank-for-woocommerce' );
			case self::KEY_SPLIT_FEE:
				return __( 'The store commission does not cover the PagBank fee', 'pagbank-for-woocommerce' );
			case self::KEY_UNAUTHORIZED:
				return __( 'PagBank refused the store credentials: reconnect your account', 'pagbank-for-woocommerce' );
			case self::KEY_BLOCKED:
				return __( 'PagBank\'s security filter blocked a payment', 'pagbank-for-woocommerce' );
			case self::KEY_MERCHANT_DECLINE:
				return __( 'PagBank declined a card payment for a reason on the store\'s side', 'pagbank-for-woocommerce' );
			default:
				return __( 'PagBank did not allow your account to receive a payment', 'pagbank-for-woocommerce' );
		}
	}

	/**
	 * What the failed payment meant for the customer.
	 *
	 * @param WC_Order $order The order.
	 */
	private static function get_consequence( WC_Order $order ): string {
		if ( function_exists( 'wcs_order_contains_renewal' ) && wcs_order_contains_renewal( $order ) ) {
			return __( 'This order renews a subscription, and the renewal was not paid.', 'pagbank-for-woocommerce' );
		}

		return __( 'At checkout, customers who get this error see a message asking them to choose another payment method.', 'pagbank-for-woocommerce' );
	}

	/**
	 * Email the merchant about the alert.
	 *
	 * @param string        $environment PagBank environment.
	 * @param string        $key         One of the KEY_* constants.
	 * @param array         $alert       Stored alert.
	 * @param WC_Order|null $order       Order that hit the error, when there is one.
	 */
	private static function send_email( string $environment, string $key, array $alert, ?WC_Order $order ): bool {
		return MerchantEmail::send(
			static function () use ( $environment, $key, $alert, $order ): array {
				$details = array(
					/* translators: %s: environment name. */
					sprintf( __( 'Environment: %s', 'pagbank-for-woocommerce' ), self::get_environment_label( $environment ) ),
					/* translators: %s: payment method title. */
					sprintf( __( 'Payment method: %s', 'pagbank-for-woocommerce' ), PaymentGateways::get_method_title( (string) $alert['gateway'] ) ),
				);

				if ( null === $order ) {
					$details[] = $alert['details'];

					return array( self::get_email_title( $key ), array( self::get_admin_message( $key ), implode( "\n", $details ) ) );
				}

				/* translators: %s: order number. */
				$details[] = sprintf( __( 'Last affected order: #%s', 'pagbank-for-woocommerce' ), $order->get_order_number() );
				/* translators: %s: PagBank error details. */
				$details[] = sprintf( __( 'PagBank error: %s', 'pagbank-for-woocommerce' ), $alert['details'] );

				$paragraphs = array( self::get_admin_message( $key ), implode( "\n", $details ), self::get_consequence( $order ) );

				if ( self::KEY_UNAUTHORIZED === $key ) {
					$paragraphs[] = array( __( 'Reconnect to PagBank', 'pagbank-for-woocommerce' ), ConnectHealth::get_settings_url() );
				}

				$paragraphs[] = MerchantEmail::get_order_link( $order );
				$paragraphs[] = __( 'The details are in the "pagbank_order_errors" log under WooCommerce > Status > Logs.', 'pagbank-for-woocommerce' );

				return array( self::get_email_title( $key ), $paragraphs );
			},
			$order
		);
	}

	/**
	 * Show a notice for every live alert.
	 */
	public function render_admin_notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$now = time();

		foreach ( self::get_alerts() as $alert_id => $alert ) {
			if ( ! is_array( $alert ) || ! self::is_active( $alert, $now ) ) {
				continue;
			}

			list( $environment, $key ) = array_pad( explode( ':', (string) $alert_id, 2 ), 2, '' );

			$order       = wc_get_order( (int) ( $alert['order_id'] ?? 0 ) );
			$dismiss_url = wp_nonce_url(
				add_query_arg(
					array(
						'action' => self::DISMISS_ACTION,
						'alert'  => (string) $alert_id,
					),
					admin_url( 'admin-post.php' )
				),
				self::DISMISS_ACTION . '_' . $alert_id
			);

			printf(
				'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s</p><p>%3$s</p><p>',
				esc_html__( 'PagBank for WooCommerce:', 'pagbank-for-woocommerce' ),
				esc_html( self::get_admin_message( $key ) ),
				esc_html(
					// It also counts methods hidden before any payment failed.
					self::KEY_SPLIT_FEE === $key ? (string) ( $alert['details'] ?? '' ) : sprintf(
						/* translators: 1: environment name, 2: number of failed payments, 3: PagBank error details */
						_n(
							'Environment: %1$s. %2$d payment failed. PagBank error: %3$s',
							'Environment: %1$s. %2$d payments failed. PagBank error: %3$s',
							(int) ( $alert['count'] ?? 1 ),
							'pagbank-for-woocommerce'
						),
						self::get_environment_label( $environment ),
						(int) ( $alert['count'] ?? 1 ),
						(string) ( $alert['details'] ?? '' )
					)
				)
			);

			if ( self::KEY_UNAUTHORIZED === $key ) {
				printf( '<a class="button button-primary" href="%1$s">%2$s</a> ', esc_url( ConnectHealth::get_settings_url() ), esc_html__( 'Reconnect to PagBank', 'pagbank-for-woocommerce' ) );
			}

			if ( $order instanceof WC_Order ) {
				printf( '<a class="button" href="%1$s">%2$s</a> ', esc_url( $order->get_edit_order_url() ), esc_html__( 'View last order', 'pagbank-for-woocommerce' ) );
			}

			printf( '<a class="button-link" href="%1$s">%2$s</a></p></div>', esc_url( $dismiss_url ), esc_html__( 'Dismiss', 'pagbank-for-woocommerce' ) );
		}
	}

	/**
	 * Dismiss an alert from its notice.
	 */
	public function handle_dismiss(): void {
		$alert_id = isset( $_GET['alert'] ) ? sanitize_text_field( wp_unslash( $_GET['alert'] ) ) : '';

		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( self::DISMISS_ACTION . '_' . $alert_id ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'pagbank-for-woocommerce' ), 403 );
		}

		$alerts = self::get_alerts();

		unset( $alerts[ $alert_id ] );

		self::save_alerts( $alerts );

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}
