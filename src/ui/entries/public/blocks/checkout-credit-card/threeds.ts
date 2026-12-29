/**
 * 3DS authentication of a credit card payment on the Blocks checkout.
 *
 * @package PagBank_WooCommerce
 */

import type { BillingDataProps } from "@woocommerce/types";
import parsePhoneNumber from "libphonenumber-js/mobile";
import type { InstallmentPlan, ThreeDSAuthenticateParams, ThreeDSResult } from "../shared";
import {
	getThreeDSAddressNumber,
	getThreeDSCustomerName,
	getThreeDSPhone,
} from "../shared/threeds-customer";
import { settings } from "./settings";

/**
 * Amount charged and refunded right away when the order total is zero, such as
 * on a subscription with a free trial.
 */
const CARD_CHECK_AMOUNT = 100;

interface AuthenticatePaymentParams {
	authenticate: (params: ThreeDSAuthenticateParams) => Promise<ThreeDSResult>;
	billing: BillingDataProps;
	card: ThreeDSAuthenticateParams["card"];
	installments: string;
	installmentPlans: InstallmentPlan[];
}

type AuthenticatePaymentResult = { error: string } | { fields: Record<string, string> };

/**
 * Authenticate the card and return the fields the gateway expects, or the message to show.
 */
export const authenticatePayment = async ({
	authenticate,
	billing,
	card,
	installments,
	installmentPlans,
}: AuthenticatePaymentParams): Promise<AuthenticatePaymentResult> => {
	const { billingData, cartTotal, currency } = billing;
	const cellphone = parsePhoneNumber(getThreeDSPhone(billingData), "BR");

	if (cellphone?.getType() !== "MOBILE") {
		return { error: settings.messages.invalid_cellphone };
	}

	const nationalNumber = cellphone.nationalNumber.replace(/\D/g, "");
	const plan = installmentPlans.find((item) => String(item.installments) === installments);

	const result = await authenticate({
		customer: {
			name: getThreeDSCustomerName(billingData, "holder" in card ? card.holder.name : ""),
			email: billingData.email,
			phones: [
				{
					country: cellphone.countryCallingCode,
					area: nationalNumber.substring(0, 2),
					number: nationalNumber.substring(2),
					type: "MOBILE",
				},
			],
		},
		card,
		amount: {
			// The plan amount carries the interest that will be charged.
			value:
				(settings.transfer_of_interest_enabled && plan?.amount) ||
				cartTotal.value ||
				CARD_CHECK_AMOUNT,
			currency: currency.code,
		},
		installments: Number.parseInt(installments, 10),
		billingAddress: {
			street: billingData.address_1,
			number: getThreeDSAddressNumber(billingData),
			regionCode: billingData.state,
			country: "BRA",
			city: billingData.city,
			postalCode: billingData.postcode.replace(/\D/g, ""),
		},
	});

	if (result.status !== "AUTH_FLOW_COMPLETED") {
		console.warn("PagBank 3DS authentication status:", result.status);
	}

	if (result.status === "AUTH_FLOW_COMPLETED" && result.id) {
		return { fields: { "pagbank_credit_card-threeds-id": result.id } };
	}

	if (result.status === "AUTH_NOT_SUPPORTED") {
		return settings.threeds_allow_unauthenticated
			? { fields: { "pagbank_credit_card-threeds-status": result.status } }
			: { error: settings.messages.threeds_not_supported };
	}

	return { error: settings.messages.threeds_change_payment_method };
};
