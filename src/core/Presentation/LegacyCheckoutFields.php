<?php
/**
 * Registers native checkout fields for the classic (shortcode) checkout.
 *
 * These fields are required by the PagBank API (CPF/CNPJ, address number,
 * neighborhood and cellphone). They are only inserted when no supported
 * third-party plugin already provides them and the merchant did not turn them
 * off (CheckoutFieldsSettings):
 *
 * - Brazilian Market on WooCommerce (woocommerce-extra-checkout-fields-for-brazil).
 * - Calculadora de Frete e Campos Checkout para o Brasil (woo-better-shipping-calculator-for-brazil).
 *
 * The document fields follow the interop contract shared with those plugins:
 * a `billing_persontype` selector ('1' = individual/CPF, '2' = legal
 * person/CNPJ) toggling between the `billing_cpf` and `billing_cnpj` fields,
 * with the core `billing_company` field relabeled as "Legal name" and
 * required for legal persons. WooCommerce persists them automatically as
 * `_billing_persontype`/`_billing_cpf`/`_billing_cnpj` order meta and the
 * same keys without the leading underscore as customer meta.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WC_Customer;
use WP_Error;

/**
 * Class LegacyCheckoutFields.
 */
class LegacyCheckoutFields {

	/**
	 * Who shows a field group.
	 */
	public const PROVIDED_BY_PAGBANK          = 'pagbank';
	public const PROVIDED_BY_BRAZILIAN_MARKET = 'brazilian_market';
	public const PROVIDED_BY_LINKNACIONAL     = 'linknacional';
	public const PROVIDED_BY_NOBODY           = 'nobody';

	/**
	 * A field of one person type, when the customer is never of that type or the
	 * plugin that asks for the document does not tell us which type it is.
	 */
	public const UNAVAILABLE = 'unavailable';

	/**
	 * Priority of the complement when the postal code comes first: between the
	 * number and the neighborhood, see stack_address_lines().
	 */
	public const ADDRESS_2_PRIORITY = 56;

	/**
	 * User meta key storing the timestamp of the last Brazilian Market
	 * deprecation notice dismissal. The notice is snoozed for 24 hours and
	 * then shown again while the plugin remains active.
	 */
	private const BRAZILIAN_MARKET_NOTICE_DISMISSED_META = 'pagbank_brazilian_market_notice_dismissed';

	/**
	 * AJAX action (and nonce action) used to persist the notice dismissal.
	 */
	private const BRAZILIAN_MARKET_NOTICE_DISMISS_ACTION = 'pagbank_dismiss_brazilian_market_notice';

	/**
	 * Instance.
	 */
	private static ?LegacyCheckoutFields $instance = null;

	/**
	 * Whether this plugin inserted the document fields in the current request.
	 */
	private bool $registered_document = false;

	/**
	 * Whether this plugin inserted the address number field in the current request.
	 */
	private bool $registered_number = false;

	/**
	 * Whether this plugin inserted the neighborhood field in the current request.
	 */
	private bool $registered_neighborhood = false;

	/**
	 * Whether this plugin inserted the cellphone field in the current request.
	 */
	private bool $registered_cellphone = false;

	/**
	 * The ExtraCheckoutFields this plugin inserted in the current request.
	 *
	 * @var string[]
	 */
	private array $registered_extras = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_filter( 'woocommerce_billing_fields', array( $this, 'add_billing_fields' ), 100, 2 );
		add_filter( 'woocommerce_shipping_fields', array( $this, 'add_shipping_fields' ), 100, 2 );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_checkout_fields' ), 10, 2 );
		add_filter( 'woocommerce_process_checkout_field_billing_cpf', array( $this, 'normalize_cpf_value' ) );
		add_filter( 'woocommerce_process_checkout_field_billing_cnpj', array( $this, 'normalize_cnpj_value' ) );
		add_filter( 'woocommerce_process_checkout_field_billing_cellphone', array( $this, 'normalize_cellphone_value' ) );
		add_filter( 'woocommerce_checkout_posted_data', array( $this, 'clear_unselected_document_fields' ) );
		add_filter( 'woocommerce_process_myaccount_field_billing_cpf', array( $this, 'normalize_cpf_value' ) );
		add_filter( 'woocommerce_process_myaccount_field_billing_cnpj', array( $this, 'normalize_cnpj_value' ) );
		add_filter( 'woocommerce_process_myaccount_field_billing_cellphone', array( $this, 'normalize_cellphone_value' ) );
		add_action( 'woocommerce_after_save_address_validation', array( $this, 'validate_account_address' ), 10, 4 );
		// Priority 20: after CheckoutBlocksFields filled an empty field.
		add_filter( 'woocommerce_my_account_edit_address_field_value', array( $this, 'extra_field_value' ), 20, 2 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
		add_action( 'admin_notices', array( $this, 'maybe_render_brazilian_market_deprecation_notice' ) );
		add_action( 'wp_ajax_' . self::BRAZILIAN_MARKET_NOTICE_DISMISS_ACTION, array( $this, 'dismiss_brazilian_market_deprecation_notice' ) );

		foreach ( array( 'ie_indicator', 'ie', 'birthdate' ) as $key ) {
			add_filter( 'default_checkout_billing_' . $key, array( $this, 'extra_field_value' ), 10, 2 );
		}
	}

