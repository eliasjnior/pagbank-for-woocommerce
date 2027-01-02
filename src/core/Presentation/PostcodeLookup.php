<?php
/**
 * Address lookup by postal code (CEP), for the checkouts and My Account.
 *
 * The store asks the services, not the browser of the customer: they receive the
 * postal code and nothing about who typed it, ad blockers do not stop it, and an
 * answer serves every customer. The endpoint only takes eight digits and only
 * talks to the two services below, so it is of no use as a proxy.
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
 * Class PostcodeLookup.
 */
class PostcodeLookup {

	/**
	 * The services, in the order they are asked. ViaCEP comes first because
	 * BrasilAPI has answered with an address for postal codes that do not exist.
	 */
	public const SERVICES = array(
		'viacep'    => 'https://viacep.com.br/ws/%s/json/',
		'brasilapi' => 'https://brasilapi.com.br/api/cep/v1/%s',
	);

	/**
	 * Seconds to wait for each service.
	 */
	private const TIMEOUT = 3;

	/**
	 * Lookups per minute that reach the services, for the whole store. Keeps a
	 * script from using it to crawl them, which they answer by blocking the store.
	 */
	private const LIMIT_PER_MINUTE = 60;

	private const CACHE_PREFIX = 'pagbank_cep_';
	private const CACHE_MISS   = 'unknown';

