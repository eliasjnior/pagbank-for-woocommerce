<?php
/**
 * Seeds the subscription products of the store itself, with no vendor.
 *
 * Run by scripts/subscriptions.sh with `wp eval-file`. Safe to run again: a product that already
 * exists is left alone.
 *
 * @package PagBank_WooCommerce
 */

if ( ! defined( 'WP_CLI' ) || ! class_exists( 'WC_Product_Subscription' ) || 'development' !== wp_get_environment_type() ) {
	fwrite( STDERR, "Run it with `wp eval-file` on a development site with WooCommerce Subscriptions active.\n" );
	exit( 1 );
}

$products = array(
	'test-sub'       => array( 'Teste assinatura mensal', '0' ),
	'test-sub-trial' => array( 'Teste assinatura mensal com 7 dias grátis', '7' ),
);

foreach ( $products as $sku => list( $name, $trial_days ) ) {
	if ( wc_get_product_id_by_sku( $sku ) ) {
		continue;
	}

	$product = new WC_Product_Subscription();
	$product->set_name( $name );
	$product->set_sku( $sku );
	$product->set_regular_price( '29.90' );
	$product->set_virtual( true );

	$meta = array(
		'_subscription_price'           => '29.90',
		'_subscription_period'          => 'month',
		'_subscription_period_interval' => '1',
		'_subscription_length'          => '0',
		'_subscription_sign_up_fee'     => '',
		'_subscription_trial_length'    => $trial_days,
		'_subscription_trial_period'    => 'day',
	);

	foreach ( $meta as $key => $value ) {
		$product->update_meta_data( $key, $value );
	}

	$product->save();
}

WP_CLI::success( 'Subscription products seeded.' );
