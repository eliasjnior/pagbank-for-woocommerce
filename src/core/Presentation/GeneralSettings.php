<?php
/**
 * General settings of the plugin, in their own WooCommerce settings tab.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class GeneralSettings.
 */
class GeneralSettings {

	/**
	 * Id of the WooCommerce settings tab.
	 */
	public const TAB = 'pagbank';

	/**
	 * Instance.
	 */
	private static ?GeneralSettings $instance = null;

	/**
	 * Constructor.
	 */
	public function __construct() {
		// Priority 60: after WooCommerce's own tabs.
		add_filter( 'woocommerce_settings_tabs_array', array( $this, 'add_tab' ), 60 );
		add_action( 'woocommerce_settings_' . self::TAB, array( $this, 'render' ) );
	}

	/**
	 * Get instance.
	 */
	public static function get_instance(): GeneralSettings {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * URL of the settings.
	 */
	public static function url(): string {
		return admin_url( 'admin.php?page=wc-settings&tab=' . self::TAB );
	}

	/**
	 * Add the tab to the WooCommerce settings.
	 *
	 * @param array $tabs Tab labels by id.
	 */
	public function add_tab( array $tabs ): array {
		$tabs[ self::TAB ] = 'PagBank';

		return $tabs;
	}

	/**
	 * Output the React root. The settings are saved through SettingsApi.
	 */
	public function render(): void {
		$GLOBALS['hide_save_button'] = true;

		echo '<div id="pagbank-general-settings-root"></div>';
	}
}
