<?php
/**
 * Vendor account id captured through a PagBank login.
 *
 * @package PagBank_WooCommerce\Marketplace
 */

namespace PagBank_WooCommerce\Marketplace;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use PagBank_WooCommerce\Presentation\Api;
use PagBank_WooCommerce\Presentation\Connect;

/**
 * Fills a vendor's account id from a PagBank login instead of a copied identifier.
 *
 * The vendor authorizes the store's application only so PagBank tells which account they
 * logged in to: the token is revoked at once and only the account id is kept.
 */
class VendorConnect {

	/**
	 * AJAX action returning the authorization URL.
	 */
	public const URL_ACTION = 'pagbank_vendor_connect_url';

	/**
	 * AJAX action PagBank redirects the vendor back to.
	 */
	public const CALLBACK_ACTION = 'pagbank_vendor_connect_callback';

	/**
	 * AJAX action the dashboard polls for the result.
	 */
	public const STATUS_ACTION = 'pagbank_vendor_connect_status';

	/**
	 * Nonce action, also sent as the OAuth state.
	 */
	public const NONCE_ACTION = 'pagbank_vendor_connect';

	/**
	 * Transient prefix of the pending authorization, per user so vendors don't overwrite each other's.
	 */
	private const PENDING_TRANSIENT = 'pagbank_vendor_connect_';

	/**
	 * Transient prefix of the finished authorization, until the dashboard reads it.
	 */
	private const RESULT_TRANSIENT = 'pagbank_vendor_connect_result_';

	/**
	 * Script handle.
	 */
	private const SCRIPT_HANDLE = 'pagbank-vendor-connect';

	/**
	 * Marketplace whose vendors connect.
	 */
	private MarketplaceIntegration $integration;

	/**
	 * Constructor.
	 *
	 * @param MarketplaceIntegration $integration Marketplace whose vendors connect.
	 */
	public function __construct( MarketplaceIntegration $integration ) {
		$this->integration = $integration;
	}

	/**
	 * Register the AJAX endpoints; all need a logged-in vendor.
	 */
	public function register_hooks(): void {
		add_action( 'wp_ajax_' . self::URL_ACTION, array( $this, 'ajax_get_authorization_url' ) );
		add_action( 'wp_ajax_' . self::CALLBACK_ACTION, array( $this, 'ajax_callback' ) );
		add_action( 'wp_ajax_' . self::STATUS_ACTION, array( $this, 'ajax_get_status' ) );
	}

	/**
	 * Environment the splittable gateways charge in: vendor accounts differ between sandbox and production.
	 */
	public static function get_environment(): string {
		$fallback = '';

		foreach ( MarketplaceIntegration::SPLIT_GATEWAYS as $gateway_id ) {
			$settings = get_option( 'woocommerce_' . $gateway_id . '_settings', array() );

			if ( ! is_array( $settings ) ) {
				continue;
			}

			$environment = 'production' === ( $settings['environment'] ?? '' ) ? 'production' : 'sandbox';

			if ( 'yes' === ( $settings['enabled'] ?? '' ) ) {
				return $environment;
			}

			$fallback = '' === $fallback ? $environment : $fallback;
		}

		return '' === $fallback ? 'sandbox' : $fallback;
	}

	/**
	 * URL PagBank sends the vendor back to; the token request must repeat it exactly.
	 */
	public static function get_callback_url(): string {
		return add_query_arg( 'action', self::CALLBACK_ACTION, admin_url( 'admin-ajax.php' ) );
	}

	/**
	 * Application the store connected with in the environment, or '' when it is not connected.
	 *
	 * @param string $environment Environment.
	 */
	public function get_application_id( string $environment ): string {
		$data = ( new Connect( $environment ) )->get_data();

		return is_array( $data ) ? (string) ( $data['application_id'] ?? '' ) : '';
	}

	/**
	 * Whether the button is offered: to a vendor on their own settings, on a connected store.
	 *
	 * Staff and administrators editing a vendor would capture their own login, not the vendor's.
	 *
	 * @param int $vendor_id Vendor whose settings are shown.
	 */
	public function is_available( int $vendor_id ): bool {
		return $vendor_id > 0
			&& get_current_user_id() === $vendor_id
			&& $this->integration->is_vendor( $vendor_id )
			&& '' !== $this->get_application_id( self::get_environment() );
	}

