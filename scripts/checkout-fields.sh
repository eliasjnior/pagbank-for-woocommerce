#!/usr/bin/env bash
# Switches the dev site between the third-party plugins that add Brazilian checkout fields.
#
#   checkout-fields.sh linknacional      activate Campos Checkout Brasileiro (LinkNacional), every field on
#   checkout-fields.sh brazilian-market  activate Brazilian Market on WooCommerce, every field on
#   checkout-fields.sh off               deactivate both, so the plugin's own fields are used
#   checkout-fields.sh install           install both, change nothing else (used by initial-setup.sh)
#
# Each switch resets the settings of the plugin it activates, and leaving a plugin undoes what it
# needs from WooCommerce's own company and phone fields.
set -euo pipefail

cd "$(dirname "$0")/.."

LINKNACIONAL=woo-better-shipping-calculator-for-brazil
BRAZILIAN_MARKET=woocommerce-extra-checkout-fields-for-brazil

wp() {
	docker compose exec -T -u www-data wordpress wp "$@"
}

install_plugin() {
	wp plugin is-installed "$1" || wp plugin install "$1"
}

leave_linknacional() {
	if wp plugin is-active "$LINKNACIONAL"; then
		# It hides WooCommerce's phone field and does not bring it back when deactivated
		wp option update woo_better_calc_phone_mode disabled
		wp plugin deactivate "$LINKNACIONAL"
	fi
}

leave_brazilian_market() {
	if wp plugin is-active "$BRAZILIAN_MARKET"; then
		wp plugin deactivate "$BRAZILIAN_MARKET"
		wp option update woocommerce_checkout_company_field hidden
	fi
}

case "${1:-}" in
	linknacional)
		leave_brazilian_market
		install_plugin "$LINKNACIONAL"
		wp plugin activate "$LINKNACIONAL"
		# CNPJ API validation asks an external service about each CNPJ, and the test ones do not exist
		wp eval '
			foreach ( array(
				"person_type_select"         => "both",
				"number_required"            => "yes",
				"enable_neighborhood_field"  => "yes",
				"phone_mode"                 => "phone_and_cellphone",
				"contact_required"           => "yes",
				"apply_phone_mask"           => "no",
				"show_phone_country_code"    => "no",
				"contact_field_position"     => "no",
				"enable_cellphone_field"     => "no",
				"enable_cellphone_shim"      => "no",
				"enable_cnpj_api_validation" => "no",
				"enable_ie_field"            => "yes",
				"enable_im_field"            => "yes",
				"enable_rg_field"            => "yes",
				"enable_birthdate_field"     => "yes",
				"enable_gender_field"        => "yes",
			) as $option => $value ) {
				update_option( "woo_better_calc_$option", $value );
			}
		'
		;;
	brazilian-market)
		leave_linknacional
		install_plugin "$BRAZILIAN_MARKET"
		wp plugin activate "$BRAZILIAN_MARKET"
		wp option update wcbcf_settings '{"person_type":"1","cell_phone":"1","maskedinput":"1","validate_cpf":"1","validate_cnpj":"1","ie":"1","rg":"1","birthdate":"1","gender":"1"}' --format=json
		# It requires the company name of a CNPJ order even when WooCommerce hides the field
		wp option update woocommerce_checkout_company_field optional
		;;
	off)
		leave_linknacional
		leave_brazilian_market
		;;
	install)
		install_plugin "$LINKNACIONAL"
		install_plugin "$BRAZILIAN_MARKET"
		;;
	*)
		echo "Usage: $0 <linknacional|brazilian-market|off|install>" >&2
		exit 1
		;;
esac
