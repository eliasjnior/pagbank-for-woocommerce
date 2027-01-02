<?php
/**
 * Tracks failures to refresh the PagBank Connect token and tells the store admin about them.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_Error;

/**
 * Class ConnectHealth.
 */
class ConnectHealth {

	public const STATUS_TRANSIENT  = 'transient';
	public const STATUS_DEFINITIVE = 'definitive';

	/**
	 * What the merchant is told once the connection expires, whatever the cause.
	 */
	private const LEVEL_EXPIRED = 'expired';

	public const PHASE_VALID       = 'valid';
	public const PHASE_REFRESH_DUE = 'refresh_due';
	public const PHASE_EXPIRED     = 'expired';

	/**
	 * Daily WP-Cron event that refreshes the token ahead of expiry when the store has no traffic.
	 */
	public const CRON_HOOK = 'pagbank_woocommerce_connect_health_check';

	public const ENVIRONMENTS = array( 'production', 'sandbox' );

	/**
	 * How long before expiry the token is refreshed.
	 */
	public const REFRESH_WINDOW = 30 * 86400;

	private const TRANSIENT_RETRY_DELAY  = 15 * 60;
	private const DEFINITIVE_RETRY_DELAY = 86400;

	/**
	 * A transient failure only alerts the admin once it outlasts this, so a single blip stays quiet.
	 */
	private const TRANSIENT_ALERT_AFTER = 86400;

	/**
	 * Error codes PagBank returns when the refresh token or the application credentials are no longer accepted.
	 */
	private const DEFINITIVE_ERROR_CODES = array(
		'invalid_grant',
		'invalid_client',
		'invalid_token',
		'unauthorized_client',
		'token_is_no_longer_active',
		'41003',
		'41004',
		'41008',
		'41012',
	);

	/**
	 * Instance.
	 */
	private static ?ConnectHealth $instance = null;

	/**
	 * Init.
	 */
	public function __construct() {
		add_action( 'init', array( $this, 'schedule_check' ) );
		add_action( self::CRON_HOOK, array( $this, 'run_check' ) );
		add_action( 'admin_notices', array( $this, 'render_admin_notice' ) );
	}

