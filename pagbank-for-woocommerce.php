<?php
/**
 * Plugin Name: PagBank for WooCommerce
 * Plugin URI: https://github.com/pagseguro/pagbank-for-woocommerce
 * Description: Accept credit card, boleto and Pix payments in the WooCommerce checkout through PagBank.
 * Version: 2.1.0
 * Author: PagBank
 * Author URI: https://pagbank.com.br/
 * License: GPL-2.0
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 6.7
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 * WC requires at least: 9.9
 * WC tested up to: 11.4
 * Text Domain: pagbank-for-woocommerce
 * Domain Path: /languages
 *
 * @package PagBank_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use PagBank_WooCommerce\Marketplace\DokanIntegration;
use PagBank_WooCommerce\Marketplace\WcfmIntegration;
use PagBank_WooCommerce\Presentation\AccessLinksApi;
use PagBank_WooCommerce\Presentation\AddressFormatting;
use PagBank_WooCommerce\Presentation\ApplePayApi;
use PagBank_WooCommerce\Presentation\ApplePaySession;
use PagBank_WooCommerce\Presentation\ApplePaySetup;
use PagBank_WooCommerce\Presentation\AdminOrderFields;
use PagBank_WooCommerce\Presentation\Blocks\BlocksPaymentMethods;
use PagBank_WooCommerce\Presentation\Blocks\CheckoutBlocksFields;
use PagBank_WooCommerce\Presentation\ChargeRefund;
use PagBank_WooCommerce\Presentation\ConnectAjaxApi;
use PagBank_WooCommerce\Presentation\ConnectHealth;
use PagBank_WooCommerce\Presentation\GatewayAccess;
use PagBank_WooCommerce\Presentation\CacheControl;
use PagBank_WooCommerce\Presentation\CardCheck;
use PagBank_WooCommerce\Presentation\GeneralSettings;
use PagBank_WooCommerce\Presentation\Helpers;
use PagBank_WooCommerce\Presentation\Hooks;
use PagBank_WooCommerce\Presentation\InstallmentInterest;
use PagBank_WooCommerce\Presentation\SavedCards;
use PagBank_WooCommerce\Presentation\LegacyCheckoutFields;
use PagBank_WooCommerce\Presentation\OrderErrorAlerts;
use PagBank_WooCommerce\Presentation\OrderPayFields;
use PagBank_WooCommerce\Presentation\OrderPaymentPanel;
use PagBank_WooCommerce\Presentation\OrderStatusApi;
use PagBank_WooCommerce\Presentation\PaymentDetails;
use PagBank_WooCommerce\Presentation\PaymentGateways;
use PagBank_WooCommerce\Presentation\PaidOrderStatus;
use PagBank_WooCommerce\Presentation\PendingOrderCheck;
use PagBank_WooCommerce\Presentation\PostcodeLookup;
use PagBank_WooCommerce\Presentation\RenewalCorrections;
use PagBank_WooCommerce\Presentation\SellerFeeQuote;
use PagBank_WooCommerce\Presentation\SettingsApi;
use PagBank_WooCommerce\Presentation\SubscriptionAddresses;
use PagBank_WooCommerce\Presentation\ThreeDSAuthentication;
use PagBank_WooCommerce\Presentation\WebhookHandler;

define( 'PAGBANK_WOOCOMMERCE_FILE_PATH', __FILE__ );
define( 'PAGBANK_WOOCOMMERCE_VERSION', '2.1.0' );
define( 'PAGBANK_WOOCOMMERCE_TEMPLATES_PATH', plugin_dir_path( PAGBANK_WOOCOMMERCE_FILE_PATH ) . 'src/templates/' );

// Enable support for the new Brazilian alphanumeric CNPJ format (starting July 2026).
// Can be overridden (e.g. set to false) via wp-config.php if needed.
if ( ! defined( 'PAGBANK_FEATURE_FLAG_ALPHANUMERIC_CNPJ_ENABLED' ) ) {
	define( 'PAGBANK_FEATURE_FLAG_ALPHANUMERIC_CNPJ_ENABLED', true );
}

add_action(
	'before_woocommerce_init',
	function (): void {
		if ( class_exists( FeaturesUtil::class ) ) {
			FeaturesUtil::declare_compatibility( 'custom_order_tables', PAGBANK_WOOCOMMERCE_FILE_PATH, true );
		}
	}
);

( function (): void {
	$autoload_filepath = __DIR__ . '/vendor/autoload.php';

	if ( file_exists( $autoload_filepath ) ) {
		require_once $autoload_filepath;
	}

	register_deactivation_hook( __FILE__, array( ConnectHealth::class, 'unschedule_check' ) );
	register_deactivation_hook( __FILE__, array( PendingOrderCheck::class, 'unschedule' ) );

	if ( ! Helpers::is_woocommerce_activated() ) {
		return;
	}

	PaymentGateways::get_instance();
	Hooks::get_instance();
	ConnectAjaxApi::get_instance();
	ConnectHealth::get_instance();
	OrderErrorAlerts::get_instance();
	OrderPayFields::get_instance();
	RenewalCorrections::get_instance();
	ChargeRefund::get_instance();
	WebhookHandler::get_instance();
	PendingOrderCheck::get_instance();
	PaidOrderStatus::get_instance();
	InstallmentInterest::get_instance();
	PaymentDetails::get_instance();
	SellerFeeQuote::get_instance();
	OrderPaymentPanel::get_instance();
	OrderStatusApi::get_instance();
	SettingsApi::get_instance();
	CacheControl::get_instance();
	GatewayAccess::get_instance();
	AccessLinksApi::get_instance();

	if ( Helpers::get_constant_value( 'PAGBANK_FEATURE_FLAG_APPLE_PAY_ENABLED', false ) ) {
		ApplePaySetup::get_instance();
		ApplePayApi::get_instance();
		ApplePaySession::get_instance();
	}
	GeneralSettings::get_instance();
	PostcodeLookup::get_instance();
	CheckoutBlocksFields::get_instance();
	LegacyCheckoutFields::get_instance();
	AddressFormatting::get_instance();
	AdminOrderFields::get_instance();
	BlocksPaymentMethods::get_instance();
	ThreeDSAuthentication::get_instance();
	CardCheck::get_instance();
	SavedCards::get_instance();
	SubscriptionAddresses::get_instance();

	// Marketplaces load after us alphabetically; only one may split, or both would rewrite it.
	add_action(
		'plugins_loaded',
		function (): void {
			if ( Helpers::is_dokan_activated() ) {
				DokanIntegration::get_instance();
			} elseif ( Helpers::is_wcfm_marketplace_activated() ) {
				WcfmIntegration::get_instance();
			}
		}
	);
} )();
