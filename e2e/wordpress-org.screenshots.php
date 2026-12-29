<?php
/**
 * Dresses the development site for the WordPress.org screenshots, and puts it back.
 *
 * Run by e2e/wordpress-org.screenshots.ts with `wp eval-file <file> <prepare|restore>`.
 *
 * @package PagBank_WooCommerce
 */

if ( ! defined( 'WP_CLI' ) || 'development' !== wp_get_environment_type() ) {
	exit( 1 );
}

const SHOTS_BACKUP = 'pagbank_dev_screenshots_backup';

$gateways = array( 'credit_card', 'debit_card', 'pix', 'boleto', 'pay_with_pagbank', 'checkout' );
$names    = array(
	'WPLANG',
	'blogname',
	'timezone_string',
	'date_format',
	'time_format',
	'woocommerce_currency_pos',
	'woocommerce_price_thousand_sep',
	'woocommerce_price_decimal_sep',
	'woocommerce_pagbank_checkout_fields',
	'woocommerce_pagbank_connect_data_production',
);

foreach ( $gateways as $gateway ) {
	$names[] = "woocommerce_pagbank_{$gateway}_settings";
}

$products = array(
	'shot-hoodie'     => array( 'Moletom com zíper', '189.90', 'hoodie-with-zipper' ),
	'shot-sunglasses' => array( 'Óculos de sol', '129.90', 'sunglasses' ),
);

if ( 'restore' === ( $args[0] ?? '' ) ) {
	foreach ( (array) get_option( SHOTS_BACKUP, array() ) as $name => $value ) {
		if ( null === $value ) {
			delete_option( $name );
		} else {
			update_option( $name, $value );
		}
	}

	delete_option( SHOTS_BACKUP );

	foreach ( array_keys( $products ) as $sku ) {
		$product = wc_get_product( wc_get_product_id_by_sku( $sku ) );

		if ( $product ) {
			$product->delete( true );
		}
	}

	return;
}

// Kept when a run was interrupted: the options already hold the values of the screenshots.
if ( false === get_option( SHOTS_BACKUP ) ) {
	$backup = array();

	foreach ( $names as $name ) {
		$backup[ $name ] = get_option( $name, null );
	}

	update_option( SHOTS_BACKUP, $backup, false );
}

update_option( 'WPLANG', 'pt_BR' );
update_option( 'blogname', 'Minha Loja' );
update_option( 'timezone_string', 'America/Sao_Paulo' );
update_option( 'date_format', 'j \d\e F \d\e Y' );
update_option( 'time_format', 'H:i' );
update_option( 'woocommerce_currency_pos', 'left_space' );
update_option( 'woocommerce_price_thousand_sep', '.' );
update_option( 'woocommerce_price_decimal_sep', ',' );
delete_option( 'woocommerce_pagbank_checkout_fields' );

// The mock answers for both environments, and a store shows production.
update_option( 'woocommerce_pagbank_connect_data_production', get_option( 'woocommerce_pagbank_connect_data_sandbox' ) );

foreach ( $gateways as $gateway ) {
	$settings = array(
		'enabled'     => 'yes',
		'environment' => 'production',
	);

	if ( 'credit_card' === $gateway ) {
		$settings += array(
			'installments_enabled'               => 'yes',
			'maximum_installments'               => '12',
			'transfer_of_interest_enabled'       => 'yes',
			'maximum_installments_interest_free' => '3',
			'threeds_enabled'                    => 'no',
		);
	}

	// Without a title, each method uses its translated default.
	update_option( "woocommerce_pagbank_{$gateway}_settings", $settings );
}

foreach ( $products as $sku => list( $name, $price, $image_of ) ) {
	$product = new WC_Product_Simple( wc_get_product_id_by_sku( $sku ) );
	$product->set_name( $name );
	$product->set_sku( $sku );
	$product->set_regular_price( $price );
	// The sample catalogue is imported without filling WooCommerce's SKU index.
	$product->set_image_id( (int) get_post_thumbnail_id( get_page_by_path( $image_of, OBJECT, 'product' ) ) );
	$product->save();
}

// e2e/wordpress-org.screenshots.ts saves the profile before this and restores it at the end.
$customer = get_user_by( 'login', 'customer' )->ID;

foreach ( array( 'billing', 'shipping' ) as $group ) {
	update_user_meta( $customer, "{$group}_first_name", 'Maria' );
	update_user_meta( $customer, "{$group}_last_name", 'Silva' );
}