	/**
	 * Get instance.
	 */
	public static function get_instance(): LegacyCheckoutFields {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Check if the Brazilian Market on WooCommerce plugin is active.
	 *
	 * Never use `Extra_Checkout_Fields_For_Brazil_Front_End` for this check:
	 * the LinkNacional plugin ships a stub of that class.
	 */
	public static function is_brazilian_market_active(): bool {
		return class_exists( 'Extra_Checkout_Fields_For_Brazil' );
	}

	/**
	 * Check if the LinkNacional checkout fields plugin is active.
	 */
	public static function is_linknacional_active(): bool {
		return defined( 'WC_BETTER_SHIPPING_CALCULATOR_FOR_BRAZIL_VERSION' );
	}

	/**
	 * Whether the Brazilian Market settings enable the CPF/CNPJ fields.
	 *
	 * The `person_type` option means: 0 = none, 1 = both, 2 = CPF only, 3 = CNPJ only.
	 *
	 * @param mixed $settings The `wcbcf_settings` option value.
	 */
	public static function brazilian_market_provides_document_fields( $settings ): bool {
		return is_array( $settings ) && 0 !== (int) ( $settings['person_type'] ?? 0 );
	}

	/**
	 * Whether the Brazilian Market settings cover the cellphone role.
	 *
	 * The `cell_phone` option means: '1' = separate optional cellphone field,
	 * '2' = separate required cellphone field, '-1' = the phone field is
	 * relabeled as cellphone (no separate field, but the role is covered),
	 * '0'/unset = disabled.
	 *
	 * @param mixed $settings The `wcbcf_settings` option value.
	 */
	public static function brazilian_market_provides_cellphone_field( $settings ): bool {
		if ( ! is_array( $settings ) ) {
			return false;
		}

		$value = (string) ( $settings['cell_phone'] ?? '0' );

		return in_array( $value, array( '1', '2', '-1' ), true );
	}

	/**
	 * Whether the LinkNacional person type option enables the CPF/CNPJ fields.
	 *
	 * @param string $option_value The `woo_better_calc_person_type_select` option value (none|physical|legal|both).
	 */
	public static function linknacional_document_fields_enabled( string $option_value ): bool {
		return 'none' !== $option_value;
	}

	/**
	 * Whether the Brazilian Market settings enable one of the optional fields.
	 *
	 * The keys only exist while the option is on. The RG and the IE belong to a
	 * person type, and are left out when the store does not have it.
	 *
	 * @param mixed  $settings The `wcbcf_settings` option value.
	 * @param string $group    One of ie, rg, birthdate and gender.
	 */
	private static function brazilian_market_provides_extra_field( $settings, string $group ): bool {
		if ( ! is_array( $settings ) || ! isset( $settings[ $group ] ) ) {
			return false;
		}

		$person_types = array(
			'ie' => array( 1, 3 ),
			'rg' => array( 1, 2 ),
		);

		return ! isset( $person_types[ $group ] ) || in_array( (int) ( $settings['person_type'] ?? 0 ), $person_types[ $group ], true );
	}

	/**
	 * Whether the LinkNacional settings enable one of the optional fields.
	 *
	 * @param array  $state Detected plugin state, see plugin_state().
	 * @param string $group One of ie, im, rg, birthdate and gender.
	 */
	private static function linknacional_provides_extra_field( array $state, string $group ): bool {
		$person_types = array(
			'ie' => array( 'legal', 'both' ),
			'im' => array( 'legal', 'both' ),
			'rg' => array( 'physical', 'both' ),
		);

		return 'yes' === ( $state['linknacional_extras'][ $group ] ?? 'no' )
			&& ( ! isset( $person_types[ $group ] ) || in_array( $state['linknacional_person_type'] ?? 'none', $person_types[ $group ], true ) );
	}

	/**
	 * The person type of every customer of a checkout, whoever asks for it.
	 *
	 * @param array $state Detected plugin state and settings, see plugin_state().
	 *
	 * @return string|null '1' (CPF), '2' (CNPJ), empty when the customer chooses in
	 *                     a field we can read, or null when we cannot know.
	 */
	public static function resolve_person_type( array $state ): ?string {
		switch ( self::resolve_external_providers( $state )['document'] ?? self::PROVIDED_BY_PAGBANK ) {
			case self::PROVIDED_BY_BRAZILIAN_MARKET:
				return array(
					2 => '1',
					3 => '2',
				)[ (int) $state['brazilian_market_settings']['person_type'] ] ?? '';
			case self::PROVIDED_BY_LINKNACIONAL:
				// With both, its single field tells them apart by the length of the document.
				return array(
					'physical' => '1',
					'legal'    => '2',
				)[ $state['linknacional_person_type'] ] ?? null;
		}

		return CheckoutFieldsSettings::fixed_person_type( $state['settings'] ?? array() );
	}

	/**
	 * Same as resolve_person_type(), for the Blocks checkout.
	 *
	 * @param array $state Detected plugin state and settings, see plugin_state().
	 */
	public static function resolve_blocks_person_type( array $state ): ?string {
		$state['brazilian_market'] = false;

		return self::resolve_person_type( $state );
	}

	/**
	 * Resolve who shows each field group: this plugin, a third-party plugin or,
	 * when the merchant turned the group off, nobody.
	 *
	 * Pure transform (no WordPress state) so it can be unit tested. Each group
	 * resolves on its own because the plugins gate them independently: Brazilian
	 * Market adds the number and neighborhood unconditionally while LinkNacional
	 * hides them behind settings that default to off, and LinkNacional manages the
	 * core `billing_phone` as the contact field, so a separate Celular next to it
	 * duplicates the role.
	 *
	 * @param array $state Detected plugin state and settings, see plugin_state().
	 *
	 * @return array<string,string> One of the PROVIDED_BY_* constants per group.
	 */
	public static function resolve_providers( array $state ): array {
		$settings  = CheckoutFieldsSettings::normalize( $state['settings'] ?? null );
		$external  = self::resolve_external_providers( $state );
		$providers = array();

		$person_type = self::resolve_person_type( $state );

		foreach ( $settings['groups'] as $group => $group_settings ) {
			$expected = CheckoutFieldsSettings::GROUPS[ $group ]['person_type'] ?? '';

			if ( isset( $external[ $group ] ) ) {
				$providers[ $group ] = $external[ $group ];
			} elseif ( ! $group_settings['enabled'] ) {
				$providers[ $group ] = self::PROVIDED_BY_NOBODY;
			} else {
				$providers[ $group ] = '' === $expected || in_array( $person_type, array( '', $expected ), true ) ? self::PROVIDED_BY_PAGBANK : self::UNAVAILABLE;
			}
		}

		return $providers;
	}

	/**
	 * Same as resolve_providers(), for the Blocks checkout.
	 *
	 * Brazilian Market only adds fields to the classic checkout, so deferring to
	 * it on Blocks would leave the address without number and neighborhood.
	 *
	 * @param array $state Detected plugin state and settings, see plugin_state().
	 *
	 * @return array<string,string> One of the PROVIDED_BY_* constants per group.
	 */
	public static function resolve_blocks_providers( array $state ): array {
		$state['brazilian_market'] = false;

		return self::resolve_providers( $state );
	}

	/**
	 * The third-party plugin that shows each field group, for the groups that
	 * have one.
	 *
	 * @param array $state Detected plugin state, see plugin_state().
	 *
	 * @return array<string,string>
	 */
	private static function resolve_external_providers( array $state ): array {
		$providers = array();

		if ( ! empty( $state['linknacional'] ) ) {
			$providers = array_filter(
				array(
					'document'     => self::linknacional_document_fields_enabled( (string) ( $state['linknacional_person_type'] ?? 'none' ) ),
					'number'       => 'yes' === ( $state['linknacional_number'] ?? 'no' ),
					'neighborhood' => 'yes' === ( $state['linknacional_neighborhood'] ?? 'no' ),
					'cellphone'    => true,
					'ie'           => self::linknacional_provides_extra_field( $state, 'ie' ),
					'im'           => self::linknacional_provides_extra_field( $state, 'im' ),
					'rg'           => self::linknacional_provides_extra_field( $state, 'rg' ),
					'birthdate'    => self::linknacional_provides_extra_field( $state, 'birthdate' ),
					'gender'       => self::linknacional_provides_extra_field( $state, 'gender' ),
				)
			);
			$providers = array_fill_keys( array_keys( $providers ), self::PROVIDED_BY_LINKNACIONAL );
		}

		if ( ! empty( $state['brazilian_market'] ) ) {
			$settings         = $state['brazilian_market_settings'] ?? null;
			$brazilian_market = array_filter(
				array(
					'document'     => self::brazilian_market_provides_document_fields( $settings ),
					'number'       => true,
					'neighborhood' => true,
					'cellphone'    => self::brazilian_market_provides_cellphone_field( $settings ),
					'ie'           => self::brazilian_market_provides_extra_field( $settings, 'ie' ),
					'rg'           => self::brazilian_market_provides_extra_field( $settings, 'rg' ),
					'birthdate'    => self::brazilian_market_provides_extra_field( $settings, 'birthdate' ),
					'gender'       => self::brazilian_market_provides_extra_field( $settings, 'gender' ),
				)
			);
			$providers        = array_merge( $providers, array_fill_keys( array_keys( $brazilian_market ), self::PROVIDED_BY_BRAZILIAN_MARKET ) );
		}

		return $providers;
	}

	/**
	 * Resolve which field groups this plugin must leave out, because another
	 * plugin provides them or because the merchant turned them off.
	 *
	 * @param array $state Detected plugin state and settings, see plugin_state().
	 *
	 * @return array<string,bool>
	 */
	public static function resolve_provides( array $state ): array {
		return self::leave_out( self::resolve_providers( $state ) );
	}

	/**
	 * Same as resolve_provides(), for the Blocks checkout.
	 *
	 * @param array $state Detected plugin state and settings, see plugin_state().
	 *
	 * @return array<string,bool>
	 */
	public static function resolve_blocks_provides( array $state ): array {
		return self::leave_out( self::resolve_blocks_providers( $state ) );
	}

	/**
	 * Whether each group is left to someone else.
	 *
	 * @param array<string,string> $providers The provider of each group.
	 *
	 * @return array<string,bool>
	 */
	private static function leave_out( array $providers ): array {
		return array_map(
			static function ( string $provider ): bool {
				return self::PROVIDED_BY_PAGBANK !== $provider;
			},
			$providers
		);
	}

	/**
	 * Who fills in the address from the postal code, on both checkouts.
	 *
	 * @param array $state Detected plugin state and settings, see plugin_state().
	 */
	public static function resolve_lookup_provider( array $state ): string {
		if ( ! empty( $state['linknacional'] ) && ! empty( $state['linknacional_lookup'] ) ) {
			return self::PROVIDED_BY_LINKNACIONAL;
		}

		return CheckoutFieldsSettings::normalize( $state['settings'] ?? null )['postcode_lookup'] ? self::PROVIDED_BY_PAGBANK : self::PROVIDED_BY_NOBODY;
	}

	/**
	 * Whether the postal code comes before the street in Brazil: only while this
	 * plugin fills in the address from it, so the order is never fought over with
	 * the plugin that does it instead.
	 *
	 * @param array $state Detected plugin state and settings, see plugin_state().
	 */
	public static function is_postcode_first( array $state ): bool {
		return self::PROVIDED_BY_PAGBANK === self::resolve_lookup_provider( $state );
	}

	/**
	 * Whether the number and the neighborhood of the classic checkout are both
	 * ours, so the complement can go between them.
	 *
	 * @param array $provides Which field groups to leave out, see resolve_provides().
	 */
	public static function has_own_address_lines( array $provides ): bool {
		return empty( $provides['number'] ) && empty( $provides['neighborhood'] );
	}

	/**
	 * Who formats each field while the customer types: the plugin that shows it,
	 * except for WooCommerce's own postal code and phone, which both plugins may
	 * take over.
	 *
	 * @param array $state Detected plugin state and settings, see plugin_state().
	 *
	 * @return array<string,string> One of the PROVIDED_BY_* constants per CheckoutFieldsSettings::MASKS.
	 */
	public static function resolve_mask_providers( array $state ): array {
		$fields    = self::resolve_providers( $state );
		$providers = array(
			'cpf'       => $fields['document'],
			'cnpj'      => $fields['document'],
			'cellphone' => $fields['cellphone'],
			'postcode'  => self::PROVIDED_BY_PAGBANK,
			'phone'     => self::PROVIDED_BY_PAGBANK,
		);

		if ( ! empty( $state['linknacional'] ) ) {
			$providers['phone'] = self::PROVIDED_BY_LINKNACIONAL;

			if ( ! empty( $state['linknacional_lookup'] ) ) {
				$providers['postcode'] = self::PROVIDED_BY_LINKNACIONAL;
			}
		}

		if ( ! empty( $state['brazilian_market'] ) && isset( $state['brazilian_market_settings']['maskedinput'] ) ) {
			$providers['postcode'] = self::PROVIDED_BY_BRAZILIAN_MARKET;
			$providers['phone']    = self::PROVIDED_BY_BRAZILIAN_MARKET;
		}

		foreach ( CheckoutFieldsSettings::normalize( $state['settings'] ?? null )['masks'] as $mask => $enabled ) {
			if ( ! $enabled && self::PROVIDED_BY_PAGBANK === $providers[ $mask ] ) {
				$providers[ $mask ] = self::PROVIDED_BY_NOBODY;
			}
		}

		return $providers;
	}

	/**
	 * Same as resolve_mask_providers(), for the Blocks checkout.
	 *
	 * @param array $state Detected plugin state and settings, see plugin_state().
	 *
	 * @return array<string,string>
	 */
	public static function resolve_blocks_mask_providers( array $state ): array {
		$state['brazilian_market'] = false;

		return self::resolve_mask_providers( $state );
	}

	/**
	 * The phone fields that have a country selector: none when the merchant
	 * turned it off, and never one that another plugin shows or formats.
	 *
	 * @param array $state     Detected plugin state and settings, see plugin_state().
	 * @param bool  $is_blocks Whether it is the Blocks checkout.
	 *
	 * @return string[] 'cellphone' and 'phone'.
	 */
	public static function resolve_phone_country_fields( array $state, bool $is_blocks ): array {
		$state['settings'] = CheckoutFieldsSettings::normalize( $state['settings'] ?? null );

		if ( ! $state['settings']['phone_country'] ) {
			return array();
		}

		$state['settings']['masks'] = array_fill_keys( array_keys( CheckoutFieldsSettings::MASKS ), true );

		$providers = $is_blocks ? self::resolve_blocks_mask_providers( $state ) : self::resolve_mask_providers( $state );

		return array_values( array_intersect( array( 'cellphone', 'phone' ), array_keys( $providers, self::PROVIDED_BY_PAGBANK, true ) ) );
	}

	/**
	 * What the browser needs to show the country selector, with its style, or null
	 * when no field has it.
	 *
	 * @param bool $is_blocks Whether it is the Blocks checkout.
	 *
	 * @return array{fields:string[],countries:array<int,array{string,string,string}>,flags:string,labels:array<string,string>}|null
	 */
	public static function enqueue_phone_country( bool $is_blocks ): ?array {
		$fields = self::resolve_phone_country_fields( self::plugin_state(), $is_blocks );

		if ( ! $fields ) {
			return null;
		}

		wp_enqueue_style(
			'pagbank-phone-country',
			plugins_url( 'dist/styles/public/phone-country.css', PAGBANK_WOOCOMMERCE_FILE_PATH ),
			array(),
			PAGBANK_WOOCOMMERCE_VERSION
		);

		$names     = array_map( 'html_entity_decode', WC()->countries->get_countries() );
		$countries = array();

		// The most used one comes first; WooCommerce sorts the others by name.
		foreach ( array( 'BR' => $names['BR'] ?? 'Brasil' ) + $names as $code => $name ) {
			$calling_code = Helpers::filter_only_numbers( (string) WC()->countries->get_country_calling_code( $code ) );

			if ( '' !== $calling_code ) {
				$countries[] = array( (string) $code, (string) $name, $calling_code );
			}
		}

		return array(
			'fields'    => $fields,
			'countries' => $countries,
			'flags'     => plugins_url( 'dist/images/flags/', PAGBANK_WOOCOMMERCE_FILE_PATH ),
			'labels'    => array(
				'country' => __( 'Country of the phone', 'pagbank-for-woocommerce' ),
				'search'  => __( 'Search by country or code', 'pagbank-for-woocommerce' ),
				'empty'   => __( 'No country found.', 'pagbank-for-woocommerce' ),
			),
		);
	}

	/**
	 * Read the third-party plugin state and the store settings from WordPress.
	 *
	 * @return array The state consumed by resolve_providers().
	 */
	public static function plugin_state(): array {
		$linknacional_extras = array();

		foreach ( array( 'ie', 'im', 'rg', 'birthdate', 'gender' ) as $group ) {
			$linknacional_extras[ $group ] = (string) get_option( "woo_better_calc_enable_{$group}_field", 'no' );
		}

		return array(
			'brazilian_market'          => self::is_brazilian_market_active(),
			'brazilian_market_settings' => get_option( 'wcbcf_settings' ),
			'linknacional'              => self::is_linknacional_active(),
			'linknacional_person_type'  => (string) get_option( 'woo_better_calc_person_type_select', 'none' ),
			'linknacional_number'       => (string) get_option( 'woo_better_calc_number_required', 'no' ),
			'linknacional_neighborhood' => (string) get_option( 'woo_better_calc_enable_neighborhood_field', 'no' ),
			'linknacional_extras'       => $linknacional_extras,
			'linknacional_lookup'       => 'yes' === get_option( 'woo_better_calc_enable_auto_address_fill', 'no' ) || 'yes' === get_option( 'woo_better_calc_enable_silent_address_fill', 'no' ),
			'settings'                  => CheckoutFieldsSettings::get(),
		);
	}

	/**
	 * Who shows a field group on the classic checkout, My Account and the order
	 * screen.
	 *
	 * @param string $group One of the CheckoutFieldsSettings::GROUPS.
	 */
	public static function provider( string $group ): string {
		return self::resolve_providers( self::plugin_state() )[ $group ];
	}

	/**
	 * Whether this plugin shows a field group on the classic checkout.
	 *
	 * @param string $group One of the CheckoutFieldsSettings::GROUPS.
	 */
	public static function is_ours( string $group ): bool {
		return self::PROVIDED_BY_PAGBANK === self::provider( $group );
	}

	/**
	 * Warn administrators that the Brazilian Market on WooCommerce plugin
	 * should be deactivated.
	 *
	 * The plugin is no longer maintained and compatibility with it will be
	 * dropped: this plugin already provides every Brazilian checkout field
	 * (CPF/CNPJ — including the new alphanumeric CNPJ format —, address
	 * number, neighborhood and cellphone).
	 */
	public function maybe_render_brazilian_market_deprecation_notice(): void {
		if ( ! self::is_brazilian_market_active() || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		$dismissed_at = (int) get_user_meta( get_current_user_id(), self::BRAZILIAN_MARKET_NOTICE_DISMISSED_META, true );

		if ( $dismissed_at && time() - $dismissed_at < DAY_IN_SECONDS ) {
			return;
		}

		printf(
			'<div class="notice notice-warning is-dismissible pagbank-brazilian-market-notice"><p><strong>%1$s</strong> %2$s %3$s <a href="%4$s">%5$s</a></p></div>',
			esc_html__( 'PagBank for WooCommerce:', 'pagbank-for-woocommerce' ),
			esc_html__( 'The "Brazilian Market on WooCommerce" plugin is active, but it is no longer needed and compatibility with it will be discontinued.', 'pagbank-for-woocommerce' ),
			esc_html__( 'PagBank already adds the CPF/CNPJ (alphanumeric CNPJ included), number, neighborhood and cellphone fields. We recommend deactivating it.', 'pagbank-for-woocommerce' ),
			esc_url( admin_url( 'plugins.php' ) ),
			esc_html__( 'Manage plugins', 'pagbank-for-woocommerce' )
		);

		// WordPress core adds the dismiss button to `.is-dismissible` notices;
		// record the dismissal timestamp per user to snooze the notice for 24h.
		printf(
			'<script>jQuery( function ( $ ) { $( document ).on( "click", ".pagbank-brazilian-market-notice .notice-dismiss", function () {'
			. ' $.post( window.ajaxurl, { action: "%1$s", _ajax_nonce: "%2$s" } );'
			. ' } ); } );</script>',
			esc_js( self::BRAZILIAN_MARKET_NOTICE_DISMISS_ACTION ),
			esc_js( wp_create_nonce( self::BRAZILIAN_MARKET_NOTICE_DISMISS_ACTION ) )
		);
	}

	/**
	 * Record the Brazilian Market deprecation notice dismissal for the current
	 * user. The stored timestamp snoozes the notice for 24 hours.
	 */
	public function dismiss_brazilian_market_deprecation_notice(): void {
		check_ajax_referer( self::BRAZILIAN_MARKET_NOTICE_DISMISS_ACTION );

		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_send_json_error( null, 403 );
		}

		update_user_meta( get_current_user_id(), self::BRAZILIAN_MARKET_NOTICE_DISMISSED_META, (string) time() );

		wp_send_json_success();
	}

	/**
	 * Insert the native billing fields into a WooCommerce billing fields array.
	 *
	 * Pure transform (no WordPress state) so it can be unit tested. Fields
	 * already present in the array are never overwritten; the core
	 * `billing_company` field is only adjusted when the person type selector
	 * was actually inserted by this plugin.
	 *
	 * @param array $fields   The billing fields array.
	 * @param array $provides Which field groups to leave out, see resolve_provides().
	 * @param bool  $required Whether the fields should be required (billing country is Brazil).
	 * @param array $settings The CheckoutFieldsSettings.
	 * @param bool  $postcode_first Whether the postal code comes before the street, see is_postcode_first().
	 */
	public static function insert_billing_fields( array $fields, array $provides, bool $required, array $settings = array(), bool $postcode_first = false ): array {
		$new_fields = array();
		$settings   = CheckoutFieldsSettings::normalize( $settings );
		$labels     = CheckoutFieldsSettings::labels( $settings );

		if ( empty( $provides['document'] ) ) {
			$new_fields['billing_persontype'] = array(
				'label'    => $labels['persontype'],
				'type'     => 'select',
				'class'    => array( 'form-row-wide', 'person-type-field' ),
				'required' => $required,
				'priority' => 41,
				'default'  => '1',
				'options'  => array(
					'1' => _x( 'Individual', 'person type', 'pagbank-for-woocommerce' ),
					'2' => _x( 'Company', 'person type', 'pagbank-for-woocommerce' ),
				),
			);

			// CPF/CNPJ requiredness depends on the selected person type, so it
			// is enforced by validate_checkout_fields() instead of the core
			// required flag (which would demand both fields at once).
			$new_fields['billing_cpf'] = array(
				'label'        => $labels['cpf'],
				'type'         => 'tel',
				'class'        => array( 'form-row-wide', 'person-type-field' ),
				'required'     => false,
				'priority'     => 42,
				'maxlength'    => 14,
				'autocomplete' => 'off',
			);

			// Text (not tel) because the new alphanumeric CNPJ may contain letters.
			$new_fields['billing_cnpj'] = array(
				'label'        => $labels['cnpj'],
				'type'         => 'text',
				'class'        => array( 'form-row-wide', 'person-type-field' ),
				'required'     => false,
				'priority'     => 43,
				'maxlength'    => 18,
				'autocomplete' => 'off',
			);
		}

		if ( empty( $provides['number'] ) ) {
			$new_fields['billing_number'] = array(
				'label'    => $labels['number'],
				'type'     => 'text',
				'class'    => array( 'form-row-first', 'address-field' ),
				'required' => $required,
				'priority' => 55,
			);
		}

		if ( empty( $provides['neighborhood'] ) ) {
			$new_fields['billing_neighborhood'] = array(
				'label'    => $labels['neighborhood'],
				'type'     => 'text',
				'class'    => array( 'form-row-last', 'address-field' ),
				'required' => $required && $settings['groups']['neighborhood']['required'],
				'priority' => 56,
			);
		}

		if ( empty( $provides['cellphone'] ) ) {
			$new_fields['billing_cellphone'] = array(
				'label'    => $labels['cellphone'],
				'type'     => 'tel',
				'class'    => array( 'form-row-wide' ),
				'required' => $required && $settings['groups']['cellphone']['required'],
				'priority' => 99,
			);
		}

		$new_fields += self::extra_fields( $provides, $labels );
		$person_type = CheckoutFieldsSettings::fixed_person_type( $settings );

		if ( '' !== $person_type && isset( $new_fields['billing_persontype'] ) ) {
			$new_fields['billing_persontype']['type']    = 'hidden';
			$new_fields['billing_persontype']['default'] = $person_type;
			unset( $new_fields['billing_persontype']['options'], $new_fields[ '1' === $person_type ? 'billing_cnpj' : 'billing_cpf' ] );
		}

		$new_fields = self::stack_address_lines( $new_fields, 'billing', $postcode_first && isset( $fields['billing_address_2'] ) && self::has_own_address_lines( $provides ) );
		$inserted   = array();

		foreach ( $new_fields as $key => $field ) {
			if ( ! isset( $fields[ $key ] ) ) {
				$fields[ $key ]   = $field;
				$inserted[ $key ] = true;
			}
		}

		// Legal persons must provide the company legal name (Razão Social):
		// move the core company field next to the CNPJ field and let the
		// person type selector toggle its visibility. The field is created
		// when missing (e.g. the store hides the company field in the
		// WooCommerce settings). Requiredness for legal persons is enforced
		// by validate_checkout_fields(). The merchant may ask everyone for it
		// instead, as the core field does.
		$for_everyone = 'person_type' !== $settings['company_field'];

		if ( isset( $inserted['billing_persontype'] ) && '1' === $person_type && ! $for_everyone ) {
			unset( $fields['billing_company'] );
		} elseif ( isset( $inserted['billing_persontype'] ) ) {
			if ( isset( $fields['billing_company'] ) ) {
				$fields['billing_company']['label']    = $labels['company'];
				$fields['billing_company']['class']    = array( 'form-row-wide', 'person-type-field' );
				$fields['billing_company']['priority'] = 44;
				$fields['billing_company']['required'] = false;
			} else {
				$fields['billing_company'] = array(
					'label'        => $labels['company'],
					'type'         => 'text',
					'class'        => array( 'form-row-wide', 'person-type-field' ),
					'required'     => false,
					'priority'     => 44,
					'autocomplete' => 'organization',
				);
			}

			$fields['billing_company']['required'] = $required && 'required' === $settings['company_field'];
		}

		return $fields;
	}

	/**
	 * The optional fields of the groups that are ours. Never marked as required
	 * for WooCommerce, which would also demand the ones hidden from the person
	 * type: validate_extra_fields() does it.
	 *
	 * @param array                $provides Which field groups to leave out, see resolve_provides().
	 * @param array<string,string> $labels   The label of each field.
	 */
	private static function extra_fields( array $provides, array $labels ): array {
		$attributes = array(
			'ie'        => array(
				'maxlength'         => 18,
				'custom_attributes' => array( 'inputmode' => 'numeric' ),
			),
			'im'        => array( 'maxlength' => 15 ),
			'rg'        => array( 'maxlength' => 20 ),
			'birthdate' => array(
				'type'         => 'date',
				'autocomplete' => 'bday',
			),
		);
		$fields     = array();

		foreach ( ExtraCheckoutFields::FIELDS as $key => $field ) {
			if ( $provides[ $field['group'] ] ?? true ) {
				continue;
			}

			$options = ExtraCheckoutFields::options( $key );

			$fields[ 'billing_' . $key ] = array_merge(
				array(
					'label'    => $labels[ $key ],
					'type'     => $options ? 'select' : 'text',
					'class'    => array( 'form-row-wide' ),
					'required' => false,
					'priority' => $field['priority'],
				),
				$options ? array( 'options' => array( '' => __( 'Select an option', 'pagbank-for-woocommerce' ) ) + $options ) : array( 'autocomplete' => 'off' ),
				$attributes[ $key ] ?? array()
			);
		}

		return $fields;
	}

	/**
	 * Give the number and the neighborhood a row each when the complement goes
	 * between them, instead of the row they share without it.
	 *
	 * @param array  $fields The fields to insert.
	 * @param string $type   Either `billing` or `shipping`.
	 * @param bool   $stack  Whether the complement goes between them.
	 */
	private static function stack_address_lines( array $fields, string $type, bool $stack ): array {
		if ( $stack ) {
			$fields[ $type . '_number' ]['class'][0]       = 'form-row-wide';
			$fields[ $type . '_neighborhood' ]['class'][0] = 'form-row-wide';
			$fields[ $type . '_neighborhood' ]['priority'] = self::ADDRESS_2_PRIORITY + 1;
		}

		return $fields;
	}

	/**
	 * Insert the native shipping fields into a WooCommerce shipping fields array.
	 *
	 * Pure transform (no WordPress state) so it can be unit tested.
	 *
	 * @param array $fields   The shipping fields array.
	 * @param array $provides Which field groups to leave out, see resolve_provides().
	 * @param bool  $required Whether the fields should be required (country is Brazil).
	 * @param array $settings The CheckoutFieldsSettings.
	 * @param bool  $postcode_first Whether the postal code comes before the street, see is_postcode_first().
	 */
	public static function insert_shipping_fields( array $fields, array $provides, bool $required, array $settings = array(), bool $postcode_first = false ): array {
		$new_fields = array();
		$settings   = CheckoutFieldsSettings::normalize( $settings );
		$labels     = CheckoutFieldsSettings::labels( $settings );

		if ( empty( $provides['number'] ) ) {
			$new_fields['shipping_number'] = array(
				'label'    => $labels['number'],
				'type'     => 'text',
				'class'    => array( 'form-row-first', 'address-field' ),
				'required' => $required,
				'priority' => 55,
			);
		}

		if ( empty( $provides['neighborhood'] ) ) {
			$new_fields['shipping_neighborhood'] = array(
				'label'    => $labels['neighborhood'],
				'type'     => 'text',
				'class'    => array( 'form-row-last', 'address-field' ),
				'required' => $required && $settings['groups']['neighborhood']['required'],
				'priority' => 56,
			);
		}

		$new_fields = self::stack_address_lines( $new_fields, 'shipping', $postcode_first && isset( $fields['shipping_address_2'] ) && self::has_own_address_lines( $provides ) );

		foreach ( $new_fields as $key => $field ) {
			if ( ! isset( $fields[ $key ] ) ) {
				$fields[ $key ] = $field;
			}
		}

		return $fields;
	}

	/**
	 * Filter callback for `woocommerce_billing_fields`.
	 *
	 * @param array $fields  The billing fields.
	 * @param mixed $country The country of the address, posted or saved.
	 */
	public function add_billing_fields( array $fields, $country = '' ): array {
		$state    = self::plugin_state();
		$provides = self::resolve_provides( $state );

		$result = self::insert_billing_fields( $fields, $provides, self::is_brazil( $country ), $state['settings'], self::is_postcode_first( $state ) );

		$this->registered_document     = isset( $result['billing_persontype'] ) && ! isset( $fields['billing_persontype'] );
		$this->registered_number       = isset( $result['billing_number'] ) && ! isset( $fields['billing_number'] );
		$this->registered_neighborhood = isset( $result['billing_neighborhood'] ) && ! isset( $fields['billing_neighborhood'] );
		$this->registered_cellphone    = isset( $result['billing_cellphone'] ) && ! isset( $fields['billing_cellphone'] );
		$this->registered_extras       = array_values(
			array_filter(
				array_keys( ExtraCheckoutFields::FIELDS ),
				static function ( string $key ) use ( $fields, $result ): bool {
					return isset( $result[ 'billing_' . $key ] ) && ! isset( $fields[ 'billing_' . $key ] );
				}
			)
		);

		return $result;
	}

	/**
	 * Filter callback for `woocommerce_shipping_fields`.
	 *
	 * @param array $fields  The shipping fields.
	 * @param mixed $country The country of the address, posted or saved.
	 */
	public function add_shipping_fields( array $fields, $country = '' ): array {
		$state = self::plugin_state();

		return self::insert_shipping_fields( $fields, self::resolve_provides( $state ), self::is_brazil( $country ), $state['settings'], self::is_postcode_first( $state ) );
	}

	/**
	 * Validate the native fields during the classic checkout submission.
	 *
	 * This is the authoritative validation: the `required` flag set during
	 * field registration reflects the customer country at render time, while
	 * this check uses the posted billing country.
	 *
	 * @param array    $data   The posted checkout data.
	 * @param WP_Error $errors The checkout validation errors.
	 */
	public function validate_checkout_fields( array $data, WP_Error $errors ): void {
		if ( 'BR' !== ( $data['billing_country'] ?? '' ) ) {
			return;
		}

		if ( $this->registered_document ) {
			$this->validate_document_fields( $data, $errors );
		}

		$this->validate_address_fields( $data, $errors );

		if ( $this->registered_cellphone ) {
			$this->validate_cellphone_field( $data, $errors );
		}

		$this->validate_extra_fields( $data, $errors );
	}

	/**
	 * Validate the native fields on the My Account billing address form, and
	 * drop the document values of the unselected person type, like the checkout.
	 *
	 * Runs after WooCommerce copied the submitted values to the customer and
	 * enforced the core required flags; an error notice stops the save.
	 *
	 * @param int         $user_id      User ID.
	 * @param string      $address_type Address type (billing|shipping).
	 * @param array       $address      The address fields.
	 * @param WC_Customer $customer     The customer being saved.
	 */
	public function validate_account_address( int $user_id, string $address_type, array $address, WC_Customer $customer ): void {
		if ( 'billing' !== $address_type || 'BR' !== $customer->get_billing_country() ) {
			return;
		}

		$data = array(
			'billing_persontype' => self::person_type( (string) $customer->get_meta( 'billing_persontype' ) ),
			'billing_cpf'        => (string) $customer->get_meta( 'billing_cpf' ),
			'billing_cnpj'       => (string) $customer->get_meta( 'billing_cnpj' ),
			'billing_company'    => $customer->get_billing_company(),
		);

		$errors = new WP_Error();

		if ( $this->registered_document ) {
			$this->validate_document_fields( $data, $errors );
		}

		// Emptiness is already reported by the core required flag.
		$cellphone = (string) $customer->get_meta( 'billing_cellphone' );

		if ( $this->registered_cellphone && '' !== $cellphone && ! Helpers::is_valid_cellphone( $cellphone ) ) {
			$errors->add( 'billing_cellphone_validation', __( 'Invalid cellphone number.', 'pagbank-for-woocommerce' ) );
		}

		$extras = array(
			'billing_state'      => $customer->get_billing_state(),
			'billing_persontype' => $data['billing_persontype'],
		);

		foreach ( $this->registered_extras as $key ) {
			$extras[ 'billing_' . $key ] = (string) $customer->get_meta( 'billing_' . $key );
		}

		$extras = $this->clean_extra_fields( $extras );
		$this->validate_extra_fields( $extras, $errors );

		foreach ( $errors->get_error_messages() as $message ) {
			wc_add_notice( $message, 'error' );
		}

		if ( $errors->has_errors() ) {
			return;
		}

		foreach ( $this->registered_extras as $key ) {
			$customer->update_meta_data( 'billing_' . $key, $extras[ 'billing_' . $key ] );
		}

		if ( ! $this->registered_document ) {
			return;
		}

		$data = self::clear_document_posted_data( $data, self::company_is_for_everyone() );

		$customer->update_meta_data( 'billing_persontype', $data['billing_persontype'] );
		$customer->update_meta_data( 'billing_cpf', $data['billing_cpf'] );
		$customer->update_meta_data( 'billing_cnpj', $data['billing_cnpj'] );
		$customer->set_billing_company( $data['billing_company'] );
	}

	/**
	 * Drop the document values that do not belong to the selected person
	 * type before WooCommerce persists them.
	 *
	 * The checkout posts every field, including the ones hidden by the
	 * person type toggle — so a partially typed CNPJ would be saved on an
	 * individual order (and vice versa). Individuals keep only the CPF;
	 * legal persons keep the CNPJ and Razão Social, never the CPF.
	 *
	 * @param array $data The posted checkout data.
	 *
	 * @return array|mixed
	 */
	public function clear_unselected_document_fields( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}

		$is_brazil = 'BR' === ( $data['billing_country'] ?? '' );

		if ( $this->registered_document && isset( $data['billing_persontype'] ) ) {
			// A foreign customer has no document: the fields are hidden, but posted.
			if ( $is_brazil ) {
				$data['billing_persontype'] = self::person_type( (string) $data['billing_persontype'] );
				$data                       = self::clear_document_posted_data( $data, self::company_is_for_everyone() );
			} else {
				$data = array_merge( $data, array_fill_keys( array( 'billing_persontype', 'billing_cpf', 'billing_cnpj' ), '' ) );
			}
		}

		if ( $is_brazil ) {
			return $this->clean_extra_fields( $data );
		}

		foreach ( $this->registered_extras as $key ) {
			$data[ 'billing_' . $key ] = '';
		}

		return $data;
	}

