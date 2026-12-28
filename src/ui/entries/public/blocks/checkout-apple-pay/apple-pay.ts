/**
 * Apple Pay session configuration.
 *
 * @package PagBank_WooCommerce
 */

import { settings } from "./settings";

const API_VERSION = 3;

export const isApplePayReady = (): boolean => {
	try {
		return (
			typeof ApplePaySession !== "undefined" &&
			ApplePaySession.supportsVersion(API_VERSION) &&
			ApplePaySession.canMakePayments()
		);
	} catch (error) {
		console.error("Apple Pay availability check error:", error);

		return false;
	}
};

export const createSession = (amount: string): ApplePayJS.ApplePaySession =>
	new ApplePaySession(API_VERSION, {
		countryCode: "BR",
		currencyCode: "BRL",
		// PagBank only processes these two through Apple Pay.
		supportedNetworks: ["visa", "masterCard"],
		merchantCapabilities: ["supports3DS"],
		total: {
			label: settings.merchant_name,
			amount,
		},
	});

export const requestMerchantSession = async (validationUrl: string): Promise<object> => {
	const response = await fetch(settings.session_url, {
		method: "POST",
		credentials: "same-origin",
		body: new URLSearchParams({
			nonce: settings.session_nonce,
			validation_url: validationUrl,
		}),
	});
	const result = (await response.json()) as { success?: boolean; data?: object } | null;

	if (!result?.success || !result.data) {
		throw new Error(`Apple Pay merchant session failed (HTTP ${response.status}).`);
	}

	return result.data;
};
