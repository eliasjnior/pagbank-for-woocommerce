<?php
/**
 * Keeps the answers of the plugin out of page caches.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_REST_Request;

/**
 * Class CacheControl.
 *
 * LiteSpeed Cache keeps the REST answers given to guests for 7 days by default, and the page of a Pix would never tell
 * that it was paid.
 */
class CacheControl {

	/**
	 * Instance.
	 */
	private static ?CacheControl $instance = null;

	/**
	 * Get instance.
	 */
	public static function get_instance(): CacheControl {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Initialize hooks.
	 */
	public function __construct() {
		add_filter( 'rest_pre_dispatch', array( $this, 'handle_rest_request' ), 10, 3 );
		add_action( 'woocommerce_api_request', array( $this, 'handle_wc_api_request' ) );
	}

	/**
	 * Leave the REST routes of the plugin out of the caches.
	 *
	 * @param mixed $result  Answer of an earlier filter.
	 * @param mixed $server  REST server.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function handle_rest_request( $result = null, $server = null, $request = null ) {
		if ( $request instanceof WP_REST_Request && str_starts_with( $request->get_route(), '/pagbank/v1/' ) && Helpers::get_constant_value( 'REST_REQUEST', false ) ) {
			self::prevent();
		}

		return $result;
	}

	/**
	 * Leave the installments, the 3DS session and the webhook out of the caches. WooCommerce only sends the headers.
	 *
	 * @param mixed $endpoint Name of the endpoint.
	 */
	public function handle_wc_api_request( $endpoint = '' ): void {
		if ( is_string( $endpoint ) && str_starts_with( $endpoint, 'pagbank_' ) ) {
			self::prevent();
		}
	}

	/**
	 * Tell caches not to keep this answer: the constant is for the cache plugins, the headers for servers and CDNs.
	 */
	private static function prevent(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		if ( ! headers_sent() ) {
			nocache_headers();
		}
	}
}