	/**
	 * Empty the optional fields the customer did not see, and write the IE the
	 * way the interop meta holds it.
	 *
	 * @param array $data The posted checkout data.
	 */
	private function clean_extra_fields( array $data ): array {
		$values = array();

		foreach ( $this->registered_extras as $key ) {
			$values[ $key ] = (string) ( $data[ 'billing_' . $key ] ?? '' );
		}

		$values = ExtraCheckoutFields::clean( $values, self::extras_person_type( $data ) );

		if ( isset( $values['ie'] ) ) {
			$values['ie'] = ExtraCheckoutFields::interop_ie( $values['ie_indicator'], $values['ie'] );
		}

		foreach ( $values as $key => $value ) {
			$data[ 'billing_' . $key ] = $value;
		}

		return $data;
	}

	/**
	 * Validate the optional fields the customer sees.
	 *
	 * @param array    $data   The posted checkout data, already cleaned.
	 * @param WP_Error $errors The checkout validation errors.
	 */
	private function validate_extra_fields( array $data, WP_Error $errors ): void {
		$person_type = self::extras_person_type( $data );
		$indicator   = (string) ( $data['billing_ie_indicator'] ?? '' );

		foreach ( $this->registered_extras as $key ) {
			if ( ! ExtraCheckoutFields::is_visible( $key, $person_type, $indicator ) ) {
				continue;
			}

			$value = (string) ( $data[ 'billing_' . $key ] ?? '' );
			// A taxpayer always has a number, even when the group is optional.
			$required = 'ie' === $key || CheckoutFieldsSettings::is_required( ExtraCheckoutFields::FIELDS[ $key ]['group'] );
			$message  = '' === $value && $required
				? self::required_field_message( CheckoutFieldsSettings::label( $key ) )
				: ExtraCheckoutFields::error( $key, $value, (string) ( $data['billing_state'] ?? '' ) );

			if ( '' !== $message ) {
				$errors->add( 'billing_' . $key . '_validation', $message );
			}
		}
	}

