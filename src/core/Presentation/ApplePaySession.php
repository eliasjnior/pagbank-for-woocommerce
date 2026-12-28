<?php
/**
 * Merchant session that Apple requires before showing the payment sheet.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use PagBank_WooCommerce\Gateways\ApplePayPaymentGateway;
use stdClass;
use WP_Error;

/**
 * Class ApplePaySession.
 */
class ApplePaySession {

	public const AJAX_ACTION = 'pagbank_apple_pay_session';

	private const PRODUCTION_HOST = 'apple-pay-gateway.apple.com';

	private const SANDBOX_HOST = 'apple-pay-gateway-cert.apple.com';

	/**
	 * Instance.
	 */
	private static ?ApplePaySession $instance = null;

	/**
	 * Get instance.
	 */
	public static function get_instance(): ApplePaySession {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_action( 'wc_ajax_' . self::AJAX_ACTION, array( $this, 'handle_request' ) );
	}

	/**
	 * Endpoint of Apple for the validation URL the browser received.
	 *
	 * The URL comes from the browser, so only its host is used, and only when it is one Apple publishes.
	 *
	 * @param string $validation_url Validation URL.
	 * @param string $environment    Environment.
	 */
	public static function get_endpoint( string $validation_url, string $environment ): ?string {
		$hosts = 'production' === $environment
			? array( self::PRODUCTION_HOST )
			: array( self::SANDBOX_HOST, self::PRODUCTION_HOST );
		$host  = parse_url( $validation_url, PHP_URL_HOST ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure function, tested without WordPress.

		return in_array( $host, $hosts, true ) ? 'https://' . $host . '/paymentservices/paymentSession' : null;
	}

	/**
	 * Answer the checkout with a merchant session.
	 */
	public function handle_request(): void {
		check_ajax_referer( self::AJAX_ACTION, 'nonce' );

		$gateway = WC()->payment_gateways()->get_available_payment_gateways()['pagbank_apple_pay'] ?? null;

		if ( ! $gateway instanceof ApplePayPaymentGateway ) {
			wp_send_json_error( null, 403 );
		}

		$validation_url = isset( $_POST['validation_url'] ) ? sanitize_url( wp_unslash( $_POST['validation_url'] ) ) : '';
		$session        = $this->request_session( $validation_url, $gateway->environment );

		if ( is_wp_error( $session ) ) {
			if ( 'yes' === $gateway->get_option( 'logs_enabled' ) ) {
				wc_get_logger()->error(
					'Apple Pay merchant session failed: ' . $session->get_error_message(),
					array(
						'source'     => 'pagbank_apple_pay',
						'error_data' => $session->get_error_data(),
					)
				);
			}

			wp_send_json_error( null, 502 );
		}

		wp_send_json_success( $session );
	}

	/**
	 * Request a merchant session from Apple.
	 *
	 * @param string $validation_url Validation URL received by the browser.
	 * @param string $environment    Environment.
	 *
	 * @return stdClass|WP_Error The session, opaque to the store.
	 */
	private function request_session( string $validation_url, string $environment ) {
		$endpoint = self::get_endpoint( $validation_url, $environment );
		$identity = ApplePaySetup::get( $environment )[ ApplePaySetup::IDENTITY ] ?? null;

		if ( null === $endpoint ) {
			return new WP_Error( 'pagbank_apple_pay_url', 'Validation URL not allowed in ' . $environment . '.', $validation_url );
		}

		if ( null === $identity ) {
			return new WP_Error( 'pagbank_apple_pay_certificate', 'Merchant identity certificate not found.' );
		}

		$files       = array();
		$certificate = static function ( $handle, $args, $url ) use ( $endpoint, $identity, &$files ): void {
			if ( $url === $endpoint ) {
				self::set_client_certificate( $handle, $identity, $files );
			}
		};

		add_action( 'http_api_curl', $certificate, 10, 3 );

		$response = wp_remote_post(
			$endpoint,
			array(
				'timeout'     => 15,
				'redirection' => 0,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => wp_json_encode(
					array(
						'merchantIdentifier' => $identity['merchant_id'],
						'displayName'        => mb_substr( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), 0, 64 ),
						'initiative'         => 'web',
						'initiativeContext'  => (string) wp_parse_url( wc_get_checkout_url(), PHP_URL_HOST ),
					)
				),
			)
		);

		remove_action( 'http_api_curl', $certificate, 10 );
		array_map( 'wp_delete_file', $files );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status  = wp_remote_retrieve_response_code( $response );
		$body    = wp_remote_retrieve_body( $response );
		$session = json_decode( $body );

		if ( 200 !== $status || ! $session instanceof stdClass ) {
			return new WP_Error( 'pagbank_apple_pay_response', 'Apple answered with status ' . $status . '.', mb_substr( $body, 0, 1000 ) );
		}

		return $session;
	}

	/**
	 * Authenticate the request with the merchant identity certificate, which the WordPress HTTP API does not support.
	 *
	 * @param resource|\CurlHandle $handle   cURL handle.
	 * @param array                $identity Merchant identity certificate and key.
	 * @param array                $files    Receives the temporary files to delete after the request.
	 */
	private static function set_client_certificate( $handle, array $identity, array &$files ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- No WordPress alternative for a client certificate.
		if ( defined( 'CURLOPT_SSLCERT_BLOB' ) && defined( 'CURLOPT_SSLKEY_BLOB' ) ) {
			curl_setopt( $handle, CURLOPT_SSLCERT_BLOB, $identity['pem'] );
			curl_setopt( $handle, CURLOPT_SSLKEY_BLOB, $identity['key'] );

			return;
		}

		// libcurl older than 7.71 only reads files. tempnam() creates them readable by the owner alone.
		foreach ( array(
			CURLOPT_SSLCERT => $identity['pem'],
			CURLOPT_SSLKEY  => $identity['key'],
		) as $option => $contents ) {
			$file    = tempnam( get_temp_dir(), 'pagbank' );
			$files[] = $file;

			file_put_contents( $file, $contents );
			curl_setopt( $handle, $option, $file );
		}
		// phpcs:enable
	}
}
