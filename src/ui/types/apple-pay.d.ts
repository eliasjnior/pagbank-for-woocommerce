/**
 * Apple Pay JS type declarations.
 *
 * @see https://developer.apple.com/documentation/applepayontheweb/apple-pay-js-api
 */

interface ApplePayPaymentToken {
	paymentData: object;
	paymentMethod: {
		displayName: string;
		network: string;
		type: string;
	};
	transactionIdentifier: string;
}

interface ApplePayPaymentAuthorizedEvent {
	payment: {
		token: ApplePayPaymentToken;
	};
}

declare const ApplePaySession: {
	new (version: number, request: ApplePayJS.ApplePayPaymentRequest): ApplePayJS.ApplePaySession;
	STATUS_SUCCESS: number;
	STATUS_FAILURE: number;
	canMakePayments(): boolean;
	supportsVersion(version: number): boolean;
};

declare namespace ApplePayJS {
	interface ApplePayPaymentRequest {
		countryCode: string;
		currencyCode: string;
		supportedNetworks: string[];
		merchantCapabilities: string[];
		total: {
			label: string;
			amount: string;
		};
	}

	interface ApplePaySession {
		onvalidatemerchant: (event: { validationURL: string }) => void;
		onpaymentauthorized: (event: ApplePayPaymentAuthorizedEvent) => void;
		oncancel: () => void;
		begin(): void;
		completeMerchantValidation(merchantSession: object): void;
		completePayment(status: number): void;
		abort(): void;
	}
}
