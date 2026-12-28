/**
 * Apple Pay settings from PHP.
 *
 * @package PagBank_WooCommerce
 */

import { getSetting } from "@woocommerce/settings";

export interface ApplePayMessages {
	apple_pay_not_available: string;
	payment_error: string;
	token_error: string;
}

export interface ApplePaySettings {
	title: string;
	description: string;
	icon: string;
	supports: string[];
	environment: "sandbox" | "production";
	gateway_merchant_id: string | null;
	merchant_name: string;
	messages: ApplePayMessages;
}

const defaultSettings: ApplePaySettings = {
	title: "Apple Pay",
	description: "",
	icon: "",
	supports: [],
	environment: "sandbox",
	gateway_merchant_id: null,
	merchant_name: "",
	messages: {
		apple_pay_not_available: "Apple Pay is not available on this device or browser.",
		payment_error: "There was an error processing the payment. Please try again.",
		token_error: "Unable to get the Apple Pay payment token.",
	},
};

export const settings = getSetting<ApplePaySettings>("pagbank_apple_pay_data", defaultSettings);
