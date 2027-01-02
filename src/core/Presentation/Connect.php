<?php
/**
 * The Connect class is responsible for saving and retrieving the Connect data from the database.
 * If the expiration date is past, the data is considered invalid.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use DateTimeImmutable;
use Exception;
use WP_Error;

/**
 * Class Connect.
 */
class Connect {

	/**
	 * The default sandbox application ID.
	 *
	 * @var string
	 */
	private const DEFAULT_SANDBOX_APPLICATION_ID = 'fa1553af-5f0c-4ff2-92c3-a0dd8984b6a1';

	/**
	 * The environment.
	 *
	 * @var string production or sandbox.
	 */
	private string $environment;

	/**
	 * Whether this request is refreshing a token: MySQL grants a lock again to the connection that holds it.
	 */
	private static bool $is_refreshing = false;

	/**
	 * The connect data key.
	 *
	 * @param string $environment The environment.
	 */
	public function __construct( string $environment ) {
		$this->environment = $environment === 'production' ? 'production' : 'sandbox';
	}

	/**
	 * Get connect applications.
	 *
	 * @param string|null $environment The environment.
	 */
	public static function get_connect_applications( ?string $environment = null ): array {
		// phpcs:disable Generic.Files.LineLength -- Access tokens are encoded strings that can't be split.
		$applications = array(
			'fa1553af-5f0c-4ff2-92c3-a0dd8984b6a1' => array(
				'id'           => 'fa1553af-5f0c-4ff2-92c3-a0dd8984b6a1',
				'title'        => 'Aplicação de demonstração',
				'app_name'     => 'WOOCOMMERCE–SANDBOX',
				'access_token' => 'qmoSqvkWfyOeT18k7K/6PZgkeNFiS9xxFK+pWlZWYbV4BqqqVCjCDgq3Gp86iyji8sSYc/pNDK5EQUAYfmUMBlNM5hJm9w6sHXXY4XsQAPnO0qbjYyx1CrudhLQTdePwIhPLvuRhLovUzAsN5gPZCMpon8D2Bt/5Jh57fvHdfBRpKthxMPZub785cAXx9SiOfRJ3SAN2SdHJg94XuSaa+9GQD6mPoQZpLpC/XfW5Ub4bZy2IiHUcHysMCUnfY3W9zXBphPLb7NAWDDhKP9ULFkEYgi+bZIDs+5ZTZdAf5eGAbEO9uCdghZoEMI1vWyFn+H3x0MoGvtqCItFqD+CsGA==',
				'environment'  => 'sandbox',
			),
			'31241905-5426-4f88-a140-4416a2cab404' => array(
				'id'           => '31241905-5426-4f88-a140-4416a2cab404',
				'title'        => 'Recebimento em 14 dias',
				'app_name'     => 'WOOCOMMERCE–D14',
				'access_token' => 'b1GAHR6uf22RrC4KUNB+6eav/3YohEBofInyaIDw9cwVfMolF0HAfP3lS7MEbkcwlYywFbxGEDPTi/k6wjabXjYXaN4hyARRkDKE4hMR4K0BWq0ya96kAnw4tn0xybXt1Nnse5CHUNqOksBlSF+IeJVPrVMSCHzAStbT5VwgwXo2YlFLCfXFRCqca0uhHAUG3es29bPPjjdYY971NSYG+eCMDYCL356sQRbL3fxV0rjNax/A/l5qnTMBAB5Ki5wjB2D1YbIYfktzHEh7HM6OO4r0CG3bMd3/4AngGf3DNShpRogG9p1VZN5hkjxIVrMgUeHAYSvQJOnXFszAmgYjSQ==',
				'environment'  => 'production',
			),
			'c8672afd-abbb-4c47-a95d-7cf9cd4cee76' => array(
				'id'           => 'c8672afd-abbb-4c47-a95d-7cf9cd4cee76',
				'title'        => 'Recebimento em 30 dias',
				'app_name'     => 'WOOCOMMERCE–D30',
				'access_token' => 'g4MGqLlpVGGE+t4C0ReTZQf8URY5D3VWJQySNYYkLnhAw9emaUmxTdxAkIxesgnxrVsK2TfPnGJ0nB43lPEOPHLHPDDoX01117kKwYBDyj7sD3p2yXwRgTdonNcBGvpOlkk3K3mTj6oP6oRNu4IaXR+9X7xtPuQVgOoufZn3CSgHFpmJo9uivoFBG4ntu4pCiYLVG+3c0KhQJxTYVgTFTHeevtbddyALC2DK25Z4Pxz0aGB3PhtV6e7fLiu7uNkaMOEfZ8g3E8hVUmfMJABArXRhgYdjlUogzjh2RLxyJUuLn++ocmF76/hW4zygC2ZNqld10r5d3fb+VzMCeIbzRg==',
				'environment'  => 'production',
			),
			'f2ad0df4-4e52-4cef-97b2-4fcf1405ab9a' => array(
				'id'           => 'f2ad0df4-4e52-4cef-97b2-4fcf1405ab9a',
				'title'        => 'Personalizado',
				'app_name'     => 'WOOCOMMERCE–TAXA-NEGOCIADA',
				'access_token' => 'kVuwzAYnBsCLL2dMBO8gRIhm01rT0mVkznG4Vgw/jNTa2Pey+Ry/EdsionLcDDxmqvOompJp1RzTqq0ZPu2x+z4x5r0R1RjrS4WZp3dY5nNX1kkValMtgDbSyblF+b/LW7Npx7t60Y5AVOvwT8wnoetRxOwjVJp9rrTt9Mk29QSUnU0iKIGfZ+QFrUDmc9Y3y+wivGmzXCBoh1pFyiXb7WZfo7XSJM1CCFtfEJx3P4rheFWsjol1enVVfrMSfopa19z6EhJ0CEb4xKP9rkqyY0VurXgEFwAmBFQLJ3VHMlOSlUs0QCpP/0xe8a96qzlT/wV2Om2ONWwDFjqKRAdOqw==',
				'environment'  => 'production',
			),
		);
		// phpcs:enable Generic.Files.LineLength

		// Merge custom applications if defined.
		$custom_applications = Helpers::get_constant_value( 'PAGBANK_CUSTOM_APPLICATIONS', array() );
		if ( is_array( $custom_applications ) && ! empty( $custom_applications ) ) {
			$applications = array_merge( $applications, $custom_applications );
		}

		if ( $environment ) {
			return array_filter(
				$applications,
				function ( $item ) use ( $environment ) {
					return $item['environment'] === $environment;
				}
			);
		}

		return $applications;
	}

