<?php
/**
 * The optional checkout fields: state and municipal registration of a company,
 * RG, date of birth and gender.
 *
 * Holds what the classic checkout, the Blocks checkout, My Account and the order
 * screen share: which fields exist, who sees them, how they are validated and
 * how each value is written in the interop meta (`_billing_ie` and so on), which
 * follows the formats of the third-party plugins with the same fields.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use DateTimeImmutable;
use PagBank_WooCommerce\Validators\StateRegistration;

/**
 * Class ExtraCheckoutFields.
 */
class ExtraCheckoutFields {

	/**
	 * The fields, by interop meta suffix. The priorities sit between the company
	 * name (44) and what comes first of the address (50), the street or the postal
	 * code, on both checkouts; RG and the taxpayer indicator share one because
	 * nobody sees both.
	 */
	public const FIELDS = array(
		'ie_indicator' => array(
			'group'    => 'ie',
			'block_id' => 'pagbank/ie-indicator',
			'priority' => 45,
		),
		'ie'           => array(
			'group'    => 'ie',
			'block_id' => 'pagbank/ie',
			'priority' => 46,
		),
		'im'           => array(
			'group'    => 'im',
			'block_id' => 'pagbank/im',
			'priority' => 47,
		),
		'rg'           => array(
			'group'    => 'rg',
			'block_id' => 'pagbank/rg',
			'priority' => 45,
		),
		'birthdate'    => array(
			'group'    => 'birthdate',
			'block_id' => 'pagbank/birthdate',
			'priority' => 48,
		),
		'gender'       => array(
			'group'    => 'gender',
			'block_id' => 'pagbank/gender',
			'priority' => 49,
		),
	);

	/**
	 * Taxpayer indicator of the customer, with the codes of `indIEDest` in the NF-e.
	 */
	public const TAXPAYER     = '1';
	public const EXEMPT       = '2';
	public const NON_TAXPAYER = '9';

	/**
	 * What the interop meta holds instead of the number of an exempt company.
	 */
	public const EXEMPT_IE = 'ISENTO';

	/**
	 * The person type that has a field: '1' (CPF), '2' (CNPJ) or empty for both.
	 *
	 * @param string $key One of the FIELDS.
	 */
	public static function person_type( string $key ): string {
		return CheckoutFieldsSettings::GROUPS[ self::FIELDS[ $key ]['group'] ]['person_type'] ?? '';
	}

	/**
	 * Whether a customer in Brazil sees a field.
	 *
	 * @param string $key         One of the FIELDS.
	 * @param string $person_type '2' for a company; anything else is an individual.
	 * @param string $indicator   The taxpayer indicator.
	 */
	public static function is_visible( string $key, string $person_type, string $indicator ): bool {
		$expected = self::person_type( $key );

		if ( '' !== $expected && ( '2' === $expected ) !== ( '2' === $person_type ) ) {
			return false;
		}

		return 'ie' !== $key || self::TAXPAYER === $indicator;
	}

	/**
	 * The options of a select, without the empty one. Empty for the other fields.
	 *
	 * The gender values are not translated: they are what is stored, and the same
	 * the other plugin with this field stores.
	 *
	 * @param string $key One of the FIELDS.
	 *
	 * @return array<int|string,string>
	 */
	public static function options( string $key ): array {
		if ( 'ie_indicator' === $key ) {
			return array(
				self::TAXPAYER     => __( 'Taxpayer, with a state registration', 'pagbank-for-woocommerce' ),
				self::EXEMPT       => __( 'Exempt from the state registration', 'pagbank-for-woocommerce' ),
				self::NON_TAXPAYER => __( 'Not a taxpayer', 'pagbank-for-woocommerce' ),
			);
		}

		if ( 'gender' === $key ) {
			return array(
				'Feminino'          => _x( 'Female', 'gender', 'pagbank-for-woocommerce' ),
				'Masculino'         => _x( 'Male', 'gender', 'pagbank-for-woocommerce' ),
				'Não-binário'       => _x( 'Non-binary', 'gender', 'pagbank-for-woocommerce' ),
				'Outro'             => _x( 'Other', 'gender', 'pagbank-for-woocommerce' ),
				'Prefiro não dizer' => _x( 'Prefer not to say', 'gender', 'pagbank-for-woocommerce' ),
			);
		}

		return array();
	}

	/**
	 * Clean up a typed value. An invalid one is kept as typed, so the customer
	 * can see and correct it.
	 *
	 * @param string $key   One of the FIELDS.
	 * @param string $value The value.
	 */
	public static function sanitize( string $key, string $value ): string {
		$value = trim( $value );

		switch ( $key ) {
			case 'ie':
				return StateRegistration::is_valid( $value, '' ) ? StateRegistration::sanitize( $value ) : $value;
			case 'im':
			case 'rg':
				return mb_strtoupper( $value );
			case 'birthdate':
				$date = self::parse_date( $value );

				return $date ? $date->format( 'Y-m-d' ) : $value;
		}

		return $value;
	}

