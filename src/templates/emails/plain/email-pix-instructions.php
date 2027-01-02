<?php
/**
 * Pix payment instructions for emails (Plain text).
 *
 * @package PagBank_WooCommerce\Templates
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

echo "\n\n";
echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";
echo esc_html( wc_strtoupper( __( 'Pix payment instructions', 'pagbank-for-woocommerce' ) ) ) . "\n\n";
echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

echo esc_html__( 'OPTION 1: SCAN THE PIX QR CODE', 'pagbank-for-woocommerce' ) . "\n\n";
echo '1. ' . esc_html__( 'Open your bank app and select the "Pay with Pix" option', 'pagbank-for-woocommerce' ) . "\n";
echo '2. ' . esc_html__( 'Scan the QR code (available in the HTML version of this email) and confirm the payment', 'pagbank-for-woocommerce' ) . "\n\n";

echo "---------------------------------------------------------------------\n\n";

echo esc_html__( 'OPTION 2: USE THE PIX CODE', 'pagbank-for-woocommerce' ) . "\n\n";
echo esc_html__( 'Copy the code below and paste it into your bank app:', 'pagbank-for-woocommerce' ) . "\n\n";

echo esc_html( $pix_text ) . "\n\n";

echo esc_html__( 'Steps to pay:', 'pagbank-for-woocommerce' ) . "\n\n";
echo '1. ' . esc_html__( 'Open your bank app or website and select the "Pay with Pix" option', 'pagbank-for-woocommerce' ) . "\n";
echo '2. ' . esc_html__( 'Paste the code above and complete the payment', 'pagbank-for-woocommerce' ) . "\n\n";

$pagbank_pix_expires_at = strtotime( (string) $pix_expiration_date );

if ( false !== $pagbank_pix_expires_at ) {
	// translators: %s is the expiration date.
	echo sprintf( esc_html__( 'ATTENTION: This Pix code expires on %s.', 'pagbank-for-woocommerce' ), esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $pagbank_pix_expires_at ) ) ) . "\n\n";
}

echo esc_html__( 'As soon as the payment is confirmed, you will receive a confirmation email.', 'pagbank-for-woocommerce' ) . "\n\n";

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";
