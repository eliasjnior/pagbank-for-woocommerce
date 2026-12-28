<?php
/**
 * Boleto payment instructions for emails (HTML).
 *
 * @package PagBank_WooCommerce\Templates
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>

<h2><?php esc_html_e( 'Boleto payment instructions', 'pagbank-for-woocommerce' ); ?></h2>

<p><?php esc_html_e( 'Use the barcode below to pay the boleto:', 'pagbank-for-woocommerce' ); ?></p>

<div style="background-color: #f5f5f5; padding: 15px; margin: 15px 0; word-wrap: break-word; font-family: monospace; font-size: 14px; border: 1px solid #ddd; text-align: center;">
	<?php echo esc_html( $boleto_barcode ); ?>
</div>

<h3><?php esc_html_e( 'Payment options:', 'pagbank-for-woocommerce' ); ?></h3>

<ol>
	<li>
		<strong><?php esc_html_e( 'With your bank app:', 'pagbank-for-woocommerce' ); ?></strong>
		<?php esc_html_e( 'Copy the barcode above and paste it into your bank app under the boleto payment option.', 'pagbank-for-woocommerce' ); ?>
	</li>
	<li>
		<strong><?php esc_html_e( 'Print the boleto:', 'pagbank-for-woocommerce' ); ?></strong>
		<?php
		printf(
			/* translators: 1: opening link tag to the boleto PDF, 2: closing link tag. */
			esc_html__( '%1$sDownload the boleto PDF%2$s and pay it at any bank or lottery outlet.', 'pagbank-for-woocommerce' ),
			'<a href="' . esc_url( $boleto_link_pdf ) . '" target="_blank" style="color: #0073aa; text-decoration: none;">',
			'</a>'
		);
		?>
	</li>
	<li>
		<strong><?php esc_html_e( 'Internet banking:', 'pagbank-for-woocommerce' ); ?></strong>
		<?php esc_html_e( 'You can also pay with your bank\'s internet banking using the barcode.', 'pagbank-for-woocommerce' ); ?>
	</li>
</ol>

<?php if ( ! empty( $boleto_expiration_date ) ) : ?>
	<p style="color: #d63638; font-weight: bold;">
		<?php
		// translators: %s is the expiration date.
		printf( esc_html__( 'Attention: This boleto is due on %s.', 'pagbank-for-woocommerce' ), esc_html( date_i18n( get_option( 'date_format' ), strtotime( $boleto_expiration_date ) ) ) );
		?>
	</p>
<?php endif; ?>

<p><?php esc_html_e( 'As soon as the payment is confirmed, you will receive a confirmation email.', 'pagbank-for-woocommerce' ); ?></p>
