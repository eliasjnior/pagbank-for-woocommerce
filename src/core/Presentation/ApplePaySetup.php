<?php
/**
 * Apple Pay certificates and domain association file of the merchant.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_Error;

/**
 * Class ApplePaySetup.
 */
class ApplePaySetup {

	/**
	 * Certificate whose private key stays with PagBank, which decrypts the payment token.
	 */
	public const PROCESSING = 'processing';

	/**
	 * Certificate the store uses to authenticate with Apple. Its private key never leaves the server.
	 */
	public const IDENTITY = 'identity';

	public const DOMAIN_FILE_PATH = '/.well-known/apple-developer-merchantid-domain-association';

	private const OPTION_PREFIX = 'woocommerce_pagbank_apple_pay_setup_';

	private const EXPIRATION_WARNING = 30 * 86400;

	private const MAX_DOMAIN_FILE_LENGTH = 65536;

	/**
	 * Instance.
	 */
	private static ?ApplePaySetup $instance = null;

	/**
	 * Get instance.
	 */
	public static function get_instance(): ApplePaySetup {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_action( 'init', array( $this, 'maybe_serve_domain_file' ), 0 );
		add_action( 'admin_notices', array( $this, 'render_admin_notice' ) );
	}

	/**
	 * Stored setup of an environment.
	 *
	 * Each environment has its own, since PagBank issues a different processing key for each.
	 *
	 * @param string $environment Environment.
	 */
	public static function get( string $environment ): array {
		$setup = get_option( self::OPTION_PREFIX . $environment, array() );

		return is_array( $setup ) ? $setup : array();
	}

	/**
	 * Merge values into the stored setup.
	 *
	 * @param string $environment Environment.
	 * @param array  $values      Values to replace.
	 */
	public static function update( string $environment, array $values ): void {
		update_option( self::OPTION_PREFIX . $environment, array_merge( self::get( $environment ), $values ), false );
	}

	/**
	 * Create the private key and the certificate signing request of the merchant identity certificate.
	 *
	 * @return array{key: string, csr: string}|WP_Error
	 */
	public static function create_identity_request() {
		$error = new WP_Error(
			'pagbank_apple_pay_openssl',
			__( 'The server could not generate the certificate request. Ask your hosting provider to check the PHP OpenSSL extension.', 'pagbank-for-woocommerce' ),
			array( 'status' => 500 )
		);

		if ( ! function_exists( 'openssl_pkey_new' ) ) {
			return $error;
		}

		$private_key = openssl_pkey_new(
			array(
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
				'private_key_bits' => 2048,
			)
		);

		if ( false === $private_key ) {
			return $error;
		}

		$request = openssl_csr_new( array( 'commonName' => 'Apple Pay Merchant Identity' ), $private_key, array( 'digest_alg' => 'sha256' ) );

		if ( false === $request || ! openssl_csr_export( $request, $csr ) || ! openssl_pkey_export( $private_key, $key ) ) {
			return $error;
		}

		return array(
			'key' => $key,
			'csr' => $csr,
		);
	}

	/**
	 * Read a certificate issued by Apple.
	 *
	 * @param string $contents File contents, in DER (as Apple delivers it) or PEM.
	 *
	 * @return array{pem: string, merchant_id: string, expires_at: int, public_key: string}|WP_Error
	 */
	public static function read_certificate( string $contents ) {
		$pem = false !== strpos( $contents, '-----BEGIN CERTIFICATE-----' )
			? $contents
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PEM is base64 by definition.
			: "-----BEGIN CERTIFICATE-----\n" . chunk_split( base64_encode( $contents ), 64, "\n" ) . "-----END CERTIFICATE-----\n";

		$details    = openssl_x509_parse( $pem );
		$public_key = openssl_pkey_get_public( $pem );

		if ( ! is_array( $details ) || false === $public_key ) {
			return self::error( __( 'This file is not a valid certificate. Upload the .cer file downloaded from the Apple Developer portal.', 'pagbank-for-woocommerce' ) );
		}

		$merchant_id = $details['subject']['UID'] ?? '';

		if ( ! is_string( $merchant_id ) || 0 !== strpos( $merchant_id, 'merchant.' ) ) {
			return self::error( __( 'This certificate does not belong to an Apple Merchant ID. Create it inside the Merchant ID, in the Apple Developer portal.', 'pagbank-for-woocommerce' ) );
		}

		return array(
			'pem'         => $pem,
			'merchant_id' => $merchant_id,
			'expires_at'  => (int) $details['validTo_time_t'],
			'public_key'  => openssl_pkey_get_details( $public_key )['key'],
		);
	}

