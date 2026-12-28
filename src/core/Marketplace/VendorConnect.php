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
	 * Nonce action, also sent as the OAuth state.
	 */
	public const NONCE_ACTION = 'pagbank_vendor_connect';

	/**
	 * Type of the message the callback posts to the dashboard.
	 */
	public const MESSAGE_TYPE = 'pagbank_vendor_connect';

	/**
	 * Transient prefix of the pending authorization, per user so vendors don't overwrite each other's.
	 */
	private const PENDING_TRANSIENT = 'pagbank_vendor_connect_';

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
	 * Register the AJAX endpoints; both need a logged-in vendor.
	 */
	public function register_hooks(): void {
		add_action( 'wp_ajax_' . self::URL_ACTION, array( $this, 'ajax_get_authorization_url' ) );
		add_action( 'wp_ajax_' . self::CALLBACK_ACTION, array( $this, 'ajax_callback' ) );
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
	 * Enqueue the button script, with its texts, since vendor dashboards are not admin pages.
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

		$config = array(
			'url'         => add_query_arg(
				array(
					'action' => self::URL_ACTION,
					'nonce'  => wp_create_nonce( self::NONCE_ACTION ),
				),
				admin_url( 'admin-ajax.php' )
			),
			'messageType' => self::MESSAGE_TYPE,
			'i18n'        => array(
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
	 * Finish the authorization in the popup and hand the result to the dashboard that opened it.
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

		$message = wp_json_encode( array( 'type' => self::MESSAGE_TYPE ) + $result, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		$origin  = wp_json_encode( self::get_home_origin() );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Both values are JSON encoded for a script context.
		echo '<script>if (window.opener) { window.opener.postMessage(' . $message . ', ' . $origin . '); } window.close();</script>';
		wp_die();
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

	/**
	 * Origin of the site's front end, where vendor dashboards live, for postMessage.
	 */
	private static function get_home_origin(): string {
		$url    = wp_parse_url( home_url() );
		$origin = ( $url['scheme'] ?? 'https' ) . '://' . ( $url['host'] ?? '' );

		return isset( $url['port'] ) ? $origin . ':' . $url['port'] : $origin;
	}
}