	/**
	 * The error of a value, or empty when it is valid. An empty value is.
	 *
	 * @param string $key   One of the FIELDS.
	 * @param string $value The value.
	 * @param string $state State of the address, for the check digits of the IE.
	 */
	public static function error( string $key, string $value, string $state = '' ): string {
		$value = self::sanitize( $key, $value );

		if ( '' === $value ) {
			return '';
		}

		switch ( $key ) {
			case 'ie':
				return StateRegistration::is_valid( $value, $state ) ? '' : __( 'Invalid state registration. Please check the number and the state of the address.', 'pagbank-for-woocommerce' );
			case 'im':
				// Each city has its own format; the NF-e takes up to 15 characters.
				return preg_match( '/^(?=.*\d)[0-9A-Z.\/\- ]{1,15}$/', $value ) ? '' : __( 'Invalid municipal registration.', 'pagbank-for-woocommerce' );
			case 'rg':
				// Each state issues its own, some with letters and without a check digit.
				return preg_match( '/^(?=.*\d)[0-9A-Z.\/\- ]{4,20}$/', $value ) ? '' : __( 'Invalid RG.', 'pagbank-for-woocommerce' );
			case 'birthdate':
				$date  = self::parse_date( $value );
				$today = new DateTimeImmutable( 'today' );

				return $date && $date <= $today && $date >= $today->modify( '-120 years' ) ? '' : __( 'Invalid date of birth.', 'pagbank-for-woocommerce' );
		}

		return isset( self::options( $key )[ $value ] ) ? '' : __( 'Invalid option.', 'pagbank-for-woocommerce' );
	}

	/**
	 * Empty the values the customer did not see and clean up the others.
	 *
	 * @param array<string,string> $values      The values by field.
	 * @param string               $person_type The person type of the customer.
	 *
	 * @return array<string,string>
	 */
	public static function clean( array $values, string $person_type ): array {
		$indicator = $values['ie_indicator'] ?? '';

		foreach ( $values as $key => $value ) {
			$values[ $key ] = self::is_visible( $key, $person_type, $indicator ) ? self::sanitize( $key, $value ) : '';
		}

		return $values;
	}

	/**
	 * What the interop meta `billing_ie` holds: the digits of a taxpayer, ISENTO
	 * for an exempt company and nothing for a company that is not a taxpayer.
	 *
	 * @param string $indicator The taxpayer indicator.
	 * @param string $ie        The number.
	 */
	public static function interop_ie( string $indicator, string $ie ): string {
		if ( self::EXEMPT === $indicator ) {
			return self::EXEMPT_IE;
		}

		return self::NON_TAXPAYER === $indicator ? '' : self::sanitize( 'ie', $ie );
	}

	/**
	 * The indicator behind an interop `billing_ie` saved by another plugin.
	 *
	 * @param string $ie The interop value.
	 */
	public static function indicator_for_ie( string $ie ): string {
		if ( '' === $ie ) {
			return '';
		}

		return self::EXEMPT_IE === strtoupper( $ie ) ? self::EXEMPT : self::TAXPAYER;
	}

	/**
	 * Turn an interop value into what the field of a checkout shows.
	 *
	 * @param string $key       One of the FIELDS.
	 * @param string $value     The interop value.
	 * @param bool   $is_blocks Whether it is for Blocks, whose date is a text field.
	 */
	public static function to_field( string $key, string $value, bool $is_blocks = false ): string {
		if ( 'ie' === $key && self::EXEMPT_IE === strtoupper( $value ) ) {
			return '';
		}

		if ( 'birthdate' === $key ) {
			$date = self::parse_date( $value );

			return $date ? $date->format( $is_blocks ? 'd/m/Y' : 'Y-m-d' ) : $value;
		}

		return $value;
	}

	/**
	 * Read a date typed in Brazil or saved in the interop meta.
	 *
	 * @param string $value `dd/mm/yyyy` or `yyyy-mm-dd`.
	 */
	private static function parse_date( string $value ): ?DateTimeImmutable {
		foreach ( array( 'd/m/Y', 'Y-m-d' ) as $format ) {
			$date = DateTimeImmutable::createFromFormat( '!' . $format, $value );

			// PHP turns 31/02 into a day of March.
			if ( $date && $date->format( $format ) === $value ) {
				return $date;
			}
		}

		return null;
	}
}
