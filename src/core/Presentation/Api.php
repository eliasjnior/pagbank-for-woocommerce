<?php
/**
 * The Api class is responsible for making requests to the PagBank Rest API.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use PagBank_WooCommerce\Marketplace\SplitPayment;
use WP_Error;

/**
 * Class Api.
 */
class Api {

	/**
	 * Required OAuth scopes for full functionality.
	 *
	 * @var array
	 */
	public const REQUIRED_SCOPES = array(
		'payments.read',
		'payments.create',
		'payments.refund',
		'payments.split.read',
		'checkout.create',
		'checkout.view',
		'checkout.update',
	);

	/**
	 * The Connect instance.
	 */
	private Connect $connect;

	/**
	 * The log ID.
	 */
	private ?string $log_id;

	/**
	 * The logger instance.
	 */
	private \WC_Logger_Interface $logger;

	/**
	 * Whether to use the sandbox environment.
	 */
	private bool $is_sandbox;

	/**
	 * Error of a charge lookup in the sandbox, which only returns orders.
	 */
	public const ERROR_SANDBOX_CHARGE = 'pagbank_sandbox_charge_unavailable';

	/**
	 * Method and path of the last request, for the log entry of its answer.
	 */
	private string $last_request = '';

	/**
	 * How long the last request took, in milliseconds.
	 */
	private int $last_duration = 0;

	/**
	 * Api constructor.
	 *
	 * @param string      $environment The environment to use.
	 * @param string|null $log_id The log ID.
	 */
	public function __construct( string $environment, ?string $log_id = null ) {
		$this->connect = new Connect( $environment );
		// Must match Connect: disagreeing sends the sandbox token to production.
		$this->is_sandbox = 'production' !== $environment;
		$this->log_id     = $log_id;
		$this->logger     = wc_get_logger();
	}

	/**
	 * Client for the environment an order was paid in, which the gateway may have left since then.
	 *
	 * @param \WC_Order $order The order.
	 */
	public function for_order( \WC_Order $order ): self {
		$environment = $order->get_meta( '_pagbank_environment' );

		// The sub-orders of a marketplace share the charge of their parent, and only the parent has the environment.
		if ( ! $environment && $order->get_parent_id() ) {
			$parent      = wc_get_order( $order->get_parent_id() );
			$environment = $parent instanceof \WC_Order ? $parent->get_meta( '_pagbank_environment' ) : '';
		}

		if ( ! in_array( $environment, array( 'production', 'sandbox' ), true ) || ( 'sandbox' === $environment ) === $this->is_sandbox ) {
			return $this;
		}

		return new self( $environment, $this->log_id );
	}

	/**
	 * Get the API URL.
	 *
	 * @param string $path The path to append to the API URL.
	 *
	 * @return string The API URL.
	 */
	public function get_api_url( string $path = '' ): string {
		return "https://{$this->get_environment()}api.pagseguro.com/$path";
	}

	/**
	 * Get the OAuth API URL.
	 *
	 * @param string $path The path to append to the API URL.
	 *
	 * @return string The API URL.
	 */
	public function get_oauth_api_url( string $path = '' ): string {
		return "https://connect.{$this->get_environment()}pagseguro.uol.com.br/$path";
	}

	/**
	 * Get the environment.
	 *
	 * @return string The environment.
	 */
	private function get_environment(): string {
		return $this->is_sandbox ? 'sandbox.' : '';
	}

	/**
	 * Get the URL for the OAuth flow.
	 *
	 * This will open a new window for the user to authenticate with PagSeguro. The state will contain the encrypted code verifier.
	 *
	 * @param string $callback_url The URL to redirect the user to after authentication.
	 * @param string $environment The environment to use.
	 * @param string $nonce The nonce to use for the state.
	 * @param string $application_id The application ID.
	 *
	 * @return string The URL to redirect the user to.
	 */
	public function get_oauth_url( string $callback_url, string $environment, string $nonce, string $application_id ): string {
		$code_challenge = $this->generate_code_challenge();

		set_transient( 'pagbank_oauth_code_verifier', $code_challenge['code_verifier'], 15 * MINUTE_IN_SECONDS );
		set_transient( 'pagbank_oauth_application_id', $application_id, 15 * MINUTE_IN_SECONDS );
		set_transient( 'pagbank_oauth_environment', $environment, 15 * MINUTE_IN_SECONDS );

		$url = $this->get_oauth_api_url( 'oauth2/authorize' ) . '?' . implode(
			'&',
			array(
				'scope=' . implode( '+', self::REQUIRED_SCOPES ),
				'response_type=code',
				'client_id=' . $application_id,
				'redirect_uri=' . rawurlencode( $callback_url ),
				'state=' . $nonce,
				'code_challenge=' . $code_challenge['code_challenge'],
				'code_challenge_method=S256',
			)
		);

		$this->log(
			'PagBank login page opened to connect the store',
			'pagbank_oauth',
			array(
				'url'           => $url,
				'code_verifier' => $code_challenge['code_verifier'],
			)
		);

		return $url;
	}