	/**
	 * The person type that decides which optional fields the customer sees: the
	 * selector may be ours or of Brazilian Market.
	 *
	 * @param array $data The posted checkout data.
	 */
	private static function extras_person_type( array $data ): string {
		$fixed = (string) self::resolve_person_type( self::plugin_state() );

		return '' === $fixed ? (string) ( $data['billing_persontype'] ?? '' ) : $fixed;
	}

	/**
	 * Show a saved optional field the way its input takes it.
	 *
	 * @param mixed $value The saved value.
	 * @param mixed $key   The field key, e.g. `billing_ie`.
	 *
	 * @return mixed
	 */
	public function extra_field_value( $value = '', $key = '' ) {
		$field = is_string( $key ) ? substr( $key, strlen( 'billing_' ) ) : '';

		if ( ! in_array( $field, $this->registered_extras, true ) || ( null !== $value && ! is_string( $value ) ) ) {
			return $value;
		}

		if ( 'ie_indicator' === $field && ! $value ) {
			$customer = function_exists( 'WC' ) ? WC()->customer : null;

			return $customer instanceof WC_Customer ? ExtraCheckoutFields::indicator_for_ie( (string) $customer->get_meta( 'billing_ie' ) ) : $value;
		}

		return ExtraCheckoutFields::to_field( $field, (string) $value );
	}