	/**
	 * Enqueue the style of the card, which also lays out Dokan's payment settings when there is no card.
	 */
	public function enqueue_style(): void {
		$style_path = plugin_dir_path( PAGBANK_WOOCOMMERCE_FILE_PATH ) . 'dist/styles/public/vendor-connect.css';

		wp_enqueue_style(
			self::SCRIPT_HANDLE,
			plugins_url( 'dist/styles/public/vendor-connect.css', PAGBANK_WOOCOMMERCE_FILE_PATH ),
			array(),
			PAGBANK_WOOCOMMERCE_VERSION . ( file_exists( $style_path ) ? '.' . filemtime( $style_path ) : '' )
		);
	}

	/**
	 * Enqueue the card script and style, with its texts, since vendor dashboards are not admin pages.
	 */
	public function enqueue_script(): void {
		$script_path    = plugin_dir_path( PAGBANK_WOOCOMMERCE_FILE_PATH ) . 'dist/public/vendor-connect.js';
		$script_version = PAGBANK_WOOCOMMERCE_VERSION . ( file_exists( $script_path ) ? '.' . filemtime( $script_path ) : '' );

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			plugins_url( 'dist/public/vendor-connect.js', PAGBANK_WOOCOMMERCE_FILE_PATH ),
			array(),
			$script_version,
			true
		);

		wp_scripts()->add_data( self::SCRIPT_HANDLE, 'pagbank_script', true );

		$this->enqueue_style();

		$nonce  = wp_create_nonce( self::NONCE_ACTION );
		$config = array(
			'url'       => add_query_arg(
				array(
					'action' => self::URL_ACTION,
					'nonce'  => $nonce,
				),
				admin_url( 'admin-ajax.php' )
			),
			'statusUrl' => add_query_arg(
				array(
					'action' => self::STATUS_ACTION,
					'nonce'  => $nonce,
				),
				admin_url( 'admin-ajax.php' )
			),
			'i18n'      => array(
				'connecting'   => __( 'Waiting for the PagBank login…', 'pagbank-for-woocommerce' ),
				'connected'    => __( 'PagBank account connected.', 'pagbank-for-woocommerce' ),
				'error'        => __( 'Could not get your PagBank account. Try again or type the identifier.', 'pagbank-for-woocommerce' ),
				'popupBlocked' => __( 'Allow pop-ups for this site to log in to PagBank.', 'pagbank-for-woocommerce' ),
			),
		);

