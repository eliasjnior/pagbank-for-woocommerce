<?php
/**
 * REST API to set up Apple Pay in the gateway settings.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class ApplePayApi.
 */
class ApplePayApi {

	/**
	 * Instance.
	 */
	private static ?ApplePayApi $instance = null;

	/**
	 * Get instance.
	 */
	public static function get_instance(): ApplePayApi {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$base = '/apple-pay/(?P<environment>sandbox|production)';
		$type = '/(?P<type>' . ApplePaySetup::PROCESSING . '|' . ApplePaySetup::IDENTITY . ')';
		$file = array(
			'contents' => array(
				'description' => 'File contents, in base64.',
				'required'    => true,
				'type'        => 'string',
				'maxLength'   => 100000,
			),
		);

		$this->register_route( $base, 'GET', 'get_status' );
		$this->register_route( $base . '/request' . $type, 'POST', 'get_request' );
		$this->register_route( $base . '/certificate' . $type, 'POST', 'upload_certificate', $file );
		$this->register_route( $base . '/domain-file', 'POST', 'upload_domain_file', $file );
		$this->register_route( $base . '/domain-file/check', 'POST', 'check_domain_file' );
	}

	/**
	 * Register an admin route.
	 *
	 * @param string $route    Route.
	 * @param string $method   HTTP method.
	 * @param string $callback Method of this class.
	 * @param array  $args     Arguments.
	 */
	private function register_route( string $route, string $method, string $callback, array $args = array() ): void {
		register_rest_route(
			'pagbank/v1',
			$route,
			array(
				'methods'             => $method,
				'callback'            => array( $this, $callback ),
				'permission_callback' => array( SettingsApi::get_instance(), 'admin_permission_check' ),
				'args'                => $args,
			)
		);
	}

