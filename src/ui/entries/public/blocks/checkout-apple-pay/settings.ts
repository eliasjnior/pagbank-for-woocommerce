/**
 * Apple Pay settings from PHP.
 *
 * @package PagBank_WooCommerce
 */

import { getSetting } from "@woocommerce/settings";

export interface ApplePaySettings {
	title: string;
	description: string;
	icon: string;
	supports: string[];
	merchant_name: string;
	session_url: string;
	session_nonce: string;
	messages: {
		token_error: string;
	};
}

const defaultSettings: ApplePaySettings = {
	title: "Apple Pay",
	description: "",
	icon: "",
	supports: [],
	merchant_name: "",
	session_url: "",
	session_nonce: "",
	messages: {
		token_error: "Unable to get the Apple Pay payment token.",
	},
};

export const settings = getSetting<ApplePaySettings>("pagbank_apple_pay_data", defaultSettings);
