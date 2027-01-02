<?php
/**
 * Seeds the marketplace test data. Run through `scripts/marketplace.sh`:
 *
 *   wp eval-file scripts/marketplace/seed.php <dokan|wcfm>
 *
 * Idempotent: users, products and settings are looked up by login/SKU and
 * updated in place, passwords are only set when a user is created.
 *
 * @package PagBank_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) || ! class_exists( 'WooCommerce' ) ) {
	fwrite( STDERR, "Run this file with wp eval-file on a site with WooCommerce active.\n" );
	exit( 1 );
}

$marketplace = $args[0] ?? '';

if ( ! in_array( $marketplace, array( 'dokan', 'wcfm' ), true ) ) {
	WP_CLI::error( 'Usage: wp eval-file seed.php <dokan|wcfm>' );
}

if ( 'dokan' === $marketplace && ! function_exists( 'dokan' ) ) {
	WP_CLI::error( 'Dokan is not active.' );
}

if ( 'wcfm' === $marketplace && ! class_exists( 'WCFMmp' ) ) {
	WP_CLI::error( 'WCFM Marketplace is not active.' );
}

const MKT_SHIPPING_COST = '15';

$mkt_vendors = array(
	'vendor1' => array(
		'store_name' => 'Loja Vendor 1',
		'slug'       => 'loja-vendor1',
		'first_name' => 'Ana',
		'last_name'  => 'Vendedora',
		'phone'      => '(11) 98765-4321',
		'account_env' => 'PAGBANK_VENDOR1_ACCOUNT_ID',
		'placeholder' => 'ACCO_00000000-0000-0000-0000-000000000001',
		'address'    => array(
			'street_1' => 'Rua Augusta, 1500',
			'street_2' => 'Consolação',
			'city'     => 'São Paulo',
			'zip'      => '01304-001',
			'state'    => 'SP',
			'country'  => 'BR',
		),
	),
	'vendor2' => array(
		'store_name' => 'Loja Vendor 2',
		'slug'       => 'loja-vendor2',
		'first_name' => 'Bruno',
		'last_name'  => 'Vendedor',
		'phone'      => '(21) 98765-4321',
		'account_env' => 'PAGBANK_VENDOR2_ACCOUNT_ID',
		'placeholder' => 'ACCO_00000000-0000-0000-0000-000000000002',
		'address'    => array(
			'street_1' => 'Avenida Atlântica, 1702',
			'street_2' => 'Copacabana',
			'city'     => 'Rio de Janeiro',
			'zip'      => '22021-001',
			'state'    => 'RJ',
			'country'  => 'BR',
		),
	),
	'vendor3' => array(
		'store_name' => 'Loja Vendor 3',
		'slug'       => 'loja-vendor3',
		'first_name' => 'Carla',
		'last_name'  => 'Sem Conta',
		'phone'      => '(31) 98765-4321',
		'address'    => array(
			'street_1' => 'Avenida Afonso Pena, 1212',
			'street_2' => 'Centro',
			'city'     => 'Belo Horizonte',
			'zip'      => '30130-005',
			'state'    => 'MG',
			'country'  => 'BR',
		),
	),
);

/**
 * Sets the vendor's PagBank account id.
 *
 * The environment wins; without it an id already saved (for instance a real one typed in the
 * vendor settings) is kept, and only a vendor with none gets the placeholder.
 *
 * @param int   $user_id Vendor id.
 * @param array $vendor  Vendor definition.
 */
function mkt_seed_account_id( int $user_id, array $vendor ): void {
	if ( empty( $vendor['account_env'] ) ) {
		delete_user_meta( $user_id, 'pagbank_account_id' );
		return;
	}

	$value = trim( (string) getenv( $vendor['account_env'] ) );

	if ( '' === $value ) {
		if ( ! get_user_meta( $user_id, 'pagbank_account_id', true ) ) {
			update_user_meta( $user_id, 'pagbank_account_id', $vendor['placeholder'] );
		}
		return;
	}

	if ( ! preg_match( '/^ACCO_[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}$/i', $value ) ) {
		WP_CLI::warning( "{$vendor['account_env']} does not look like a PagBank account id (ACCO_ + UUID); saving it anyway." );
	}

	update_user_meta( $user_id, 'pagbank_account_id', $value );
}

