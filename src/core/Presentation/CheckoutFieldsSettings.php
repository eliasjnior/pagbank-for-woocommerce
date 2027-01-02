<?php
/**
 * Store settings of the Brazilian checkout fields.
 *
 * The merchant chooses, per field group, whether it is shown, whether it is
 * required and how its fields are called. Which plugin ends up showing a group
 * is resolved by LegacyCheckoutFields, which takes these settings as one of its
 * inputs.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CheckoutFieldsSettings.
 */
class CheckoutFieldsSettings {

	/**
	 * Option that stores the settings. Missing until the merchant saves them.
	 */
	public const OPTION = 'woocommerce_pagbank_checkout_fields';

	/**
	 * Longest custom label, in characters.
	 */
	public const LABEL_MAX_LENGTH = 60;

	/**
	 * Who the store sells to, and the person type of every order when it is only
	 * one: '1' = CPF, '2' = CNPJ, as in the `billing_persontype` contract.
	 */
	public const PERSON_TYPES = array(
		'both'       => '',
		'individual' => '1',
		'company'    => '2',
	);

	/**
	 * When the company name is shown: only to companies, which must fill it in, or
	 * to everyone, as WooCommerce's own setting does.
	 */
	public const COMPANY_FIELD = array( 'person_type', 'optional', 'required' );

	/**
	 * The fields formatted while the customer types, with the defaults.
	 */
	public const MASKS = array(
		'cpf'       => true,
		'cnpj'      => true,
		'cellphone' => true,
		'postcode'  => true,
		'phone'     => true,
	);

	/**
	 * The field groups, with the defaults of a store that never saved the
	 * settings. PagBank needs the locked ones, the cellphone for the 3DS
	 * authentication, so they can only be renamed. The ones with a `person_type` are for that person type alone.
	 */
	public const GROUPS = array(
		'document'     => array(
			'locked'   => true,
			'enabled'  => true,
			'required' => true,
			'labels'   => array( 'persontype', 'cpf', 'cnpj', 'company' ),
		),
		'number'       => array(
			'locked'   => true,
			'enabled'  => true,
			'required' => true,
			'labels'   => array( 'number' ),
		),
		'neighborhood' => array(
			'locked'   => true,
			'enabled'  => true,
			'required' => true,
			'labels'   => array( 'neighborhood' ),
		),
		'cellphone'    => array(
			'locked'   => true,
			'enabled'  => true,
			'required' => true,
			'labels'   => array( 'cellphone' ),
		),
		'ie'           => array(
			'locked'      => false,
			'enabled'     => false,
			'required'    => true,
			'person_type' => '2',
			'labels'      => array( 'ie_indicator', 'ie' ),
		),
		'im'           => array(
			'locked'      => false,
			'enabled'     => false,
			'required'    => false,
			'person_type' => '2',
			'labels'      => array( 'im' ),
		),
		'rg'           => array(
			'locked'      => false,
			'enabled'     => false,
			'required'    => false,
			'person_type' => '1',
			'labels'      => array( 'rg' ),
		),
		'birthdate'    => array(
			'locked'      => false,
			'enabled'     => false,
			'required'    => false,
			'person_type' => '',
			'labels'      => array( 'birthdate' ),
		),
		'gender'       => array(
			'locked'      => false,
			'enabled'     => false,
			'required'    => false,
			'person_type' => '',
			'labels'      => array( 'gender' ),
		),
	);

	/**
	 * The settings of this store.
	 *
	 * @return array{person_types:string,company_field:string,number_shortcut:bool,postcode_lookup:bool,address_after_postcode:bool,phone_country:bool,masks:array<string,bool>,groups:array<string,array{enabled:bool,required:bool}>,labels:array<string,string>}
	 */
	public static function get(): array {
		return self::normalize( get_option( self::OPTION ) );
	}

	/**
	 * Sanitize and save the settings.
	 *
	 * @param mixed $settings The settings to save.
	 */
	public static function save( $settings ): void {
		update_option( self::OPTION, self::normalize( $settings ) );
	}

