<?php
/**
 * "Connect with PagBank" card of the Dokan and WCFM vendor payment settings.
 *
 * @package PagBank_WooCommerce\Templates
 *
 * @var string $target     Id of the account id field the login fills.
 * @var string $account_id Account id saved for the vendor.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$logo_url = plugins_url( 'dist/images/logos/logo-pagbank.png', PAGBANK_WOOCOMMERCE_FILE_PATH );
?>
<div class="pagbank-vc" data-state="<?php echo esc_attr( '' === $account_id ? 'idle' : 'linked' ); ?>">
	<div class="pagbank-vc__body">
		<span class="pagbank-vc__badge" aria-hidden="true">
			<svg class="pagbank-vc__icon pagbank-vc__icon--link" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>
			<svg class="pagbank-vc__icon pagbank-vc__icon--check" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>
		</span>
		<div class="pagbank-vc__text">
			<p class="pagbank-vc__title">
				<span class="pagbank-vc__title-idle"><?php esc_html_e( 'Connect your PagBank account', 'pagbank-for-woocommerce' ); ?></span>
				<span class="pagbank-vc__title-connected"><?php esc_html_e( 'PagBank account connected', 'pagbank-for-woocommerce' ); ?></span>
			</p>
			<p class="pagbank-vc__description">
				<?php esc_html_e( 'Log in to PagBank and we fill in the identifier for you. Your password stays with PagBank.', 'pagbank-for-woocommerce' ); ?>
			</p>
			<p class="pagbank-vc__account">
				<?php esc_html_e( 'Your share of each sale goes to', 'pagbank-for-woocommerce' ); ?>
				<code class="pagbank-vc__account-id"><?php echo esc_html( $account_id ); ?></code>
			</p>
		</div>
	</div>
	<button
		type="button"
		class="pagbank-vc__button pagbank-vendor-connect"
		data-target="<?php echo esc_attr( $target ); ?>"
		aria-label="<?php esc_attr_e( 'Connect with PagBank', 'pagbank-for-woocommerce' ); ?>"
	>
		<span class="pagbank-vc__spinner" aria-hidden="true"></span>
		<span class="pagbank-vc__button-text" aria-hidden="true"><?php echo esc_html_x( 'Connect with', 'followed by the PagBank logo', 'pagbank-for-woocommerce' ); ?></span>
		<img class="pagbank-vc__logo" src="<?php echo esc_url( $logo_url ); ?>" alt="" width="71" height="22">
	</button>
	<p class="pagbank-vc__status pagbank-vendor-connect-status" role="status" aria-live="polite"></p>
</div>
<p class="pagbank-vc__divider"><span><?php esc_html_e( 'or type the identifier', 'pagbank-for-woocommerce' ); ?></span></p>