	/**
	 * Get the default sandbox application ID.
	 *
	 * This method allows customization of the default sandbox application ID
	 * via the PAGBANK_SANDBOX_APPLICATION_ID constant.
	 *
	 * @return string The default sandbox application ID.
	 */
	public static function get_default_sandbox_application_id(): string {
		return Helpers::get_constant_value(
			'PAGBANK_SANDBOX_APPLICATION_ID',
			self::DEFAULT_SANDBOX_APPLICATION_ID
		);
	}

	/**
	 * Get the connect application by id.
	 *
	 * @param string $id The application id.
	 *
	 * @return array|null
	 */
	public function get_connect_application( string $id ): ?array {
		return isset( $this->get_connect_applications()[ $id ] ) ? $this->get_connect_applications()[ $id ] : null;
	}

	/**
	 * Get the connect data key.
	 */
	private function get_connect_data_key(): string {
		return 'woocommerce_pagbank_connect_data_' . ( $this->environment === 'production' ? 'production' : 'sandbox' );
	}

	/**
	 * Save the connection data to the database.
	 *
	 * @param array $data The data to be saved.
	 *
	 * @throws Exception If any of the required keys are empty.
	 */
	public function save( array $data ): bool {
		$default = array(
			'application_id'  => '',
			'environment'     => '',
			'access_token'    => '',
			'expiration_date' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'refresh_token'   => '',
			'scope'           => '',
			'account_id'      => '',
			'public_key'      => '',
		);

		$new_data = wp_parse_args( $data, $default );

		$check_for_emptiness = array( 'application_id', 'environment', 'access_token', 'expiration_date', 'refresh_token', 'scope', 'account_id', 'public_key' );

		foreach ( $check_for_emptiness as $key ) {
			if ( empty( $new_data[ $key ] ) ) {
				throw new Exception( esc_html( 'The key ' . $key . ' is empty.' ) );
			}
		}

		$saved = update_option( $this->get_connect_data_key(), $new_data );

		ConnectHealth::clear( $this->environment );

		return $saved;
	}

	/**
	 * Get the connection data from the database, refreshing the token when it is due.
	 *
	 * Never throws: it runs while the gateways are built, so a failure here would break every page that lists them.
	 *
	 * @return array|null Null when there is no usable access token.
	 */
	public function get_data(): ?array {
		$data = get_option( $this->get_connect_data_key(), null );

		if ( ! $data ) {
			return null;
		}

		$expires_at = self::parse_expiration_date( (string) ( $data['expiration_date'] ?? '' ) );
		$phase      = ConnectHealth::token_phase( $expires_at, time() );

		if ( ConnectHealth::PHASE_VALID === $phase ) {
			return $data;
		}

		$refreshed = $this->maybe_refresh_token( $data, $expires_at );

		if ( $refreshed ) {
			return $refreshed;
		}

		if ( ConnectHealth::PHASE_EXPIRED !== $phase ) {
			return $data;
		}

		$this->maybe_notify_expiry();

		return null;
	}

	/**
	 * Parse the stored expiration date into a Unix timestamp, 0 when unreadable.
	 *
	 * @param string $expiration_date The stored expiration date.
	 */
	public static function parse_expiration_date( string $expiration_date ): int {
		try {
			return ( new DateTimeImmutable( $expiration_date ) )->getTimestamp();
		} catch ( Exception $e ) {
			return 0;
		}
	}