		wp_add_inline_script( self::SCRIPT_HANDLE, 'window.PagBankVendorConnectConfig = ' . wp_json_encode( $config ) . ';', 'before' );
	}

	/**
	 * Start an authorization: keep the PKCE verifier for the callback and return PagBank's URL.
	 */
	public function ajax_get_authorization_url(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		$user_id        = get_current_user_id();
		$environment    = self::get_environment();
		$application_id = $this->get_application_id( $environment );

		if ( ! $this->integration->is_vendor( $user_id ) || '' === $application_id ) {
			wp_send_json_error( null, 403 );
		}

		$api  = $this->api( $environment );
		$pkce = $api->generate_code_challenge();

		delete_transient( self::RESULT_TRANSIENT . $user_id );

		set_transient(
			self::PENDING_TRANSIENT . $user_id,
			array(
				'code_verifier'  => $pkce['code_verifier'],
				'application_id' => $application_id,
				'environment'    => $environment,
			),
			15 * MINUTE_IN_SECONDS
		);

		wp_send_json_success(
			array(
				'url' => $api->get_vendor_authorization_url( self::get_callback_url(), $application_id, wp_create_nonce( self::NONCE_ACTION ), $pkce['code_challenge'] ),
			)
		);
	}

	/**
	 * Finish the authorization in the popup and keep the result for the dashboard.
	 *
	 * PagBank's login page cuts the popup off from its opener (Cross-Origin-Opener-Policy), so the
	 * result cannot be posted back: the dashboard polls for it instead.
	 */
	public function ajax_callback(): void {
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';

		if ( ! wp_verify_nonce( $state, self::NONCE_ACTION ) ) {
			wp_die( esc_html__( 'Invalid nonce.', 'pagbank-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		$user_id = get_current_user_id();
		$pending = get_transient( self::PENDING_TRANSIENT . $user_id );

		delete_transient( self::PENDING_TRANSIENT . $user_id );

		$result = $this->complete_authorization(
			$user_id,
			is_array( $pending ) ? $pending : null,
			isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '',
			isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : ''
		);

		$this->keep_result( $user_id, $result );

		$message = $result['success']
			? __( 'PagBank account connected. You can close this window.', 'pagbank-for-woocommerce' )
			: $result['error'];

		wp_die(
			'<p>' . esc_html( $message ) . '</p><script>window.close();</script>',
			esc_html__( 'PagBank', 'pagbank-for-woocommerce' ),
			array( 'response' => 200 )
		);
	}

	/**
	 * Hand the dashboard the finished authorization once, or tell it to keep waiting.
	 */
	public function ajax_get_status(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		wp_send_json_success( $this->take_result( get_current_user_id() ) );
	}

	/**
	 * Store the result of the user's authorization until the dashboard collects it.
	 *
	 * @param int   $user_id Logged-in user.
	 * @param array $result  Result of complete_authorization().
	 */
	public function keep_result( int $user_id, array $result ): void {
		set_transient( self::RESULT_TRANSIENT . $user_id, $result, 10 * MINUTE_IN_SECONDS );
	}

	/**
	 * Return the user's finished authorization once, or `pending` while there is none.
	 *
	 * @param int $user_id Logged-in user.
	 */
	public function take_result( int $user_id ): array {
		$result = get_transient( self::RESULT_TRANSIENT . $user_id );

		if ( ! is_array( $result ) ) {
			return array( 'pending' => true );
		}

		delete_transient( self::RESULT_TRANSIENT . $user_id );

		return $result;
	}

	/**
	 * Save the account id PagBank reports for the code, for the vendor who started the authorization.
	 *
	 * @param int        $user_id Logged-in user.
	 * @param array|null $pending Authorization started by the user, or null when it expired.
	 * @param string     $code    Authorization code.
	 * @param string     $error   OAuth error PagBank returned instead of a code.
	 *
	 * @return array{success: bool, account_id?: string, error?: string}
	 */
	public function complete_authorization( int $user_id, ?array $pending, string $code, string $error ): array {
		if ( 'access_denied' === $error ) {
			return $this->failure( __( 'The PagBank login was cancelled.', 'pagbank-for-woocommerce' ) );
		}

		if ( '' !== $error || '' === $code || null === $pending || ! $this->integration->is_vendor( $user_id ) ) {
			return $this->failure( __( 'Could not get your PagBank account. Try again or type the identifier.', 'pagbank-for-woocommerce' ) );
		}

		$account_id = $this->api( (string) ( $pending['environment'] ?? 'sandbox' ) )->get_vendor_account_id_from_oauth_code(
			self::get_callback_url(),
			$code,
			(string) ( $pending['code_verifier'] ?? '' ),
			(string) ( $pending['application_id'] ?? '' )
		);

		if ( is_wp_error( $account_id ) || ! $this->integration->save_vendor_account_id( $user_id, $account_id ) ) {
			return $this->failure( __( 'Could not get your PagBank account. Try again or type the identifier.', 'pagbank-for-woocommerce' ) );
		}

		return array(
			'success'    => true,
			'account_id' => $this->integration->get_vendor_account_id( $user_id ),
		);
	}

	/**
	 * API client for the environment.
	 *
	 * @param string $environment Environment.
	 */
	protected function api( string $environment ): Api {
		return new Api( $environment );
	}

	/**
	 * Failed authorization result.
	 *
	 * @param string $message Message for the vendor.
	 *
	 * @return array{success: bool, error: string}
	 */
	private function failure( string $message ): array {
		return array(
			'success' => false,
			'error'   => $message,
		);
	}
}
