<?php
/**
 * State registration (Inscrição Estadual, IE) validator.
 *
 * Each state defines its own length and check digits. The rules come from the
 * calculation guides the states publish at
 * http://www.sintegra.gov.br/insc_est.html.
 *
 * Only the length and the check digits are checked. The first digits some states
 * reserve are not: states add new ranges, and refusing a valid number would stop
 * a sale. Whether the registration exists and is active is not checked either.
 *
 * @package PagBank_WooCommerce\Validators
 */

namespace PagBank_WooCommerce\Validators;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class StateRegistration.
 */
class StateRegistration {

	/**
	 * States whose check digits all follow the usual rule: the weighted sum
	 * modulo 11, subtracted from 11. For each length, the weights of each check
	 * digit, in order.
	 */
	private const WEIGHTS = array(
		'AC' => array( 13 => array( '4,3,2,9,8,7,6,5,4,3,2', '5,4,3,2,9,8,7,6,5,4,3,2' ) ),
		'AL' => array( 9 => array( '9,8,7,6,5,4,3,2' ) ),
		'AM' => array( 9 => array( '9,8,7,6,5,4,3,2' ) ),
		'CE' => array( 9 => array( '9,8,7,6,5,4,3,2' ) ),
		'DF' => array( 13 => array( '4,3,2,9,8,7,6,5,4,3,2', '5,4,3,2,9,8,7,6,5,4,3,2' ) ),
		'ES' => array( 9 => array( '9,8,7,6,5,4,3,2' ) ),
		'GO' => array( 9 => array( '9,8,7,6,5,4,3,2' ) ),
		'MA' => array( 9 => array( '9,8,7,6,5,4,3,2' ) ),
		'MS' => array( 9 => array( '9,8,7,6,5,4,3,2' ) ),
		'MT' => array( 11 => array( '3,2,9,8,7,6,5,4,3,2' ) ),
		'PA' => array( 9 => array( '9,8,7,6,5,4,3,2' ) ),
		'PB' => array( 9 => array( '9,8,7,6,5,4,3,2' ) ),
		'PE' => array( 9 => array( '8,7,6,5,4,3,2', '9,8,7,6,5,4,3,2' ) ),
		'PI' => array( 9 => array( '9,8,7,6,5,4,3,2' ) ),
		'PR' => array( 10 => array( '3,2,7,6,5,4,3,2', '4,3,2,7,6,5,4,3,2' ) ),
		'RJ' => array( 8 => array( '2,7,6,5,4,3,2' ) ),
		'RN' => array(
			9  => array( '9,8,7,6,5,4,3,2' ),
			10 => array( '10,9,8,7,6,5,4,3,2' ),
		),
		'RS' => array( 10 => array( '2,9,8,7,6,5,4,3,2' ) ),
		'SC' => array( 9 => array( '9,8,7,6,5,4,3,2' ) ),
		'SE' => array( 9 => array( '9,8,7,6,5,4,3,2' ) ),
		'TO' => array(
			9  => array( '9,8,7,6,5,4,3,2' ),
			11 => array( '9,8,0,0,7,6,5,4,3,2' ),
		),
	);

