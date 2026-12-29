<?php
/**
 * Pix payment instructions for emails (HTML).
 *
 * @package PagBank_WooCommerce\Templates
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>

<h2><?php esc_html_e( 'Pix payment instructions', 'pagbank-for-woocommerce' ); ?></h2>

<h3><?php esc_html_e( 'Option 1: Scan the Pix QR code', 'pagbank-for-woocommerce' ); ?></h3>
<ol>
	<li><?php esc_html_e( 'Open your bank app and select the "Pay with Pix" option', 'pagbank-for-woocommerce' ); ?></li>
	<li><?php esc_html_e( 'Scan the QR code below and confirm the payment', 'pagbank-for-woocommerce' ); ?></li>
</ol>

<p style="text-align: center;">
	<img src="<?php echo esc_url( $pix_qr_code ); ?>" alt="<?php esc_attr_e( 'Pix QR code', 'pagbank-for-woocommerce' ); ?>" style="max-width: 300px; height: auto;" />
</p>

<h3><?php esc_html_e( 'Option 2: Use the Pix code', 'pagbank-for-woocommerce' ); ?></h3>
<p><?php esc_html_e( 'Copy the code below and paste it into your bank app:', 'pagbank-for-woocommerce' ); ?></p>

<div style="background-color: #f5f5f5; padding: 15px; margin: 15px 0; word-wrap: break-word; font-family: monospace; font-size: 12px; border: 1px solid #ddd;">
	<?php echo esc_html( $pix_text ); ?>
</div>

<h4><?php esc_html_e( 'Steps to pay:', 'pagbank-for-woocommerce' ); ?></h4>
<ol>
	<li><?php esc_html_e( 'Open your bank app or website and select the "Pay with Pix" option', 'pagbank-for-woocommerce' ); ?></li>
	<li><?php esc_html_e( 'Paste the code above and complete the payment', 'pagbank-for-woocommerce' ); ?></li>
</ol>

<?php $pagbank_pix_expires_at = strtotime( (string) $pix_expiration_date ); ?>
<?php if ( false !== $pagbank_pix_expires_at ) : ?>
	<p style="color: #d63638; font-weight: bold;">
		<?php
		// translators: %s is the expiration date.
		printf( esc_html__( 'Attention: This Pix code expires on %s.', 'pagbank-for-woocommerce' ), esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $pagbank_pix_expires_at ) ) );
		?>
	</p>
<?php endif; ?>

<p><?php esc_html_e( 'As soon as the payment is confirmed, you will receive a confirmation email.', 'pagbank-for-woocommerce' ); ?></p>
