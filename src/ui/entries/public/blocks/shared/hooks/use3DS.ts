/**
 * Shared hook for managing 3DS authentication.
 *
 * @package PagBank_WooCommerce
 */

import apiFetch from "@wordpress/api-fetch";
import { useCallback, useState } from "react";
import { authenticateThreeDS, requestThreeDSSession } from "@/shared/card-payment";
import { sanitizePagBankName, toPagBankCustomerName } from "@/shared/pagbank-name";
import { getUniqueParam } from "@/shared/unique-param";
import type { CardPaymentMethodSettings, CardType } from "../types";
import { sanitizePagBankEmail } from "../utils";

export type ThreeDSStatus =
	| "AUTH_FLOW_COMPLETED"
	| "AUTH_NOT_SUPPORTED"
	| "CHANGE_PAYMENT_METHOD"
	| "REQUIRE_CHALLENGE"
	| "REQUIRE_INITIALIZATION";

export interface ThreeDSResult {
	status: ThreeDSStatus;
	id?: string;
}

interface ThreeDSCustomerPhone {
	country: string;
	area: string;
	number: string;
	type: "MOBILE" | "HOME" | "BUSINESS";
}

interface ThreeDSAddress {
	street: string;
	number: string;
	complement?: string;
	regionCode: string;
	country: string;
	city: string;
	postalCode: string;
}

/**
 * Card typed in the form, or the PagBank id of a saved one.
 */
type ThreeDSCard =
	| {
			number: string;
			expMonth: string;
			expYear: string;
			holder: {
				name: string;
			};
	  }
	| { id: string };

export interface ThreeDSAuthenticateParams {
	customer: {
		name: string;
		email: string;
		phones?: ThreeDSCustomerPhone[];
	};
	card: ThreeDSCard;
	amount: {
		value: number;
		currency: string;
	};
	installments: number;
	billingAddress: ThreeDSAddress;
	shippingAddress?: ThreeDSAddress;
}

interface Use3DSOptions {
	settings: CardPaymentMethodSettings;
	cardType: CardType;
}

interface Use3DSReturn {
	/** Throws a CustomerError when the authentication cannot go on. */
	authenticate: (params: ThreeDSAuthenticateParams) => Promise<ThreeDSResult>;
	isAuthenticating: boolean;
	isEnabled: boolean;
}

interface SessionData {
	session: string;
	expires_at: number;
	env: PagSeguroEnvironment;
}

export const use3DS = ({ settings, cardType }: Use3DSOptions): Use3DSReturn => {
	const [isAuthenticating, setIsAuthenticating] = useState(false);

	const authenticate = useCallback(
		async (params: ThreeDSAuthenticateParams): Promise<ThreeDSResult> => {
			setIsAuthenticating(true);

			try {
				// Fetch a new session for each authentication
				const query = new URLSearchParams({
					nonce: settings.threeds_nonce,
					...getUniqueParam(),
				});
				const { session, env } = await requestThreeDSSession<SessionData>(
					(signal) =>
						apiFetch({ url: `${settings.api_3ds_session_url}?${query}`, signal }),
					settings.messages,
				);

				// Same names the order API receives (ApiHelpers::get_order_person_name
				// and get_card_holder_name).
				const typedHolderName = "id" in params.card ? "" : params.card.holder.name;
				const customerName = toPagBankCustomerName(params.customer.name, typedHolderName);
				const card =
					"id" in params.card
						? params.card
						: {
								...params.card,
								holder: {
									name: sanitizePagBankName(typedHolderName) || customerName,
								},
							};

				const { status, id } = await authenticateThreeDS(
					{ session, env },
					{
						customer: {
							name: customerName,
							email: sanitizePagBankEmail(params.customer.email),
							phones: params.customer.phones || [],
						},
						paymentMethod: {
							type: cardType,
							installments: cardType === "DEBIT_CARD" ? 1 : params.installments,
							card,
						},
						amount: {
							value: params.amount.value,
							currency: params.amount.currency,
						},
						billingAddress: params.billingAddress,
						shippingAddress: params.shippingAddress,
						dataOnly: false, // Allow challenge
					},
					settings.messages,
				);

				return { status, id };
			} finally {
				setIsAuthenticating(false);
			}
		},
		[cardType, settings.api_3ds_session_url, settings.threeds_nonce, settings.messages],
	);

	return {
		authenticate,
		isAuthenticating,
		isEnabled: settings.threeds_enabled,
	};
};
