<?php
/**
 * Plugin Name: PagBank mock (development only)
 * Description: Sends every PagBank request of this site to the mock in dev/pagbank-mock. Remove it with `pnpm pagbank sandbox`.
 *
 * Loaded by `pnpm pagbank mock` from wp-content/mu-plugins. The plugin itself knows nothing about it.
 *
 * @package PagBank_WooCommerce
 */

namespace PagBank_WooCommerce_Dev;

if ( ! defined( 'ABSPATH' ) || 'development' !== wp_get_environment_type() ) {
	return;
}

/**
 * Diverts the traffic to the mock: PHP requests, the OAuth popup and the browser SDK.
 */
class PagBank_Mock {

	private const HOSTS = '/(^|\.)(pagseguro\.com|pagseguro\.com\.br|pagseguro\.uol\.com\.br|pagbank\.com\.br)$/i';

	/**
	 * The postal code services, with the prefix of each one in the mock.
	 */
	private const POSTCODE_HOSTS = array(
		'viacep.com.br'    => '/viacep',
		'brasilapi.com.br' => '/brasilapi',
	);

	/**
	 * Mock address inside the Compose network.
	 */
	private string $internal_url;

	/**
	 * Mock address for the browser.
	 */
	private string $public_url;

	/**
	 * Registers the hooks.
	 */
	public function __construct() {
		$this->internal_url = untrailingslashit( getenv( 'PAGBANK_MOCK_INTERNAL_URL' ) ?: 'http://pagbank-mock:8080' );
		$this->public_url   = untrailingslashit( getenv( 'PAGBANK_MOCK_PUBLIC_URL' ) ?: 'http://localhost:8082' );

		// Last, so no other filter can put a PagBank request back on its way.
		add_filter( 'pre_http_request', array( $this, 'divert_request' ), PHP_INT_MAX, 3 );
		add_filter( 'wp_redirect', array( $this, 'rewrite_connect_url' ), PHP_INT_MAX );
		add_filter( 'script_loader_tag', array( $this, 'divert_browser_sdk' ), 10, 3 );
		add_action( 'init', array( $this, 'rewrite_api_output' ), 0 );
		add_action( 'admin_bar_menu', array( $this, 'add_badge' ), 100 );
	}

	/**
	 * Answers PagBank and postal code requests from the mock, or fails them: they never leave the machine.
	 *
	 * @param mixed  $response Response of an earlier filter.
	 * @param array  $args     Request arguments.
	 * @param string $url      Request URL.
	 */
	public function divert_request( $response, $args, $url ) {
		$parts = wp_parse_url( $url );
		$host  = $parts['host'] ?? '';

		$prefix = self::POSTCODE_HOSTS[ strtolower( $host ) ] ?? ( str_starts_with( $host, 'connect.' ) ? '/connect' : '' );

		if ( ! preg_match( self::HOSTS, $host ) && ! isset( self::POSTCODE_HOSTS[ strtolower( $host ) ] ) ) {
			return $response;
		}

		$target = $this->internal_url . $prefix . ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );

		return wp_remote_request( $target, $args );
	}

	/**
	 * Points the authorization page at the mock, in plain and in JSON-escaped URLs.
	 *
	 * @param string $content Text with the URL.
	 */
	public function rewrite_connect_url( $content ) {
		return preg_replace_callback(
			'#https:(\\\\?/){2}connect\.(sandbox\.)?pagseguro\.uol\.com\.br#',
			function ( array $matches ): string {
				$url = $this->public_url . '/connect';

				return '\\/' === $matches[1] ? str_replace( '/', '\\/', $url ) : $url;
			},
			(string) $content
		);
	}

	/**
	 * The browser opens the authorization URL that an AJAX or REST answer carries.
	 */
	public function rewrite_api_output(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only tells which kind of request this is.
		if ( wp_doing_ajax() || isset( $_GET['wc-ajax'] ) || str_contains( $_SERVER['REQUEST_URI'] ?? '', '/' . rest_get_url_prefix() . '/' ) ) {
			ob_start( array( $this, 'rewrite_connect_url' ) );
		}
	}

	/**
	 * Keeps PagBank's own SDK and sends only its 3DS requests to the mock.
	 *
	 * @param string $tag    Script tag.
	 * @param string $handle Script handle.
	 * @param string $src    Script URL.
	 */
	public function divert_browser_sdk( $tag, $handle, $src ) {
		if ( ! str_contains( (string) $src, 'pagseguro.min.js' ) ) {
			return $tag;
		}

		$script = sprintf(
			'(()=>{const f=window.fetch;window.fetch=(r,i)=>typeof r==="string"?f(r.replace(/^https:\/\/([a-z-]+\.)*sdk\.pagseguro\.com/,%s),i):f(r,i)})();',
			wp_json_encode( $this->public_url )
		);

		return wp_get_inline_script_tag( $script ) . $tag;
	}

	/**
	 * Shows that the site is on the mock, with a link to its dashboard.
	 *
	 * @param \WP_Admin_Bar $admin_bar Admin bar.
	 */
	public function add_badge( $admin_bar ): void {
		$admin_bar->add_node(
			array(
				'id'    => 'pagbank-mock',
				'title' => 'PagBank: mock',
				'href'  => $this->public_url,
				'meta'  => array( 'target' => '_blank' ),
			)
		);
	}
}

new PagBank_Mock();
