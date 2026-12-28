<?php
/**
 * Boleto payment instructions for emails (Plain text).
 *
 * @package PagBank_WooCommerce\Templates
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

echo "\n\n";
echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";
echo esc_html( wc_strtoupper( __( 'Boleto payment instructions', 'pagbank-for-woocommerce' ) ) ) . "\n\n";
echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

echo esc_html__( 'Use the barcode below to pay the boleto:', 'pagbank-for-woocommerce' ) . "\n\n";

echo esc_html( $boleto_barcode ) . "\n\n";

echo "---------------------------------------------------------------------\n\n";

echo esc_html__( 'PAYMENT OPTIONS:', 'pagbank-for-woocommerce' ) . "\n\n";

echo '1. ' . esc_html__( 'WITH YOUR BANK APP:', 'pagbank-for-woocommerce' ) . "\n";
echo '   ' . esc_html__( 'Copy the barcode above and paste it into your bank app under the boleto payment option.', 'pagbank-for-woocommerce' ) . "\n\n";

echo '2. ' . esc_html__( 'PRINT THE BOLETO:', 'pagbank-for-woocommerce' ) . "\n";
echo '   ' . esc_html__( 'Open the link below to download the boleto PDF:', 'pagbank-for-woocommerce' ) . "\n";
echo '   ' . esc_url_raw( $boleto_link_pdf ) . "\n";
echo '   ' . esc_html__( 'Pay it at any bank or lottery outlet.', 'pagbank-for-woocommerce' ) . "\n\n";

echo '3. ' . esc_html__( 'INTERNET BANKING:', 'pagbank-for-woocommerce' ) . "\n";
echo '   ' . esc_html__( 'You can also pay with your bank\'s internet banking using the barcode.', 'pagbank-for-woocommerce' ) . "\n\n";

if ( ! empty( $boleto_expiration_date ) ) {
	// translators: %s is the expiration date.
	echo sprintf( esc_html__( 'ATTENTION: This boleto is due on %s.', 'pagbank-for-woocommerce' ), esc_html( date_i18n( get_option( 'date_format' ), strtotime( $boleto_expiration_date ) ) ) ) . "\n\n";
}

echo esc_html__( 'As soon as the payment is confirmed, you will receive a confirmation email.', 'pagbank-for-woocommerce' ) . "\n\n";

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";