/**
 * Creates the user when missing and returns its id.
 *
 * @param string $login Login, also used as the password and e-mail local part.
 * @param array  $data  Extra wp_insert_user fields.
 */
function mkt_ensure_user( string $login, array $data = array() ): int {
	$user = get_user_by( 'login', $login );

	if ( $user ) {
		$data['ID'] = $user->ID;
		$result     = wp_update_user( $data );
	} else {
		$result = wp_insert_user(
			array_merge(
				array(
					'user_login' => $login,
					'user_pass'  => $login,
					'user_email' => $login . '@example.com',
					'role'       => 'customer',
				),
				$data
			)
		);
	}

	if ( is_wp_error( $result ) ) {
		WP_CLI::error( "Could not save user $login: " . $result->get_error_message() );
	}

	return (int) $result;
}

/**
 * Writes user meta from a key => value map.
 *
 * @param int   $user_id User id.
 * @param array $meta    Meta to write.
 */
function mkt_update_user_meta( int $user_id, array $meta ): void {
	foreach ( $meta as $key => $value ) {
		update_user_meta( $user_id, $key, $value );
	}
}

/**
 * Fills the store settings PagBank needs, only on a store that was never configured.
 */
function mkt_seed_store(): void {
	if ( '' === (string) get_option( 'woocommerce_store_address', '' ) ) {
		$settings = array(
			'woocommerce_store_address'   => 'Avenida Brigadeiro Faria Lima, 1384',
			'woocommerce_store_address_2' => 'Jardim Paulistano',
			'woocommerce_store_city'      => 'São Paulo',
			'woocommerce_store_postcode'  => '01452-002',
			'woocommerce_default_country' => 'BR:SP',
			'woocommerce_currency'        => 'BRL',
			'woocommerce_currency_pos'    => 'left_space',
			'woocommerce_price_thousand_sep' => '.',
			'woocommerce_price_decimal_sep'  => ',',
			'woocommerce_price_num_decimals' => '2',
			'woocommerce_weight_unit'     => 'kg',
			'woocommerce_dimension_unit'  => 'cm',
		);

		foreach ( $settings as $option => $value ) {
			update_option( $option, $value );
		}

		WP_CLI::log( 'Store address, BR:SP and BRL configured.' );
	}

	if ( 'BRL' !== get_option( 'woocommerce_currency' ) ) {
		WP_CLI::warning( 'The store currency is not BRL; PagBank only accepts BRL.' );
	}

	if ( empty( WC_Shipping_Zones::get_zones() ) ) {
		$zone = new WC_Shipping_Zone();
		$zone->set_zone_name( 'Brasil' );
		$zone->add_location( 'BR', 'country' );
		$zone->save();

		$instance_id = $zone->add_shipping_method( 'flat_rate' );
		update_option(
			'woocommerce_flat_rate_' . $instance_id . '_settings',
			array(
				'title'      => 'Frete fixo',
				'tax_status' => 'none',
				'cost'       => MKT_SHIPPING_COST,
			)
		);

		WP_CLI::log( 'Shipping zone "Brasil" with a R$ 15,00 flat rate created.' );
	}
}

/**
 * The shipping zone a Brazilian address falls in, 0 for "rest of the world".
 */
function mkt_brazil_zone_id(): int {
	$zone = WC_Shipping_Zones::get_zone_matching_package(
		array(
			'destination' => array(
				'country'  => 'BR',
				'state'    => 'SP',
				'postcode' => '01310-100',
			),
		)
	);

	return (int) $zone->get_id();
}

/**
 * Creates or updates a vendor with the store data of both marketplaces.
 *
 * Both sets of meta are always written, so switching marketplaces keeps every store complete.
 *
 * @param string $login       Vendor login.
 * @param array  $vendor      Vendor definition.
 * @param string $marketplace Active marketplace.
 */
