<?php
/**
 * Completes the store the marketplace seed starts: a company customer, a coupon, free shipping and
 * products priced for what is hard to reproduce by hand.
 *
 * Run by scripts/initial-setup.sh with `wp eval-file`. Safe to run again: everything is looked up
 * before being created, and what already exists is left alone.
 *
 * @package PagBank_WooCommerce
 */

if ( ! defined( 'WP_CLI' ) || ! function_exists( 'wc_get_product_id_by_sku' ) || 'development' !== wp_get_environment_type() ) {
	fwrite( STDERR, "Run it with `wp eval-file` on a development site with WooCommerce active.\n" );
	exit( 1 );
}

$company = get_user_by( 'login', 'company' );

if ( ! $company ) {
	$user_id = wp_insert_user(
		array(
			'user_login' => 'company',
			'user_pass'  => 'company',
			'user_email' => 'company@example.com',
			'first_name' => 'Marina',
			'last_name'  => 'Compradora',
			'role'       => 'customer',
		)
	);

	if ( is_wp_error( $user_id ) ) {
		WP_CLI::error( $user_id );
	}

	$address = array(
		'first_name' => 'Marina',
		'last_name'  => 'Compradora',
		'company'    => 'Empresa de Teste Ltda',
		'address_1'  => 'Avenida Rio Branco',
		'address_2'  => 'Sala 201',
		'city'       => 'Rio de Janeiro',
		'state'      => 'RJ',
		'postcode'   => '20040-002',
		'country'    => 'BR',
	);

	foreach ( array( 'billing', 'shipping' ) as $group ) {
		foreach ( $address as $field => $value ) {
			update_user_meta( $user_id, "{$group}_{$field}", $value );
		}

		update_user_meta( $user_id, "{$group}_number", '156' );
		update_user_meta( $user_id, "{$group}_neighborhood", 'Centro' );
		update_user_meta( $user_id, "_wc_{$group}/pagbank/persontype", '2' );
		update_user_meta( $user_id, "_wc_{$group}/pagbank/cnpj", '11.222.333/0001-81' );
		update_user_meta( $user_id, "_wc_{$group}/pagbank/company", 'Empresa de Teste Ltda' );
		update_user_meta( $user_id, "_wc_{$group}/pagbank/address-number", '156' );
		update_user_meta( $user_id, "_wc_{$group}/pagbank/neighborhood", 'Centro' );
		update_user_meta( $user_id, "_wc_{$group}/pagbank/cellphone", '(21) 99876-5432' );
	}

	update_user_meta( $user_id, 'billing_email', 'company@example.com' );
	update_user_meta( $user_id, 'billing_phone', '(21) 3333-4444' );
	update_user_meta( $user_id, 'billing_cellphone', '(21) 99876-5432' );
	update_user_meta( $user_id, 'billing_persontype', '2' );
	update_user_meta( $user_id, 'billing_cnpj', '11.222.333/0001-81' );
}

// Virtual, so the order total is exactly the price. The first four sit in the ranges of PagBank's
// Pix and boleto simulator: https://developer.pagbank.com.br/reference/simulador
$products = array(
	'test-50'   => array( 'Teste R$ 50 (Pix e boleto pagos na hora)', '50' ),
	'test-150'  => array( 'Teste R$ 150 (Pix e boleto pagos em 5 minutos)', '150' ),
	'test-250'  => array( 'Teste R$ 250 (Pix pendente, boleto cancelado em 5 minutos)', '250' ),
	'test-350'  => array( 'Teste R$ 350 (Pix recusado, boleto cancelado)', '350' ),
	'test-1200' => array( 'Teste R$ 1.200 (parcelamento)', '1200' ),
	'test-1999' => array( 'Teste R$ 19,99 (arredondamento)', '19.99' ),
);

foreach ( $products as $sku => list( $name, $price ) ) {
	if ( wc_get_product_id_by_sku( $sku ) ) {
		continue;
	}

	$product = new WC_Product_Simple();
	$product->set_name( $name );
	$product->set_sku( $sku );
	$product->set_regular_price( $price );
	$product->set_virtual( true );
	$product->save();
}

if ( ! wc_get_coupon_id_by_code( 'teste10' ) ) {
	$coupon = new WC_Coupon();
	$coupon->set_code( 'teste10' );
	$coupon->set_discount_type( 'percent' );
	$coupon->set_amount( 10 );
	$coupon->set_free_shipping( true );
	$coupon->save();
}

$zone = WC_Shipping_Zones::get_zone_matching_package(
	array(
		'destination' => array(
			'country'  => 'BR',
			'state'    => 'SP',
			'postcode' => '01310-100',
		),
	)
);

if ( $zone->get_id() && ! in_array( 'free_shipping', wp_list_pluck( $zone->get_shipping_methods(), 'id' ), true ) ) {
	$instance_id = $zone->add_shipping_method( 'free_shipping' );

	update_option(
		"woocommerce_free_shipping_{$instance_id}_settings",
		array(
			'title'    => 'Frete grátis com cupom',
			'requires' => 'coupon',
		)
	);
}

WP_CLI::success( 'Store data seeded.' );
