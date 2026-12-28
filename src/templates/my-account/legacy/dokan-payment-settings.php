<?php
/**
 * PagBank account id field of the Dokan vendor dashboard payment settings.
 *
 * @package PagBank_WooCommerce\Templates
 *
 * @var string $account_id        Account id saved for the vendor.
 * @var bool   $connect_available Whether the vendor can fill it by logging in to PagBank.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="dokan-form-group">
	<div class="dokan-w8">
		<div class="dokan-input-group">
			<span class="dokan-input-group-addon"><?php esc_html_e( 'Identifier', 'pagbank-for-woocommerce' ); ?></span>
			<label class="screen-reader-text" for="pagbank_account_id"><?php esc_html_e( 'PagBank account identifier', 'pagbank-for-woocommerce' ); ?></label>
			<input
				type="text"
				id="pagbank_account_id"
				name="settings[pagbank][account_id]"
				class="dokan-form-control"
				value="<?php echo esc_attr( $account_id ); ?>"
				maxlength="41"
				autocomplete="off"
				spellcheck="false"
				placeholder="ACCO_XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX"
			>
		</div>
		<?php if ( ! empty( $connect_available ) ) : ?>
			<p>
				<button type="button" class="dokan-btn dokan-btn-default pagbank-vendor-connect" data-target="pagbank_account_id">
					<?php esc_html_e( 'Fill in with my PagBank login', 'pagbank-for-woocommerce' ); ?>
				</button>
				<span class="pagbank-vendor-connect-status" role="status"></span>
			</p>
		<?php endif; ?>
		<input type="hidden" name="dokan_update_payment_settings">
		<p class="help-block">
			<?php esc_html_e( 'The account that receives your share of each sale, directly in PagBank. Without it, your products cannot be purchased.', 'pagbank-for-woocommerce' ); ?>
			<a href="https://minhaconta.pagbank.com.br/venda-online/integracoes/identificador-de-marketplace" target="_blank" rel="noopener">
				<?php esc_html_e( 'Click here to open the Marketplace Identifier page.', 'pagbank-for-woocommerce' ); ?>
			</a>
		</p>
	</div>
</div>
