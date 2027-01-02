<?php
/**
 * REST API to manage the payment method access links.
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
 * Class AccessLinksApi.
 */
class AccessLinksApi {

	/**
	 * Instance.
	 */
	private static ?AccessLinksApi $instance = null;

	/**
	 * Get instance.
	 */
	public static function get_instance(): AccessLinksApi {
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
		$permission = array( SettingsApi::get_instance(), 'admin_permission_check' );

		register_rest_route(
			'pagbank/v1',
			'/access-links',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_links' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'create_link' ),
					'permission_callback' => $permission,
					'args'                => $this->get_link_args( true ),
				),
			)
		);

		register_rest_route(
			'pagbank/v1',
			'/access-links/(?P<id>[a-f0-9]+)',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update_link' ),
					'permission_callback' => $permission,
					'args'                => $this->get_link_args( false ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete_link' ),
					'permission_callback' => $permission,
				),
			)
		);
	}

	/**
	 * Arguments of the create and update routes.
	 *
	 * @param bool $is_new Whether the link is being created, when the validity is mandatory.
	 */
	private function get_link_args( bool $is_new ): array {
		return array(
			'title'           => array(
				'required'          => true,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => static function ( $value ) {
					return is_string( $value ) && '' !== sanitize_text_field( $value );
				},
			),
			'description'     => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_textarea_field',
			),
			'gateways'        => array(
				'required'    => true,
				'type'        => 'array',
				'minItems'    => 1,
				'uniqueItems' => true,
				'items'       => array(
					'type' => 'string',
					'enum' => PaymentGateways::get_gateway_ids(),
				),
			),
			'expires_in_days' => array(
				'description' => 'Validity counted from now, 0 for no expiration. Omit it on update to keep the current one.',
				'required'    => $is_new,
				'type'        => 'integer',
				'minimum'     => 0,
				'maximum'     => 3650,
			),
		);
	}

	/**
	 * List the links.
	 */
	public function get_links(): WP_REST_Response {
		return new WP_REST_Response( array_map( array( $this, 'prepare_link' ), GatewayAccess::get_links() ) );
	}

	/**
	 * Create a link.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function create_link( WP_REST_Request $request ): WP_REST_Response {
		$link = array(
			'id'          => bin2hex( random_bytes( 8 ) ),
			'token'       => bin2hex( random_bytes( 16 ) ),
			'title'       => $request['title'],
			'description' => $request['description'],
			'gateways'    => array_values( $request['gateways'] ),
			'created_at'  => time(),
			'expires_at'  => GatewayAccess::get_expiration( (int) $request['expires_in_days'], time() ),
		);

		GatewayAccess::save_links( array_merge( array( $link ), GatewayAccess::get_links() ) );

		return new WP_REST_Response( $this->prepare_link( $link ), 201 );
	}

	/**
	 * Update a link, keeping its URL.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_link( WP_REST_Request $request ) {
		$links = GatewayAccess::get_links();
		$index = array_search( $request['id'], array_column( $links, 'id' ), true );

		if ( false === $index ) {
			return $this->not_found();
		}

		$links[ $index ]['title']       = $request['title'];
		$links[ $index ]['description'] = $request['description'];
		$links[ $index ]['gateways']    = array_values( $request['gateways'] );

		if ( null !== $request['expires_in_days'] ) {
			$links[ $index ]['expires_at'] = GatewayAccess::get_expiration( (int) $request['expires_in_days'], time() );
		}

		GatewayAccess::save_links( $links );

		return new WP_REST_Response( $this->prepare_link( $links[ $index ] ) );
	}

	/**
	 * Delete a link, which revokes the access of everyone who opened it.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_link( WP_REST_Request $request ) {
		$links = GatewayAccess::get_links();
		$index = array_search( $request['id'], array_column( $links, 'id' ), true );

		if ( false === $index ) {
			return $this->not_found();
		}

		unset( $links[ $index ] );
		GatewayAccess::save_links( $links );

		return new WP_REST_Response( array( 'deleted' => true ) );
	}

	/**
	 * Error for an unknown link.
	 */
	private function not_found(): WP_Error {
		return new WP_Error( 'pagbank_access_link_not_found', __( 'Link not found.', 'pagbank-for-woocommerce' ), array( 'status' => 404 ) );
	}

	/**
	 * Link as the settings screen reads it.
	 *
	 * @param array $link Link.
	 */
	private function prepare_link( array $link ): array {
		return array(
			'id'          => $link['id'],
			'title'       => $link['title'],
			'description' => $link['description'],
			'gateways'    => $link['gateways'],
			'url'         => GatewayAccess::get_url( $link ),
			'expires_at'  => null === $link['expires_at'] ? null : gmdate( 'c', $link['expires_at'] ),
			'is_expired'  => null !== $link['expires_at'] && $link['expires_at'] <= time(),
		);
	}
}