	/**
	 * Whether a state registration is well formed.
	 *
	 * @param string $value The number, formatted or not.
	 * @param string $state Two-letter state code. An unknown one only has its length checked.
	 */
	public static function is_valid( string $value, string $state ): bool {
		// Punctuation is fine, but a letter means it is something else.
		if ( ! preg_match( '/^[0-9.\/\- ]+$/', $value ) ) {
			return false;
		}

		$digits = self::sanitize( $value );
		$length = strlen( $digits );

		if ( '' === trim( $digits, '0' ) ) {
			return false;
		}

		switch ( $state ) {
			case 'AP':
				return 9 === $length && self::is_valid_ap( $digits );
			case 'BA':
				return ( 8 === $length || 9 === $length ) && self::is_valid_ba( $digits );
			case 'GO':
				if ( 9 === $length && self::is_valid_old_go( $digits ) ) {
					return true;
				}
				break;
			case 'MG':
				return 13 === $length && self::is_valid_mg( $digits );
			case 'PE':
				if ( 14 === $length ) {
					return ( 11 - self::sum( $digits, '5,4,3,2,1,9,8,7,6,5,4,3,2' ) % 11 ) % 10 === (int) $digits[13];
				}
				break;
			case 'RO':
				return ( 9 === $length || 14 === $length ) && self::is_valid_ro( $digits );
			case 'RR':
				return 9 === $length && self::sum( $digits, '1,2,3,4,5,6,7,8' ) % 9 === (int) $digits[8];
			case 'SP':
				return 12 === $length
					&& self::sum( $digits, '1,3,4,5,6,7,8,10' ) % 11 % 10 === (int) $digits[8]
					&& self::sum( $digits, '3,2,10,9,8,7,6,5,4,3,2' ) % 11 % 10 === (int) $digits[11];
		}

		if ( ! isset( self::WEIGHTS[ $state ] ) ) {
			// The length the NF-e accepts.
			return $length >= 2 && $length <= 14;
		}

		if ( ! isset( self::WEIGHTS[ $state ][ $length ] ) ) {
			return false;
		}

		foreach ( self::WEIGHTS[ $state ][ $length ] as $weights ) {
			$position = substr_count( $weights, ',' ) + 1;

			if ( self::modulo_11( self::sum( $digits, $weights ) ) !== (int) $digits[ $position ] ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Keep only the digits, which is how the NF-e takes the number.
	 *
	 * @param string $value The number, formatted or not.
	 */
	public static function sanitize( string $value ): string {
		return (string) preg_replace( '/\D/', '', $value );
	}

	/**
	 * Sum of the first digits, each multiplied by its weight.
	 *
	 * @param string $digits  The digits.
	 * @param string $weights Comma-separated weights.
	 */
	private static function sum( string $digits, string $weights ): int {
		$sum = 0;

		foreach ( explode( ',', $weights ) as $position => $weight ) {
			$sum += (int) $digits[ $position ] * (int) $weight;
		}

		return $sum;
	}

	/**
	 * The usual check digit: 11 minus the rest, or 0 when that takes two digits.
	 *
	 * @param int $sum The weighted sum.
	 */
	private static function modulo_11( int $sum ): int {
		$digit = 11 - $sum % 11;

		return $digit >= 10 ? 0 : $digit;
	}

	/**
	 * Amapá: the sum and the digit that replaces 11 depend on the range.
	 *
	 * @param string $digits The digits.
	 */
	private static function is_valid_ap( string $digits ): bool {
		$number      = (int) substr( $digits, 0, 8 );
		$start       = 0;
		$replacement = 0;

		if ( $number >= 3000001 && $number <= 3017000 ) {
			$start = 5;
		} elseif ( $number >= 3017001 && $number <= 3019022 ) {
			$start       = 9;
			$replacement = 1;
		}

		$digit = 11 - ( $start + self::sum( $digits, '9,8,7,6,5,4,3,2' ) ) % 11;

		if ( 10 === $digit ) {
			$digit = 0;
		} elseif ( 11 === $digit ) {
			$digit = $replacement;
		}

		return (int) $digits[8] === $digit;
	}

	/**
	 * Bahia: the last digit comes first and takes part in the one before it. The
	 * modulo depends on the first digit, or on the second one of nine.
	 *
	 * @param string $digits The digits.
	 */
	private static function is_valid_ba( string $digits ): bool {
		$base   = substr( $digits, 0, -2 );
		$modulo = in_array( $digits[ strlen( $digits ) - 8 ], array( '6', '7', '9' ), true ) ? 11 : 10;
		$last   = self::ba_digit( $base, $modulo );
		$first  = self::ba_digit( $base . $last, $modulo );

		return $base . $first . $last === $digits;
	}

	/**
	 * A check digit of Bahia, with weights that grow from 2, right to left.
	 *
	 * @param string $digits The digits.
	 * @param int    $modulo 10 or 11.
	 */
	private static function ba_digit( string $digits, int $modulo ): int {
		$rest = self::sum( $digits, implode( ',', range( strlen( $digits ) + 1, 2 ) ) ) % $modulo;

		return $rest <= $modulo - 10 ? 0 : $modulo - $rest;
	}

	/**
	 * Goiás: numbers that end in 1 where the usual rule gives 0. The guide dropped
	 * this exception in 2022, but numbers issued under it may still be in use.
	 *
	 * @param string $digits The digits.
	 */
	private static function is_valid_old_go( string $digits ): bool {
		$number = (int) substr( $digits, 0, 8 );

		return '1' === $digits[8]
			&& ( 11094402 === $number || ( $number >= 10103105 && $number <= 10119997 ) )
			&& 1 === self::sum( $digits, '9,8,7,6,5,4,3,2' ) % 11;
	}

	/**
	 * Minas Gerais: the first check digit adds the digits of each product, not
	 * the products, after a zero that aligns the city code.
	 *
	 * @param string $digits The digits.
	 */
	private static function is_valid_mg( string $digits ): bool {
		$aligned  = substr( $digits, 0, 3 ) . '0' . substr( $digits, 3, 8 );
		$products = '';

		foreach ( str_split( $aligned ) as $position => $digit ) {
			$products .= (int) $digit * ( 0 === $position % 2 ? 1 : 2 );
		}

		$first = ( 10 - array_sum( str_split( $products ) ) % 10 ) % 10;

		return (int) $digits[11] === $first
			&& self::modulo_11( self::sum( $digits, '3,2,11,10,9,8,7,6,5,4,3,2' ) ) === (int) $digits[12];
	}

	/**
	 * Rondônia: 10 and 11 become 0 and 1. The old nine-digit number leaves out
	 * the city code of its first three digits.
	 *
	 * @param string $digits The digits.
	 */
	private static function is_valid_ro( string $digits ): bool {
		$weights = 14 === strlen( $digits ) ? '6,5,4,3,2,9,8,7,6,5,4,3,2' : '0,0,0,6,5,4,3,2';
		$digit   = 11 - self::sum( $digits, $weights ) % 11;

		return (int) substr( $digits, -1 ) === $digit % 10;
	}
}