	/**
	 * Whether individuals are asked for the company name too.
	 */
	private static function company_is_for_everyone(): bool {
		return 'person_type' !== CheckoutFieldsSettings::get()['company_field'];
	}

	/**
	 * The person type of the customer: the only one the store sells to, whatever
	 * was posted or saved, or the selected one.
	 *
	 * @param string $selected The selected person type.
	 */
	private static function person_type( string $selected ): string {
		$fixed = CheckoutFieldsSettings::fixed_person_type();

		return '' === $fixed ? $selected : $fixed;
	}

	/**
	 * Clear the document fields of the unselected person type.
	 *
	 * Pure transform (no WordPress state) so it can be unit tested.
	 *
	 * @param array $data         The posted checkout data.
	 * @param bool  $keep_company Whether individuals also fill in the company name.
	 */
	public static function clear_document_posted_data( array $data, bool $keep_company = false ): array {
		// '1' or anything else defaults to individual (the selector defaults
		// to '1'), mirroring the validation.
		if ( '2' === (string) ( $data['billing_persontype'] ?? '' ) ) {
			$data['billing_cpf'] = '';

			return $data;
		}

		$data['billing_cnpj'] = '';

		// The company field is the Razão Social of legal persons when the
		// document group is ours.
		if ( isset( $data['billing_company'] ) && ! $keep_company ) {
			$data['billing_company'] = '';
		}

		return $data;
	}