function mkt_seed_vendor( string $login, array $vendor, string $marketplace ): int {
	$user_id = mkt_ensure_user(
		$login,
		array(
			'first_name'    => $vendor['first_name'],
			'last_name'     => $vendor['last_name'],
			'display_name'  => $vendor['store_name'],
			'user_nicename' => $vendor['slug'],
		)
	);

	$address = $vendor['address'];
	$user    = new WP_User( $user_id );

	// Only the active marketplace's role: each one treats the other's vendor role as a stranger.
	$user->set_role( 'dokan' === $marketplace ? 'seller' : 'wcfm_vendor' );

	$billing = array(
		'billing_first_name' => $vendor['first_name'],
		'billing_last_name'  => $vendor['last_name'],
		'billing_company'    => $vendor['store_name'],
		'billing_address_1'  => $address['street_1'],
		'billing_address_2'  => $address['street_2'],
		'billing_city'       => $address['city'],
		'billing_postcode'   => $address['zip'],
		'billing_state'      => $address['state'],
		'billing_country'    => $address['country'],
		'billing_phone'      => $vendor['phone'],
		'billing_email'      => $login . '@example.com',
	);

	$dokan_profile = get_user_meta( $user_id, 'dokan_profile_settings', true );
	$dokan_profile = array_merge(
		is_array( $dokan_profile ) ? $dokan_profile : array(),
		array(
			'store_name' => $vendor['store_name'],
			'phone'      => $vendor['phone'],
			'address'    => $address,
			'show_email' => 'no',
			'location'   => '',
		)
	);

	$wcfm_profile = get_user_meta( $user_id, 'wcfmmp_profile_settings', true );
	$wcfm_profile = array_merge(
		is_array( $wcfm_profile ) ? $wcfm_profile : array(),
		array(
			'store_name'  => $vendor['store_name'],
			'store_slug'  => $vendor['slug'],
			'store_email' => $login . '@example.com',
			'phone'       => $vendor['phone'],
			'address'     => $address,
		)
	);

	mkt_update_user_meta(
		$user_id,
		array_merge(
			$billing,
			array(
				// Dokan.
				'dokan_enable_selling'     => 'yes',
				'dokan_publishing'         => 'no',
				'dokan_store_name'         => $vendor['store_name'],
				'dokan_profile_settings'   => $dokan_profile,
				// WCFM.
				'store_name'               => $vendor['store_name'],
				'wcfmmp_store_name'        => $vendor['store_name'],
				'wcfmmp_profile_settings'  => $wcfm_profile,
				'_wcfm_street_1'           => $address['street_1'],
				'_wcfm_street_2'           => $address['street_2'],
				'_wcfm_city'               => $address['city'],
				'_wcfm_zip'                => $address['zip'],
				'_wcfm_state'              => $address['state'],
				'_wcfm_country'            => $address['country'],
				'_wcfmmp_profile_id'       => $user_id,
				'_wcfm_email_verified'     => true,
				'wcfm_register_member'     => 'yes',
				'_store_setup'             => 'yes',
				'_wcfmmp_shipping'         => array(
					'_wcfmmp_user_shipping_enable' => 'yes',
					'_wcfmmp_user_shipping_type'   => 'by_zone',
				),
				'show_admin_bar_front'     => 'false',
			)
		)
	);

	delete_user_meta( $user_id, '_disable_vendor' );

	mkt_seed_account_id( $user_id, $vendor );

	if ( 'wcfm' === $marketplace ) {
		mkt_seed_wcfm_vendor_shipping( $user_id );
	}

	return $user_id;
}

/**
 * Gives a WCFM vendor its own flat rate in the Brazil zone; WCFM ships vendor items in
 * per-vendor packages and hides the store rates there, so without it they have no shipping.
 *
 * @param int $vendor_id Vendor id.
 */
function mkt_seed_wcfm_vendor_shipping( int $vendor_id ): void {
	global $wpdb;

	$table   = $wpdb->prefix . 'wcfm_marketplace_shipping_zone_methods';
	$zone_id = mkt_brazil_zone_id();

	$exists = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT instance_id FROM {$table} WHERE zone_id = %d AND vendor_id = %d AND method_id = 'flat_rate'",
			$zone_id,
			$vendor_id
		)
	);

	if ( $exists ) {
		return;
	}

	$wpdb->insert(
		$table,
		array(
			'method_id'  => 'flat_rate',
			'zone_id'    => $zone_id,
			'vendor_id'  => $vendor_id,
			'is_enabled' => 1,
			'settings'   => maybe_serialize(
				array(
					'title'      => 'Frete do vendedor',
					'cost'       => MKT_SHIPPING_COST,
					'tax_status' => 'none',
				)
			),
		)
	);
}

