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
import { __ } from "@wordpress/i18n";
import { useEffect, useRef, useState } from "react";
import { formatSavedCardNumber } from "@/shared/card";
import { getCustomerMessage } from "@/shared/card-payment";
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

	const {
		installments,
		setInstallments,
		installmentPlans,
		isLoading,
		isChoicePending,
		retryIfFailed,
	} = useInstallments({
		cartTotalInCents: billing.cartTotal.value,
		paymentToken: token,
	});

	const panel = useSavedCardPanel(token);
	const [cvc, setCvc] = useState("");

	// Ref for the payment data to avoid re-registering callback
	const paymentRef = useRef({
		installments,
		isChoicePending,
		retryIfFailed,
		installmentPlans,
		billing,
		cvc,
	});

	useEffect(() => {
		paymentRef.current = {
			installments,
			isChoicePending,
			retryIfFailed,
			installmentPlans,
			billing,
			cvc,
		};
	}, [installments, isChoicePending, retryIfFailed, installmentPlans, billing, cvc]);

	// Payment setup handler for saved token
	// biome-ignore lint/correctness/useExhaustiveDependencies: eventRegistration and emitResponse are stable WooCommerce Blocks references.
	useEffect(() => {
		const unsubscribe = eventRegistration.onPaymentSetup(async () => {
			const { cvc, isChoicePending, retryIfFailed, ...payment } = paymentRef.current;
			const cardId = settings.threeds_saved_cards?.[token];
			let threedsFields: Record<string, string> = {};

			if (settings.cart_has_subscription && cvc.length < 3) {
				return {
					type: emitResponse.responseTypes.ERROR,
					message: settings.messages.invalid_security_code,
					messageContext: emitResponse.noticeContexts.PAYMENTS,
				};
			}

			if (isChoicePending) {
				retryIfFailed();

				return {
					type: emitResponse.responseTypes.ERROR,
					message: settings.messages.installments_error,
					messageContext: emitResponse.noticeContexts.PAYMENTS,
				};
			}

			if (cardId) {
				try {
					const result = await authenticatePayment({
						authenticate,
						card: { id: cardId },
						...payment,
					});

					if ("error" in result) {
						return {
							type: emitResponse.responseTypes.ERROR,
							message: result.error,
							messageContext: emitResponse.noticeContexts.PAYMENTS,
						};
					}

					threedsFields = result.fields;
				} catch (error) {
					return {
						type: emitResponse.responseTypes.ERROR,
						message: getCustomerMessage(error, settings.messages.card_unavailable),
						messageContext: emitResponse.noticeContexts.PAYMENTS,
					};
				}
			}

			return {
				type: emitResponse.responseTypes.SUCCESS,
				meta: {
					paymentMethodData: {
						[SUBMISSION_ID_FIELD]: createSubmissionId(),
						"wc-pagbank_credit_card-payment-token": token,
						"pagbank_credit_card-installments": payment.installments,
						...(settings.cart_has_subscription && {
							"pagbank_credit_card-card-cvc": cvc,
						}),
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
					{settings.cart_has_subscription && (
						<div className="pagbank-card-group">
							<div className="pagbank-card-cell">
								<label htmlFor={`pagbank-saved-card-${token}-cvc`}>
									{__("CVV", "pagbank-for-woocommerce")}
								</label>
								<input
									type="text"
									id={`pagbank-saved-card-${token}-cvc`}
									value={cvc}
									onChange={(e) =>
										setCvc(e.target.value.replace(/\D/g, "").substring(0, 4))
									}
									placeholder="123"
									autoComplete="cc-csc"
									inputMode="numeric"
									maxLength={4}
									aria-required="true"
									required
								/>
							</div>
						</div>
					)}

					{settings.installments_enabled && !settings.cart_has_subscription && (
						<InstallmentsSelect
							id={`pagbank-installments-${token}`}
							value={installments}
							onChange={setInstallments}
							plans={installmentPlans}
							isLoading={isLoading}
							disabled={isAuthenticating}
						/>
					)}

					<SecuritySeal logoUrl={settings.logo_url} />
				</div>
			</div>
		</div>
	);

	return panel ? createPortal(content, panel) : content;
};
