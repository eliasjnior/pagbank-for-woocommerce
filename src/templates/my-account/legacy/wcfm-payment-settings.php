<?php
/**
 * PagBank account field of the WCFM vendor settings.
 *
 * @package PagBank_WooCommerce\Templates
 *
 * @var int    $user_id           Vendor user id.
 * @var string $account_id        Saved PagBank account id.
 * @var bool   $standalone        Whether the field needs its own collapsible section.
 * @var bool   $connect_available Whether the vendor can fill it by logging in to PagBank.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<?php if ( $standalone ) : ?>
	<div class="page_collapsible" id="wcfm_settings_form_pagbank_head">
		<label class="wcfmfa fa-money fa-money-bill-alt"></label>
		<?php esc_html_e( 'PagBank Marketplace', 'pagbank-for-woocommerce' ); ?><span></span>
	</div>
	<div class="wcfm-container">
		<div id="wcfm_settings_form_pagbank_expander" class="wcfm-content">
<?php else : ?>
	<h2><?php esc_html_e( 'PagBank Marketplace', 'pagbank-for-woocommerce' ); ?></h2>
	<div class="wcfm_clearfix"></div>
<?php endif; ?>
<div class="form-field">
	<p class="wcfm_title wcfm_ele"><strong><?php esc_html_e( 'Account identifier', 'pagbank-for-woocommerce' ); ?></strong></p>
	<label class="screen-reader-text" for="pagbank_account_id"><?php esc_html_e( 'Account identifier', 'pagbank-for-woocommerce' ); ?></label>
	<input
		type="text"
		id="pagbank_account_id"
		name="payment[pagbank][account_id]"
		class="wcfm-text wcfm_ele"
		value="<?php echo esc_attr( $account_id ); ?>"
		placeholder="ACCO_00000000-0000-0000-0000-000000000000"
		autocomplete="off"
	>
	<?php if ( ! empty( $connect_available ) ) : ?>
		<p class="wcfm_title wcfm_ele"></p>
		<p class="wcfm_ele">
			<button type="button" class="wcfm_submit_button pagbank-vendor-connect" data-target="pagbank_account_id">
				<?php esc_html_e( 'Fill in with my PagBank login', 'pagbank-for-woocommerce' ); ?>
			</button>
			<span class="pagbank-vendor-connect-status" role="status"></span>
		</p>
	<?php endif; ?>
	<p class="wcfm_desc">
		<a href="https://minhaconta.pagbank.com.br/venda-online/integracoes/identificador-de-marketplace" target="_blank" rel="noopener">
			<?php esc_html_e( 'Click here to open the Marketplace Identifier page.', 'pagbank-for-woocommerce' ); ?>
		</a>
	</p>
</div>
<?php if ( $standalone ) : ?>
		</div>
	</div>
	<div class="wcfm_clearfix"></div>
<?php endif; ?>
