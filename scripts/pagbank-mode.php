<?php
/**
 * Swaps the site's PagBank connection between the real one and the mock's.
 *
 * Run by scripts/pagbank-mode.sh. Each mode keeps its own copy of the options, so the real tokens
 * never reach the mock and the mock's never reach PagBank.
 *
 * @package PagBank_WooCommerce
 */

if ( ! defined( 'WP_CLI' ) || 'development' !== wp_get_environment_type() ) {
	fwrite( STDERR, "The PagBank mode only changes on a development site, through WP-CLI.\n" );
	exit( 1 );
}

$target  = 'mock' === ( $args[0] ?? '' ) ? 'mock' : 'sandbox';
$current = get_option( 'pagbank_dev_mode', 'sandbox' );
$names   = array(
	'woocommerce_pagbank_connect_data_sandbox',
	'woocommerce_pagbank_connect_data_production',
	'woocommerce_pagbank_connect_health_sandbox',
	'woocommerce_pagbank_connect_health_production',
	'woocommerce_pagbank_order_error_alerts',
);

if ( $target !== $current ) {
	foreach ( $names as $name ) {
		$value  = get_option( $name, null );
		$stored = get_option( "pagbank_dev_{$target}_{$name}", null );

		if ( null === $value ) {
			delete_option( "pagbank_dev_{$current}_{$name}" );
		} else {
			update_option( "pagbank_dev_{$current}_{$name}", $value, false );
		}

		if ( null === $stored ) {
			delete_option( $name );
		} else {
			update_option( $name, $stored );
		}
	}

	update_option( 'pagbank_dev_mode', $target );

	// Installment plans are cached by URL, which is the same in both modes.
	global $wpdb;
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%pagbank\\_cached\\_request\\_%'" );
	wp_cache_flush();
}

if ( 'mock' === $target ) {
	// Always new: the mock may have lost its state since the last time.
	$response   = wp_remote_post( ( getenv( 'PAGBANK_MOCK_INTERNAL_URL' ) ?: 'http://pagbank-mock:8080' ) . '/__mock/connection' );
	$connection = json_decode( wp_remote_retrieve_body( $response ), true );

	if ( empty( $connection['access_token'] ) ) {
		WP_CLI::error( 'The PagBank mock did not answer: docker compose logs pagbank-mock' );
	}

	update_option( $names[0], $connection );
}