/**
 * Seeds the customer with a complete Brazilian billing address for classic and Blocks checkout.
 */
function mkt_seed_customer(): int {
	$user_id = mkt_ensure_user(
		'customer',
		array(
			'first_name' => 'Cliente',
			'last_name'  => 'Teste',
		)
	);

	$address = array(
		'first_name' => 'Cliente',
		'last_name'  => 'Teste',
		'address_1'  => 'Avenida Paulista',
		'address_2'  => 'Conjunto 101',
		'city'       => 'São Paulo',
		'state'      => 'SP',
		'postcode'   => '01310-100',
		'country'    => 'BR',
	);

	$meta = array(
		'billing_email'        => 'customer@example.com',
		'billing_phone'        => '(11) 3333-4444',
		'billing_persontype'   => '1',
		'billing_cpf'          => '529.982.247-25',
		'billing_number'       => '1000',
		'billing_neighborhood' => 'Bela Vista',
		'billing_cellphone'    => '(11) 99876-5432',
		'shipping_number'      => '1000',
		'shipping_neighborhood' => 'Bela Vista',
	);

	foreach ( $address as $field => $value ) {
		$meta[ 'billing_' . $field ]  = $value;
		$meta[ 'shipping_' . $field ] = $value;
	}

	// Blocks checkout additional fields (address location), read before the legacy meta.
	foreach ( array( 'billing', 'shipping' ) as $group ) {
		$meta[ "_wc_{$group}/pagbank/persontype" ]     = '1';
		$meta[ "_wc_{$group}/pagbank/cpf" ]            = '529.982.247-25';
		$meta[ "_wc_{$group}/pagbank/address-number" ] = '1000';
		$meta[ "_wc_{$group}/pagbank/neighborhood" ]   = 'Bela Vista';
		$meta[ "_wc_{$group}/pagbank/cellphone" ]      = '(11) 99876-5432';
	}

	mkt_update_user_meta( $user_id, $meta );

	return $user_id;
}

/**
 * Creates or updates a product identified by its SKU.
 *
 * @param array $data Product definition.
 */
function mkt_seed_product( array $data ): WC_Product {
	$class      = $data['class'] ?? WC_Product_Simple::class;
	$product_id = wc_get_product_id_by_sku( $data['sku'] );
	$product    = $product_id ? wc_get_product( $product_id ) : null;

	if ( ! $product || ! is_a( $product, $class ) ) {
		$product = new $class( $product_id ?: 0 );
	}

	$product->set_name( $data['name'] );
	$product->set_sku( $data['sku'] );
	$product->set_status( 'publish' );
	$product->set_catalog_visibility( 'visible' );
	$product->set_virtual( ! empty( $data['virtual'] ) );
	$product->set_weight( $data['weight'] ?? '' );
	$product->set_length( isset( $data['weight'] ) ? '20' : '' );
	$product->set_width( isset( $data['weight'] ) ? '15' : '' );
	$product->set_height( isset( $data['weight'] ) ? '10' : '' );
	$product->set_short_description( $data['description'] ?? '' );

	if ( isset( $data['price'] ) ) {
		$product->set_regular_price( $data['price'] );
	}

	foreach ( $data['meta'] ?? array() as $key => $value ) {
		$product->update_meta_data( $key, $value );
	}

	if ( ! empty( $data['author'] ) ) {
		$product->update_meta_data( '_wcfm_product_author', $data['author'] );
	}

	$product->save();

	wp_update_post(
		array(
			'ID'          => $product->get_id(),
			'post_author' => $data['author'] ?: 1,
		)
	);

	return $product;
}

/**
 * Seeds a variable product whose sizes are its variations.
 *
 * @param array $data       Product definition.
 * @param array $variations Size => price.
 */
