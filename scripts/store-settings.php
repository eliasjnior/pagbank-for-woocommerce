<?php
/**
 * Configures the development store: settings, pages and PagBank gateways.
 *
 * Run by scripts/initial-setup.sh, in one go because every WP-CLI command loads WordPress again.
 *
 * @package PagBank_WooCommerce
 */

if ( ! defined( 'WP_CLI' ) || 'development' !== wp_get_environment_type() ) {
	fwrite( STDERR, "The store is only configured on a development site, through WP-CLI.\n" );
	exit( 1 );
}

// A Brazilian store that is open and ready to check out.
$options = array(
	'timezone_string'                => 'America/Sao_Paulo',
	'date_format'                    => 'j \d\e F \d\e Y',
	'time_format'                    => 'H:i',
	'woocommerce_default_country'    => 'BR:SP',
	'woocommerce_currency'           => 'BRL',
	'woocommerce_currency_pos'       => 'left_space',
	'woocommerce_price_thousand_sep' => '.',
	'woocommerce_price_decimal_sep'  => ',',
	'woocommerce_store_address'      => 'Rua de Teste, 100',
	'woocommerce_store_city'         => 'São Paulo',
	'woocommerce_store_postcode'     => '01001-000',
	'woocommerce_coming_soon'        => 'no',
	'woocommerce_onboarding_profile' => array( 'skipped' => true ),
	// The shop is the home page.
	'show_on_front'                  => 'page',
	'page_on_front'                  => get_option( 'woocommerce_shop_page_id' ),
);
foreach ( $options as $name => $value ) {
	update_option( $name, $value );
}

// The cart and checkout use Storefront's template without a sidebar.
foreach ( array( 'cart', 'checkout' ) as $page ) {
	update_post_meta( (int) get_option( "woocommerce_{$page}_page_id" ), '_wp_page_template', 'template-fullwidth.php' );
}

// Only the titles and the contents of the pages are translated: the addresses are the ones in the docs.
$slugs = array(
	'shop'      => 'shop',
	'cart'      => 'cart',
	'checkout'  => 'checkout',
	'myaccount' => 'my-account',
);
foreach ( $slugs as $page => $slug ) {
	$updated = wp_update_post(
		array(
			'ID'        => (int) get_option( "woocommerce_{$page}_page_id" ),
			'post_name' => $slug,
		),
		true
	);
	if ( is_wp_error( $updated ) ) {
		WP_CLI::error( "The $page page: " . $updated->get_error_message() );
	}
}

// Checkout is the Blocks one; the shortcode checkout stays reachable for testing the classic flow.
if ( ! get_page_by_path( 'legacy-checkout' ) ) {
	$created = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Finalizar compra (clássico)',
			'post_name'    => 'legacy-checkout',
			'post_content' => '<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->',
			'meta_input'   => array( '_wp_page_template' => 'template-fullwidth.php' ),
		),
		true
	);
	if ( is_wp_error( $created ) ) {
		WP_CLI::error( 'The classic checkout page: ' . $created->get_error_message() );
	}
}

// A new site starts with every PagBank gateway enabled on sandbox, even when production is connected
// too; settings saved later are left alone.
foreach ( array_keys( WC()->payment_gateways()->payment_gateways() ) as $gateway ) {
	if ( str_starts_with( $gateway, 'pagbank_' ) ) {
		add_option(
			"woocommerce_{$gateway}_settings",
			array(
				'enabled'     => 'yes',
				'environment' => 'sandbox',
			)
		);
	}
}

WP_CLI::success( 'Store configured.' );