	/**
	 * Get instance.
	 */
	public static function get_instance(): ConnectHealth {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Where the token is in its lifetime.
	 *
	 * @param int $expires_at Access token expiry as a Unix timestamp.
	 * @param int $now        Current Unix timestamp.
	 */
	public static function token_phase( int $expires_at, int $now ): string {
		if ( $expires_at <= $now ) {
			return self::PHASE_EXPIRED;
		}

		if ( $expires_at - self::REFRESH_WINDOW <= $now ) {
			return self::PHASE_REFRESH_DUE;
		}

		return self::PHASE_VALID;
	}

	/**
	 * Read the error code out of a PagBank error body, whichever of its shapes it uses.
	 *
	 * @param mixed $body Decoded response body.
	 */
	public static function extract_error_code( $body ): string {
		if ( ! is_array( $body ) ) {
			return '';
		}

		if ( isset( $body['error'] ) && is_scalar( $body['error'] ) ) {
			return (string) $body['error'];
		}

		if ( isset( $body['error_messages'][0] ) && is_array( $body['error_messages'][0] ) ) {
			$message = $body['error_messages'][0];

			foreach ( array( 'error', 'description', 'code' ) as $key ) {
				if ( isset( $message[ $key ] ) && is_scalar( $message[ $key ] ) && in_array( (string) $message[ $key ], self::DEFINITIVE_ERROR_CODES, true ) ) {
					return (string) $message[ $key ];
				}
			}

			return isset( $message['code'] ) && is_scalar( $message['code'] ) ? (string) $message['code'] : '';
		}

		return isset( $body['code'] ) && is_scalar( $body['code'] ) ? (string) $body['code'] : '';
	}

	/**
	 * Whether a refresh failure can heal by retrying (transient) or needs a new authorization (definitive).
	 *
	 * The refresh request never changes, so any other 4xx would fail the same way on every retry.
	 *
	 * @param string   $wp_error_code  The WP_Error code.
	 * @param int|null $http_status    HTTP status of the token endpoint, null when no response arrived.
	 * @param string   $api_error_code Error code from the response body.
	 */
	public static function classify_refresh_error( string $wp_error_code, ?int $http_status, string $api_error_code ): string {
		if ( in_array( $api_error_code, self::DEFINITIVE_ERROR_CODES, true ) || 'pagbank_oauth_invalid_application_id' === $wp_error_code ) {
			return self::STATUS_DEFINITIVE;
		}

		if ( null === $http_status || in_array( $http_status, array( 408, 425, 429 ), true ) ) {
			return self::STATUS_TRANSIENT;
		}

		return $http_status >= 400 && $http_status < 500 ? self::STATUS_DEFINITIVE : self::STATUS_TRANSIENT;
	}

	/**
	 * Whether the token endpoint may be called again after the recorded failure.
	 *
	 * @param array|null $failure Recorded failure.
	 * @param int        $now     Current Unix timestamp.
	 */
	public static function can_attempt_refresh( ?array $failure, int $now ): bool {
		if ( ! $failure ) {
			return true;
		}

		$delay = self::STATUS_DEFINITIVE === ( $failure['status'] ?? '' ) ? self::DEFINITIVE_RETRY_DELAY : self::TRANSIENT_RETRY_DELAY;

		return $now - (int) ( $failure['last_failed_at'] ?? 0 ) >= $delay;
	}

	/**
	 * Add a refresh failure to the incident record, keeping when the incident started and who was told.
	 *
	 * @param array|null $previous   Failure recorded so far in this incident.
	 * @param string     $status     transient or definitive.
	 * @param string     $error      Human readable error.
	 * @param string     $code       Error code.
	 * @param int        $expires_at Access token expiry as a Unix timestamp.
	 * @param int        $now        Current Unix timestamp.
	 */
	public static function merge_failure( ?array $previous, string $status, string $error, string $code, int $expires_at, int $now ): array {
		return array(
			'status'          => $status,
			'error'           => $error,
			'code'            => $code,
			'expires_at'      => $expires_at,
			'first_failed_at' => (int) ( $previous['first_failed_at'] ?? $now ),
			'last_failed_at'  => $now,
			'attempts'        => (int) ( $previous['attempts'] ?? 0 ) + 1,
			'notified'        => (string) ( $previous['notified'] ?? '' ),
		);
	}

	/**
	 * Which alert the admin should see for the recorded failure, if any.
	 *
	 * @param array|null $failure Recorded failure.
	 * @param int        $now     Current Unix timestamp.
	 *
	 * @return string|null transient, definitive or null.
	 */
	public static function alert_level( ?array $failure, int $now ): ?string {
		if ( ! $failure ) {
			return null;
		}

		// An expired token has already disabled the checkout, so it needs action whatever the cause.
		if ( self::STATUS_DEFINITIVE === ( $failure['status'] ?? '' ) || (int) ( $failure['expires_at'] ?? 0 ) <= $now ) {
			return self::STATUS_DEFINITIVE;
		}

		return $now - (int) ( $failure['first_failed_at'] ?? $now ) >= self::TRANSIENT_ALERT_AFTER ? self::STATUS_TRANSIENT : null;
	}

	/**
	 * Which email the recorded failure calls for, if any.
	 *
	 * @param array|null $failure Recorded failure.
	 * @param int        $now     Current Unix timestamp.
	 *
	 * @return string|null transient, definitive, expired or null.
	 */
	public static function email_level( ?array $failure, int $now ): ?string {
		return $failure && (int) ( $failure['expires_at'] ?? 0 ) <= $now ? self::LEVEL_EXPIRED : self::alert_level( $failure, $now );
	}

	/**
	 * Whether an email is due: once per incident, plus once more each time it gets worse.
	 *
	 * @param array       $failure Recorded failure.
	 * @param string|null $level   Current email level.
	 */
	public static function should_notify( array $failure, ?string $level ): bool {
		$rank = array(
			''                      => 0,
			self::STATUS_TRANSIENT  => 1,
			self::STATUS_DEFINITIVE => 2,
			self::LEVEL_EXPIRED     => 3,
		);

		$notified = $failure['notified'] ?? '';

		// Records of earlier versions say definitive for the email about an expired connection too.
		if ( self::STATUS_DEFINITIVE === $notified && (int) ( $failure['first_failed_at'] ?? 0 ) >= (int) ( $failure['expires_at'] ?? PHP_INT_MAX ) ) {
			$notified = self::LEVEL_EXPIRED;
		}

		return null !== $level && $rank[ $level ] > ( $rank[ $notified ] ?? 0 );
	}

	/**
	 * Whether a PagBank gateway depends on the connection of the environment.
	 *
	 * A disabled production gateway counts: it still renews subscriptions and refunds old orders.
	 *
	 * @param string $environment The environment.
	 */
	private static function is_in_use( string $environment ): bool {
		foreach ( PaymentGateways::get_gateway_ids() as $gateway_id ) {
			$settings = get_option( 'woocommerce_' . $gateway_id . '_settings', array() );

			if ( ! is_array( $settings ) ) {
				continue;
			}

			$is_production = 'production' === ( $settings['environment'] ?? '' );

			if ( 'production' === $environment ? $is_production : ! $is_production && 'yes' === ( $settings['enabled'] ?? '' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Option that stores the failure of an environment.
	 *
	 * @param string $environment The environment.
	 */
	private static function option_key( string $environment ): string {
		return 'woocommerce_pagbank_connect_health_' . ( 'production' === $environment ? 'production' : 'sandbox' );
	}

	/**
	 * Get the recorded failure.
	 *
	 * @param string $environment The environment.
	 */
	public static function get_failure( string $environment ): ?array {
		$failure = get_option( self::option_key( $environment ), null );

		if ( ! is_array( $failure ) ) {
			return null;
		}

		$data = get_option( 'woocommerce_pagbank_connect_data_' . ( 'production' === $environment ? 'production' : 'sandbox' ), null );

		if ( is_array( $data ) && isset( $data['expiration_date'] ) ) {
			$failure['expires_at'] = Connect::parse_expiration_date( (string) $data['expiration_date'] );
		}

		return $failure;
	}

	/**
	 * Forget the failure, after a successful refresh, a reconnect or a disconnect.
	 *
	 * @param string $environment The environment.
	 */
	public static function clear( string $environment ): void {
		if ( null !== self::get_failure( $environment ) ) {
			delete_option( self::option_key( $environment ) );
		}
	}

	/**
	 * Record a failed refresh, log it and email the admin when the incident calls for it.
	 *
	 * @param string   $environment The environment.
	 * @param WP_Error $error       The refresh error.
	 * @param int      $expires_at  Access token expiry as a Unix timestamp.
	 */
	public static function record_refresh_failure( string $environment, WP_Error $error, int $expires_at ): void {
		$now        = time();
		$error_data = $error->get_error_data();
		$http       = is_array( $error_data ) && isset( $error_data['status'] ) ? (int) $error_data['status'] : null;
		$api_code   = is_array( $error_data ) && isset( $error_data['error'] ) ? (string) $error_data['error'] : '';
		$status     = self::classify_refresh_error( (string) $error->get_error_code(), $http, $api_code );
		$code       = '' !== $api_code ? $api_code : (string) $error->get_error_code();
		$failure    = self::merge_failure( self::get_failure( $environment ), $status, $error->get_error_message(), $code, $expires_at, $now );

		wc_get_logger()->error(
			sprintf( 'The connection with PagBank (%s) could not be renewed: %s', $environment, $error->get_error_message() ),
			array(
				'source'      => 'pagbank_oauth',
				'environment' => $environment,
				'status'      => $status,
				'http_status' => $http,
				'code'        => $code,
				'error'       => $error->get_error_message(),
				'expires_at'  => gmdate( 'c', $expires_at ),
			)
		);

		$level = self::email_level( $failure, $now );

		$failure['expiry_email_tried'] = self::LEVEL_EXPIRED === $level;

		// Left as not notified while unused, so the email is still due if the environment comes back into use.
		if ( self::is_in_use( $environment ) && self::should_notify( $failure, $level ) && self::send_email( $environment, $failure, $now ) ) {
			$failure['notified'] = $level;
		}

		update_option( self::option_key( $environment ), $failure, false );
	}

	/**
	 * Whether the connection expired after its refresh was refused and the merchant was not told yet.
	 *
	 * A transient failure is retried within minutes, and that attempt sends the email.
	 *
	 * @param string $environment The environment.
	 */
	public static function is_expiry_email_due( string $environment ): bool {
		$failure = self::get_failure( $environment );

		return null !== $failure
			&& self::STATUS_DEFINITIVE === ( $failure['status'] ?? '' )
			&& empty( $failure['expiry_email_tried'] )
			&& self::LEVEL_EXPIRED === self::email_level( $failure, time() )
			&& self::should_notify( $failure, self::LEVEL_EXPIRED )
			&& self::is_in_use( $environment );
	}

	/**
	 * Email the merchant that the connection expired, once per incident. The caller holds the refresh lock.
	 *
	 * @param string $environment The environment.
	 */
	public static function notify_expiry( string $environment ): void {
		$key = self::option_key( $environment );

		// Another request may have sent it since this one read the option.
		wp_cache_delete( $key, 'options' );
		wp_cache_delete( 'alloptions', 'options' );

		if ( ! self::is_expiry_email_due( $environment ) ) {
			return;
		}

		$failure = (array) self::get_failure( $environment );

		// Saved before sending: with a broken mail server, each request would try again. The next failed refresh does.
		$failure['expiry_email_tried'] = true;
		update_option( $key, $failure, false );

		if ( self::send_email( $environment, $failure, time() ) ) {
			$failure['notified'] = self::LEVEL_EXPIRED;
			update_option( $key, $failure, false );
		}
	}

	/**
	 * Settings page that holds the Connect UI.
	 */
	public static function get_settings_url(): string {
		return admin_url( 'admin.php?page=wc-settings&tab=checkout&section=pagbank_credit_card' );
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
	 * Explain what happened to the connection and what to do, the same way in the email and in the notice.
	 *
	 * @param array $failure Recorded failure.
	 * @param int   $now     Current Unix timestamp.
	 */
	private static function get_explanation( array $failure, int $now ): string {
		$expires_at = (int) ( $failure['expires_at'] ?? 0 );
		$date       = wp_date( (string) get_option( 'date_format' ), $expires_at );

		if ( $expires_at <= $now ) {
			$sentences = array(
				__( 'The PagBank connection has expired and could not be renewed.', 'pagbank-for-woocommerce' ),
				__( 'The PagBank payment methods have been disabled at checkout.', 'pagbank-for-woocommerce' ),
				__( 'Reconnect your account to start receiving payments again.', 'pagbank-for-woocommerce' ),
			);
		} elseif ( self::STATUS_DEFINITIVE === ( $failure['status'] ?? '' ) ) {
			$sentences = array(
				__( 'PagBank refused to renew the connection to your account.', 'pagbank-for-woocommerce' ),
				/* translators: %s: date the PagBank connection expires */
				sprintf( __( 'Payments keep working until %s; after that, the PagBank payment methods will be disabled at checkout.', 'pagbank-for-woocommerce' ), $date ),
				__( 'Reconnect your account to avoid the interruption.', 'pagbank-for-woocommerce' ),
			);
		} else {
			$sentences = array(
				__( 'The PagBank connection could not be renewed. It will be retried automatically.', 'pagbank-for-woocommerce' ),
				/* translators: %s: date the PagBank connection expires */
				sprintf( __( 'If the problem persists until %s, the PagBank payment methods will be disabled at checkout.', 'pagbank-for-woocommerce' ), $date ),
				__( 'If it keeps failing, reconnect your account.', 'pagbank-for-woocommerce' ),
			);
		}

		return implode( ' ', $sentences );
	}

	/**
	 * Text of the notice about the failure.
	 *
	 * @param string $environment The environment.
	 * @param array  $failure     Recorded failure.
	 * @param int    $now         Current Unix timestamp.
	 */
	private static function get_message( string $environment, array $failure, int $now ): string {
		/* translators: 1: environment name, 2: error message */
		$details = sprintf( __( 'Environment: %1$s. Error: %2$s', 'pagbank-for-woocommerce' ), self::get_environment_label( $environment ), $failure['error'] ?? '' );

		return self::get_explanation( $failure, $now ) . ' ' . $details;
	}

	/**
	 * Email the merchant about the failure.
	 *
	 * @param string $environment The environment.
	 * @param array  $failure     Recorded failure.
	 * @param int    $now         Current Unix timestamp.
	 */
	private static function send_email( string $environment, array $failure, int $now ): bool {
		return MerchantEmail::send(
			static function () use ( $environment, $failure, $now ): array {
				switch ( self::email_level( $failure, $now ) ) {
					case self::LEVEL_EXPIRED:
						$title = __( 'The PagBank connection has expired: reconnect your account', 'pagbank-for-woocommerce' );
						break;
					case self::STATUS_DEFINITIVE:
						$title = __( 'Action required: reconnect your PagBank account', 'pagbank-for-woocommerce' );
						break;
					default:
						$title = __( 'The PagBank connection could not be renewed', 'pagbank-for-woocommerce' );
				}

				$details = array(
					/* translators: %s: environment name. */
					sprintf( __( 'Environment: %s', 'pagbank-for-woocommerce' ), self::get_environment_label( $environment ) ),
					/* translators: %s: error message. */
					sprintf( __( 'Technical error: %s', 'pagbank-for-woocommerce' ), $failure['error'] ?? '' ),
				);

				return array(
					$title,
					array(
						self::get_explanation( $failure, $now ),
						implode( "\n", $details ),
						array( __( 'Reconnect to PagBank', 'pagbank-for-woocommerce' ), self::get_settings_url() ),
						__( 'The details are in the "pagbank_oauth" log under WooCommerce > Status > Logs.', 'pagbank-for-woocommerce' ),
					),
				);
			}
		);
	}

	/**
	 * Connection health for the settings UI.
	 *
	 * @param string $environment The environment.
	 */
	public static function get_status( string $environment ): array {
		$now     = time();
		$failure = self::get_failure( $environment );
		$level   = self::alert_level( $failure, $now );

		return array(
			'alert'   => $level,
			'expired' => null !== $failure && (int) ( $failure['expires_at'] ?? 0 ) <= $now,
			'message' => null !== $level && null !== $failure ? self::get_message( $environment, $failure, $now ) : null,
		);
	}

	/**
	 * Show a notice while a refresh failure is unresolved.
	 */
	public function render_admin_notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$now = time();

		foreach ( self::ENVIRONMENTS as $environment ) {
			if ( ! self::is_in_use( $environment ) ) {
				continue;
			}

			$failure = self::get_failure( $environment );
			$level   = self::alert_level( $failure, $now );

			if ( null === $level || null === $failure ) {
				continue;
			}

			printf(
				'<div class="notice %1$s"><p><strong>%2$s</strong> %3$s</p><p><a class="button button-primary" href="%4$s">%5$s</a></p></div>',
				esc_attr( self::STATUS_DEFINITIVE === $level ? 'notice-error' : 'notice-warning' ),
				esc_html__( 'PagBank for WooCommerce:', 'pagbank-for-woocommerce' ),
				esc_html( self::get_message( $environment, $failure, $now ) ),
				esc_url( self::get_settings_url() ),
				esc_html__( 'Reconnect to PagBank', 'pagbank-for-woocommerce' )
			);
		}
	}

	/**
	 * Schedule the daily check.
	 */
	public function schedule_check(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Remove the daily check, on plugin deactivation.
	 */
	public static function unschedule_check(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Refresh the connected tokens that are due, so a failure surfaces weeks before they expire.
	 *
	 * Environments no gateway uses are refreshed too, to stay connected until they are needed.
	 */
	public function run_check(): void {
		foreach ( self::ENVIRONMENTS as $environment ) {
			( new Connect( $environment ) )->get_data();
		}
	}
}