	/**
	 * Setup status. It never includes the private key.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function get_status( WP_REST_Request $request ): WP_REST_Response {
		$environment = $request['environment'];
		$setup       = ApplePaySetup::get( $environment );
		$account_id  = $this->get_account_id( $environment );

		return new WP_REST_Response(
			array(
				'is_connected' => null !== $account_id,
				'merchant_id'  => $setup[ ApplePaySetup::IDENTITY ]['merchant_id'] ?? $setup[ ApplePaySetup::PROCESSING ]['merchant_id'] ?? null,
				'processing'   => $this->get_certificate_status( $setup, ApplePaySetup::PROCESSING ),
				'identity'     => $this->get_certificate_status( $setup, ApplePaySetup::IDENTITY ),
				'domain'       => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
				'domain_file'  => isset( $setup['domain_file'] ) ? $this->get_domain_file_url() : null,
				'problems'     => ApplePaySetup::get_problems( $setup, $account_id, time() ),
			)
		);
	}

	/**
	 * Certificate signing request to upload to Apple.
	 *
	 * The pending one is reused: PagBank creates another key on every call, which would invalidate the file already sent to Apple.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_request( WP_REST_Request $request ) {
		$environment = $request['environment'];
		$type        = $request['type'];
		$account_id  = $this->get_account_id( $environment );
		$pending     = ApplePaySetup::get( $environment )[ $type . '_request' ] ?? null;

		if ( ApplePaySetup::PROCESSING === $type ) {
			if ( null === $account_id ) {
				return $this->get_not_connected_error();
			}

			if ( null !== $pending && $pending['account_id'] !== $account_id ) {
				$pending = null;
			}
		}

		if ( null === $pending ) {
			$pending = ApplePaySetup::IDENTITY === $type
				? ApplePaySetup::create_identity_request()
				: $this->request_processing_csr( $environment, (string) $account_id );

			if ( is_wp_error( $pending ) ) {
				return $pending;
			}

			ApplePaySetup::update( $environment, array( $type . '_request' => $pending ) );
		}

		return new WP_REST_Response( array( 'csr' => $pending['csr'] ) );
	}

	/**
	 * Save a certificate issued by Apple, sending the processing one to PagBank.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function upload_certificate( WP_REST_Request $request ) {
		$environment = $request['environment'];
		$type        = $request['type'];
		$contents    = $this->decode_file( $request );
		$setup       = ApplePaySetup::get( $environment );
		$certificate = ApplePaySetup::read_certificate( $contents );

		if ( is_wp_error( $certificate ) ) {
			return $certificate;
		}

		$is_valid = ApplePaySetup::check_certificate( $type, $certificate, $setup, time() );

		if ( is_wp_error( $is_valid ) ) {
			return $is_valid;
		}

		$pending = $setup[ $type . '_request' ];
		$values  = array(
			'merchant_id' => $certificate['merchant_id'],
			'expires_at'  => $certificate['expires_at'],
		);

		if ( ApplePaySetup::IDENTITY === $type ) {
			$values['pem'] = $certificate['pem'];
			$values['key'] = $pending['key'];
		} else {
			$account_id = $this->get_account_id( $environment );

			if ( null === $account_id ) {
				return $this->get_not_connected_error();
			}

			if ( $pending['account_id'] !== $account_id ) {
				return new WP_Error(
					'pagbank_apple_pay_account',
					__( 'You connected another PagBank account after downloading the request file. Download it again and create a new certificate.', 'pagbank-for-woocommerce' ),
					array( 'status' => 400 )
				);
			}

			$sent = $this->get_api( $environment )->upload_apple_pay_certificate( $contents );

			if ( is_wp_error( $sent ) ) {
				return $this->get_pagbank_error( $sent );
			}

			$values['account_id'] = $account_id;
		}

		ApplePaySetup::update(
			$environment,
			array(
				$type              => $values,
				// The next renewal needs a request of its own.
				$type . '_request' => null,
			)
		);

		return $this->get_status( $request );
	}

	/**
	 * Save the domain association file.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function upload_domain_file( WP_REST_Request $request ) {
		$contents = $this->decode_file( $request );

		if ( ! ApplePaySetup::is_valid_domain_file( $contents ) ) {
			return new WP_Error(
				'pagbank_apple_pay_domain_file',
				__( 'This is not the domain association file. Upload it as downloaded from the Apple Developer portal.', 'pagbank-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}

		ApplePaySetup::update( $request['environment'], array( 'domain_file' => $contents ) );

		return $this->get_status( $request );
	}

	/**
	 * Check that the public address returns the domain association file, as Apple will.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function check_domain_file( WP_REST_Request $request ) {
		$contents = ApplePaySetup::get( $request['environment'] )['domain_file'] ?? null;
		// Apple does not follow redirects.
		$response = wp_remote_get( $this->get_domain_file_url(), array( 'redirection' => 0 ) );

		if ( is_wp_error( $response ) ) {
			$reason = $response->get_error_message();
		} elseif ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
			$reason = 'HTTP ' . wp_remote_retrieve_response_code( $response );
		} elseif ( null === $contents || trim( wp_remote_retrieve_body( $response ) ) !== trim( $contents ) ) {
			$reason = __( 'the address returns other contents. Save the settings with this environment selected, or remove an old file from the .well-known folder', 'pagbank-for-woocommerce' );
		} else {
			return new WP_REST_Response( array( 'is_reachable' => true ) );
		}

		return new WP_Error(
			'pagbank_apple_pay_domain_unreachable',
			/* translators: %s: reason. */
			sprintf( __( 'Apple will not be able to verify the domain: %s.', 'pagbank-for-woocommerce' ), rtrim( $reason, '.' ) ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Request a new processing CSR from PagBank.
	 *
	 * @param string $environment Environment.
	 * @param string $account_id  Connected account.
	 *
	 * @return array{csr: string, account_id: string}|WP_Error
	 */
	private function request_processing_csr( string $environment, string $account_id ) {
		$csr = $this->get_api( $environment )->create_apple_pay_csr();

		if ( is_wp_error( $csr ) ) {
			return $this->get_pagbank_error( $csr );
		}

		return array(
			'csr'        => $csr,
			'account_id' => $account_id,
		);
	}

	/**
	 * Certificate status for the settings screen.
	 *
	 * @param array  $setup Stored setup.
	 * @param string $type  Certificate type.
	 */
	private function get_certificate_status( array $setup, string $type ): array {
		$expires_at = $setup[ $type ]['expires_at'] ?? null;

		return array(
			'has_request' => isset( $setup[ $type . '_request' ] ),
			'expires_at'  => null !== $expires_at ? gmdate( 'c', $expires_at ) : null,
		);
	}

	/**
	 * Contents of the uploaded file, empty when it is not valid base64.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private function decode_file( WP_REST_Request $request ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Certificates are binary and the request is JSON.
		return (string) base64_decode( $request['contents'], true );
	}

	/**
	 * Address Apple reads to verify the domain.
	 */
	private function get_domain_file_url(): string {
		return 'https://' . wp_parse_url( home_url(), PHP_URL_HOST ) . ApplePaySetup::DOMAIN_FILE_PATH;
	}

	/**
	 * Connected PagBank account.
	 *
	 * @param string $environment Environment.
	 */
	private function get_account_id( string $environment ): ?string {
		return ( new Connect( $environment ) )->get_data()['account_id'] ?? null;
	}

	/**
	 * API client that logs as the gateway.
	 *
	 * @param string $environment Environment.
	 */
	private function get_api( string $environment ): Api {
		$settings = get_option( 'woocommerce_pagbank_apple_pay_settings', array() );

		return new Api( $environment, 'no' !== ( $settings['logs_enabled'] ?? 'yes' ) ? 'pagbank_apple_pay' : null );
	}

	/**
	 * Error when no PagBank account is connected.
	 */
	private function get_not_connected_error(): WP_Error {
		return new WP_Error( 'pagbank_not_connected', __( 'Your PagBank account is not connected.', 'pagbank-for-woocommerce' ), array( 'status' => 400 ) );
	}

	/**
	 * Error of a PagBank request, without its details, which are in the logs.
	 *
	 * @param WP_Error $error Error.
	 */
	private function get_pagbank_error( WP_Error $error ): WP_Error {
		return new WP_Error(
			$error->get_error_code(),
			/* translators: %s: error. */
			sprintf( __( 'PagBank refused the request (%s). Try again, and check the payment method logs if it continues.', 'pagbank-for-woocommerce' ), $error->get_error_message() ),
			array( 'status' => 502 )
		);
	}
}
