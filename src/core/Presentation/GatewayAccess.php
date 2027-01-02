<?php
/**
 * Restricts the plugin's payment methods to administrators or to people with an access link.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class GatewayAccess.
 */
class GatewayAccess {

	public const EVERYONE = 'everyone';
	public const ADMINS   = 'admins';
	public const LINK     = 'link';

	/**
	 * Query argument of the access links.
	 */
	public const QUERY_ARG = 'pagbank_access';

	private const COOKIE        = 'pagbank_access';
	private const OPTION        = 'woocommerce_pagbank_access_links';
	private const TOKEN_PATTERN = '/^[a-f0-9]{32}$/D';
	private const DAY           = 86400;

	/**
	 * Tokens kept in the cookie, so opening many links cannot outgrow the header limit.
	 */
	private const MAX_COOKIE_TOKENS = 20;

	/**
	 * Instance.
	 */
	private static ?GatewayAccess $instance = null;

	/**
	 * Get instance.
	 */
	public static function get_instance(): GatewayAccess {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_filter( 'woocommerce_available_payment_gateways', array( $this, 'filter_available_gateways' ), 20 );
		// Before redirect_canonical(), which could drop the token.
		add_action( 'template_redirect', array( $this, 'maybe_open_link' ), 1 );
	}

	/**
	 * Settings field shared by every gateway.
	 */
	public static function get_form_field(): array {
		return array(
			'title'       => __( 'Who can use it', 'pagbank-for-woocommerce' ),
			'type'        => 'select',
			'description' => __( 'Who sees this payment method at checkout.', 'pagbank-for-woocommerce' ),
			'default'     => self::EVERYONE,
			'options'     => array(
				self::EVERYONE => __( 'Everyone', 'pagbank-for-woocommerce' ),
				self::ADMINS   => __( 'Administrators only (testing)', 'pagbank-for-woocommerce' ),
				self::LINK     => __( 'People with an access link', 'pagbank-for-woocommerce' ),
			),
			'desc_tip'    => true,
		);
	}

	/**
	 * Remove the PagBank methods the current visitor may not use.
	 *
	 * @param mixed $gateways Available gateways.
	 *
	 * @return mixed
	 */
	public function filter_available_gateways( $gateways = array() ) {
		if ( ! is_array( $gateways ) ) {
			return $gateways;
		}

		$is_admin = current_user_can( 'manage_woocommerce' );
		$tokens   = self::get_visitor_tokens();
		$links    = self::get_links();

		foreach ( PaymentGateways::get_gateway_ids() as $id ) {
			if ( ! isset( $gateways[ $id ] ) ) {
				continue;
			}

			$access = (string) $gateways[ $id ]->get_option( 'access', self::EVERYONE );

			if ( ! self::is_allowed( $id, $access, $is_admin, $tokens, $links, time() ) ) {
				unset( $gateways[ $id ] );
			}
		}

		return $gateways;
	}