	/**
	 * Check that Apple issued a certificate from the request the plugin provided.
	 *
	 * @param string $type        Certificate type.
	 * @param array  $certificate Certificate, from read_certificate().
	 * @param array  $setup       Stored setup.
	 * @param int    $now         Current timestamp.
	 *
	 * @return true|WP_Error
	 */
	public static function check_certificate( string $type, array $certificate, array $setup, int $now ) {
		if ( $certificate['expires_at'] <= $now ) {
			return self::error( __( 'This certificate has expired. Create a new one in the Apple Developer portal.', 'pagbank-for-woocommerce' ) );
		}

		$csr = $setup[ $type . '_request' ]['csr'] ?? null;

		if ( null === $csr ) {
			return self::error( __( 'Download the request file here first, and use it to create the certificate at Apple.', 'pagbank-for-woocommerce' ) );
		}

		if ( self::get_request_public_key( $csr ) === $certificate['public_key'] ) {
			return true;
		}

		$other     = self::IDENTITY === $type ? self::PROCESSING : self::IDENTITY;
		$other_csr = $setup[ $other . '_request' ]['csr'] ?? null;

		if ( null !== $other_csr && self::get_request_public_key( $other_csr ) === $certificate['public_key'] ) {
			return self::error( __( 'The certificates are swapped: this file belongs to the other certificate step.', 'pagbank-for-woocommerce' ) );
		}

		return self::error( __( 'This certificate was not created from the request file downloaded here. Create it again at Apple with that file.', 'pagbank-for-woocommerce' ) );
	}

	/**
	 * Public key of a certificate signing request.
	 *
	 * @param string $csr Request, in PEM.
	 */
	public static function get_request_public_key( string $csr ): ?string {
		$public_key = openssl_csr_get_public_key( $csr );

		return $public_key ? openssl_pkey_get_details( $public_key )['key'] : null;
	}

	/**
	 * What still prevents the store from charging with Apple Pay.
	 *
	 * @param array       $setup      Stored setup.
	 * @param string|null $account_id Connected PagBank account.
	 * @param int         $now        Current timestamp.
	 *
	 * @return array<string>
	 */
	public static function get_problems( array $setup, ?string $account_id, int $now ): array {
		$processing = $setup[ self::PROCESSING ] ?? null;
		$identity   = $setup[ self::IDENTITY ] ?? null;
		$problems   = array();

		if ( null === $processing ) {
			$problems[] = __( 'The payment processing certificate is missing.', 'pagbank-for-woocommerce' );
		} elseif ( $processing['expires_at'] <= $now ) {
			$problems[] = __( 'The payment processing certificate has expired.', 'pagbank-for-woocommerce' );
		} elseif ( null !== $account_id && $processing['account_id'] !== $account_id ) {
			$problems[] = __( 'The payment processing certificate belongs to another PagBank account. Create one for the connected account.', 'pagbank-for-woocommerce' );
		}

		if ( null === $identity ) {
			$problems[] = __( 'The merchant identity certificate is missing.', 'pagbank-for-woocommerce' );
		} elseif ( $identity['expires_at'] <= $now ) {
			$problems[] = __( 'The merchant identity certificate has expired.', 'pagbank-for-woocommerce' );
		}

		if ( null !== $processing && null !== $identity && $processing['merchant_id'] !== $identity['merchant_id'] ) {
			$problems[] = __( 'The two certificates belong to different Apple Merchant IDs. Create both in the same one.', 'pagbank-for-woocommerce' );
		}

		return $problems;
	}

