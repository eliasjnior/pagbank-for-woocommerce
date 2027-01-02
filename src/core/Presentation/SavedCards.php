<?php
/**
 * How saved cards are listed, on the classic checkout and in My Account.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WC_Payment_Tokens;

/**
 * Class SavedCards.
 */
class SavedCards {

	/**
	 * Instance.
	 *
	 * @var SavedCards|null
	 */
	private static $instance = null;

	/**
	 * SavedCards constructor.
	 */
	private function __construct() {
		add_action( 'woocommerce_account_payment_methods_column_method', array( $this, 'render_account_column' ) );
	}

	/**
	 * Get instance.
	 */
	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Brand of a card as the stylesheet names it, empty when it has no logo.
	 *
	 * @param string $card_type Brand returned by PagBank.
	 */
	public static function get_brand( string $card_type ): string {
		$brand   = strtolower( trim( $card_type ) );
		$aliases = array(
			'american express' => 'amex',
			'american-express' => 'amex',
			'diners club'      => 'diners',
			'diners-club'      => 'diners',
		);
		$brand   = $aliases[ $brand ] ?? $brand;

		return in_array( $brand, array( 'visa', 'mastercard', 'elo', 'amex', 'hipercard', 'diners' ), true ) ? $brand : '';
	}

	/**
	 * Logo, last digits and expiry of a saved card.
	 *
	 * @param PaymentToken $token Saved card.
	 */
	public static function get_card_html( PaymentToken $token ): string {
		return sprintf(
			'<span class="pagbank-saved-card">
				<span class="pagbank-card-brand" data-brand="%1$s"></span>
				<span class="pagbank-saved-card__text">
					<span class="pagbank-saved-card__name">%2$s%3$s</span>
					<span class="pagbank-saved-card__expiry">%4$s</span>
				</span>
			</span>',
			esc_attr( self::get_brand( $token->get_card_type() ) ),
			esc_html(
				sprintf(
					/* translators: 1: card brand, 2: last 4 digits. */
					__( '%1$s ending in %2$s', 'pagbank-for-woocommerce' ),
					wc_get_credit_card_type_label( $token->get_card_type() ),
					$token->get_last4()
				)
			),
			$token->is_default()
				? ' <span class="pagbank-saved-card__default">' . esc_html__( 'Default', 'pagbank-for-woocommerce' ) . '</span>'
				: '',
			esc_html(
				sprintf(
					/* translators: %s: expiry date, such as 10/29. */
					__( 'Valid until %s', 'pagbank-for-woocommerce' ),
					self::get_expiry( $token )
				)
			)
		);
	}

	/**
	 * Saved cards of the current customer, as the Blocks checkout draws them.
	 *
	 * @param string $gateway_id Gateway of the cards.
	 *
	 * @return array<int, array{brand: string, last4: string, holder: string, expiry: string}> By token id.
	 */
	public static function get_cards( string $gateway_id ): array {
		if ( ! is_user_logged_in() ) {
			return array();
		}

		$cards = array();

		foreach ( WC_Payment_Tokens::get_customer_tokens( get_current_user_id(), $gateway_id ) as $token ) {
			if ( $token instanceof PaymentToken ) {
				$cards[ $token->get_id() ] = array(
					'brand'  => self::get_brand( $token->get_card_type() ),
					'last4'  => $token->get_last4(),
					'holder' => $token->get_holder(),
					'expiry' => self::get_expiry( $token ),
				);
			}
		}

		return $cards;
	}

	/**
	 * Logo and expiry of each saved card on the Blocks checkout, whose options only take plain text.
	 *
	 * @param array<int, array{brand: string, last4: string, holder: string, expiry: string}> $cards Cards from get_cards().
	 */
	public static function get_blocks_css( array $cards ): string {
		$css = '';

		foreach ( $cards as $token_id => $card ) {
			/* translators: %s: expiry date, such as 10/29. */
			$expiry = sprintf( __( 'Valid until %s', 'pagbank-for-woocommerce' ), $card['expiry'] );

			$css .= sprintf(
				'label[for="radio-control-wc-payment-method-saved-tokens-%1$d"]{--pagbank-saved-card:"";--pagbank-saved-card-logo:var(--pagbank-brand-%2$s);--pagbank-saved-card-expiry:"%3$s"}',
				$token_id,
				$card['brand'] ? $card['brand'] : 'generic',
				str_replace( array( '"', '\\', "\n", '<' ), '', $expiry )
			);
		}

		return $css;
	}

	/**
	 * Expiry as printed on the card, such as 10/29.
	 *
	 * @param PaymentToken $token Saved card.
	 */
	private static function get_expiry( PaymentToken $token ): string {
		return $token->get_expiry_month() . '/' . substr( $token->get_expiry_year(), -2 );
	}

	/**
	 * Render the method column of My Account.
	 *
	 * WooCommerce skips its own output for every row once this hook has a callback, so the rows of
	 * other gateways are written here as it would.
	 *
	 * @param mixed $method Saved method, as WooCommerce lists it.
	 */
	public function render_account_column( $method = array() ): void {
		$token_id = is_array( $method ) ? ( $method['pagbank_token_id'] ?? null ) : null;
		$token    = $token_id ? WC_Payment_Tokens::get( (int) $token_id ) : null;

		if ( $token instanceof PaymentToken ) {
			echo wp_kses_post( self::get_card_html( $token ) );

			return;
		}

		$brand = is_array( $method ) ? (string) ( $method['method']['brand'] ?? '' ) : '';
		$last4 = is_array( $method ) ? (string) ( $method['method']['last4'] ?? '' ) : '';
		$name  = is_array( $method ) && is_string( $method['display_name'] ?? null ) ? trim( $method['display_name'] ) : '';
		$label = wc_get_credit_card_type_label( $brand );

		if ( '' === $label && '' !== $name ) {
			$label = $name;
		} elseif ( '' !== $last4 ) {
			/* translators: 1: card brand, 2: last 4 digits. */
			$label = sprintf( __( '%1$s ending in %2$s', 'pagbank-for-woocommerce' ), $label, $last4 );
		}

		echo esc_html( $label );
	}
}