function mkt_seed_variable_product( array $data, array $variations ): void {
	$attribute = new WC_Product_Attribute();
	$attribute->set_name( 'Tamanho' );
	$attribute->set_options( array_keys( $variations ) );
	$attribute->set_visible( true );
	$attribute->set_variation( true );

	$product = mkt_seed_product( array_merge( $data, array( 'class' => WC_Product_Variable::class ) ) );
	$product->set_attributes( array( $attribute ) );
	$product->save();

	foreach ( $variations as $size => $price ) {
		$sku          = $data['sku'] . '-' . strtolower( $size );
		$variation_id = wc_get_product_id_by_sku( $sku );
		$variation    = $variation_id ? wc_get_product( $variation_id ) : new WC_Product_Variation();

		$variation->set_parent_id( $product->get_id() );
		$variation->set_sku( $sku );
		$variation->set_attributes( array( 'tamanho' => $size ) );
		$variation->set_regular_price( $price );
		$variation->set_weight( $data['weight'] ?? '' );
		$variation->set_status( 'publish' );
		$variation->save();

		wp_update_post(
			array(
				'ID'          => $variation->get_id(),
				'post_author' => $data['author'],
			)
		);
	}

	WC_Product_Variable::sync( $product->get_id() );
}

/**
 * Seeds the subscription products when WooCommerce Subscriptions is active.
 *
 * @param array $vendor_ids Login => user id.
 */
function mkt_seed_subscriptions( array $vendor_ids ): void {
	if ( ! class_exists( 'WC_Product_Subscription' ) ) {
		WP_CLI::log( 'WooCommerce Subscriptions not installed: see "Subscriptions" in the README to seed subscription products.' );
		return;
	}

	$base = array(
		'class'   => WC_Product_Subscription::class,
		'author'  => $vendor_ids['vendor1'],
		'price'   => '29.90',
		'virtual' => true,
	);

	$subscriptions = array(
		array(
			'sku'  => 'mkt-v1-assinatura',
			'name' => 'Assinatura Mensal (Vendor 1)',
			'meta' => array(),
		),
		array(
			'sku'  => 'mkt-v1-assinatura-trial',
			'name' => 'Assinatura Mensal com 7 dias grátis (Vendor 1)',
			'meta' => array(
				'_subscription_trial_length' => '7',
				'_subscription_trial_period' => 'day',
			),
		),
		array(
			'sku'    => 'mkt-v2-assinatura',
			'name'   => 'Assinatura Mensal (Vendor 2)',
			'author' => $vendor_ids['vendor2'],
			'meta'   => array(),
		),
	);

	foreach ( $subscriptions as $subscription ) {
		$data         = array_merge( $base, $subscription );
		$data['meta'] = array_merge(
			array(
				'_subscription_price'           => '29.90',
				'_subscription_period'          => 'month',
				'_subscription_period_interval' => '1',
				'_subscription_length'          => '0',
				'_subscription_sign_up_fee'     => '',
				'_subscription_trial_length'    => '0',
				'_subscription_trial_period'    => 'day',
			),
			$subscription['meta']
		);

		mkt_seed_product( $data );
	}

	WP_CLI::log( 'Subscription products seeded for vendor1 and vendor2.' );
}

/**
 * Seeds the products of every vendor and of the store itself.
 *
 * @param array $vendor_ids Login => user id.
 */
function mkt_seed_products( array $vendor_ids ): void {
	foreach ( array( 1, 2, 3 ) as $n ) {
		$author = $vendor_ids[ "vendor$n" ];

		mkt_seed_product(
			array(
				'sku'         => "mkt-v{$n}-caneca",
				'name'        => "Caneca (Vendor $n)",
				'price'       => '49.90',
				'weight'      => '0.5',
				'author'      => $author,
				'description' => 'Produto físico, com peso para cálculo de frete.',
			)
		);

		mkt_seed_product(
			array(
				'sku'         => "mkt-v{$n}-curso",
				'name'        => "Curso Online (Vendor $n)",
				'price'       => '120.00',
				'virtual'     => true,
				'author'      => $author,
				'description' => 'Produto virtual, sem frete.',
			)
		);
	}

	mkt_seed_variable_product(
		array(
			'sku'    => 'mkt-v1-camiseta',
			'name'   => 'Camiseta (Vendor 1)',
			'weight' => '0.3',
			'author' => $vendor_ids['vendor1'],
		),
		array(
			'P' => '79.90',
			'M' => '79.90',
			'G' => '89.90',
		)
	);

	mkt_seed_product(
		array(
			'sku'         => 'mkt-admin-ecobag',
			'name'        => 'Ecobag (Loja)',
			'price'       => '30.00',
			'weight'      => '0.2',
			'author'      => 0,
			'description' => 'Produto da própria loja, sem vendedor.',
		)
	);

	mkt_seed_subscriptions( $vendor_ids );
}

