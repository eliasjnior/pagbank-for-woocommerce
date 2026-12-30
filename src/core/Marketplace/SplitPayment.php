<?php
/**
 * PagBank split payload builder.
 *
 * @package PagBank_WooCommerce\Marketplace
 */

namespace PagBank_WooCommerce\Marketplace;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the `charges[].splits` object PagBank expects, without touching WordPress.
 */
class SplitPayment {

	/**
	 * Matches a PagBank account id: `ACCO_` followed by a UUID.
	 */
	private const ACCOUNT_ID_PATTERN = '/^ACCO_[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}$/i';

	/**
	 * Whether the value looks like a PagBank account id.
	 *
	 * @param string $account_id Account id.
	 */
	public static function is_valid_account_id( string $account_id ): bool {
		return 1 === preg_match( self::ACCOUNT_ID_PATTERN, $account_id );
	}

	/**
	 * Normalise what a vendor typed as their account id.
	 *
	 * @param string $account_id Raw account id.
	 */
	public static function normalize_account_id( string $account_id ): string {
		$account_id = strtoupper( trim( $account_id ) );

		return preg_replace( '/\s+/', '', $account_id );
	}

	/**
	 * Convert a decimal amount to cents.
	 *
	 * Rounds instead of truncating: 19.99 * 100 is 1998.9999… in floating point.
	 *
	 * @param float $amount Amount in currency units.
	 */
	public static function to_cents( float $amount ): int {
		return (int) round( $amount * 100 );
	}

	/**
	 * Shrink the shares so they leave at least one cent to the primary account.
	 *
	 * PagBank refuses a primary receiver with zero, and shares can exceed the charge
	 * when the marketplace computes commissions before discounts. The largest share
	 * gives way first; what it loses stays owed to the vendor in the marketplace.
	 *
	 * @param array $shares        Cents per key (vendor id).
	 * @param int   $charge_amount Charge amount in cents.
	 *
	 * @return array Shares that fit, keys preserved, non-positive shares dropped.
	 */
	public static function fit( array $shares, int $charge_amount ): array {
		$shares = array_filter(
			array_map( 'intval', $shares ),
			static function ( int $amount ): bool {
				return $amount > 0;
			}
		);

		$excess = array_sum( $shares ) - max( 0, $charge_amount - 1 );

		while ( $excess > 0 && ! empty( $shares ) ) {
			arsort( $shares );
			$key       = array_key_first( $shares );
			$deduction = min( $excess, $shares[ $key ] );

			$shares[ $key ] -= $deduction;
			$excess         -= $deduction;

			if ( $shares[ $key ] <= 0 ) {
				unset( $shares[ $key ] );
			}
		}

		return $shares;
	}

	/**
	 * Build the split for a charge.
	 *
	 * The primary account keeps whatever the vendors do not receive, so the
	 * receivers always add up to the charge amount, buyer-paid interest included.
	 *
	 * @param string $primary_account_id PagBank account that owns the charge.
	 * @param int    $charge_amount      Charge amount in cents.
	 * @param array  $account_amounts    Cents per vendor PagBank account id, already fitted.
	 *
	 * @return array|null The splits object, or null when no vendor receives anything.
	 */
	public static function build( string $primary_account_id, int $charge_amount, array $account_amounts ): ?array {
		$receivers = array();

		foreach ( $account_amounts as $account_id => $amount ) {
			$account_id = (string) $account_id;
			$amount     = (int) $amount;

			if ( $amount <= 0 || '' === $account_id || $account_id === $primary_account_id ) {
				continue;
			}

			$receivers[ $account_id ] = ( $receivers[ $account_id ] ?? 0 ) + $amount;
		}

		$primary_amount = $charge_amount - array_sum( $receivers );

		if ( empty( $receivers ) || $primary_amount <= 0 ) {
			return null;
		}

		$payload = array( self::receiver( $primary_account_id, $primary_amount ) );

		foreach ( $receivers as $account_id => $amount ) {
			$payload[] = self::receiver( (string) $account_id, $amount );
		}

		return array(
			'method'    => 'FIXED',
			'receivers' => $payload,
		);
	}

	/**
	 * Build the split of a refund: who PagBank debits for it.
	 *
	 * @param string             $primary_account_id PagBank account that owns the charge.
	 * @param int                $amount             Refunded amount in cents.
	 * @param array<string, int> $debits             Cents by vendor account, the store paying the rest.
	 */
	public static function build_refund( string $primary_account_id, int $amount, array $debits ): array {
		unset( $debits[ $primary_account_id ] );

		$receivers = array_sum( $debits ) < $amount ? array( self::receiver( $primary_account_id, $amount - array_sum( $debits ) ) ) : array();

		foreach ( $debits as $account_id => $cents ) {
			$receivers[] = self::receiver( (string) $account_id, $cents );
		}

		return array(
			'method'    => 'FIXED',
			'receivers' => $receivers,
		);
	}

	/**
	 * Find the split id PagBank returns as a `SPLIT` link on the charge.
	 *
	 * @param array $charge Charge from the order response.
	 */
	public static function find_split_id( array $charge ): ?string {
		foreach ( $charge['links'] ?? array() as $link ) {
			if ( isset( $link['rel'], $link['href'] ) && 'SPLIT' === $link['rel'] ) {
				$path = (string) wp_parse_url( $link['href'], PHP_URL_PATH );

				return basename( $path ) ? basename( $path ) : null;
			}
		}

		return null;
	}

	/**
	 * What a split sent to each account besides the one that owns the charge.
	 *
	 * @param array $split  Split answered by PagBank.
	 * @param int   $amount Charge amount in cents.
	 *
	 * @return array<string, int>|null Cents by account id. Null when the split does not explain the whole charge.
	 */
	public static function get_sent_amounts( array $split, int $amount ): ?array {
		$sent      = array();
		$total     = 0;
		$primaries = 0;

		foreach ( is_array( $split['receivers'] ?? null ) ? $split['receivers'] : array() as $receiver ) {
			$account_id = self::normalize_account_id( (string) ( $receiver['account']['id'] ?? '' ) );
			$value      = (int) ( $receiver['amount']['value'] ?? 0 );
			$total     += $value;

			if ( 'PRIMARY' === ( $receiver['type'] ?? '' ) ) {
				++$primaries;
			} elseif ( $value > 0 ) {
				$sent[ $account_id ] = ( $sent[ $account_id ] ?? 0 ) + $value;
			}
		}

		return 'FIXED' === ( $split['method'] ?? '' ) && 1 === $primaries && $total === $amount ? $sent : null;
	}

	/**
	 * Build one receiver entry.
	 *
	 * @param string $account_id PagBank account id.
	 * @param int    $amount     Amount in cents.
	 */
	private static function receiver( string $account_id, int $amount ): array {
		return array(
			'account' => array(
				'id' => $account_id,
			),
			'amount'  => array(
				'value' => $amount,
			),
		);
	}
}