	/**
	 * Get the access token from the OAuth code.
	 *
	 * This will exchange the code for an access token.
	 *
	 * @param string $callback_url The URL to redirect the user to after authentication. Needs to be the same as used to generate the OAuth URL.
	 * @param string $oauth_code The OAuth code.
	 *
	 * @return array|WP_Error The access token, the token expiration time (in seconds), the account ID and the refresh token.
	 */
	public function get_access_token_from_oauth_code( string $callback_url, string $oauth_code ) {
		$url = $this->get_api_url( 'oauth2/token' );

		$code_verifier  = get_transient( 'pagbank_oauth_code_verifier' );
		$application_id = get_transient( 'pagbank_oauth_application_id' );
		$environment    = get_transient( 'pagbank_oauth_environment' );

		delete_transient( 'pagbank_oauth_code_verifier' );
		delete_transient( 'pagbank_oauth_application_id' );
		delete_transient( 'pagbank_oauth_environment' );

		if ( ! $environment ) {
			return new WP_Error( 'pagbank_oauth_invalid_environment', __( 'The environment is invalid.', 'pagbank-for-woocommerce' ) );
		}

		if ( ! $code_verifier ) {
			return new WP_Error( 'pagbank_oauth_invalid_code_verifier', __( 'The verification code is invalid.', 'pagbank-for-woocommerce' ) );
		}

		$applications = Connect::get_connect_applications( $environment );

		if ( ! $application_id || ! array_key_exists( $application_id, $applications ) ) {
			return new WP_Error( 'pagbank_oauth_invalid_application_id', __( 'Invalid application ID.', 'pagbank-for-woocommerce' ) );
		}

		$data = array(
			'grant_type'    => 'authorization_code',
			'code'          => $oauth_code,
			'redirect_uri'  => $callback_url,
			'code_verifier' => $code_verifier,
		);
		$body = $this->json_encode( $data );

		$headers = array(
			'Authorization' => 'Pub ' . $applications[ $application_id ]['access_token'],
			'Content-Type'  => 'application/json',
		);

		if ( true === Helpers::get_constant_value( 'PAGBANK_LOG_OAUTH_REQUEST' ) ) {
			$this->log_api_request( 'POST', $url, $data, $headers, 'pagbank_oauth' );
		}

		$response = $this->request(
			$url,
			array(
				'method'  => 'POST',
				'headers' => $headers,
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			if ( true === Helpers::get_constant_value( 'PAGBANK_LOG_OAUTH_REQUEST' ) ) {
				$this->log_api_request_error( $response, 'pagbank_oauth' );
			}

			return $response;
		}

		$response_code         = wp_remote_retrieve_response_code( $response );
		$response_body         = wp_remote_retrieve_body( $response );
		$decoded_response_body = json_decode( $response_body, true );

		if ( true === Helpers::get_constant_value( 'PAGBANK_LOG_OAUTH_REQUEST' ) ) {
			$this->log_api_response( $response_code, $response_body, 'pagbank_oauth' );
		}

		if ( ! $this->is_success_response_code( $response_code ) ) {
			return new WP_Error( 'pagbank_request_error', __( 'Invalid HTTP status.', 'pagbank-for-woocommerce' ) );
		}

		return array(
			'application_id'  => $application_id,
			'environment'     => $environment,
			'token_type'      => $decoded_response_body['token_type'],
			'access_token'    => $decoded_response_body['access_token'],
			'expiration_date' => gmdate( 'Y-m-d\TH:i:s\Z', time() + (int) $decoded_response_body['expires_in'] ),
			'refresh_token'   => $decoded_response_body['refresh_token'],
			'scope'           => $decoded_response_body['scope'],
			'account_id'      => $decoded_response_body['account_id'],
		);
	}

	/**
	 * Refresh the access token.
	 *
	 * @param string $refresh_token The refresh token.
	 * @param string $environment The environment.
	 * @param string $application_id The application ID.
	 *
	 * @return array|WP_Error The access token, the token expiration time (in seconds), the account ID and the refresh token.
	 */
	public function refresh_access_token( string $refresh_token, string $environment, string $application_id ) {
		$url = $this->get_api_url( 'oauth2/refresh' );

		$applications = Connect::get_connect_applications( $environment );

		if ( ! $application_id || ! array_key_exists( $application_id, $applications ) ) {
			return new WP_Error( 'pagbank_oauth_invalid_application_id', __( 'The application ID is invalid.', 'pagbank-for-woocommerce' ) );
		}

		$data = array(
			'grant_type'    => 'refresh_token',
			'refresh_token' => $refresh_token,
		);
		$body = $this->json_encode( $data );

		$headers = array(
			'Authorization' => 'Pub ' . $applications[ $application_id ]['access_token'],
			'Content-Type'  => 'application/json',
		);

		$this->log_api_request( 'POST', $url, $data, $headers, 'pagbank_oauth' );

		$response = $this->request(
			$url,
			array(
				'method'  => 'POST',
				'headers' => $headers,
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->log_api_request_error( $response, 'pagbank_oauth' );

			return $response;
		}

		$response_code         = wp_remote_retrieve_response_code( $response );
		$response_body         = wp_remote_retrieve_body( $response );
		$decoded_response_body = json_decode( $response_body, true );

		$this->log_api_response( $response_code, $response_body, 'pagbank_oauth' );

		if ( ! $this->is_success_response_code( $response_code ) ) {
			$error_code = ConnectHealth::extract_error_code( $decoded_response_body );

			return new WP_Error(
				'pagbank_request_error',
				'' !== $error_code
					/* translators: 1: HTTP status code, 2: PagBank error code */
					? sprintf( __( 'PagBank answered with HTTP status %1$d (%2$s).', 'pagbank-for-woocommerce' ), $response_code, $error_code )
					/* translators: %d: HTTP status code */
					: sprintf( __( 'PagBank answered with HTTP status %d.', 'pagbank-for-woocommerce' ), $response_code ),
				array(
					'status' => $response_code,
					'error'  => $error_code,
				)
			);
		}

		if ( empty( $decoded_response_body['access_token'] ) || empty( $decoded_response_body['refresh_token'] ) || empty( $decoded_response_body['expires_in'] ) ) {
			return new WP_Error( 'pagbank_oauth_invalid_response', __( 'PagBank answered without the new token data.', 'pagbank-for-woocommerce' ) );
		}

		return array(
			'application_id'  => $application_id,
			'environment'     => $environment,
			'token_type'      => $decoded_response_body['token_type'] ?? '',
			'access_token'    => $decoded_response_body['access_token'],
			'expiration_date' => gmdate( 'Y-m-d\TH:i:s\Z', time() + (int) $decoded_response_body['expires_in'] ),
			'refresh_token'   => $decoded_response_body['refresh_token'],
			'scope'           => $decoded_response_body['scope'] ?? '',
			'account_id'      => $decoded_response_body['account_id'] ?? '',
		);
	}

	/**
	 * Generate a PKCE code verifier and its S256 challenge (RFC 7636).
	 *
	 * @return array The code verifier and the code challenge.
	 */
	public function generate_code_challenge(): array {
		$code_verifier = $this->base64url_encode( random_bytes( 43 ) );

		return array(
			'code_verifier'  => $code_verifier,
			'code_challenge' => $this->base64url_encode( hash( 'sha256', $code_verifier, true ) ),
		);
	}

	/**
	 * Encode binary data as base64url without padding, the only encoding PKCE accepts.
	 *
	 * @param string $data Binary data.
	 */
	private function base64url_encode( string $data ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}

	/**
	 * URL where a marketplace vendor authorizes the store's application, only to tell which account is theirs.
	 *
	 * PagBank refuses an authorization without a scope; `accounts.read` is the narrowest one.
	 *
	 * @param string $callback_url   Where PagBank sends the vendor back.
	 * @param string $application_id Application the store connected with.
	 * @param string $state          Nonce checked by the callback.
	 * @param string $code_challenge PKCE code challenge.
	 */
	public function get_vendor_authorization_url( string $callback_url, string $application_id, string $state, string $code_challenge ): string {
		$query = array(
			'response_type'         => 'code',
			'client_id'             => $application_id,
			'redirect_uri'          => $callback_url,
			'scope'                 => 'accounts.read',
			'state'                 => $state,
			'code_challenge'        => $code_challenge,
			'code_challenge_method' => 'S256',
		);

		return $this->get_oauth_api_url( 'oauth2/authorize' ) . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Exchange a vendor's authorization code for their account id, revoking the token right away.
	 *
	 * The token is never stored or logged: the account id is all the split needs.
	 *
	 * @param string $callback_url   Redirect URI sent with the authorization.
	 * @param string $oauth_code     Authorization code.
	 * @param string $code_verifier  PKCE code verifier.
	 * @param string $application_id Application the vendor authorized.
	 *
	 * @return string|WP_Error The account id.
	 */
	public function get_vendor_account_id_from_oauth_code( string $callback_url, string $oauth_code, string $code_verifier, string $application_id ) {
		$applications = Connect::get_connect_applications( $this->is_sandbox ? 'sandbox' : 'production' );

		if ( ! isset( $applications[ $application_id ]['access_token'] ) ) {
			return new WP_Error( 'pagbank_oauth_invalid_application_id', __( 'Invalid application ID.', 'pagbank-for-woocommerce' ) );
		}

		$application_token = $applications[ $application_id ]['access_token'];
		$response          = $this->request(
			$this->get_api_url( 'oauth2/token' ),
			array(
				'method'  => 'POST',
				'headers' => array(
					'Authorization' => 'Pub ' . $application_token,
					'Content-Type'  => 'application/json',
				),
				'body'    => $this->json_encode(
					array(
						'grant_type'    => 'authorization_code',
						'code'          => $oauth_code,
						'redirect_uri'  => $callback_url,
						'code_verifier' => $code_verifier,
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->log_api_request_error( $response, 'pagbank_oauth' );

			return $response;
		}

		$response_code = wp_remote_retrieve_response_code( $response );
		$body          = json_decode( wp_remote_retrieve_body( $response ), true );
		$body          = is_array( $body ) ? $body : array();

		if ( ! $this->is_success_response_code( $response_code ) ) {
			$this->log(
				'Vendor authorization code exchange failed',
				'pagbank_oauth',
				array(
					'status' => $response_code,
					'error'  => ConnectHealth::extract_error_code( $body ),
				),
				'error'
			);

			return new WP_Error( 'pagbank_vendor_oauth_failed', __( 'Invalid HTTP status.', 'pagbank-for-woocommerce' ) );
		}

		if ( ! empty( $body['access_token'] ) ) {
			$this->revoke_access_token( $application_token, (string) $body['access_token'] );
		}

		$account_id = (string) ( $body['account_id'] ?? '' );

		if ( '' === $account_id ) {
			return new WP_Error( 'pagbank_vendor_oauth_failed', __( 'PagBank answered without the account id.', 'pagbank-for-woocommerce' ) );
		}

		return $account_id;
	}

	/**
	 * Revoke an access token nobody will use; a failure only leaves it to expire.
	 *
	 * @param string $application_token Public token of the application that got it.
	 * @param string $access_token      Token to revoke.
	 */
	private function revoke_access_token( string $application_token, string $access_token ): void {
		$response = $this->request(
			$this->get_api_url( 'oauth2/revoke' ),
			array(
				'method'  => 'POST',
				'headers' => array(
					'Authorization' => 'Pub ' . $application_token,
					'Content-Type'  => 'application/json',
				),
				'body'    => $this->json_encode(
					array(
						'token_type_hint' => 'access_token',
						'token'           => $access_token,
					)
				),
			)
		);

		$response_code = is_wp_error( $response ) ? 0 : wp_remote_retrieve_response_code( $response );

		if ( ! $this->is_success_response_code( $response_code ) ) {
			$this->log( 'Vendor access token revocation failed', 'pagbank_oauth', array( 'status' => $response_code ), 'warning' );
		}
	}

	/**
	 * Create order.
	 *
	 * @param array       $data            The order data.
	 * @param string|null $idempotency_key Optional idempotency key sent as `x-idempotency-key`.
	 *
	 * @return array|WP_Error The order data.
	 */
	public function create_order( array $data, ?string $idempotency_key = null ) {
		$url = $this->get_api_url( 'orders' );

		$body = $this->json_encode( $data );

		$headers = array(
			'Authorization' => $this->connect->get_access_token(),
			'Content-Type'  => 'application/json',
		);

		if ( ! empty( $idempotency_key ) ) {
			$headers['x-idempotency-key'] = $idempotency_key;
		}

		$this->log_api_request( 'POST', $url, $data, $headers );

		$response = $this->request(
			$url,
			array(
				'method'  => 'POST',
				'headers' => $headers,
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->log_api_request_error( $response );

			return $response;
		}

		$response_code         = wp_remote_retrieve_response_code( $response );
		$response_body         = wp_remote_retrieve_body( $response );
		$decoded_response_body = json_decode( $response_body, true );

		$this->log_api_response( $response_code, $response_body );

		if ( 201 !== $response_code ) {
			return new WP_Error( 'pagbank_order_creation_failed', 'PagBank order creation failed', $this->get_error_data( $decoded_response_body, $response_code ) );
		}

		return $decoded_response_body;
	}

	/**
	 * Error data for a failed request: the decoded body, as before, plus the HTTP status.
	 *
	 * Callers read the body keys (`error_messages`) at the top level, so the status is added beside them.
	 *
	 * @param mixed $decoded_response_body Decoded response body.
	 * @param int   $response_code         HTTP status.
	 */
	private function get_error_data( $decoded_response_body, int $response_code ): array {
		if ( ! is_array( $decoded_response_body ) ) {
			return array( 'http_status' => $response_code );
		}

		return $decoded_response_body + array( 'http_status' => $response_code );
	}

	/**
	 * Create checkout.
	 *
	 * @param array       $data            The checkout data.
	 * @param string|null $idempotency_key Optional idempotency key sent as `x-idempotency-key`.
	 *
	 * @return array|WP_Error The checkout data.
	 */
	public function create_checkout( array $data, ?string $idempotency_key = null ) {
		$url = $this->get_api_url( 'checkouts' );

		$body = $this->json_encode( $data );

		$headers = array(
			'Authorization' => 'Bearer ' . $this->connect->get_access_token(),
			'Content-Type'  => 'application/json',
		);

		if ( ! empty( $idempotency_key ) ) {
			$headers['x-idempotency-key'] = $idempotency_key;
		}

		$this->log_api_request( 'POST', $url, $data, $headers );

		$response = $this->request(
			$url,
			array(
				'method'  => 'POST',
				'headers' => $headers,
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->log_api_request_error( $response );

			return $response;
		}

		$response_code         = wp_remote_retrieve_response_code( $response );
		$response_body         = wp_remote_retrieve_body( $response );
		$decoded_response_body = json_decode( $response_body, true );

		$this->log_api_response( $response_code, $response_body );

		if ( 201 !== $response_code ) {
			return new WP_Error( 'pagbank_checkout_creation_failed', 'PagBank checkout creation failed', $this->get_error_data( $decoded_response_body, $response_code ) );
		}

		return $decoded_response_body;
	}

	/**
	 * Refund an order.
	 *
	 * @param string      $charge_id       The order ID.
	 * @param float       $amount          The amount to be refunded.
	 * @param string|null $idempotency_key Optional idempotency key sent as `x-idempotency-key`.
	 * @param array|null  $debits          Cents to debit from each account of a split, the store paying the rest.
	 *                                     Null debits everyone in proportion to what they received.
	 *
	 * @return array|WP_Error The refund data.
	 */
	public function refund( string $charge_id, float $amount, ?string $idempotency_key = null, ?array $debits = null ) {
		$url = $this->get_api_url( 'charges/' . $charge_id . '/cancel' );

		$data = array(
			'amount' => array(
				'value' => Helpers::format_money_cents( $amount ),
			),
		);

		if ( null !== $debits ) {
			$data['splits'] = SplitPayment::build_refund( (string) ( $this->connect->get_data()['account_id'] ?? '' ), $data['amount']['value'], $debits );
		}

		$body = $this->json_encode( $data );

		$headers = array(
			'Authorization' => $this->connect->get_access_token(),
			'Content-Type'  => 'application/json',
		);

		if ( ! empty( $idempotency_key ) ) {
			$headers['x-idempotency-key'] = $idempotency_key;
		}

		$this->log_api_request( 'POST', $url, $data, $headers );

		$response = $this->request(
			$url,
			array(
				'method'  => 'POST',
				'headers' => $headers,
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->log_api_request_error( $response );

			return $response;
		}

		$response_code         = wp_remote_retrieve_response_code( $response );
		$response_body         = wp_remote_retrieve_body( $response );
		$decoded_response_body = json_decode( $response_body, true );

		$this->log_api_response( $response_code, $response_body );

		if ( 201 !== $response_code ) {
			return new WP_Error( 'pagbank_charge_refund_failed', ApiHelpers::get_refund_error_message( $decoded_response_body ), $decoded_response_body );
		}

		return $decoded_response_body;
	}

	/**
	 * Get charge fees.
	 *
	 * @param float  $amount                         The charge value.
	 * @param int    $max_installments             The max installments.
	 * @param int    $max_installments_no_interest The max installments no interest.
	 * @param string $credit_card_bin              The credit card bin.
	 *
	 * @return array|WP_Error The fees data.
	 */
	public function charge_fees( float $amount, int $max_installments, int $max_installments_no_interest, string $credit_card_bin ) {
		$url = add_query_arg(
			array(
				'payment_methods'              => 'CREDIT_CARD',
				'value'                        => $amount,
				'max_installments'             => $max_installments,
				'max_installments_no_interest' => $max_installments_no_interest,
				'credit_card_bin'              => $credit_card_bin,
			),
			$this->get_api_url( 'charges/fees/calculate' )
		);

		$url_hash        = hash( 'sha256', $url );
		$cached_response = get_transient( 'pagbank_cached_request_' . $url_hash );

		if ( $cached_response ) {
			return json_decode( $cached_response, true );
		}

		$charge_fees = $this->request_fees( $url );

		if ( ! is_wp_error( $charge_fees ) ) {
			set_transient( 'pagbank_cached_request_' . $url_hash, wp_json_encode( $charge_fees ), 15 * MINUTE_IN_SECONDS );
		}

		return $charge_fees;
	}

	/**
	 * Simulate a payment with the fee the store pays.
	 *
	 * @param array $query   Parameters of the calculator.
	 * @param int   $timeout Seconds to wait for the answer.
	 *
	 * @return array|WP_Error The fees data.
	 */
	public function seller_fees( array $query, int $timeout = 15 ) {
		return $this->request_fees( add_query_arg( $query, $this->get_api_url( 'charges/fees/calculate' ) ), $timeout );
	}

	/**
	 * Ask the calculator of fees.
	 *
	 * @param string $url     URL with the parameters.
	 * @param int    $timeout Seconds to wait for the answer.
	 *
	 * @return array|WP_Error The fees data.
	 */
	private function request_fees( string $url, int $timeout = 15 ) {
		$headers = array(
			'Authorization' => $this->connect->get_access_token(),
			'Content-Type'  => 'application/json',
		);

		$this->log_api_request( 'GET', $url, null, $headers );

		$args = array(
			'method'  => 'GET',
			'headers' => $headers,
			'timeout' => $timeout,
		);

		$response = $this->request(
			$url,
			$args
		);

		if ( is_wp_error( $response ) ) {
			$this->log_api_request_error( $response );

			return $response;
		}

		$response_code         = wp_remote_retrieve_response_code( $response );
		$response_body         = wp_remote_retrieve_body( $response );
		$decoded_response_body = json_decode( $response_body, true );

		$this->log_api_response( $response_code, $response_body );

		if ( 200 !== $response_code ) {
			return new WP_Error( 'pagbank_charge_calculate_fees_failed', 'PagBank calculate fees failed', $this->get_error_data( $decoded_response_body, $response_code ) );
		}

		return $decoded_response_body;
	}

	/**
	 * Get a single charge by ID.
	 *
	 * Used by the webhook handler to verify the charge status against the canonical
	 * source — webhook bodies are not trusted; this API response is.
	 *
	 * @param string      $charge_id    The PagBank charge ID.
	 * @param string|null $access_token Optional override; defaults to the configured connect token.
	 *
	 * @return array|WP_Error Decoded charge payload, or WP_Error on non-200 / network failure.
	 */
	public function get_charge( string $charge_id, ?string $access_token = null ) {
		$url = $this->get_api_url( 'charges/' . rawurlencode( $charge_id ) );

		$headers = array(
			'Authorization' => $access_token ?? $this->connect->get_access_token(),
			'Content-Type'  => 'application/json',
		);

		$this->log_api_request( 'GET', $url, null, $headers );

		$args = array(
			'method'  => 'GET',
			'headers' => $headers,
		);

		$response = $this->request( $url, $args );

		if ( is_wp_error( $response ) ) {
			$this->log_api_request_error( $response );

			return $response;
		}

		$response_code         = wp_remote_retrieve_response_code( $response );
		$response_body         = wp_remote_retrieve_body( $response );
		$decoded_response_body = json_decode( $response_body, true );

		// The sandbox always answers this to a lookup that works in production, so it is not an error.
		if ( $this->is_sandbox && 400 === $response_code ) {
			$this->log( sprintf( 'Answer from PagBank to %s: HTTP 400, as expected in the sandbox, which does not return charges', $this->last_request ) );

			return new WP_Error( self::ERROR_SANDBOX_CHARGE, 'The sandbox does not return charges' );
		}

		$this->log_api_response( $response_code, $response_body );

		if ( 200 !== $response_code ) {
			return new WP_Error( 'pagbank_get_charge_failed', 'PagBank get charge failed', $decoded_response_body );
		}

		return $decoded_response_body;
	}

	/**
	 * Get a single order by ID.
	 *
	 * Fallback for the webhook handler when get_charge() fails: the PagBank sandbox
	 * answers GET /charges/{id} with a 400 HTML page while GET /orders/{id} works.
	 *
	 * @param string      $order_id     The PagBank order ID.
	 * @param string|null $access_token Optional override; defaults to the configured connect token.
	 *
	 * @return array|WP_Error Decoded order payload, or WP_Error on non-200 / network failure.
	 */
	public function get_order( string $order_id, ?string $access_token = null ) {
		$url = $this->get_api_url( 'orders/' . rawurlencode( $order_id ) );

		$headers = array(
			'Authorization' => $access_token ?? $this->connect->get_access_token(),
			'Content-Type'  => 'application/json',
		);

		$this->log_api_request( 'GET', $url, null, $headers );

		$args = array(
			'method'  => 'GET',
			'headers' => $headers,
		);

		$response = $this->request( $url, $args );

		if ( is_wp_error( $response ) ) {
			$this->log_api_request_error( $response );

			return $response;
		}

		$response_code         = wp_remote_retrieve_response_code( $response );
		$response_body         = wp_remote_retrieve_body( $response );
		$decoded_response_body = json_decode( $response_body, true );

		$this->log_api_response( $response_code, $response_body );

		if ( 200 !== $response_code || ! is_array( $decoded_response_body ) ) {
			return new WP_Error( 'pagbank_get_order_failed', 'PagBank get order failed', $decoded_response_body );
		}

		return $decoded_response_body;
	}

	/**
	 * Get a checkout created by create_checkout().
	 *
	 * @param string $checkout_id The PagBank checkout ID.
	 *
	 * @return array|WP_Error Decoded checkout payload, or WP_Error on non-200 / network failure.
	 */
	public function get_checkout( string $checkout_id ) {
		$url = $this->get_api_url( 'checkouts/' . rawurlencode( $checkout_id ) );

		$headers = array(
			'Authorization' => 'Bearer ' . $this->connect->get_access_token(),
			'Content-Type'  => 'application/json',
		);

		$this->log_api_request( 'GET', $url, null, $headers );

		$args = array(
			'method'  => 'GET',
			'headers' => $headers,
		);

		$response = $this->request( $url, $args );

		if ( is_wp_error( $response ) ) {
			$this->log_api_request_error( $response );

			return $response;
		}

		$response_code         = wp_remote_retrieve_response_code( $response );
		$response_body         = wp_remote_retrieve_body( $response );
		$decoded_response_body = json_decode( $response_body, true );

		$this->log_api_response( $response_code, $response_body );

		if ( 200 !== $response_code || ! is_array( $decoded_response_body ) ) {
			return new WP_Error( 'pagbank_get_checkout_failed', 'PagBank get checkout failed', $decoded_response_body );
		}

		return $decoded_response_body;
	}

	/**
	 * Get who received each part of a split charge.
	 *
	 * @param string $split_id The PagBank split ID.
	 *
	 * @return array|WP_Error Decoded split payload, or WP_Error on non-200 / network failure.
	 */
	public function get_split( string $split_id ) {
		$url = $this->get_api_url( 'splits/' . rawurlencode( $split_id ) );

		$headers = array(
			'Authorization' => $this->connect->get_access_token(),
			'Content-Type'  => 'application/json',
		);

		$this->log_api_request( 'GET', $url, null, $headers );

		$args = array(
			'method'  => 'GET',
			'headers' => $headers,
		);

		$response = $this->request( $url, $args );

		if ( is_wp_error( $response ) ) {
			$this->log_api_request_error( $response );

			return $response;
		}

		$response_code         = wp_remote_retrieve_response_code( $response );
		$response_body         = wp_remote_retrieve_body( $response );
		$decoded_response_body = json_decode( $response_body, true );

		$this->log_api_response( $response_code, $response_body );

		if ( 200 !== $response_code || ! is_array( $decoded_response_body ) ) {
			return new WP_Error( 'pagbank_get_split_failed', 'PagBank get split failed', $decoded_response_body );
		}

		return $decoded_response_body;
	}

	/**
	 * Get the 3DS SDK API URL.
	 *
	 * @param string $path The path to append to the API URL.
	 *
	 * @return string The API URL.
	 */
	public function get_3ds_api_url( string $path = '' ): string {
		return "https://{$this->get_environment()}sdk.pagseguro.com/$path";
	}

	/**
	 * Create 3DS authentication session.
	 *
	 * The session is used for authentication operations with PagBank's internal 3DS SDK.
	 * The session is valid for 30 minutes after creation.
	 *
	 * @return array|WP_Error The session data containing 'session' and 'expires_at'.
	 */
	public function create_3ds_session() {
		$url = $this->get_3ds_api_url( 'checkout-sdk/sessions' );

		$headers = array(
			'Authorization' => $this->connect->get_access_token(),
			'Content-Type'  => 'application/json',
		);

		$this->log_api_request( 'POST', $url, null, $headers );

		$response = $this->request(
			$url,
			array(
				'method'  => 'POST',
				'headers' => $headers,
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->log_api_request_error( $response );

			return $response;
		}

		$response_code         = wp_remote_retrieve_response_code( $response );
		$response_body         = wp_remote_retrieve_body( $response );
		$decoded_response_body = json_decode( $response_body, true );

		$this->log_api_response( $response_code, $response_body );

		if ( 201 !== $response_code ) {
			return new WP_Error( 'pagbank_3ds_session_failed', 'PagBank 3DS session creation failed', $decoded_response_body );
		}

		return $decoded_response_body;
	}

	/**
	 * Create the certificate signing request of the Apple Pay payment processing certificate.
	 *
	 * PagBank generates a new key on every call.
	 *
	 * @return string|WP_Error The request, in PEM.
	 */
	public function create_apple_pay_csr() {
		$csr = $this->post_apple_pay( 'wallets/apple-pay/csr', 'application/json' );

		if ( is_wp_error( $csr ) ) {
			return $csr;
		}

		if ( 0 !== strpos( trim( $csr ), '-----BEGIN CERTIFICATE REQUEST-----' ) ) {
			return new WP_Error( 'pagbank_apple_pay_csr_invalid', 'unexpected response' );
		}

		return $csr;
	}

	/**
	 * Send the Apple Pay payment processing certificate.
	 *
	 * @param string $certificate Contents of the .cer file.
	 *
	 * @return string|WP_Error The response body.
	 */
	public function upload_apple_pay_certificate( string $certificate ) {
		$boundary = wp_generate_password( 24, false );
		$body     = "--{$boundary}\r\n"
			. "Content-Disposition: form-data; name=\"cer\"; filename=\"apple_pay.cer\"\r\n"
			. "Content-Type: application/pkix-cert\r\n\r\n"
			. $certificate . "\r\n--{$boundary}--\r\n";

		return $this->post_apple_pay( 'wallets/apple-pay/cer', 'multipart/form-data; boundary=' . $boundary, $body );
	}

	/**
	 * Post to an Apple Pay certificate endpoint.
	 *
	 * @param string $path         Endpoint path.
	 * @param string $content_type Content type.
	 * @param string $body         Request body.
	 *
	 * @return string|WP_Error The response body.
	 */
	private function post_apple_pay( string $path, string $content_type, string $body = '' ) {
		$url     = $this->get_api_url( $path );
		$headers = array(
			'Authorization' => $this->connect->get_access_token(),
			'Content-Type'  => $content_type,
		);

		$this->log_api_request( 'POST', $url, null, $headers );

		$response = $this->request(
			$url,
			array(
				'method'  => 'POST',
				'headers' => $headers,
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->log_api_request_error( $response );

			return $response;
		}

		$response_code = wp_remote_retrieve_response_code( $response );
		$response_body = wp_remote_retrieve_body( $response );

		$this->log_api_response( $response_code, $response_body );

		if ( ! $this->is_success_response_code( $response_code ) ) {
			return new WP_Error( 'pagbank_apple_pay_request_failed', 'HTTP ' . $response_code );
		}

		return $response_body;
	}

	/**
	 * Get public key.
	 *
	 * @param string|null $access_token The access token.
	 *
	 * @return array|WP_Error The public key data.
	 */
	public function get_public_key( ?string $access_token = null ) {
		$url = $this->get_api_url( 'public-keys' );

		$data = array(
			'type' => 'card',
		);
		$body = $this->json_encode( $data );

		$headers = array(
			'Authorization' => $access_token ?? $this->connect->get_access_token(),
			'Content-Type'  => 'application/json',
		);

		$this->log_api_request( 'POST', $url, $data, $headers, 'pagbank_oauth' );

		$response = $this->request(
			$url,
			array(
				'method'  => 'POST',
				'headers' => $headers,
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->log_api_request_error( $response, 'pagbank_oauth' );

			return $response;
		}

		$response_code         = wp_remote_retrieve_response_code( $response );
		$response_body         = wp_remote_retrieve_body( $response );
		$decoded_response_body = json_decode( $response_body, true );

		$this->log_api_response( $response_code, $response_body, 'pagbank_oauth' );

		if ( 200 !== $response_code ) {
			return new WP_Error( 'pagbank_public_key_failed', 'PagBank get public key failed', $decoded_response_body );
		}

		return $decoded_response_body;
	}

	/**
	 * Log a message.
	 *
	 * @param string      $message The message to be logged.
	 * @param string|null $log_id  The log ID.
	 * @param array       $context Additional context data.
	 * @param string      $level   Log level (debug, info, notice, warning, error, critical, alert, emergency).
	 */
	private function log( string $message, ?string $log_id = null, array $context = array(), string $level = 'debug' ): void {
		$id = $log_id ?? $this->log_id;
		if ( $id ) {
			if ( 'pagbank_oauth' === $id ) {
				$context = self::mask_oauth_secrets( $context );
			}

			$log_context = array_merge( array( 'source' => $id ), self::mask_card_data( LogPrivacy::mask( $context ) ) );
			$this->logger->log( $level, $message, $log_context );
		}
	}

	/**
	 * Hide the CVV, and the encrypted card that contains it, at any depth of a log context.
	 *
	 * PCI DSS forbids storing it, so PAGBANK_SAFE_REQUEST_LOG does not turn this off.
	 *
	 * @param array $data Data to be logged.
	 */
	private static function mask_card_data( array $data ): array {
		foreach ( $data as $key => $value ) {
			if ( 'cvv' === $key || 'encrypted' === $key ) {
				$data[ $key ] = '*****';
			} elseif ( is_array( $value ) ) {
				$data[ $key ] = self::mask_card_data( $value );
			}
		}

		return $data;
	}

	/**
	 * Hide the OAuth credentials of a log context, unless PAGBANK_SAFE_REQUEST_LOG is false.
	 *
	 * @param array $context Log context.
	 */
	public static function mask_oauth_secrets( array $context ): array {
		if ( false === Helpers::get_constant_value( 'PAGBANK_SAFE_REQUEST_LOG' ) ) {
			return $context;
		}

		$secrets = array( 'access_token', 'refresh_token', 'code_verifier' );

		// PagBank's errors also have a `code`, which has to stay readable.
		if ( isset( $context['grant_type'] ) ) {
			$secrets[] = 'code';
		}

		foreach ( $context as $key => $value ) {
			if ( is_array( $value ) ) {
				$context[ $key ] = self::mask_oauth_secrets( $value );
			} elseif ( is_string( $value ) && '' !== $value ) {
				// URLs, and response bodies that are not valid JSON, are logged as text.
				$context[ $key ] = in_array( $key, $secrets, true ) ? '*****' : (string) preg_replace(
					array( '/([?&](?:code|state)=)[^&\s]+/', '/("(?:access|refresh)_token"\s*:\s*")[^"]+/' ),
					'$1*****',
					$value
				);
			}
		}

		return $context;
	}

	/**
	 * Log request begin.
	 *
	 * @param string            $method  The request method.
	 * @param string            $url     The request URL.
	 * @param string|array|null $body    The request body.
	 * @param array             $headers The request headers.
	 * @param string|null       $log_id  The log ID.
	 */
	private function log_api_request( string $method, string $url, $body = null, array $headers = array(), ?string $log_id = null ): void {
		$context = array(
			'method' => $method,
			'url'    => $url,
		);

		$safe_log = false !== Helpers::get_constant_value( 'PAGBANK_SAFE_REQUEST_LOG' );

		if ( null !== $body ) {
			$context['body'] = $safe_log && is_array( $body ) ? Wallets::mask_keys( $body ) : $body;
		}

		if ( ! empty( $headers ) ) {
			if ( $safe_log && isset( $headers['Authorization'] ) ) {
				$headers['Authorization'] = $this->mask_authorization_header( (string) $headers['Authorization'] );
			}

			$context['headers'] = $headers;
		}

		$this->log(
			'Request to PagBank: ' . self::describe_request( $method, $url ),
			$log_id,
			$context
		);
	}

	/**
	 * Mask an Authorization header value for logging.
	 *
	 * Most endpoints send the bare connect token, so anchoring on a
	 * `Bearer`/`Pub` prefix left the credential in cleartext in the logs.
	 *
	 * @param string $value The raw header value.
	 */
	private function mask_authorization_header( string $value ): string {
		if ( '' === trim( $value ) ) {
			return $value;
		}

		if ( preg_match( '/^(Bearer|Pub)\s+/i', $value, $matches ) ) {
			return $matches[1] . ' *****';
		}

		return '*****';
	}

	/**
	 * Log request error.
	 *
	 * @param WP_Error    $error  The request error.
	 * @param string|null $log_id The log ID.
	 */
	private function log_api_request_error( WP_Error $error, ?string $log_id = null ): void {
		$this->log(
			sprintf( 'No answer from PagBank to %s: %s', $this->last_request, $error->get_error_message() ),
			$log_id,
			array(
				'request'       => $this->last_request,
				'duration_ms'   => $this->last_duration,
				'error_code'    => $error->get_error_code(),
				'error_message' => $error->get_error_message(),
				'error_data'    => $error->get_error_data(),
			),
			'error'
		);
	}

	/**
	 * Log request ends.
	 *
	 * @param int         $response_code The response code.
	 * @param string      $response_body The response body.
	 * @param string|null $log_id        The log ID.
	 */
	private function log_api_response( int $response_code, string $response_body, ?string $log_id = null ): void {
		$is_success   = $response_code >= 200 && $response_code < 300;
		$level        = $is_success ? 'debug' : 'error';
		$decoded_body = json_decode( $response_body, true );

		if ( json_last_error() !== JSON_ERROR_NONE ) {
			$decoded_body = $response_body;
		}

		$this->log(
			sprintf( 'Answer from PagBank to %s: HTTP %d', $this->last_request, $response_code ),
			$log_id,
			array(
				'request'       => $this->last_request,
				'duration_ms'   => $this->last_duration,
				'response_code' => $response_code,
				'response_body' => null !== $decoded_body && json_last_error() === JSON_ERROR_NONE ? $decoded_body : $response_body,
			),
			$level
		);
	}

	/**
	 * Encode data.
	 *
	 * @param array $data The data to be encoded.
	 *
	 * @return string The encoded data.
	 */
	private function json_encode( array $data ): string {
		return wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * Request API.
	 *
	 * @param string $url  The request URL.
	 * @param array  $args The request args.
	 *
	 * @return array|WP_Error
	 */
	private function request( string $url, array $args = array() ) {
		$default_args = array(
			'timeout' => 15, // timeout in seconds.
		);
		$request_args = wp_parse_args( $args, $default_args );

		$started_at = microtime( true );
		$response   = wp_remote_request( $url, $request_args );

		$this->last_request  = self::describe_request( (string) ( $request_args['method'] ?? 'GET' ), $url );
		$this->last_duration = (int) round( ( microtime( true ) - $started_at ) * 1000 );

		return $response;
	}

	/**
	 * Method and path of a request. The query string may be long or carry credentials.
	 *
	 * @param string $method The request method.
	 * @param string $url    The request URL.
	 */
	private static function describe_request( string $method, string $url ): string {
		return $method . ' ' . wp_parse_url( $url, PHP_URL_PATH );
	}

	/**
	 * Check if a response code is success.
	 *
	 * @param int $response_code The response code.
	 * @return bool if it's a success response code.
	 */
	private function is_success_response_code( int $response_code ): bool {
		return 201 === $response_code || 200 === $response_code;
	}
}
