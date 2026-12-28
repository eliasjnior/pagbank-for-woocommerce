/**
 * Saved token content component for credit card payments.
 *
 * @package PagBank_WooCommerce
 */

import type {
	BillingDataProps,
	EmitResponseProps,
	EventRegistrationProps,
} from "@woocommerce/types";
import { createPortal } from "@wordpress/element";
import { useEffect, useRef } from "react";
import { formatSavedCardNumber } from "@/shared/card";
import { createSubmissionId, SUBMISSION_ID_FIELD } from "@/shared/submission-id";
import { CardPreview, SecuritySeal, use3DS } from "../../shared";
import { useInstallments } from "../hooks/useInstallments";
import { useSavedCardPanel } from "../hooks/useSavedCardPanel";
import { settings } from "../settings";
import { authenticatePayment } from "../threeds";
import { InstallmentsSelect } from "./InstallmentsSelect";

interface SavedTokenContentProps {
	token: string;
	activePaymentMethod: string;
	eventRegistration: EventRegistrationProps;
	emitResponse: EmitResponseProps;
	billing: BillingDataProps;
}

export const SavedTokenContent = ({
	token,
	eventRegistration,
	emitResponse,
	billing,
}: SavedTokenContentProps): JSX.Element => {
	const { authenticate, isAuthenticating } = use3DS({ settings, cardType: "CREDIT_CARD" });

	const { installments, setInstallments, installmentPlans, isLoading } = useInstallments({
		cartTotalInCents: billing.cartTotal.value,
		paymentToken: token,
	});

	const panel = useSavedCardPanel(token);

	// Ref for the payment data to avoid re-registering callback
	const paymentRef = useRef({ installments, installmentPlans, billing });

	useEffect(() => {
		paymentRef.current = { installments, installmentPlans, billing };
	}, [installments, installmentPlans, billing]);

	// Payment setup handler for saved token
	// biome-ignore lint/correctness/useExhaustiveDependencies: eventRegistration and emitResponse are stable WooCommerce Blocks references.
	useEffect(() => {
		const unsubscribe = eventRegistration.onPaymentSetup(async () => {
			const cardId = settings.threeds_saved_cards?.[token];
			let threedsFields: Record<string, string> = {};

			if (cardId) {
				const result = await authenticatePayment({
					authenticate,
					card: { id: cardId },
					...paymentRef.current,
				});

				if ("error" in result) {
					return {
						type: emitResponse.responseTypes.ERROR,
						message: result.error,
						messageContext: emitResponse.noticeContexts.PAYMENTS,
					};
				}

				threedsFields = result.fields;
			}

			return {
				type: emitResponse.responseTypes.SUCCESS,
				meta: {
					paymentMethodData: {
						[SUBMISSION_ID_FIELD]: createSubmissionId(),
						"wc-pagbank_credit_card-payment-token": token,
						"pagbank_credit_card-installments": paymentRef.current.installments,
						...threedsFields,
					},
				},
			};
		});

		return unsubscribe;
	}, [token, authenticate]);

	const card = settings.saved_cards?.[token];

	const content = (
		<div className="pagbank-card-form pagbank-card-form--saved">
			<div className="pagbank-card-form__layout">
				{card && (
					<CardPreview
						brand={card.brand}
						number={formatSavedCardNumber(card.brand, card.last4)}
						holder={card.holder}
						expiry={card.expiry}
					/>
				)}

				<div className="pagbank-card-form__fields">
					{settings.installments_enabled && !settings.cart_has_subscription && (
						<InstallmentsSelect
							id={`pagbank-installments-${token}`}
							value={installments}
							onChange={setInstallments}
							plans={installmentPlans}
							isLoading={isLoading || isAuthenticating}
						/>
					)}

					<SecuritySeal logoUrl={settings.logo_url} />
				</div>
			</div>
		</div>
	);

	return panel ? createPortal(content, panel) : content;
};
