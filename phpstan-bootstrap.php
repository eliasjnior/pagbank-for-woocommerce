<?php
/**
 * PHPStan bootstrap file.
 *
 * Defines constants and loads stubs needed for static analysis.
 *
 * @package PagBank_WooCommerce
 */

// Define plugin constants for PHPStan analysis.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', '/var/www/html/' );
}
// Missing from the WordPress stubs.
define( 'COOKIEPATH', '/' );
define( 'DB_NAME', 'wordpress' );
define( 'PAGBANK_WOOCOMMERCE_FILE_PATH', __DIR__ . '/pagbank-for-woocommerce.php' );
define( 'PAGBANK_WOOCOMMERCE_VERSION', '2.1.0' );
define( 'PAGBANK_WOOCOMMERCE_TEMPLATES_PATH', __DIR__ . '/src/templates/' );