	/**
	 * Validate the person type, CPF/CNPJ and company (Razão Social) fields.
	 *
	 * @param array    $data   The posted checkout data.
	 * @param WP_Error $errors The checkout validation errors.
	 */
	private function validate_document_fields( array $data, WP_Error $errors ): void {
		$person_type = (string) ( $data['billing_persontype'] ?? '' );

		if ( '2' === $person_type ) {
			$cnpj = trim( (string) ( $data['billing_cnpj'] ?? '' ) );

			if ( '' === $cnpj ) {
				$errors->add( 'billing_cnpj_validation', self::required_field_message( CheckoutFieldsSettings::label( 'cnpj' ) ) );
			} elseif ( ! Helpers::is_valid_cnpj( $cnpj ) ) {
				$errors->add( 'billing_cnpj_validation', __( 'Invalid CNPJ. Please check the digits you entered.', 'pagbank-for-woocommerce' ) );
			}

			if ( ! self::company_is_for_everyone() && '' === trim( (string) ( $data['billing_company'] ?? '' ) ) ) {
				$errors->add( 'billing_company_validation', self::required_field_message( CheckoutFieldsSettings::label( 'company' ) ) );
			}

			return;
		}

		// '1' or anything else defaults to individual (the selector defaults to '1').
		$cpf = trim( (string) ( $data['billing_cpf'] ?? '' ) );

		if ( '' === $cpf ) {
			$errors->add( 'billing_cpf_validation', self::required_field_message( CheckoutFieldsSettings::label( 'cpf' ) ) );
		} elseif ( ! Helpers::is_valid_cpf( $cpf ) ) {
			$errors->add( 'billing_cpf_validation', __( 'Invalid CPF. Please check the digits you entered.', 'pagbank-for-woocommerce' ) );
		}
	}

