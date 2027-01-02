/**
 * Google Pay settings from PHP.
 *
 * @package PagBank_WooCommerce
 */

import { getSetting } from "@woocommerce/settings";

export interface GooglePayMessages {
	google_pay_not_available: string;
	payment_error: string;
	token_error: string;
}

export interface GooglePaySettings {
	title: string;
	description: string;
	icon: string;
	supports: string[];
	environment: "TEST" | "PRODUCTION";
	gateway_merchant_id: string | null;
	merchant_id: string;
	merchant_name: string;
	allowed_auth_methods: google.payments.api.CardAuthMethod[];
	messages: GooglePayMessages;
}

const defaultSettings: GooglePaySettings = {
	title: "Google Pay",
	description: "",
	icon: "",
	supports: [],
	environment: "TEST",
	gateway_merchant_id: null,
	merchant_id: "",
	merchant_name: "",
	allowed_auth_methods: ["PAN_ONLY", "CRYPTOGRAM_3DS"],
	messages: {
		google_pay_not_available: "Google Pay is not available on this device or browser.",
		payment_error: "There was an error processing the payment. Please try again.",
		token_error: "Unable to get the Google Pay payment token.",
	},
};

export const settings = getSetting<GooglePaySettings>("pagbank_google_pay_data", defaultSettings);
