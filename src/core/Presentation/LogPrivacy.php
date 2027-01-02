<?php
/**
 * Personal data in the logs.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class LogPrivacy.
 *
 * Hides who the customer is from the log entries. Empty values stay empty and part of some values stays readable, so a
 * log still tells a missing or wrong field. The city, the region and the area code are kept: alone they identify nobody.
 */
class LogPrivacy {

	private const MASK = '*****';

	/**
	 * Parts of a payload whose `name` is of a person. Products, issuers and networks have one too.
	 */
	private const PEOPLE = array( 'customer', 'holder', 'payer', 'recipient' );

	/**
	 * How many characters at the end of each field stay readable.
	 */
	private const VISIBLE_ENDS = array(
		'tax_id'      => 2,
		'number'      => 2,
		'postal_code' => 0,
		'phone'       => 2,
		'street'      => 0,
		'complement'  => 0,
		'locality'    => 0,
	);

	/**
	 * Hide the personal data of a log context, unless PAGBANK_SAFE_REQUEST_LOG is false.
	 *
	 * @param array $context Log context.
	 */
	public static function mask( array $context ): array {
		return false === Helpers::get_constant_value( 'PAGBANK_SAFE_REQUEST_LOG' ) ? $context : self::mask_fields( $context );
	}

	/**
	 * Hide the personal data at any depth.
	 *
	 * @param array $data      Data to be logged.
	 * @param bool  $is_person Whether the data describes a person.
	 */
	private static function mask_fields( array $data, bool $is_person = false ): array {
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$data[ $key ] = self::mask_fields( $value, in_array( $key, self::PEOPLE, true ) );
			} elseif ( ! is_string( $value ) && ! is_int( $value ) ) {
				continue;
			} elseif ( 'name' === $key && $is_person ) {
				$data[ $key ] = self::mask_name( (string) $value );
			} elseif ( isset( self::VISIBLE_ENDS[ $key ] ) ) {
				$data[ $key ] = self::mask_start( (string) $value, self::VISIBLE_ENDS[ $key ] );
			} elseif ( is_string( $value ) ) {
				$data[ $key ] = self::mask_text( $value );
			}
		}

		return $data;
	}

	/**
	 * Keep only the first letter of each name.
	 *
	 * @param string $name Name of a person.
	 */
	private static function mask_name( string $name ): string {
		return (string) preg_replace( '/(\S)\S*/u', '$1***', $name );
	}

	/**
	 * Hide the start of a value, or all of it when little would be left hidden.
	 *
	 * @param string $value   Value.
	 * @param int    $visible Characters to keep at the end.
	 */
	private static function mask_start( string $value, int $visible ): string {
		if ( '' === $value ) {
			return '';
		}

		return $visible > 0 && strlen( $value ) >= 3 * $visible ? self::MASK . substr( $value, -$visible ) : self::MASK;
	}

	/**
	 * Hide what identifies the customer, or opens the order, inside any text.
	 *
	 * @param string $text Text, such as a URL or an error message.
	 */
	private static function mask_text( string $text ): string {
		$masked = preg_replace(
			array(
				// E-mail address.
				'/([^\s@"\'<>:=,;(])[^\s@"\'<>:=,;(]*@([\w-]+(?:\.[\w-]+)+)/u',
				// Key that shows the order to whoever has its URL.
				'/\bwc_order_\w+/',
				// Secret of the reference_id, in its current form and in the one of older versions.
				'/^(\d+:)[a-f0-9]{32}$/',
				'/("password"\s*:\s*")[^"]+/',
			),
			array( '$1***@$2', 'wc_order_' . self::MASK, '$1' . self::MASK, '$1' . self::MASK ),
			$text
		);

		// Text that is not valid UTF-8 cannot be searched.
		return $masked ?? self::MASK;
	}
}