	/**
	 * Complete the settings with the defaults and drop what is not a setting.
	 *
	 * @param mixed $settings The saved or submitted settings.
	 *
	 * @return array{person_types:string,company_field:string,number_shortcut:bool,postcode_lookup:bool,address_after_postcode:bool,phone_country:bool,masks:array<string,bool>,groups:array<string,array{enabled:bool,required:bool}>,labels:array<string,string>}
	 */
	public static function normalize( $settings ): array {
		$settings   = is_array( $settings ) ? $settings : array();
		$groups     = is_array( $settings['groups'] ?? null ) ? $settings['groups'] : array();
		$labels     = is_array( $settings['labels'] ?? null ) ? $settings['labels'] : array();
		$types      = $settings['person_types'] ?? null;
		$company    = $settings['company_field'] ?? null;
		$normalized = array(
			'person_types'           => is_string( $types ) && isset( self::PERSON_TYPES[ $types ] ) ? $types : 'both',
			'company_field'          => in_array( $company, self::COMPANY_FIELD, true ) ? $company : 'person_type',
			'number_shortcut'        => ! empty( $settings['number_shortcut'] ),
			'postcode_lookup'        => (bool) ( $settings['postcode_lookup'] ?? true ),
			'address_after_postcode' => (bool) ( $settings['address_after_postcode'] ?? true ),
			'phone_country'          => (bool) ( $settings['phone_country'] ?? true ),
			'masks'                  => array(),
			'groups'                 => array(),
			'labels'                 => array(),
		);

		foreach ( self::MASKS as $mask => $default ) {
			$normalized['masks'][ $mask ] = (bool) ( $settings['masks'][ $mask ] ?? $default );
		}

		foreach ( self::GROUPS as $group => $defaults ) {
			$saved = ! $defaults['locked'] && is_array( $groups[ $group ] ?? null ) ? $groups[ $group ] : array();

			$normalized['groups'][ $group ] = array(
				'enabled'  => (bool) ( $saved['enabled'] ?? $defaults['enabled'] ),
				'required' => (bool) ( $saved['required'] ?? $defaults['required'] ),
			);

			foreach ( $defaults['labels'] as $key ) {
				$label = is_string( $labels[ $key ] ?? null ) ? sanitize_text_field( $labels[ $key ] ) : '';

				$normalized['labels'][ $key ] = mb_substr( $label, 0, self::LABEL_MAX_LENGTH );
			}
		}

		return $normalized;
	}

	/**
	 * The label of each field when the merchant did not choose one.
	 *
	 * @return array<string,string>
	 */
	public static function default_labels(): array {
		return array(
			'persontype'   => __( 'Person type', 'pagbank-for-woocommerce' ),
			'cpf'          => __( 'CPF', 'pagbank-for-woocommerce' ),
			'cnpj'         => __( 'CNPJ', 'pagbank-for-woocommerce' ),
			'company'      => __( 'Legal name', 'pagbank-for-woocommerce' ),
			'number'       => _x( 'Number', 'address number', 'pagbank-for-woocommerce' ),
			'neighborhood' => __( 'Neighborhood', 'pagbank-for-woocommerce' ),
			'cellphone'    => __( 'Cellphone', 'pagbank-for-woocommerce' ),
			'ie_indicator' => __( 'ICMS taxpayer', 'pagbank-for-woocommerce' ),
			'ie'           => __( 'State registration (IE)', 'pagbank-for-woocommerce' ),
			'im'           => __( 'Municipal registration (IM)', 'pagbank-for-woocommerce' ),
			'rg'           => __( 'RG', 'pagbank-for-woocommerce' ),
			'birthdate'    => __( 'Date of birth', 'pagbank-for-woocommerce' ),
			'gender'       => __( 'Gender', 'pagbank-for-woocommerce' ),
		);
	}

	/**
	 * The label of every field, chosen by the merchant or not.
	 *
	 * @param array|null $settings Settings to read instead of the saved ones.
	 *
	 * @return array<string,string>
	 */
	public static function labels( ?array $settings = null ): array {
		$settings = null === $settings ? self::get() : self::normalize( $settings );

		return array_merge( self::default_labels(), array_filter( $settings['labels'], 'strlen' ) );
	}

	/**
	 * The label of a field.
	 *
	 * @param string $key Field key, one of the `labels` of a group.
	 */
	public static function label( string $key ): string {
		return self::labels()[ $key ] ?? '';
	}

	/**
	 * The person type of every customer, when the store sells to only one.
	 *
	 * @param array|null $settings Settings to read instead of the saved ones.
	 *
	 * @return string '1' (CPF), '2' (CNPJ), or empty when the customer chooses.
	 */
	public static function fixed_person_type( ?array $settings = null ): string {
		$settings = null === $settings ? self::get() : self::normalize( $settings );

		return self::PERSON_TYPES[ $settings['person_types'] ];
	}

	/**
	 * Whether the customer must fill in a field group.
	 *
	 * @param string $group One of the GROUPS.
	 */
	public static function is_required( string $group ): bool {
		return self::get()['groups'][ $group ]['required'] ?? false;
	}
}
