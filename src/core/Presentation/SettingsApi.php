<?php
/**
 * Settings REST API endpoint.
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
 * Class SettingsApi.
 */
class SettingsApi {

	/**
	 * Instance.
	 */
	private static ?SettingsApi $instance = null;

	/**
	 * Get instance.
	 */
	public static function get_instance(): SettingsApi {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * SettingsApi constructor.
	 */
	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register REST API routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			'pagbank/v1',
			'/connect-status',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_connect_status' ),
				'permission_callback' => array( $this, 'admin_permission_check' ),
				'args'                => array(
					'environment' => array(
						'required'          => true,
						'type'              => 'string',
						'enum'              => array( 'sandbox', 'production' ),
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			'pagbank/v1',
			'/disconnect',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'disconnect' ),
				'permission_callback' => array( $this, 'admin_permission_check' ),
				'args'                => array(
					'environment' => array(
						'required'          => true,
						'type'              => 'string',
						'enum'              => array( 'sandbox', 'production' ),
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			'pagbank/v1',
			'/webhook-test',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'test_webhook' ),
				'permission_callback' => array( $this, 'admin_permission_check' ),
			)
		);

		register_rest_route(
			'pagbank/v1',
			'/settings/checkout',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_checkout_settings' ),
					'permission_callback' => array( $this, 'admin_permission_check' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'save_checkout_settings' ),
					'permission_callback' => array( $this, 'admin_permission_check' ),
					'args'                => array(
						'person_types'           => array(
							'required' => true,
							'type'     => 'string',
							'enum'     => array_keys( CheckoutFieldsSettings::PERSON_TYPES ),
						),
						'company_field'          => array(
							'required' => true,
							'type'     => 'string',
							'enum'     => CheckoutFieldsSettings::COMPANY_FIELD,
						),
						'number_shortcut'        => array(
							'required' => true,
							'type'     => 'boolean',
						),
						'postcode_lookup'        => array(
							'required' => true,
							'type'     => 'boolean',
						),
						'address_after_postcode' => array(
							'required' => true,
							'type'     => 'boolean',
						),
						'phone_country'          => array(
							'required' => true,
							'type'     => 'boolean',
						),
						'pending_check'          => array(
							'required' => true,
							'type'     => 'boolean',
						),
						'paid_status'            => array(
							'required' => true,
							'type'     => 'string',
						),
						'masks'                  => array(
							'required'             => true,
							'type'                 => 'object',
							'additionalProperties' => array( 'type' => 'boolean' ),
						),
						'groups'                 => array(
							'required'             => true,
							'type'                 => 'object',
							'additionalProperties' => array(
								'type'       => 'object',
								'properties' => array(
									'enabled'  => array( 'type' => 'boolean' ),
									'required' => array( 'type' => 'boolean' ),
								),
							),
						),
						'labels'                 => array(
							'required'             => true,
							'type'                 => 'object',
							'additionalProperties' => array( 'type' => 'string' ),
						),
					),
				),
			)
		);
	}

	/**
	 * Test whether the webhooks of PagBank reach the store.
	 */
	public function test_webhook(): WP_REST_Response {
		return new WP_REST_Response( WebhookTest::run(), 200 );
	}

	/**
	 * Get the checkout fields settings, with who shows each group today.
	 */
	public function get_checkout_settings(): WP_REST_Response {
		$settings = CheckoutFieldsSettings::get();
		$defaults = CheckoutFieldsSettings::default_labels();

		// With everything turned on, what is not ours belongs to another plugin.
		$state             = LegacyCheckoutFields::plugin_state();
		$state['settings'] = array( 'groups' => array_fill_keys( array_keys( CheckoutFieldsSettings::GROUPS ), array( 'enabled' => true ) ) );

		$state['settings'] += array(
			'postcode_lookup' => true,
			'masks'           => array_fill_keys( array_keys( CheckoutFieldsSettings::MASKS ), true ),
		);

		$classic = LegacyCheckoutFields::resolve_providers( $state );
		$blocks  = LegacyCheckoutFields::resolve_blocks_providers( $state );
		$groups  = array();

		foreach ( CheckoutFieldsSettings::GROUPS as $id => $group ) {
			$labels = array();

			foreach ( $group['labels'] as $key ) {
				$labels[] = array(
					'id'      => $key,
					'default' => $defaults[ $key ],
					'value'   => $settings['labels'][ $key ],
				);
			}

			$groups[] = array(
				'id'        => $id,
				'locked'    => $group['locked'],
				'enabled'   => $settings['groups'][ $id ]['enabled'],
				'required'  => $settings['groups'][ $id ]['required'],
				'for'       => $group['person_type'] ?? '',
				'labels'    => $labels,
				'providers' => array(
					'classic' => $classic[ $id ],
					'blocks'  => $blocks[ $id ],
				),
			);
		}

		$paid_statuses = array();

		foreach ( PaidOrderStatus::get_choices() as $value => $label ) {
			$paid_statuses[] = array(
				'value' => (string) $value,
				'label' => $label,
			);
		}

		return new WP_REST_Response(
			array(
				'person_types'           => $settings['person_types'],
				'company_field'          => $settings['company_field'],
				'number_shortcut'        => $settings['number_shortcut'],
				'postcode_lookup'        => $settings['postcode_lookup'],
				'address_after_postcode' => $settings['address_after_postcode'],
				'phone_country'          => $settings['phone_country'],
				'pending_check'          => PendingOrderCheck::is_enabled(),
				'paid_status'            => PaidOrderStatus::get(),
				'paid_statuses'          => $paid_statuses,
				'masks'                  => $settings['masks'],
				'groups'                 => $groups,
				'lookup_provider'        => LegacyCheckoutFields::resolve_lookup_provider( $state ),
				'mask_providers'         => array(
					'classic' => LegacyCheckoutFields::resolve_mask_providers( $state ),
					'blocks'  => LegacyCheckoutFields::resolve_blocks_mask_providers( $state ),
				),
			),
			200
		);
	}

	/**
	 * Save the checkout fields settings.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	public function save_checkout_settings( WP_REST_Request $request ): WP_REST_Response {
		CheckoutFieldsSettings::save(
			array(
				'person_types'           => $request->get_param( 'person_types' ),
				'company_field'          => $request->get_param( 'company_field' ),
				'number_shortcut'        => $request->get_param( 'number_shortcut' ),
				'postcode_lookup'        => $request->get_param( 'postcode_lookup' ),
				'address_after_postcode' => $request->get_param( 'address_after_postcode' ),
				'phone_country'          => $request->get_param( 'phone_country' ),
				'masks'                  => $request->get_param( 'masks' ),
				'groups'                 => $request->get_param( 'groups' ),
				'labels'                 => $request->get_param( 'labels' ),
			)
		);

		PendingOrderCheck::set_enabled( (bool) $request->get_param( 'pending_check' ) );
		PaidOrderStatus::save( (string) $request->get_param( 'paid_status' ) );

		return $this->get_checkout_settings();
	}

	/**
	 * Check if the user has admin permissions.
	 *
	 * @return bool|WP_Error
	 */
	public function admin_permission_check() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You are not allowed to access this resource.', 'pagbank-for-woocommerce' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Get PagBank connection status.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	public function get_connect_status( WP_REST_Request $request ): WP_REST_Response {
		$environment = $request->get_param( 'environment' );
		$connect     = new Connect( $environment );
		$data        = $connect->get_data();

		$response_data = array(
			'connected'      => false,
			'account_id'     => null,
			'environment'    => $environment,
			'scopes'         => array(),
			'missing_scopes' => array(),
			'expires_at'     => null,
			'health'         => ConnectHealth::get_status( $environment ),
		);

		if ( $data ) {
			$response_data['connected']  = true;
			$response_data['account_id'] = $data['account_id'] ?? null;
			$response_data['expires_at'] = gmdate( 'c', Connect::parse_expiration_date( (string) ( $data['expiration_date'] ?? '' ) ) );

			// Get current scopes and check for missing ones.
			$current_scopes                  = ! empty( $data['scope'] ) ? explode( ' ', $data['scope'] ) : array();
			$response_data['scopes']         = array_values( $current_scopes );
			$response_data['missing_scopes'] = array_values( array_diff( Api::REQUIRED_SCOPES, $current_scopes ) );
		}

		return new WP_REST_Response( $response_data, 200 );
	}

	/**
	 * Disconnect PagBank account.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	public function disconnect( WP_REST_Request $request ): WP_REST_Response {
		$environment = $request->get_param( 'environment' );
		$option_key  = 'woocommerce_pagbank_connect_data_' . $environment;

		delete_option( $option_key );
		ConnectHealth::clear( $environment );

		return new WP_REST_Response(
			array(
				'success'     => true,
				'environment' => $environment,
			),
			200
		);
	}
}