	/**
	 * Instance.
	 */
	private static ?PostcodeLookup $instance = null;

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'admin_init', array( $this, 'add_privacy_policy_content' ) );
	}

	/**
	 * Get instance.
	 */
	public static function get_instance(): PostcodeLookup {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * What the browser needs to look an address up, or null when it must not.
	 *
	 * @return array{url:string,nonce:string}|null
	 */
	public static function script_config(): ?array {
		if ( LegacyCheckoutFields::PROVIDED_BY_PAGBANK !== LegacyCheckoutFields::resolve_lookup_provider( LegacyCheckoutFields::plugin_state() ) ) {
			return null;
		}

		return array(
			'url'   => esc_url_raw( rest_url( 'pagbank/v1/cep/' ) ),
			'nonce' => wp_create_nonce( 'wp_rest' ),
		);
	}

	/**
	 * Enqueue the styles of the lookup and get what its script needs, or null without it.
	 *
	 * @return array{url:string,nonce:string,hide_address:bool,hint:string,loading:string}|null
	 */
	public static function enqueue(): ?array {
		$config = self::script_config();

		if ( null === $config ) {
			return null;
		}

		$path = plugin_dir_path( PAGBANK_WOOCOMMERCE_FILE_PATH ) . 'dist/styles/public/address-lookup.css';

		wp_enqueue_style(
			'pagbank-address-lookup',
			plugins_url( 'dist/styles/public/address-lookup.css', PAGBANK_WOOCOMMERCE_FILE_PATH ),
			array(),
			PAGBANK_WOOCOMMERCE_VERSION . ( file_exists( $path ) ? '.' . filemtime( $path ) : '' )
		);

		return $config + array(
			'hide_address' => CheckoutFieldsSettings::get()['address_after_postcode'],
			'hint'         => __( 'Type the CEP and we fill in the address for you.', 'pagbank-for-woocommerce' ),
			'loading'      => __( 'Looking up the address...', 'pagbank-for-woocommerce' ),
		);
	}

	/**
	 * Register the endpoint, only while the store uses it.
	 */
	public function register_routes(): void {
		if ( null === self::script_config() ) {
			return;
		}

		register_rest_route(
			'pagbank/v1',
			'/cep/(?P<cep>\d{8})',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_address' ),
				'permission_callback' => array( $this, 'permission_check' ),
			)
		);
	}

	/**
	 * Only the pages of this store ask, customers without an account included.
	 *
	 * @param WP_REST_Request $request Request object.
	 *
	 * @return bool|WP_Error
	 */
	public function permission_check( WP_REST_Request $request ) {
		if ( wp_verify_nonce( (string) $request->get_header( 'X-WP-Nonce' ), 'wp_rest' ) ) {
			return true;
		}

		return new WP_Error( 'rest_forbidden', __( 'You are not allowed to access this resource.', 'pagbank-for-woocommerce' ), array( 'status' => 403 ) );
	}

	/**
	 * Answer with the address: 404 when no service knows the postal code, 503
	 * when they could not be asked.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	public function get_address( WP_REST_Request $request ): WP_REST_Response {
		$cep    = (string) $request->get_param( 'cep' );
		$cached = get_transient( self::CACHE_PREFIX . $cep );

		if ( false === $cached ) {
			if ( ! self::take_slot() ) {
				return new WP_REST_Response( null, 429 );
			}

			$cached = self::lookup( $cep );

			if ( null === $cached ) {
				return new WP_REST_Response( null, 503 );
			}

			set_transient( self::CACHE_PREFIX . $cep, $cached, self::CACHE_MISS === $cached ? HOUR_IN_SECONDS : DAY_IN_SECONDS );
		}

		return is_array( $cached ) ? new WP_REST_Response( $cached, 200 ) : new WP_REST_Response( null, 404 );
	}

	/**
	 * Ask each service until one knows the postal code.
	 *
	 * @param string $cep Eight digits.
	 *
	 * @return array<string,string>|string|null The address, CACHE_MISS when every
	 *                                          service says it does not exist, or
	 *                                          null when one of them failed.
	 */
	public static function lookup( string $cep ) {
		$has_failed = false;

		foreach ( self::SERVICES as $service => $url ) {
			$response = wp_remote_get(
				sprintf( $url, $cep ),
				array(
					'timeout'             => self::TIMEOUT,
					'redirection'         => 0,
					'limit_response_size' => 10 * KB_IN_BYTES,
					// WordPress would send the address of the store.
					'user-agent'          => 'PagBank for WooCommerce',
				)
			);

			$status  = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$address = self::parse( $service, $status, is_wp_error( $response ) ? '' : wp_remote_retrieve_body( $response ) );

			if ( is_array( $address ) ) {
				return $address;
			}

			$has_failed = $has_failed || null === $address;
		}

		return $has_failed ? null : self::CACHE_MISS;
	}

	/**
	 * Read the answer of a service.
	 *
	 * @param string $service One of the SERVICES.
	 * @param int    $status  HTTP status, 0 without an answer.
	 * @param string $body    Response body.
	 *
	 * @return array<string,string>|string|null The address, CACHE_MISS when the
	 *                                          postal code does not exist, or null
	 *                                          when the service failed.
	 */
	public static function parse( string $service, int $status, string $body ) {
		if ( 'brasilapi' === $service && 404 === $status ) {
			return self::CACHE_MISS;
		}

		$data = 200 === $status ? json_decode( $body, true ) : null;

		if ( ! is_array( $data ) ) {
			return null;
		}

		if ( ! empty( $data['erro'] ) ) {
			return self::CACHE_MISS;
		}

		$keys = 'viacep' === $service
			? array( 'logradouro', 'bairro', 'localidade', 'uf' )
			: array( 'street', 'neighborhood', 'city', 'state' );

		$address = array();

		foreach ( array( 'address_1', 'neighborhood', 'city', 'state' ) as $position => $field ) {
			$value             = $data[ $keys[ $position ] ] ?? '';
			$address[ $field ] = is_string( $value ) ? sanitize_text_field( $value ) : '';
		}

		// A postal code of a whole city has no street, but always these two.
		return '' !== $address['city'] && preg_match( '/^[A-Z]{2}$/', $address['state'] ) ? $address : null;
	}

	/**
	 * Count a lookup of this minute.
	 *
	 * @return bool Whether it may go on.
	 */
	private static function take_slot(): bool {
		$key  = self::CACHE_PREFIX . 'minute_' . ( (int) floor( time() / MINUTE_IN_SECONDS ) % 10 );
		$used = (int) get_transient( $key );

		if ( $used >= self::LIMIT_PER_MINUTE ) {
			return false;
		}

		set_transient( $key, $used + 1, 2 * MINUTE_IN_SECONDS );

		return true;
	}

	/**
	 * Suggest a text for the privacy policy of the store.
	 */
	public function add_privacy_policy_content(): void {
		wp_add_privacy_policy_content(
			'PagBank for WooCommerce',
			'<p class="privacy-policy-tutorial">' . esc_html__( 'Only needed if the address lookup by postal code is on, in WooCommerce > Settings > PagBank.', 'pagbank-for-woocommerce' ) . '</p>'
			. '<p>' . esc_html__( 'When you type a postal code, our server asks ViaCEP and, if needed, BrasilAPI for the street, neighborhood, city and state.', 'pagbank-for-woocommerce' )
			. ' ' . esc_html__( 'They receive only the postal code, without anything that identifies you.', 'pagbank-for-woocommerce' ) . '</p>'
		);
	}
}
