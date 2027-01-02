/**
 * Google Pay client and request configuration.
 *
 * @package PagBank_WooCommerce
 */

import { settings } from "./settings";

const API_VERSION = { apiVersion: 2, apiVersionMinor: 0 };

export const cardPaymentMethod: google.payments.api.PaymentMethodSpecification = {
	type: "CARD",
	parameters: {
		allowedAuthMethods: settings.allowed_auth_methods,
		allowedCardNetworks: ["VISA", "MASTERCARD", "ELO"],
	},
	tokenizationSpecification: {
		type: "PAYMENT_GATEWAY",
		parameters: {
			gateway: "pagbank",
			gatewayMerchantId: settings.gateway_merchant_id ?? "",
		},
	},
};

let client: google.payments.api.PaymentsClient | null = null;

export const getPaymentsClient = (): google.payments.api.PaymentsClient | null => {
	if (!client && typeof google !== "undefined" && google.payments?.api?.PaymentsClient) {
		client = new google.payments.api.PaymentsClient({ environment: settings.environment });
	}

	return client;
};

let readiness: Promise<boolean> | null = null;

// WooCommerce asks again on every cart change, and the answer depends only on the browser.
export const isGooglePayReady = (): Promise<boolean> => {
	readiness ??= (async () => {
		try {
			const response = await getPaymentsClient()?.isReadyToPay({
				...API_VERSION,
				allowedPaymentMethods: [cardPaymentMethod],
			});

			return Boolean(response?.result);
		} catch (error) {
			console.error("Google Pay availability check error:", error);

			return false;
		}
	})();

	return readiness;
};

export const requestToken = async (totalPrice: string): Promise<string> => {
	const paymentsClient = getPaymentsClient();

	if (!paymentsClient) {
		throw new Error("Google Pay is not loaded.");
	}

	const paymentData = await paymentsClient.loadPaymentData({
		...API_VERSION,
		allowedPaymentMethods: [cardPaymentMethod],
		transactionInfo: {
			totalPriceStatus: "FINAL",
			totalPrice,
			currencyCode: "BRL",
			countryCode: "BR",
		},
		merchantInfo: {
			merchantName: settings.merchant_name,
			// Google issues this ID; the PagBank account goes in gatewayMerchantId.
			...(settings.merchant_id && { merchantId: settings.merchant_id }),
		},
	});

	return paymentData.paymentMethodData.tokenizationData.token;
};
