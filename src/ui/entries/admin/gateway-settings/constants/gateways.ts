/**
 * Gateways of the plugin, as the settings screen names them.
 *
 * @package PagBank_WooCommerce
 */

import { __ } from "@wordpress/i18n";
import type { GatewayId } from "../schemas/settings";

export const GATEWAY_TITLES: Record<GatewayId, string> = {
	pagbank_credit_card: __("Credit card", "pagbank-for-woocommerce"),
	pagbank_debit_card: __("Debit card", "pagbank-for-woocommerce"),
	pagbank_pix: __("Pix", "pagbank-for-woocommerce"),
	pagbank_boleto: __("Boleto", "pagbank-for-woocommerce"),
	pagbank_pay_with_pagbank: __("Pay with PagBank", "pagbank-for-woocommerce"),
	pagbank_google_pay: __("Google Pay", "pagbank-for-woocommerce"),
	pagbank_apple_pay: __("Apple Pay", "pagbank-for-woocommerce"),
	pagbank_checkout: __("Checkout PagBank", "pagbank-for-woocommerce"),
};

const ALL_GATEWAYS: GatewayId[] = [
	"pagbank_credit_card",
	"pagbank_debit_card",
	"pagbank_pix",
	"pagbank_boleto",
	"pagbank_pay_with_pagbank",
	"pagbank_google_pay",
	"pagbank_apple_pay",
	"pagbank_checkout",
];

export const getRegisteredGateways = (): GatewayId[] => {
	const registered = window.pagbankSettings?.registeredGatewayIds;
	if (!registered || registered.length === 0) {
		return ALL_GATEWAYS;
	}
	return ALL_GATEWAYS.filter((id) => registered.includes(id));
};