	/**
	 * Timestamp of the next certificate to expire, when it is close enough to warn about.
	 *
	 * @param array $setup Stored setup.
	 * @param int   $now   Current timestamp.
	 */
	public static function get_upcoming_expiration( array $setup, int $now ): ?int {
		$dates = array_filter(
			array(
				$setup[ self::PROCESSING ]['expires_at'] ?? null,
				$setup[ self::IDENTITY ]['expires_at'] ?? null,
			)
		);

		return $dates && min( $dates ) - self::EXPIRATION_WARNING <= $now ? min( $dates ) : null;
	}

	/**
	 * Whether the contents look like the association file, which is plain hexadecimal or JSON text.
	 *
	 * @param string $contents File contents.
	 */
	public static function is_valid_domain_file( string $contents ): bool {
		return strlen( $contents ) <= self::MAX_DOMAIN_FILE_LENGTH && 1 === preg_match( '/^[A-Za-z0-9+\/=\s{}\[\]":,._-]{32,}$/D', $contents );
	}

	/**
	 * Whether a request path is the one Apple reads to verify the domain.
	 *
	 * @param string $path Request path.
	 */
	public static function is_domain_file_path( string $path ): bool {
		return in_array( $path, array( self::DOMAIN_FILE_PATH, self::DOMAIN_FILE_PATH . '.txt' ), true );
	}

	/**
	 * Serve the domain association file.
	 */
	public function maybe_serve_domain_file(): void {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only compared with a constant.
		$path = (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH );

		if ( ! self::is_domain_file_path( $path ) ) {
			return;
		}

		$contents = self::get( self::get_active_environment() )['domain_file'] ?? null;

		if ( null === $contents ) {
			return;
		}

		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain text restricted by is_valid_domain_file().
		echo $contents;
		exit;
	}

	/**
	 * Warn about certificates that expired or are about to, which stops Apple Pay.
	 */
	public function render_admin_notice(): void {
		$settings = get_option( 'woocommerce_pagbank_apple_pay_settings', array() );

		if ( 'yes' !== ( $settings['enabled'] ?? 'no' ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$expires_at = self::get_upcoming_expiration( self::get( self::get_active_environment() ), time() );

		if ( null === $expires_at ) {
			return;
		}

		$is_expired = $expires_at <= time();
		$message    = $is_expired
			/* translators: %s: date. */
			? __( 'An Apple Pay certificate expired on %s, and the method is hidden at checkout. Renew it in the settings.', 'pagbank-for-woocommerce' )
			/* translators: %s: date. */
			: __( 'An Apple Pay certificate expires on %s. Renew it in the settings, or the method will be hidden at checkout.', 'pagbank-for-woocommerce' );

		printf(
			'<div class="notice %1$s"><p><strong>%2$s</strong> %3$s</p><p><a class="button button-primary" href="%4$s">%5$s</a></p></div>',
			esc_attr( $is_expired ? 'notice-error' : 'notice-warning' ),
			esc_html__( 'PagBank for WooCommerce:', 'pagbank-for-woocommerce' ),
			esc_html( sprintf( $message, wp_date( get_option( 'date_format' ), $expires_at ) ) ),
			esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=pagbank_apple_pay' ) ),
			esc_html__( 'Renew certificate', 'pagbank-for-woocommerce' )
		);
	}

	/**
	 * Environment saved in the gateway settings.
	 */
	private static function get_active_environment(): string {
		$settings = get_option( 'woocommerce_pagbank_apple_pay_settings', array() );

		return 'production' === ( $settings['environment'] ?? '' ) ? 'production' : 'sandbox';
	}

	/**
	 * Error the admin can fix.
	 *
	 * @param string $message Message.
	 */
	private static function error( string $message ): WP_Error {
		return new WP_Error( 'pagbank_apple_pay_invalid_certificate', $message, array( 'status' => 400 ) );
	}
}
