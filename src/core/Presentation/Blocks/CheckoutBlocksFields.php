<?php
/**
 * Registers additional checkout fields for WooCommerce Blocks.
 *
 * These fields are required by PagBank API (CPF/CNPJ, number, neighborhood).
 *
 * @package PagBank_WooCommerce\Presentation\Blocks
 */

namespace PagBank_WooCommerce\Presentation\Blocks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields as WooCheckoutFields;
use Automattic\WooCommerce\Blocks\Package;
use PagBank_WooCommerce\Presentation\CheckoutFieldsSettings;
use PagBank_WooCommerce\Presentation\ExtraCheckoutFields;
use PagBank_WooCommerce\Presentation\Helpers;
use PagBank_WooCommerce\Presentation\LegacyCheckoutFields;
use PagBank_WooCommerce\Presentation\PostcodeLookup;
use WC_Customer;
use WC_Order;
use WP_Error;
use WP_REST_Request;

/**
 * Class CheckoutBlocksFields.
 */
class CheckoutBlocksFields {

	/**
	 * Every additional checkout field this plugin may register.
	 */
	public const FIELD_IDS = array(
		'pagbank/persontype',
		'pagbank/cpf',
		'pagbank/cnpj',
		'pagbank/company',
		'pagbank/address-number',
		'pagbank/neighborhood',
		'pagbank/cellphone',
		'pagbank/ie-indicator',
		'pagbank/ie',
		'pagbank/im',
		'pagbank/rg',
		'pagbank/birthdate',
		'pagbank/gender',
	);

	/**
	 * Interop meta suffix of each field. The company has none: it maps to the
	 * core company address field.
	 */
	private const LEGACY_META_SUFFIXES = array(
		'pagbank/persontype'     => 'persontype',
		'pagbank/cpf'            => 'cpf',
		'pagbank/cnpj'           => 'cnpj',
		'pagbank/address-number' => 'number',
		'pagbank/neighborhood'   => 'neighborhood',
		'pagbank/cellphone'      => 'cellphone',
		'pagbank/ie-indicator'   => 'ie_indicator',
		'pagbank/ie'             => 'ie',
		'pagbank/im'             => 'im',
		'pagbank/rg'             => 'rg',
		'pagbank/birthdate'      => 'birthdate',
		'pagbank/gender'         => 'gender',
	);

	/**
	 * Document of the orders older than the person type, no longer registered but still read by ApiHelpers.
	 */
	public const OLD_DOCUMENT_FIELD = 'pagbank/tax-id';

	/**
	 * Instance.
	 */
	private static ?CheckoutBlocksFields $instance = null;