/**
 * Dokan: pages, 10% admin commission, shipping to vendors, no wizards.
 */
function mkt_configure_dokan(): void {
	$dashboard = (int) dokan_get_option( 'dashboard', 'dokan_pages', 0 );

	if ( ! $dashboard || ! get_post( $dashboard ) ) {
		delete_option( 'dokan_pages_created' );
		( new \WeDevs\Dokan\Install\Installer() )->setup_pages();
	}

	( new \WeDevs\Dokan\Commission\Settings\GlobalSetting( 0 ) )->save(
		array(
			'type'       => 'fixed',
			'percentage' => '10',
			'flat'       => '0',
		)
	);

	$selling = array(
		'shipping_fee_recipient'     => 'seller',
		'tax_fee_recipient'          => 'seller',
		'shipping_tax_fee_recipient' => 'seller',
		'new_seller_enable_selling'  => 'automatically',
		'disable_welcome_wizard'     => 'on',
	);

	$repository = '\WeDevs\Dokan\Admin\Settings\Repository\LegacySettingsRepository';

	if ( function_exists( 'dokan_get_container' ) && class_exists( $repository ) ) {
		dokan_get_container()->get( $repository )->update( 'dokan_selling', $selling );
	} else {
		update_option( 'dokan_selling', array_merge( (array) get_option( 'dokan_selling', array() ), $selling ) );
	}

	update_option( 'dokan_admin_setup_wizard_ready', true );
	delete_transient( '_dokan_setup_page_redirect' );
}

/**
 * WCFM: pages, 90% vendor commission (10% to the admin), shipping to vendors, no wizards.
 */
function mkt_configure_wcfm(): void {
	$pages = (array) get_option( 'wcfm_page_options', array() );

	if ( empty( $pages['wc_frontend_manager_page_id'] ) || ! get_post( $pages['wc_frontend_manager_page_id'] ) ) {
		delete_option( 'wcfm_page_install' );
		require_once WP_PLUGIN_DIR . '/wc-frontend-manager/helpers/class-wcfm-install.php';
		new WCFM_Install();
	}

	update_option(
		'wcfm_commission_options',
		array_merge(
			(array) get_option( 'wcfm_commission_options', array() ),
			array(
				'commission_for'     => 'vendor',
				'commission_mode'    => 'percent',
				'commission_percent' => '90',
				'commission_fixed'   => '',
				'get_shipping'       => 'yes',
				'get_tax'            => 'yes',
			)
		)
	);

	update_option(
		'wcfm_shipping_options',
		array_merge( (array) get_option( 'wcfm_shipping_options', array() ), array( 'enable_store_shipping' => 'yes' ) )
	);

	// Vendor rates are only computed in zones that offer WCFM's "Store Shipping" method.
	$zone = WC_Shipping_Zones::get_zone( mkt_brazil_zone_id() );

	if ( ! in_array( 'wcfmmp_product_shipping_by_zone', wp_list_pluck( $zone->get_shipping_methods(), 'id' ), true ) ) {
		$zone->add_shipping_method( 'wcfmmp_product_shipping_by_zone' );
	}

	update_option( 'wcfm_installed', 1 );
	update_option( 'wcfmmp_installed', 1 );
	delete_transient( '_wcfm_activation_redirect' );
	delete_transient( '_wcfmmp_activation_redirect' );
}

mkt_seed_store();

if ( 'dokan' === $marketplace ) {
	mkt_configure_dokan();
} else {
	mkt_configure_wcfm();
}

delete_transient( '_wc_activation_redirect' );

$mkt_vendor_ids = array();

foreach ( $mkt_vendors as $login => $vendor ) {
	$mkt_vendor_ids[ $login ] = mkt_seed_vendor( $login, $vendor, $marketplace );
}

mkt_seed_customer();
mkt_seed_products( $mkt_vendor_ids );

// WP-CLI cannot detect mod_rewrite, so without this filter it never writes the .htaccess
// that the store and dashboard URLs need.
add_filter( 'got_rewrite', '__return_true' );
flush_rewrite_rules( true );

WP_CLI::success( "Marketplace data seeded for $marketplace." );
