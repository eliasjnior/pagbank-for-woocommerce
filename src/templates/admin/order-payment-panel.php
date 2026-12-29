<?php
/**
 * PagBank panel of the order screen.
 *
 * @package PagBank_WooCommerce
 *
 * @var array $panel Data from OrderPaymentPanel::get_data().
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="pagbank-order-panel">
	<?php if ( $panel['status'] || $panel['sandbox'] ) : ?>
		<p class="pagbank-order-panel__status">
			<?php if ( $panel['status'] ) : ?>
				<span class="pagbank-order-panel__badge is-<?php echo esc_attr( $panel['status'][1] ); ?>"><?php echo esc_html( $panel['status'][0] ); ?></span>
			<?php endif; ?>
			<?php if ( $panel['sandbox'] ) : ?>
				<span class="pagbank-order-panel__sandbox"><?php esc_html_e( 'Sandbox', 'pagbank-for-woocommerce' ); ?></span>
			<?php endif; ?>
		</p>
	<?php endif; ?>

	<?php if ( $panel['headline'] ) : ?>
		<p class="pagbank-order-panel__headline">
			<span><?php echo esc_html( $panel['headline'][0] ); ?></span>
			<strong><?php echo esc_html( $panel['headline'][1] ); ?></strong>
		</p>
	<?php endif; ?>

	<?php if ( $panel['message'] ) : ?>
		<p class="pagbank-order-panel__message"><?php echo esc_html( $panel['message'] ); ?></p>
	<?php endif; ?>

	<?php if ( $panel['payment'] ) : ?>
		<dl class="pagbank-order-panel__rows">
			<?php foreach ( $panel['payment'] as $pagbank_label => $pagbank_value ) : ?>
				<div><dt><?php echo esc_html( $pagbank_label ); ?></dt><dd><?php echo esc_html( $pagbank_value ); ?></dd></div>
			<?php endforeach; ?>
		</dl>
	<?php endif; ?>

	<?php foreach ( $panel['sections'] as $pagbank_title => $pagbank_rows ) : ?>
		<h3 class="pagbank-order-panel__title"><?php echo esc_html( $pagbank_title ); ?></h3>
		<dl class="pagbank-order-panel__rows">
			<?php foreach ( $pagbank_rows as $pagbank_label => $pagbank_value ) : ?>
				<div><dt><?php echo esc_html( $pagbank_label ); ?></dt><dd><?php echo esc_html( $pagbank_value ); ?></dd></div>
			<?php endforeach; ?>
		</dl>
	<?php endforeach; ?>

	<?php if ( $panel['identifiers'] ) : ?>
		<details class="pagbank-order-panel__identifiers">
			<summary><?php esc_html_e( 'Identifiers for support', 'pagbank-for-woocommerce' ); ?></summary>
			<dl>
				<?php foreach ( $panel['identifiers'] as $pagbank_label => $pagbank_value ) : ?>
					<dt><?php echo esc_html( $pagbank_label ); ?></dt>
					<dd><code><?php echo esc_html( $pagbank_value ); ?></code></dd>
				<?php endforeach; ?>
			</dl>
		</details>
	<?php endif; ?>

	<?php if ( $panel['url'] ) : ?>
		<p class="pagbank-order-panel__link">
			<a href="<?php echo esc_url( $panel['url'] ); ?>" target="_blank" rel="noreferrer"><?php esc_html_e( 'View payment on PagBank', 'pagbank-for-woocommerce' ); ?></a>
		</p>
	<?php endif; ?>
</div>