	/**
	 * Fields deregistered from the My Account address pages in this request.
	 *
	 * @var string[]
	 */
	private array $account_field_ids = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'woocommerce_init', array( $this, 'register_additional_checkout_fields' ) );
		// Priority 1000: after any plugin that rewrites the BR locale (the
		// Brazilian Market plugin replaces it with a postcode-only entry).
		add_filter( 'woocommerce_get_country_locale', array( $this, 'pin_brazil_locale_priorities' ), 1000 );
		add_action( 'wp', array( $this, 'maybe_set_default_persontype' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
		add_action( 'woocommerce_set_additional_field_value', array( $this, 'save_field_to_legacy_meta' ), 10, 4 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'clear_hidden_order_fields' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'update_order_copies' ), 10, 2 );
		add_action( 'woocommerce_blocks_validate_location_address_fields', array( $this, 'validate_state_registration' ), 10, 3 );
		add_action( 'wp', array( $this, 'maybe_deregister_on_my_account' ) );
		add_filter( 'woocommerce_my_account_edit_address_field_value', array( $this, 'fill_edit_address_value' ), 10, 2 );
		// Priority 5: WooCommerce Subscriptions ends the request at 10 when the address is of a single subscription.
		add_action( 'woocommerce_customer_save_address', array( $this, 'mirror_account_address_to_fields' ), 5, 4 );

		foreach ( array_merge( array_keys( self::LEGACY_META_SUFFIXES ), array( 'pagbank/company' ) ) as $field_id ) {
			add_filter( 'woocommerce_get_default_value_for_' . $field_id, array( $this, 'default_from_legacy_meta' ), 10, 3 );
		}
	}

	/**
	 * Get instance.
	 */
	public static function get_instance(): CheckoutBlocksFields {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Enqueue scripts and styles for checkout blocks fields.
	 */
	public function enqueue_scripts(): void {
		// Version with the bundle mtime so browsers pick up new builds even
		// when the plugin version has not changed (e.g. during development).
		$style_path    = plugin_dir_path( PAGBANK_WOOCOMMERCE_FILE_PATH ) . 'dist/styles/blocks/checkout-fields.css';
		$style_version = PAGBANK_WOOCOMMERCE_VERSION . ( file_exists( $style_path ) ? '.' . filemtime( $style_path ) : '' );

		wp_register_style(
			'pagbank-checkout-blocks-fields',
			plugins_url( 'dist/styles/blocks/checkout-fields.css', PAGBANK_WOOCOMMERCE_FILE_PATH ),
			array(),
			$style_version,
			'all'
		);

		wp_enqueue_style( 'pagbank-checkout-blocks-fields' );

		// Input masks, address lookup, "no number" checkbox and address card.
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return;
		}

		$no_number = self::is_ours( 'number' ) ? LegacyCheckoutFields::no_number_label() : '';

		$masks  = array_keys( LegacyCheckoutFields::resolve_blocks_mask_providers( LegacyCheckoutFields::plugin_state() ), LegacyCheckoutFields::PROVIDED_BY_PAGBANK, true );
		$lookup = PostcodeLookup::enqueue();
		$phone  = LegacyCheckoutFields::enqueue_phone_country( true );

		if ( ! self::is_ours( 'document' ) && ! self::is_ours( 'cellphone' ) && ! $masks && ! $lookup && ! $phone && '' === $no_number ) {
			return;
		}

		$script_path    = plugin_dir_path( PAGBANK_WOOCOMMERCE_FILE_PATH ) . 'dist/public/blocks/checkout-fields.js';
		$script_version = PAGBANK_WOOCOMMERCE_VERSION . ( file_exists( $script_path ) ? '.' . filemtime( $script_path ) : '' );

		wp_enqueue_script(
			'pagbank-blocks-checkout-fields',
			plugins_url( 'dist/public/blocks/checkout-fields.js', PAGBANK_WOOCOMMERCE_FILE_PATH ),
			array(),
			$script_version,
			true
		);

		wp_scripts()->add_data( 'pagbank-blocks-checkout-fields', 'pagbank_script', true );

		$config = array(
			'alphanumeric_cnpj' => (bool) Helpers::get_constant_value( 'PAGBANK_FEATURE_FLAG_ALPHANUMERIC_CNPJ_ENABLED', false ),
			'masks'             => $masks,
			'lookup'            => $lookup,
			'phone'             => $phone,
			'no_number'         => $no_number,
			'errors'            => (object) ( self::is_ours( 'document' ) ? LegacyCheckoutFields::document_errors() : array() ),
		);

		wp_add_inline_script(
			'pagbank-blocks-checkout-fields',
			'window.PagBankBlocksCheckoutFieldsConfig = ' . wp_json_encode( $config ) . ';',
			'before'
		);
	}

	/**
	 * Pin the BR locale priorities of the core address fields.
	 *
	 * The Blocks address form sorts fields by the defaultFields indexes
	 * (country 1, first_name 10, ..., address_1 40) overridden by the
	 * country locale (country 40, address_1 50, ...). Plugins can rewrite
	 * the BR locale — the Brazilian Market plugin replaces it with a
	 * postcode-only entry, which silently switches the whole scale and
	 * scrambles our field indexes. Filling the missing anchors keeps the
	 * scale stable in every scenario; existing overrides (e.g. the BM
	 * postcode at 45) are preserved.
	 *
	 * When the postal code fills in the address, it comes right before the
	 * street. The classic checkout and My Account sort by the same locale, in
	 * PHP and in address-i18n.js.
	 *
	 * @param array|mixed $locale Country locales.
	 *
	 * @return array|mixed
	 */
	public function pin_brazil_locale_priorities( $locale ) {
		if ( ! is_array( $locale ) ) {
			return $locale;
		}

		// The company (30) and the phone (100) are there by default. WooCommerce 9.9 warns
		// about fields only the locale has, when it does not say whether they are required.
		$anchors = array(
			'first_name' => 10,
			'last_name'  => 20,
			'country'    => 40,
			'address_1'  => 50,
			'address_2'  => 60,
			'city'       => 70,
			'state'      => 80,
			'postcode'   => 90,
		);

		$state = LegacyCheckoutFields::plugin_state();

		if ( LegacyCheckoutFields::is_postcode_first( $state ) ) {
			$anchors['address_1'] = 51;
			$anchors['postcode']  = (int) ( $locale['BR']['address_1']['priority'] ?? $anchors['address_1'] ) - 1;

			if ( LegacyCheckoutFields::has_own_address_lines( LegacyCheckoutFields::resolve_provides( $state ) ) ) {
				$anchors['address_2'] = LegacyCheckoutFields::ADDRESS_2_PRIORITY;
			}
		}

		foreach ( $anchors as $key => $priority ) {
			if ( ! isset( $locale['BR'][ $key ]['priority'] ) ) {
				$locale['BR'][ $key ]['priority'] = $priority;
			}
		}

		// The core company field, when the store shows it, holds the Razão Social.
		// Renamed only on request: individuals see it too on this checkout.
		$company_label = CheckoutFieldsSettings::get()['labels']['company'];

		if ( '' !== $company_label && self::is_ours( 'document' ) ) {
			$locale['BR']['company']['label'] = $company_label;
		}

		$company_field = CheckoutFieldsSettings::get()['company_field'];

		if ( 'person_type' !== $company_field && self::is_ours( 'document' ) ) {
			$locale['BR']['company']['required'] = 'required' === $company_field;
		}

		return $locale;
	}

	/**
	 * Register additional checkout fields for Blocks.
	 */
	public function register_additional_checkout_fields(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}

		$labels = CheckoutFieldsSettings::labels();

		// Gated per group: LinkNacional covers document, number and neighborhood
		// behind independent settings, so one of theirs being on must not suppress
		// the rest of ours.

		// Field indexes are relative to the BR locale scale pinned by
		// pin_brazil_locale_priorities() (first_name 10, last_name 20,
		// company 30, country 40, address_1 50, address_2 60, city 70,
		// state 80, postcode 90, phone 100), which overrides the raw
		// defaultFields indexes and is stable regardless of other plugins.

		$person_type    = CheckoutFieldsSettings::fixed_person_type();
		$not_individual = '' === $person_type ? self::any_rule( self::rule_country_is_not_brazil(), self::rule_persontype_is_legal_person() ) : self::rule_country_is_not_brazil();
		$not_company    = '' === $person_type ? self::any_rule( self::rule_country_is_not_brazil(), self::rule_persontype_is_not_legal_person() ) : self::rule_country_is_not_brazil();

		if ( self::is_ours( 'document' ) && '' === $person_type ) {
			// Person type selector - shown only for Brazil. Mirrors the classic
			// checkout experience: Pessoa física shows the CPF field; Pessoa
			// jurídica shows the CNPJ and Razão Social fields. Rendered right
			// after the country field, which drives its visibility.
			woocommerce_register_additional_checkout_field(
				array(
					'id'                         => 'pagbank/persontype',
					'index'                      => 41,
					'label'                      => $labels['persontype'],
					// The field is only visible when it is effectively required
					// (Brazil), so never show the "(optional)" suffix.
					'optionalLabel'              => $labels['persontype'],
					'location'                   => 'address',
					'type'                       => 'select',
					'show_in_order_confirmation' => false,
					'options'                    => array(
						array(
							'value' => '1',
							'label' => _x( 'Individual', 'person type', 'pagbank-for-woocommerce' ),
						),
						array(
							'value' => '2',
							'label' => _x( 'Company', 'person type', 'pagbank-for-woocommerce' ),
						),
					),
					'required'                   => self::rule_country_is_brazil(),
					'hidden'                     => self::rule_country_is_not_brazil(),
				)
			);
		}

		if ( self::is_ours( 'document' ) && '2' !== $person_type ) {
			// CPF - visible for Brazil while the person type is not legal person
			// (an empty selection defaults to Pessoa física, like the classic
			// checkout). Hidden fields are never required, so requiring for
			// Brazil is enough.
			woocommerce_register_additional_checkout_field(
				array(
					'id'                         => 'pagbank/cpf',
					'index'                      => 42,
					'label'                      => $labels['cpf'],
					'optionalLabel'              => $labels['cpf'],
					'location'                   => 'address',
					'type'                       => 'text',
					'show_in_order_confirmation' => false,
					'required'                   => self::rule_country_is_brazil(),
					'hidden'                     => $not_individual,
					'sanitize_callback'          => function ( $field_value ) {
						$value = (string) $field_value;

						return Helpers::is_valid_cpf( $value ) ? Helpers::format_cpf( $value ) : $field_value;
					},
					'validate_callback'          => function ( $field_value ) {
						$value = (string) $field_value;

						if ( '' !== $value && ! Helpers::is_valid_cpf( $value ) ) {
							return new WP_Error( 'invalid_cpf', __( 'Invalid CPF. Please check the digits you entered.', 'pagbank-for-woocommerce' ) );
						}
					},
				)
			);
		}

		if ( self::is_ours( 'document' ) && '1' !== $person_type ) {
			// CNPJ - visible only for Brazil legal persons. Accepts the new
			// alphanumeric format when the feature flag is enabled.
			woocommerce_register_additional_checkout_field(
				array(
					'id'                         => 'pagbank/cnpj',
					'index'                      => 43,
					'label'                      => $labels['cnpj'],
					'optionalLabel'              => $labels['cnpj'],
					'location'                   => 'address',
					'type'                       => 'text',
					'show_in_order_confirmation' => false,
					'required'                   => self::rule_country_is_brazil(),
					'hidden'                     => $not_company,
					'sanitize_callback'          => function ( $field_value ) {
						$value = (string) $field_value;

						return Helpers::is_valid_cnpj( $value ) ? Helpers::format_cnpj( $value ) : $field_value;
					},
					'validate_callback'          => function ( $field_value ) {
						$value = (string) $field_value;

						if ( '' !== $value && ! Helpers::is_valid_cnpj( $value ) ) {
							return new WP_Error( 'invalid_cnpj', __( 'Invalid CNPJ. Please check the digits you entered.', 'pagbank-for-woocommerce' ) );
						}
					},
				)
			);

		}

		// Razão Social - only when the store hides the core company field
		// (otherwise the Blocks checkout already offers it). For legal persons
		// alone, unless the merchant asks everyone for it.
		$company_field = CheckoutFieldsSettings::get()['company_field'];
		$for_everyone  = 'person_type' !== $company_field;

		if ( self::is_ours( 'document' ) && ( $for_everyone || '1' !== $person_type ) && 'hidden' === get_option( 'woocommerce_checkout_company_field', 'optional' ) ) {
			$company = array(
				'id'                         => 'pagbank/company',
				'index'                      => 44,
				'label'                      => $labels['company'],
				'location'                   => 'address',
				'type'                       => 'text',
				'show_in_order_confirmation' => false,
				'required'                   => 'optional' === $company_field ? false : self::rule_country_is_brazil(),
				'hidden'                     => $for_everyone ? self::rule_country_is_not_brazil() : $not_company,
			);

			woocommerce_register_additional_checkout_field( $for_everyone ? $company : array_merge( $company, array( 'optionalLabel' => $labels['company'] ) ) );
		}

		$this->register_extra_fields( $labels );

		if ( self::is_ours( 'number' ) ) {
			// Billing number - between address_1 (50, or 51 after the postal code) and address_2.
			woocommerce_register_additional_checkout_field(
				array(
					'id'                         => 'pagbank/address-number',
					'index'                      => 52,
					'label'                      => $labels['number'],
					'location'                   => 'address',
					'type'                       => 'text',
					'show_in_order_confirmation' => false,
					'required'                   => self::rule_country_is_brazil(),
					'hidden'                     => self::rule_country_is_not_brazil(),
				)
			);
		}

		if ( self::is_ours( 'neighborhood' ) ) {
			// Billing neighborhood.
			woocommerce_register_additional_checkout_field(
				array(
					'id'                         => 'pagbank/neighborhood',
					'index'                      => 53,
					'label'                      => $labels['neighborhood'],
					'location'                   => 'address',
					'type'                       => 'text',
					'show_in_order_confirmation' => false,
					'required'                   => CheckoutFieldsSettings::is_required( 'neighborhood' ) ? self::rule_country_is_brazil() : false,
					'hidden'                     => self::rule_country_is_not_brazil(),
				)
			);
		}

		if ( self::is_ours( 'cellphone' ) ) {
			// Cellphone - before the optional core phone (100).
			$cellphone_required = CheckoutFieldsSettings::is_required( 'cellphone' );

			woocommerce_register_additional_checkout_field(
				array(
					'id'                         => 'pagbank/cellphone',
					'index'                      => 99,
					'label'                      => $labels['cellphone'],
					'location'                   => 'address',
					'type'                       => 'text',
					'show_in_order_confirmation' => false,
					'required'                   => $cellphone_required ? self::rule_country_is_brazil() : false,
					'hidden'                     => self::rule_country_is_not_brazil(),
					'sanitize_callback'          => function ( $field_value ) {
						return Helpers::format_cellphone( (string) $field_value );
					},
					'validate_callback'          => function ( $field_value ) {
						if ( '' !== (string) $field_value && ! Helpers::is_valid_cellphone( (string) $field_value ) ) {
							return new WP_Error( 'invalid_cellphone', __( 'Invalid cellphone number.', 'pagbank-for-woocommerce' ) );
						}

						return null;
					},
				)
			);
		}
	}

	/**
	 * Register the optional fields that are ours: state and municipal
	 * registration, RG, date of birth and gender.
	 *
	 * @param array<string,string> $labels The label of each field.
	 */
	private function register_extra_fields( array $labels ): void {
		$person_type = (string) LegacyCheckoutFields::resolve_blocks_person_type( LegacyCheckoutFields::plugin_state() );

		foreach ( ExtraCheckoutFields::FIELDS as $key => $extra ) {
			if ( ! self::is_ours( $extra['group'] ) ) {
				continue;
			}

			$hidden   = array( self::rule_country_is_not_brazil() );
			$expected = '' === $person_type ? ExtraCheckoutFields::person_type( $key ) : '';

			if ( '' !== $expected ) {
				$hidden[] = '2' === $expected ? self::rule_persontype_is_not_legal_person() : self::rule_persontype_is_legal_person();
			}

			if ( 'ie' === $key ) {
				$hidden[] = self::address_rule( ExtraCheckoutFields::FIELDS['ie_indicator']['block_id'], array( 'not' => array( 'const' => ExtraCheckoutFields::TAXPAYER ) ) );
			}

			// A taxpayer always has a number, even when the group is optional.
			$required = 'ie' === $key || CheckoutFieldsSettings::is_required( $extra['group'] );
			$options  = ExtraCheckoutFields::options( $key );
			$field    = array(
				'id'                         => $extra['block_id'],
				'index'                      => $extra['priority'],
				'label'                      => $labels[ $key ],
				'location'                   => 'address',
				'type'                       => $options ? 'select' : 'text',
				'show_in_order_confirmation' => false,
				'required'                   => $required ? self::rule_country_is_brazil() : false,
				'hidden'                     => self::any_rule( ...$hidden ),
			);

			if ( $required ) {
				// Hidden from whoever does not need it, so never "(optional)".
				$field['optionalLabel'] = $labels[ $key ];
			}

			if ( $options ) {
				$field['placeholder'] = __( 'Select an option', 'pagbank-for-woocommerce' );
				$field['options']     = array_map(
					static function ( $value, string $label ): array {
						return array(
							'value' => (string) $value,
							'label' => $label,
						);
					},
					array_keys( $options ),
					$options
				);
			} else {
				$field['sanitize_callback'] = static function ( $field_value ) use ( $key ) {
					return ExtraCheckoutFields::to_field( $key, ExtraCheckoutFields::sanitize( $key, (string) $field_value ), true );
				};
				$field['validate_callback'] = static function ( $field_value ) use ( $key ) {
					$message = ExtraCheckoutFields::error( $key, (string) $field_value );

					return '' === $message ? null : new WP_Error( 'invalid_' . $key, $message );
				};
			}

			woocommerce_register_additional_checkout_field( $field );
		}
	}

	/**
	 * Check the digits of the state registration, which depend on the state of
	 * the address and so are out of reach of the validation of the field.
	 *
	 * @param mixed $errors The errors to add to.
	 * @param mixed $fields The address, additional fields included.
	 * @param mixed $group  The address (billing|shipping).
	 */
	public function validate_state_registration( $errors = null, $fields = array(), $group = '' ): void {
		if ( ! $errors instanceof WP_Error || ! is_array( $fields ) || 'billing' !== $group || 'BR' !== ( $fields['country'] ?? '' ) || ! self::is_ours( 'ie' ) ) {
			return;
		}

		if ( in_array( 'pagbank/ie', self::order_hidden_fields( $fields ), true ) ) {
			return;
		}

		$message = ExtraCheckoutFields::error( 'ie', (string) ( $fields['pagbank/ie'] ?? '' ), (string) ( $fields['state'] ?? '' ) );

		if ( '' !== $message ) {
			$errors->add( 'invalid_ie', $message );
		}
	}

	/**
	 * Whether this plugin shows a field group on the Blocks checkout.
	 *
	 * @param string $group One of the CheckoutFieldsSettings::GROUPS.
	 */
	private static function is_ours( string $group ): bool {
		return ! LegacyCheckoutFields::resolve_blocks_provides( LegacyCheckoutFields::plugin_state() )[ $group ];
	}

	/**
	 * Default the person type to Pessoa física on the checkout page.
	 *
	 * The additional checkout fields API has no default-value option: the
	 * select hydrates from the customer's stored value, which is empty for
	 * new customers. Persist '1' (individual) when empty so the selector
	 * starts as Pessoa física, matching the classic checkout behavior. Runs
	 * before the Blocks hydration reads the customer object.
	 */
	public function maybe_set_default_persontype(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || ! function_exists( 'WC' ) || empty( WC()->customer ) ) {
			return;
		}

		if ( ! self::is_ours( 'document' ) || '' !== CheckoutFieldsSettings::fixed_person_type() ) {
			return;
		}

		if ( ! class_exists( Package::class ) ) {
			return;
		}

		try {
			$checkout_fields = Package::container()->get( WooCheckoutFields::class );

			foreach ( array( 'billing', 'shipping' ) as $group ) {
				$current = $checkout_fields->get_field_from_object( 'pagbank/persontype', WC()->customer, $group );

				if ( empty( $current ) ) {
					$checkout_fields->persist_field_for_customer( 'pagbank/persontype', '1', WC()->customer, $group );
				}
			}
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/**
	 * Conditional rule about one property of the address.
	 *
	 * Evaluated against the checkout document object (Opis JSON Schema); the
	 * address-location additional fields live inside `customer.address`
	 * alongside the core address properties. A `properties` check passes when the
	 * property is missing, so a rule that needs it there must say so.
	 *
	 * The properties of the document come at the top level because WooCommerce 9.9
	 * does not take a whole schema there: it ignores one, and shows every field.
	 *
	 * @param string $property Address property, e.g. `country`.
	 * @param array  $schema   Schema of its value.
	 * @param bool   $present  Whether a missing property fails the rule.
	 */
	private static function address_rule( string $property, array $schema, bool $present = false ): array {
		return array(
			'customer' => array(
				'properties' => array(
					'address' => array_merge(
						array( 'properties' => array( $property => $schema ) ),
						$present ? array( 'required' => array( $property ) ) : array()
					),
				),
			),
		);
	}

	/**
	 * Conditional rule: any of the address rules.
	 *
	 * @param array ...$rules Rules from address_rule().
	 */
	private static function any_rule( array ...$rules ): array {
		return array( 'customer' => array( 'anyOf' => array_column( $rules, 'customer' ) ) );
	}

	/**
	 * Conditional rule: the address country is Brazil.
	 */
	private static function rule_country_is_brazil(): array {
		return self::address_rule( 'country', array( 'const' => 'BR' ) );
	}

	/**
	 * Conditional rule: the address country is not Brazil.
	 */
	private static function rule_country_is_not_brazil(): array {
		return self::address_rule( 'country', array( 'not' => array( 'const' => 'BR' ) ) );
	}

	/**
	 * Conditional rule: the person type is legal person (CNPJ). A missing one is
	 * not, so the CPF stays visible before any selection is made.
	 */
	private static function rule_persontype_is_legal_person(): array {
		return self::address_rule( 'pagbank/persontype', array( 'const' => '2' ), true );
	}

	/**
	 * Conditional rule: the person type is not legal person.
	 *
	 * A missing or empty selection counts as not legal person, so the CNPJ
	 * and Razão Social fields stay hidden by default (Pessoa física).
	 */
	private static function rule_persontype_is_not_legal_person(): array {
		return self::address_rule( 'pagbank/persontype', array( 'not' => array( 'const' => '2' ) ) );
	}

	/**
	 * Save field values to legacy meta keys for compatibility with existing code.
	 *
	 * This method maps the new checkout block fields to the interop meta keys
	 * used by the classic checkout, the My Account address form and other
	 * parts of the plugin.
	 *
	 * @param string $key       Field key.
	 * @param mixed  $value     Field value.
	 * @param string $group     Field group (billing, shipping, other).
	 * @param object $wc_object WooCommerce object (WC_Order or WC_Customer).
	 */
	public function save_field_to_legacy_meta( string $key, $value, string $group, object $wc_object ): void {
		$is_order = $wc_object instanceof WC_Order;

		if ( ! $is_order && ! ( $wc_object instanceof WC_Customer ) ) {
			return;
		}

		if ( 'pagbank/company' === $key ) {
			// Razão Social maps to the core company address field.
			if ( 'billing' === $group ) {
				$wc_object->set_billing_company( (string) $value );
			} elseif ( 'shipping' === $group ) {
				$wc_object->set_shipping_company( (string) $value );
			}

			return;
		}

		if ( 'pagbank/persontype' === $key && ! in_array( (string) $value, array( '1', '2' ), true ) ) {
			return;
		}

		$meta_key = self::legacy_meta_key( $key, $group, $is_order );

		if ( '' === $meta_key ) {
			return;
		}

		$wc_object->update_meta_data( $meta_key, 'pagbank/birthdate' === $key ? ExtraCheckoutFields::to_field( 'birthdate', (string) $value ) : (string) $value );

		// The interop IE depends on two fields, saved one at a time.
		if ( 'pagbank/ie' === $key || 'pagbank/ie-indicator' === $key ) {
			$indicator = 'pagbank/ie' === $key ? $wc_object->get_meta( self::blocks_meta_key( $group, 'pagbank/ie-indicator' ) ) : $value;
			$ie        = 'pagbank/ie' === $key ? $value : $wc_object->get_meta( self::blocks_meta_key( $group, 'pagbank/ie' ) );

			$wc_object->update_meta_data( self::legacy_meta_key( 'pagbank/ie', $group, $is_order ), ExtraCheckoutFields::interop_ie( (string) $indicator, (string) $ie ) );
		}

		// Without the selector, the document is what tells the person type.
		$person_type = CheckoutFieldsSettings::fixed_person_type();

		if ( '' !== $person_type && '' !== (string) $value && in_array( $key, array( 'pagbank/cpf', 'pagbank/cnpj' ), true ) ) {
			$wc_object->update_meta_data( self::legacy_meta_key( 'pagbank/persontype', $group, $is_order ), $person_type );
		}

		// Whoever persists a customer field saves the customer afterwards; saving
		// here would write a half-updated session customer.
		if ( $is_order ) {
			$wc_object->save_meta_data();
		}
	}

	/**
	 * Empty the fields the customer did not see before the order is paid.
	 *
	 * WooCommerce saves hidden fields too, so an order could carry the CNPJ of an
	 * earlier choice next to the CPF, or a document in a foreign address.
	 *
	 * @param mixed $order   The order being placed.
	 * @param mixed $request The checkout request.
	 */
	public function clear_hidden_order_fields( $order = null, $request = null ): void {
		if ( ! $order instanceof WC_Order || ! $request instanceof WP_REST_Request || 'POST' !== $request->get_method() ) {
			return;
		}

		try {
			$checkout_fields = Package::container()->get( WooCheckoutFields::class );

			foreach ( array( 'billing', 'shipping' ) as $group ) {
				$address = array( 'country' => 'billing' === $group ? $order->get_billing_country() : $order->get_shipping_country() );

				foreach ( array( 'pagbank/persontype', 'pagbank/ie-indicator' ) as $field_id ) {
					$address[ $field_id ] = $order->get_meta( self::blocks_meta_key( $group, $field_id ) );
				}

				foreach ( self::order_hidden_fields( $address ) as $field_id ) {
					if ( ! $checkout_fields->is_field( $field_id ) ) {
						continue;
					}

					// WooCommerce 9.9 already sends a hidden field empty, and the interop meta ignores an empty person type.
					$legacy_key = self::legacy_meta_key( $field_id, $group, true );

					if ( 'pagbank/persontype' === $field_id && '' !== (string) $order->get_meta( $legacy_key ) ) {
						$order->update_meta_data( $legacy_key, '' );
					}

					if ( '' !== (string) $order->get_meta( self::blocks_meta_key( $group, $field_id ) ) ) {
						$checkout_fields->persist_field_for_order( $field_id, '', $order, $group, false );
					}
				}
			}
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/**
	 * Give the fields the Blocks checkout left on an order what the classic checkout received.
	 *
	 * A renewal carries the ones of its subscription, and ApiHelpers reads them first.
	 *
	 * @param mixed $order The order being placed.
	 * @param mixed $data  The posted data.
	 */
	public function update_order_copies( $order = null, $data = array() ): void {
		if ( ! $order instanceof WC_Order || ! is_array( $data ) ) {
			return;
		}

		foreach ( array_keys( $data ) as $key ) {
			$field    = self::blocks_field_for_legacy_key( (string) $key );
			$meta_key = $field ? self::blocks_meta_key( $field['group'], $field['id'] ) : '';

			if ( $field && $order->meta_exists( $meta_key ) ) {
				$order->update_meta_data( $meta_key, self::from_legacy_value( $field['id'], (string) $order->get_meta( '_' . $key ) ) );
			}
		}

		$company_key = self::blocks_meta_key( 'billing', 'pagbank/company' );

		if ( isset( $data['billing_company'] ) && $order->meta_exists( $company_key ) ) {
			$order->update_meta_data( $company_key, $order->get_billing_company() );
		}

		if ( isset( $data['billing_cpf'] ) || isset( $data['billing_cnpj'] ) ) {
			$order->delete_meta_data( self::blocks_meta_key( 'billing', self::OLD_DOCUMENT_FIELD ) );
		}
	}

	/**
	 * The fields hidden from an address, with the settings of the store.
	 *
	 * @param array $address The address, additional fields included.
	 *
	 * @return string[]
	 */
	private static function order_hidden_fields( array $address ): array {
		$fixed = (string) LegacyCheckoutFields::resolve_blocks_person_type( LegacyCheckoutFields::plugin_state() );

		return self::hidden_fields(
			(string) ( $address['country'] ?? '' ),
			'' === $fixed ? (string) ( $address['pagbank/persontype'] ?? '' ) : $fixed,
			(string) ( $address['pagbank/ie-indicator'] ?? '' ),
			'person_type' !== CheckoutFieldsSettings::get()['company_field']
		);
	}

	/**
	 * The fields hidden from an address.
	 *
	 * @param string $country              Country of the address.
	 * @param string $person_type          Person type, '1' or empty (individual) or '2' (company).
	 * @param string $indicator            Taxpayer indicator.
	 * @param bool   $company_for_everyone Whether individuals fill in the company name too.
	 *
	 * @return string[]
	 */
	public static function hidden_fields( string $country, string $person_type, string $indicator = '', bool $company_for_everyone = false ): array {
		if ( 'BR' !== $country ) {
			return self::FIELD_IDS;
		}

		$hidden = '2' === $person_type ? array( 'pagbank/cpf' ) : array( 'pagbank/cnpj' );

		if ( '2' !== $person_type && ! $company_for_everyone ) {
			$hidden[] = 'pagbank/company';
		}

		foreach ( ExtraCheckoutFields::FIELDS as $key => $extra ) {
			if ( ! ExtraCheckoutFields::is_visible( $key, $person_type, $indicator ) ) {
				$hidden[] = $extra['block_id'];
			}
		}

		return $hidden;
	}

	/**
	 * Remove the fields from the My Account address pages.
	 *
	 * WooCommerce adds every address-location additional field to the edit
	 * address form, where the classic fields (ours or a third-party plugin's)
	 * already collect the same data. Deregistering, rather than filtering the
	 * form, also keeps WooCommerce from saving the missing fields as empty.
	 */
	public function maybe_deregister_on_my_account(): void {
		if ( ! function_exists( 'is_account_page' ) || ! is_account_page() || ! is_wc_endpoint_url( 'edit-address' ) ) {
			return;
		}

		$this->account_field_ids = self::deregister_fields( self::FIELD_IDS );
	}

	/**
	 * Deregister additional checkout fields for the current request.
	 *
	 * @param string[] $field_ids Field IDs.
	 *
	 * @return string[] The IDs that were registered and are now removed.
	 */
	public static function deregister_fields( array $field_ids ): array {
		if ( ! class_exists( Package::class ) ) {
			return array();
		}

		try {
			$checkout_fields = Package::container()->get( WooCheckoutFields::class );
		} catch ( \Throwable $e ) {
			return array();
		}

		// `deregister_checkout_field()` is marked @internal in WooCommerce and has
		// no public equivalent; degrade to keeping the fields if it ever goes away.
		if ( ! ( $checkout_fields instanceof WooCheckoutFields ) || ! method_exists( $checkout_fields, 'deregister_checkout_field' ) ) {
			return array();
		}

		$removed = array();

		foreach ( $field_ids as $field_id ) {
			if ( $checkout_fields->is_field( $field_id ) ) {
				$checkout_fields->deregister_checkout_field( $field_id );
				$removed[] = $field_id;
			}
		}

		return $removed;
	}

	/**
	 * Prefill an empty classic field on the My Account edit address form with
	 * the value saved by the Blocks checkout.
	 *
	 * @param mixed  $value The stored user meta value.
	 * @param string $key   The address field key.
	 *
	 * @return mixed
	 */
	public function fill_edit_address_value( $value, string $key ) {
		if ( ! empty( $value ) ) {
			return $value;
		}

		$fallback = self::get_customer_meta( get_current_user_id(), $key );

		return '' === $fallback ? $value : $fallback;
	}

	/**
	 * Copy the classic fields saved on the My Account address form to the
	 * Blocks fields, so the next Blocks checkout prefills the new values.
	 *
	 * Core's own callback on this hook defaults `$address` and `$customer`,
	 * both added in WooCommerce 9.8.
	 *
	 * @param mixed $user_id      User ID.
	 * @param mixed $address_type Address type (billing|shipping).
	 * @param mixed $address      The address fields of the submitted form.
	 * @param mixed $customer     The saved customer.
	 */
	public function mirror_account_address_to_fields( $user_id = 0, $address_type = '', $address = array(), $customer = null ): void {
		if ( empty( $this->account_field_ids ) || ! is_array( $address ) ) {
			return;
		}

		if ( ! ( $customer instanceof WC_Customer ) ) {
			if ( (int) $user_id <= 0 ) {
				return;
			}

			$customer = new WC_Customer( (int) $user_id );
		}

		$changed = false;

		if ( 'billing' === $address_type && in_array( 'pagbank/company', $this->account_field_ids, true ) ) {
			$customer->update_meta_data( self::blocks_meta_key( 'billing', 'pagbank/company' ), $customer->get_billing_company() );
			$changed = true;
		}

		foreach ( array_keys( $address ) as $key ) {
			$field = self::blocks_field_for_legacy_key( (string) $key );

			if ( ! $field || $address_type !== $field['group'] || ! in_array( $field['id'], $this->account_field_ids, true ) ) {
				continue;
			}

			$meta_key = self::blocks_meta_key( $field['group'], $field['id'] );

			$customer->update_meta_data( $meta_key, self::from_legacy_value( $field['id'], (string) $customer->get_meta( (string) $key ) ) );
			$changed = true;
		}

		if ( $changed ) {
			$customer->save_meta_data();
		}
	}

	/**
	 * Default an empty field to the interop meta saved by the classic checkout,
	 * the My Account form or a third-party plugin.
	 *
	 * @param mixed $value     The default value (null).
	 * @param mixed $group     The field group (billing|shipping|other).
	 * @param mixed $wc_object The object the field is read from.
	 *
	 * @return mixed
	 */
	public function default_from_legacy_meta( $value = null, $group = '', $wc_object = null ) {
		if ( null !== $value || ! ( $wc_object instanceof WC_Customer ) ) {
			return $value;
		}

		$field_id = substr( current_filter(), strlen( 'woocommerce_get_default_value_for_' ) );

		if ( 'pagbank/company' === $field_id ) {
			return self::default_company( $wc_object, (string) $group ) ?? $value;
		}

		$meta_key = self::legacy_meta_key( $field_id, (string) $group, false );

		if ( '' === $meta_key ) {
			return $value;
		}

		$legacy = self::from_legacy_value( $field_id, (string) $wc_object->get_meta( $meta_key ) );

		if ( 'pagbank/ie-indicator' === $field_id && '' === $legacy ) {
			$legacy = ExtraCheckoutFields::indicator_for_ie( (string) $wc_object->get_meta( self::legacy_meta_key( 'pagbank/ie', (string) $group, false ) ) );
		}

		return '' === $legacy ? $value : $legacy;
	}

	/**
	 * Turn an interop value into the value of its Blocks field.
	 *
	 * @param string $field_id Field ID.
	 * @param string $value    The interop value.
	 */
	public static function from_legacy_value( string $field_id, string $value ): string {
		$key = self::LEGACY_META_SUFFIXES[ $field_id ];

		return isset( ExtraCheckoutFields::FIELDS[ $key ] ) ? ExtraCheckoutFields::to_field( $key, $value, true ) : $value;
	}

	/**
	 * The company name saved in the core address field, for a legal person only:
	 * the order of an individual must not carry it.
	 *
	 * @param WC_Customer $customer The customer.
	 * @param string      $group    The field group (billing|shipping|other).
	 */
	private static function default_company( WC_Customer $customer, string $group ): ?string {
		if ( ! in_array( $group, array( 'billing', 'shipping' ), true ) ) {
			return null;
		}

		$persontype = (string) $customer->get_meta( self::blocks_meta_key( $group, 'pagbank/persontype' ) );
		$persontype = '' === $persontype ? (string) $customer->get_meta( $group . '_persontype' ) : $persontype;
		$persontype = '' === CheckoutFieldsSettings::fixed_person_type() ? $persontype : CheckoutFieldsSettings::fixed_person_type();
		$company    = 'billing' === $group ? $customer->get_billing_company() : $customer->get_shipping_company();

		$has_company = '2' === $persontype || 'person_type' !== CheckoutFieldsSettings::get()['company_field'];

		return $has_company && '' !== $company ? $company : null;
	}

	/**
	 * Read an interop customer meta, falling back to the Blocks field that
	 * holds the same data.
	 *
	 * @param int    $customer_id Customer ID.
	 * @param string $legacy_key  Interop meta key, e.g. `billing_cpf`.
	 */
	public static function get_customer_meta( int $customer_id, string $legacy_key ): string {
		$value = (string) get_user_meta( $customer_id, $legacy_key, true );

		if ( '' !== $value ) {
			return $value;
		}

		$field = self::blocks_field_for_legacy_key( $legacy_key );

		if ( ! $field ) {
			return '';
		}

		return (string) get_user_meta( $customer_id, self::blocks_meta_key( $field['group'], $field['id'] ), true );
	}

	/**
	 * Interop meta key of a field: `billing_cpf` on the customer, `_billing_cpf`
	 * on the order.
	 *
	 * @param string $field_id  Field ID.
	 * @param string $group     Field group (billing|shipping|other).
	 * @param bool   $for_order Whether the key is for an order.
	 *
	 * @return string Empty when the field has no interop meta.
	 */
	public static function legacy_meta_key( string $field_id, string $group, bool $for_order ): string {
		if ( ! isset( self::LEGACY_META_SUFFIXES[ $field_id ] ) || ( 'billing' !== $group && 'shipping' !== $group ) ) {
			return '';
		}

		// About the customer, not about where the order goes.
		if ( 'shipping' === $group && isset( ExtraCheckoutFields::FIELDS[ self::LEGACY_META_SUFFIXES[ $field_id ] ] ) ) {
			return '';
		}

		return ( $for_order ? '_' : '' ) . $group . '_' . self::LEGACY_META_SUFFIXES[ $field_id ];
	}

	/**
	 * Field behind an interop customer meta key.
	 *
	 * @param string $legacy_key Interop meta key, e.g. `billing_cpf`.
	 *
	 * @return array{group?:string,id?:string} Empty when no field matches.
	 */
	public static function blocks_field_for_legacy_key( string $legacy_key ): array {
		if ( ! preg_match( '/^(billing|shipping)_(.+)$/', $legacy_key, $matches ) ) {
			return array();
		}

		$field_id = array_search( $matches[2], self::LEGACY_META_SUFFIXES, true );

		return false === $field_id ? array() : array(
			'group' => $matches[1],
			'id'    => $field_id,
		);
	}

	/**
	 * Meta key WooCommerce stores a field under.
	 *
	 * Literal copy of `CheckoutFields::get_group_key()` so the mapping is
	 * testable without WooCommerce.
	 *
	 * @param string $group    Field group (billing|shipping).
	 * @param string $field_id Field ID.
	 */
	public static function blocks_meta_key( string $group, string $field_id ): string {
		return '_wc_' . $group . '/' . $field_id;
	}
}