	/**
	 * Whether a visitor may use a gateway.
	 *
	 * @param string        $gateway_id Gateway ID.
	 * @param string        $access     Access setting of the gateway.
	 * @param bool          $is_admin   Whether the visitor manages the store.
	 * @param array<string> $tokens     Tokens the visitor holds.
	 * @param array<array>  $links      Existing links.
	 * @param int           $now        Current timestamp.
	 */
	public static function is_allowed( string $gateway_id, string $access, bool $is_admin, array $tokens, array $links, int $now ): bool {
		if ( self::ADMINS !== $access && self::LINK !== $access ) {
			return true;
		}

		if ( $is_admin ) {
			return true;
		}

		if ( self::ADMINS === $access ) {
			return false;
		}

		foreach ( self::find_active_links( $tokens, $links, $now ) as $link ) {
			if ( in_array( $gateway_id, $link['gateways'], true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Links the tokens open, leaving out expired ones.
	 *
	 * @param array<string> $tokens Tokens.
	 * @param array<array>  $links  Existing links.
	 * @param int           $now    Current timestamp.
	 *
	 * @return array<array>
	 */
	private static function find_active_links( array $tokens, array $links, int $now ): array {
		return array_values(
			array_filter(
				$links,
				static function ( array $link ) use ( $tokens, $now ): bool {
					return in_array( $link['token'], $tokens, true ) && ( null === $link['expires_at'] || $link['expires_at'] > $now );
				}
			)
		);
	}

	/**
	 * Store the token of an access link in a cookie and reload the page without it.
	 */
	public function maybe_open_link(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public link; the token itself is the credential.
		$token = isset( $_GET[ self::QUERY_ARG ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::QUERY_ARG ] ) ) : '';

		if ( '' === $token ) {
			return;
		}

		nocache_headers();

		$links = self::get_links();
		$now   = time();

		if ( ! self::find_active_links( array( $token ), $links, $now ) ) {
			wp_die(
				esc_html__( 'This link has expired or is no longer valid. Ask the store for a new one.', 'pagbank-for-woocommerce' ),
				esc_html__( 'Invalid link', 'pagbank-for-woocommerce' ),
				array(
					'response'  => 410,
					'link_url'  => esc_url( home_url( '/' ) ),
					'link_text' => esc_html__( 'Go to the store', 'pagbank-for-woocommerce' ),
				)
			);
		}

		$active = self::find_active_links( array_merge( self::get_visitor_tokens(), array( $token ) ), $links, $now );
		$tokens = array_diff( array_column( $active, 'token' ), array( $token ) );
		$tokens = array_slice( array_merge( array( $token ), $tokens ), 0, self::MAX_COOKIE_TOKENS );

		setcookie(
			self::COOKIE,
			implode( '.', $tokens ),
			array(
				'expires'  => self::get_cookie_expiration( $active, $now ),
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => (string) COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);

		wp_safe_redirect( remove_query_arg( self::QUERY_ARG ) );
		exit;
	}

	/**
	 * When the cookie expires. Every request checks the links again, so it never outlives them.
	 *
	 * @param array<array> $links Active links of the visitor.
	 * @param int          $now   Current timestamp.
	 */
	public static function get_cookie_expiration( array $links, int $now ): int {
		$expirations = array_column( $links, 'expires_at' );

		return in_array( null, $expirations, true ) || ! $expirations ? $now + 365 * self::DAY : max( $expirations );
	}

	/**
	 * Expiration timestamp for a validity in days.
	 *
	 * @param int $days Days, 0 for no expiration.
	 * @param int $now  Current timestamp.
	 */
	public static function get_expiration( int $days, int $now ): ?int {
		return $days > 0 ? $now + $days * self::DAY : null;
	}

	/**
	 * Tokens in the visitor's cookie.
	 *
	 * @return array<string>
	 */
	private static function get_visitor_tokens(): array {
		return self::parse_cookie( isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '' );
	}

	/**
	 * Read the tokens of a cookie value.
	 *
	 * @param mixed $value Cookie value.
	 *
	 * @return array<string>
	 */
	public static function parse_cookie( $value ): array {
		if ( ! is_string( $value ) ) {
			return array();
		}

		return array_values( array_unique( (array) preg_grep( self::TOKEN_PATTERN, explode( '.', $value ) ) ) );
	}

	/**
	 * Get every link, newest first.
	 *
	 * @return array<array>
	 */
	public static function get_links(): array {
		$links = get_option( self::OPTION, array() );

		return is_array( $links ) ? array_values( $links ) : array();
	}

	/**
	 * Save the links.
	 *
	 * @param array<array> $links Links.
	 */
	public static function save_links( array $links ): void {
		update_option( self::OPTION, array_values( $links ) );
	}

	/**
	 * Public URL of a link.
	 *
	 * @param array $link Link.
	 */
	public static function get_url( array $link ): string {
		return add_query_arg( self::QUERY_ARG, $link['token'], home_url( '/' ) );
	}
}
