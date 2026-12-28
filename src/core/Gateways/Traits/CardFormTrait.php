<?php
/**
 * Card form of the classic checkout and My Account.
 *
 * @package PagBank_WooCommerce\Gateways\Traits
 */

namespace PagBank_WooCommerce\Gateways\Traits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use PagBank_WooCommerce\Presentation\PaymentToken;
use PagBank_WooCommerce\Presentation\SavedCards;

/**
 * Trait CardFormTrait.
 *
 * The Blocks checkout renders the same markup in `CardForm.tsx`, and both use `card-form.scss`.
 */
trait CardFormTrait {

	/**
	 * Open the card form, with the illustrated card that follows the fields.
	 */
	protected function open_card_form(): void {
		$holder = __( 'Name on card', 'pagbank-for-woocommerce' );
		$expiry = __( 'MM/YY', 'pagbank-for-woocommerce' );
		?>
		<div class="pagbank-card-form">
			<div class="pagbank-card-form__layout">
				<?php // WooCommerce hides .wc-payment-form while a saved card is selected. ?>
				<div class="wc-payment-form pagbank-card-form__preview" aria-hidden="true">
					<div class="pagbank-card-preview">
						<div class="pagbank-card-preview__card">
							<div class="pagbank-card-preview__face">
								<div class="pagbank-card-preview__top">
									<span class="pagbank-card-preview__chip"></span>
									<span class="pagbank-card-preview__brand"></span>
								</div>
								<div class="pagbank-card-preview__number">&bull;&bull;&bull;&bull; &bull;&bull;&bull;&bull; &bull;&bull;&bull;&bull; &bull;&bull;&bull;&bull;</div>
								<div class="pagbank-card-preview__bottom">
									<span class="pagbank-card-preview__holder" data-placeholder="<?php echo esc_attr( $holder ); ?>"><?php echo esc_html( $holder ); ?></span>
									<span class="pagbank-card-preview__expiry" data-placeholder="<?php echo esc_attr( $expiry ); ?>"><?php echo esc_html( $expiry ); ?></span>
								</div>
							</div>
							<div class="pagbank-card-preview__face pagbank-card-preview__face--back">
								<div class="pagbank-card-preview__strip"></div>
								<div class="pagbank-card-preview__cvc" data-placeholder="&bull;&bull;&bull;">&bull;&bull;&bull;</div>
							</div>
						</div>
					</div>
				</div>
				<div class="pagbank-card-form__fields">
		<?php
	}

	/**
	 * Close the card form, with the PagBank seal.
	 *
	 * @param string $seal Text shown before the PagBank logo.
	 */
	protected function close_card_form( string $seal ): void {
		?>
					<p class="pagbank-card-seal">
						<svg viewBox="0 0 13 15" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" aria-hidden="true">
							<rect x="1" y="6" width="11" height="8" rx="1.8"/>
							<path d="M3.5 6V4a3 3 0 0 1 6 0v2"/>
						</svg>
						<span><?php echo esc_html( $seal ); ?></span>
						<img src="<?php echo esc_url( plugins_url( 'dist/images/logos/logo-pagbank.png', PAGBANK_WOOCOMMERCE_FILE_PATH ) ); ?>" alt="PagBank" width="55" height="17" />
					</p>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Row of a saved card.
	 *
	 * @param \WC_Payment_Token $token Payment token.
	 */
	public function get_saved_payment_method_option_html( $token ): string {
		if ( ! $token instanceof PaymentToken ) {
			return parent::get_saved_payment_method_option_html( $token );
		}

		$input_id = 'wc-' . $this->id . '-payment-token-' . $token->get_id();

		$html = sprintf(
			'<li class="woocommerce-SavedPaymentMethods-token">
				<input id="%1$s" type="radio" name="%2$s" value="%3$s" class="woocommerce-SavedPaymentMethods-tokenInput" %4$s />
				<label for="%1$s">%5$s</label>
			</li>',
			esc_attr( $input_id ),
			esc_attr( 'wc-' . $this->id . '-payment-token' ),
			esc_attr( (string) $token->get_id() ),
			checked( $token->is_default(), true, false ),
			SavedCards::get_card_html( $token )
		);

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
		return apply_filters( 'woocommerce_payment_gateway_get_saved_payment_method_option_html', $html, $token, $this );
	}

	/**
	 * Row that opens the form for another card.
	 */
	public function get_new_payment_method_option_html(): string {
		$input_id = 'wc-' . $this->id . '-payment-token-new';

		$html = sprintf(
			'<li class="woocommerce-SavedPaymentMethods-new">
				<input id="%1$s" type="radio" name="%2$s" value="new" class="woocommerce-SavedPaymentMethods-tokenInput" />
				<label for="%1$s"><span class="pagbank-saved-card"><span class="pagbank-card-brand"></span><span class="pagbank-saved-card__name">%3$s</span></span></label>
			</li>',
			esc_attr( $input_id ),
			esc_attr( 'wc-' . $this->id . '-payment-token' ),
			esc_html__( 'Use another card', 'pagbank-for-woocommerce' )
		);

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
		return apply_filters( 'woocommerce_payment_gateway_get_new_payment_method_option_html', $html, $this );
	}

	/**
	 * Checkbox that saves the card for the next purchases.
	 */
	public function save_payment_method_checkbox(): void {
		$html = sprintf(
			'<p class="form-row woocommerce-SavedPaymentMethods-saveNew pagbank-card-save-row">
				<span class="pagbank-card-save">
					<input id="%1$s" name="%1$s" type="checkbox" value="true" />
					<label for="%1$s">%2$s</label>
				</span>
			</p>',
			esc_attr( 'wc-' . $this->id . '-new-payment-method' ),
			esc_html__( 'Save card for future purchases', 'pagbank-for-woocommerce' )
		);

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Escaped above; WooCommerce core hook.
		echo apply_filters( 'woocommerce_payment_gateway_save_new_payment_method_option_html', $html, $this );
	}
}