	/**
	 * Validate the address number and neighborhood fields.
	 *
	 * @param array    $data   The posted checkout data.
	 * @param WP_Error $errors The checkout validation errors.
	 */
	private function validate_address_fields( array $data, WP_Error $errors ): void {
		$required_fields = array();

		if ( $this->registered_number ) {
			$required_fields['billing_number'] = CheckoutFieldsSettings::label( 'number' );
		}

		if ( $this->registered_neighborhood && CheckoutFieldsSettings::is_required( 'neighborhood' ) ) {
			$required_fields['billing_neighborhood'] = CheckoutFieldsSettings::label( 'neighborhood' );
		}

		foreach ( $required_fields as $key => $label ) {
			if ( '' === trim( (string) ( $data[ $key ] ?? '' ) ) && ! $errors->get_error_message( $key . '_required' ) ) {
				$errors->add( $key . '_validation', self::required_field_message( $label ) );
			}
		}
	}

	/**
	 * Validate the cellphone field.
	 *
	 * @param array    $data   The posted checkout data.
	 * @param WP_Error $errors The checkout validation errors.
	 */
	private function validate_cellphone_field( array $data, WP_Error $errors ): void {
		$cellphone = trim( (string) ( $data['billing_cellphone'] ?? '' ) );

		if ( '' === $cellphone ) {
			if ( CheckoutFieldsSettings::is_required( 'cellphone' ) && ! $errors->get_error_message( 'billing_cellphone_required' ) ) {
				$errors->add( 'billing_cellphone_validation', self::required_field_message( CheckoutFieldsSettings::label( 'cellphone' ) ) );
			}

			return;
		}

		if ( ! Helpers::is_valid_cellphone( $cellphone ) ) {
			$errors->add( 'billing_cellphone_validation', __( 'Invalid cellphone number.', 'pagbank-for-woocommerce' ) );
		}
	}

	/**
	 * Build the standard "required field" validation message.
	 *
	 * @param string $label The field label.
	 */
	private static function required_field_message( string $label ): string {
		// translators: %s: field label.
		return sprintf( __( '%s is a required field.', 'pagbank-for-woocommerce' ), '<strong>' . $label . '</strong>' );
	}