	/**
	 * Get the access token from the database.
	 */
	public function get_access_token(): ?string {
		$data = $this->get_data();

		return $data['access_token'] ?? null;
	}

	/**
	 * Tell the merchant that the connection expired, which happens between two daily attempts to refresh it.
	 */
	private function maybe_notify_expiry(): void {
		// The lock keeps simultaneous requests from sending the same e-mail.
		if ( self::$is_refreshing || ! ConnectHealth::is_expiry_email_due( $this->environment ) || ! $this->acquire_refresh_lock() ) {
			return;
		}

		self::$is_refreshing = true;

		try {
			ConnectHealth::notify_expiry( $this->environment );
		} finally {
			self::$is_refreshing = false;
			$this->release_refresh_lock();
		}
	}

	/**
	 * Refresh the token unless a recent failure or another request's refresh says to wait.
	 *
	 * @param array $data       The stored token data.
	 * @param int   $expires_at The stored expiry as a Unix timestamp.
	 *
	 * @return array|null The refreshed data, or null when not refreshed.
	 */
	private function maybe_refresh_token( array $data, int $expires_at ): ?array {
		if ( empty( $data['refresh_token'] ) || ! ConnectHealth::can_attempt_refresh( ConnectHealth::get_failure( $this->environment ), time() ) ) {
			return null;
		}

		if ( self::$is_refreshing || ! $this->acquire_refresh_lock() ) {
			return null;
		}

		self::$is_refreshing = true;

		try {
			// PagBank invalidates a refresh token once used, so reusing a copy another request already rotated would fail as invalid_grant.
			$current = $this->get_stored_data_uncached( $data );

			if ( ! $current || ( $current['refresh_token'] ?? '' ) !== $data['refresh_token'] ) {
				$is_usable = $current && self::parse_expiration_date( (string) ( $current['expiration_date'] ?? '' ) ) > time();

				return $is_usable ? $current : null;
			}

			// The error is stored to be shown to the merchant, whoever made the request.
			$refreshed = MerchantEmail::in_store_locale( fn() => $this->refresh_token( $current ) );

			if ( is_wp_error( $refreshed ) ) {
				ConnectHealth::record_refresh_failure( $this->environment, $refreshed, $expires_at );

				return null;
			}

			return $refreshed;
		} finally {
			self::$is_refreshing = false;
			$this->release_refresh_lock();
		}
	}

	/**
	 * Take the refresh lock without waiting. The database frees it by itself if the request dies.
	 *
	 * @return bool False when another request holds it.
	 */
	private function acquire_refresh_lock(): bool {
		global $wpdb;

		// Null is an error, such as a cluster without GET_LOCK: go on, or the token would never be refreshed there.
		return '0' !== $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $this->get_refresh_lock_name() ) );
	}

	/**
	 * Release the lock taken by acquire_refresh_lock().
	 */
	private function release_refresh_lock(): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->get_refresh_lock_name() ) );
	}

	/**
	 * Lock name, hashed because locks are shared by the whole database server and limited to 64 characters.
	 */
	private function get_refresh_lock_name(): string {
		global $wpdb;

		return 'pagbank_refresh_' . md5( DB_NAME . '|' . $wpdb->prefix . '|' . $this->environment );
	}

	/**
	 * Read the stored data straight from the database, dropping the cached copy when it is outdated.
	 *
	 * @param array $cached The data get_option() returned.
	 *
	 * @return array|null
	 */
	private function get_stored_data_uncached( array $cached ): ?array {
		global $wpdb;

		$key  = $this->get_connect_data_key();
		$data = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $key ) ) );

		if ( $data !== $cached ) {
			wp_cache_delete( $key, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
		}

		return is_array( $data ) ? $data : null;
	}

	/**
	 * Refresh access token.
	 *
	 * @param array $data The old token data.
	 *
	 * @return array|WP_Error The new token data.
	 */
	private function refresh_token( array $data ) {
		$api = new Api( $data['environment'] );

		$refresh_token = $api->refresh_access_token(
			$data['refresh_token'],
			$data['environment'],
			$data['application_id']
		);

		if ( is_wp_error( $refresh_token ) ) {
			return $refresh_token;
		}

		// The old refresh token is already invalidated: keep the new tokens even if a field or the public key is missing.
		$refresh_token = array_merge( $data, array_filter( $refresh_token ) );
		$public_key    = $api->get_public_key( $refresh_token['access_token'] );

		if ( ! is_wp_error( $public_key ) && ! empty( $public_key['public_key'] ) ) {
			$refresh_token['public_key'] = $public_key['public_key'];
		}

		try {
			$this->save( $refresh_token );
		} catch ( Exception $e ) {
			return new WP_Error( 'pagbank_oauth_invalid_response', $e->getMessage() );
		}

		return $refresh_token;
	}
}