	/**
	 * Normalize the posted CPF value to the formatted representation.
	 *
	 * Keeps the raw input when it does not validate, so validation still
	 * shows the value typed by the customer.
	 *
	 * @param mixed $value The posted value.
	 *
	 * @return mixed
	 */
	public function normalize_cpf_value( $value ) { // phpcs:ignore SlevomatCodingStandard.TypeHints.ReturnTypeHint.MissingNativeTypeHint -- Native mixed hint requires PHP 8.0.
		if ( ! $this->registered_document || ! is_string( $value ) || '' === $value ) {
			return $value;
		}

		return Helpers::is_valid_cpf( $value ) ? Helpers::format_cpf( $value ) : $value;
	}

	/**
	 * Normalize the posted CNPJ value to the formatted representation.
	 *
	 * Alphanumeric-CNPJ aware via the Helpers routing.
	 *
	 * @param mixed $value The posted value.
	 *
	 * @return mixed
	 */
	public function normalize_cnpj_value( $value ) { // phpcs:ignore SlevomatCodingStandard.TypeHints.ReturnTypeHint.MissingNativeTypeHint -- Native mixed hint requires PHP 8.0.
		if ( ! $this->registered_document || ! is_string( $value ) || '' === $value ) {
			return $value;
		}

		return Helpers::is_valid_cnpj( $value ) ? Helpers::format_cnpj( $value ) : $value;
	}

	/**
	 * Normalize the posted cellphone value to the national format.
	 *
	 * @param mixed $value The posted value.
	 *
	 * @return mixed
	 */
	public function normalize_cellphone_value( $value ) { // phpcs:ignore SlevomatCodingStandard.TypeHints.ReturnTypeHint.MissingNativeTypeHint -- Native mixed hint requires PHP 8.0.
		if ( ! $this->registered_cellphone || ! is_string( $value ) || '' === $value ) {
			return $value;
		}

		return Helpers::format_cellphone( $value );
	}

	/**
	 * Enqueue the person type toggle and input masks on the classic checkout.
	 */
	public function enqueue_scripts(): void {
		// has_block() inspects the CURRENT page content (not the configured
		// checkout page like Helpers::is_checkout_block() does), so the script
		// still loads when the classic checkout shortcode is used on another
		// page while the main checkout page uses Blocks.
		$is_classic_checkout = is_checkout() && ! is_wc_endpoint_url( 'order-received' ) && ! is_wc_endpoint_url( 'order-pay' ) && ! has_block( 'woocommerce/checkout' );
		$is_edit_address     = is_account_page() && is_wc_endpoint_url( 'edit-address' );

		if ( ! $is_classic_checkout && ! $is_edit_address ) {
			return;
		}

		$will_add_document = self::is_ours( 'document' );
		$masks             = array_keys( self::resolve_mask_providers( self::plugin_state() ), self::PROVIDED_BY_PAGBANK, true );
		$lookup            = PostcodeLookup::enqueue();
		$phone             = self::enqueue_phone_country( false );
		$address_fields    = array_values( array_filter( array( 'number', 'neighborhood', 'cellphone' ), array( self::class, 'is_ours' ) ) );

		$extras = array();

		foreach ( ExtraCheckoutFields::FIELDS as $key => $field ) {
			if ( self::is_ours( $field['group'] ) ) {
				$extras[ $key ] = array(
					'person_type' => ExtraCheckoutFields::person_type( $key ),
					'required'    => 'ie' === $key || CheckoutFieldsSettings::is_required( $field['group'] ),
				);
			}
		}

		$errors = $will_add_document ? self::document_errors() : array();

		if ( in_array( self::resolve_mask_providers( self::plugin_state() )['postcode'], array( self::PROVIDED_BY_PAGBANK, self::PROVIDED_BY_NOBODY ), true ) ) {
			$errors['postcode'] = __( 'Invalid CEP. Type its 8 digits.', 'pagbank-for-woocommerce' );
		}

		if ( ! $will_add_document && ! $address_fields && ! $extras && ! $errors && ! $masks && ! $lookup && ! $phone ) {
			return;
		}

		// Version with the bundle mtime so browsers pick up new builds even
		// when the plugin version has not changed (e.g. during development).
		$script_path    = plugin_dir_path( PAGBANK_WOOCOMMERCE_FILE_PATH ) . 'dist/public/legacy/checkout-fields.js';
		$script_version = PAGBANK_WOOCOMMERCE_VERSION . ( file_exists( $script_path ) ? '.' . filemtime( $script_path ) : '' );

		wp_enqueue_script(
			'pagbank-checkout-fields',
			plugins_url( 'dist/public/legacy/checkout-fields.js', PAGBANK_WOOCOMMERCE_FILE_PATH ),
			array( 'jquery' ),
			$script_version,
			true
		);

		wp_scripts()->add_data( 'pagbank-checkout-fields', 'pagbank_script', true );

		$config = array(
			'alphanumeric_cnpj' => (bool) Helpers::get_constant_value( 'PAGBANK_FEATURE_FLAG_ALPHANUMERIC_CNPJ_ENABLED', false ),
			'document'          => $will_add_document,
			'masks'             => $masks,
			'lookup'            => $lookup,
			'phone'             => $phone,
			'person_type'       => (string) self::resolve_person_type( self::plugin_state() ),
			'address_fields'    => $address_fields,
			'company'           => ! self::company_is_for_everyone(),
			'extras'            => (object) $extras,
			'no_number'         => self::is_ours( 'number' ) ? self::no_number_label() : '',
			'errors'            => (object) $errors,
		);

		$style_path = plugin_dir_path( PAGBANK_WOOCOMMERCE_FILE_PATH ) . 'dist/styles/public/field-error.css';

		wp_enqueue_style(
			'pagbank-field-error',
			plugins_url( 'dist/styles/public/field-error.css', PAGBANK_WOOCOMMERCE_FILE_PATH ),
			array(),
			PAGBANK_WOOCOMMERCE_VERSION . ( file_exists( $style_path ) ? '.' . filemtime( $style_path ) : '' )
		);

		wp_add_inline_script(
			'pagbank-checkout-fields',
			'window.PagBankCheckoutFieldsConfig = ' . wp_json_encode( $config ) . ';',
			'before'
		);
	}

	/**
	 * What the customer reads below an invalid document.
	 *
	 * @return array{cpf:string,cnpj:string}
	 */
	public static function document_errors(): array {
		return array(
			'cpf'  => __( 'Invalid CPF. Please check the digits you entered.', 'pagbank-for-woocommerce' ),
			'cnpj' => __( 'Invalid CNPJ. Please check the digits you entered.', 'pagbank-for-woocommerce' ),
		);
	}

	/**
	 * The label of the checkbox that fills in the number of an address without
	 * one, or empty when the merchant did not turn it on.
	 */
	public static function no_number_label(): string {
		return CheckoutFieldsSettings::get()['number_shortcut'] ? __( 'No number', 'pagbank-for-woocommerce' ) : '';
	}

	/**
	 * Check if an address is in Brazil.
	 *
	 * Without a country, falls back to the billing one of the customer and then to
	 * the store base location.
	 *
	 * @param mixed $country The country of the address.
	 */
	private static function is_brazil( $country ): bool {
		$country = is_string( $country ) ? $country : '';

		if ( ! $country && function_exists( 'WC' ) && isset( WC()->customer ) && WC()->customer instanceof WC_Customer ) {
			$country = WC()->customer->get_billing_country();
		}

		if ( ! $country ) {
			$base_location = wc_get_base_location();
			$country       = $base_location['country'] ?? '';
		}

		return 'BR' === $country;
	}
}
