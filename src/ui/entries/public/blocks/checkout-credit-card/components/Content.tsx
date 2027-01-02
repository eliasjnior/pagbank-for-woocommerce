/**
 * Main content component for new credit card payments.
 *
 * @package PagBank_WooCommerce
 */

import type {
	BillingDataProps,
	EmitResponseProps,
	EventRegistrationProps,
} from "@woocommerce/types";
import { decodeEntities } from "@wordpress/html-entities";
import cardValidator from "card-validator";
import { useEffect, useRef, useState } from "react";
import { getCustomerMessage, getPagBankSdk } from "@/shared/card-payment";
import { createSubmissionId, SUBMISSION_ID_FIELD } from "@/shared/submission-id";
import { CardForm, convertTwoDigitsYearToFourDigits, getCardBin, use3DS } from "../../shared";
import { useInstallments } from "../hooks/useInstallments";
import { settings } from "../settings";
import { authenticatePayment } from "../threeds";
import { InstallmentsSelect } from "./InstallmentsSelect";
import { SaveCardCheckbox, useCanSaveCard } from "./SaveCardCheckbox";

interface ContentProps {
	eventRegistration: EventRegistrationProps;
	emitResponse: EmitResponseProps;
	billing: BillingDataProps;
}

export const Content = ({
	eventRegistration,
	emitResponse,
	billing,
}: ContentProps): JSX.Element => {
	// Form state
	const [holder, setHolder] = useState("");
	const [number, setNumber] = useState("");
	const [expiry, setExpiry] = useState("");
	const [cvc, setCvc] = useState("");
	const [isSaveChecked, setIsSaveChecked] = useState(false);

	const canSaveCard = useCanSaveCard();
	const shouldSavePayment = canSaveCard && isSaveChecked;

	const cardBin = getCardBin(number);

	const {
		installments,
		setInstallments,
		installmentPlans,
		isLoading,
		isChoicePending,
		retryIfFailed,
	} = useInstallments({
		cartTotalInCents: billing.cartTotal.value,
		cardBin,
	});

	const {
		authenticate,
		isAuthenticating,
		isEnabled: is3DSEnabled,
	} = use3DS({
		settings,
		cardType: "CREDIT_CARD",
	});

	// Refs for form data to avoid re-registering callback
	const formDataRef = useRef({
		holder,
		number,
		expiry,
		cvc,
		installments,
		isChoicePending,
		retryIfFailed,
		shouldSavePayment,
	});

	// Ref for billing data
	const billingRef = useRef(billing);

	useEffect(() => {
		formDataRef.current = {
			holder,
			number,
			expiry,
			cvc,
			installments,
			isChoicePending,
			retryIfFailed,
			shouldSavePayment,
		};
	}, [
		holder,
		number,
		expiry,
		cvc,
		installments,
		isChoicePending,
		retryIfFailed,
		shouldSavePayment,
	]);

	useEffect(() => {
		billingRef.current = billing;
	}, [billing]);

	const installmentPlansRef = useRef(installmentPlans);

	useEffect(() => {
		installmentPlansRef.current = installmentPlans;
	}, [installmentPlans]);

	// Payment setup handler - register only once
	// biome-ignore lint/correctness/useExhaustiveDependencies: eventRegistration and emitResponse are stable WooCommerce Blocks references.
	useEffect(() => {
		const unsubscribe = eventRegistration.onPaymentSetup(async () => {
			const {
				holder,
				number,
				expiry,
				cvc,
				installments,
				isChoicePending,
				retryIfFailed,
				shouldSavePayment,
			} = formDataRef.current;
			const currentBilling = billingRef.current;

			const cardBin = getCardBin(number);

			try {
				// Validate cardholder name
				const cardHolderValidation = cardValidator.cardholderName(holder);
				if (!cardHolderValidation.isValid) {
					return {
						type: emitResponse.responseTypes.ERROR,
						message: settings.messages.invalid_holder_name,
						messageContext: emitResponse.noticeContexts.PAYMENTS,
					};
				}

				// Validate card number
				const cardNumber = number.replace(/\s/g, "");
				const cardNumberValidation = cardValidator.number(cardNumber);

				if (cardNumberValidation.card == null || !cardNumberValidation.isValid) {
					return {
						type: emitResponse.responseTypes.ERROR,
						message: settings.messages.invalid_card_number,
						messageContext: emitResponse.noticeContexts.PAYMENTS,
					};
				}

				// Validate expiry date
				const cardExpirationDateValidation = cardValidator.expirationDate(expiry);
				if (!cardExpirationDateValidation.isValid) {
					return {
						type: emitResponse.responseTypes.ERROR,
						message: settings.messages.invalid_card_expiry_date,
						messageContext: emitResponse.noticeContexts.PAYMENTS,
					};
				}

				// Validate CVC (3-4 digits depending on card type - Amex uses 4)
				const cvcMaxLength = cardNumberValidation.card?.code?.size || 3;
				const cardCvcValidation = cardValidator.cvv(cvc, cvcMaxLength);
				if (!cardCvcValidation.isValid) {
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

				// Check public key
				if (!settings.card_public_key) {
					return {
						type: emitResponse.responseTypes.ERROR,
						message: settings.messages.invalid_public_key,
						messageContext: emitResponse.noticeContexts.PAYMENTS,
					};
				}

				const expMonth = cardExpirationDateValidation.month as string;
				const expYear = convertTwoDigitsYearToFourDigits(
					cardExpirationDateValidation.year as string,
				);

				// Encrypt card using PagBank SDK
				const encryptedCard = getPagBankSdk(settings.messages).encryptCard({
					publicKey: settings.card_public_key,
					holder: holder.trim(),
					number: cardNumber,
					expMonth,
					expYear,
					securityCode: cvc.trim(),
				});

				// Handle encryption errors
				if (encryptedCard.hasErrors) {
					const errorMessages: Record<PagSeguroEncryptCardErrorCode, string> = {
						INVALID_NUMBER: settings.messages.invalid_card_number,
						INVALID_SECURITY_CODE: settings.messages.invalid_security_code,
						INVALID_EXPIRATION_MONTH: settings.messages.invalid_card_expiry_date,
						INVALID_EXPIRATION_YEAR: settings.messages.invalid_card_expiry_date,
						INVALID_PUBLIC_KEY: settings.messages.invalid_public_key,
						INVALID_HOLDER: settings.messages.invalid_holder_name,
					};

					const firstError = encryptedCard.errors[0];
					const errorMessage =
						errorMessages[firstError.code] || settings.messages.invalid_card_number;

					return {
						type: emitResponse.responseTypes.ERROR,
						message: errorMessage,
						messageContext: emitResponse.noticeContexts.PAYMENTS,
					};
				}

				let threedsFields: Record<string, string> = {};

				if (is3DSEnabled) {
					const result = await authenticatePayment({
						authenticate,
						billing: currentBilling,
						card: {
							number: cardNumber,
							expMonth,
							expYear,
							holder: { name: holder.trim() },
						},
						installments,
						installmentPlans: installmentPlansRef.current,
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

				// Return success with payment data
				return {
					type: emitResponse.responseTypes.SUCCESS,
					meta: {
						paymentMethodData: {
							[SUBMISSION_ID_FIELD]: createSubmissionId(),
							"pagbank_credit_card-encrypted-card": encryptedCard.encryptedCard,
							"pagbank_credit_card-card-holder": holder.trim(),
							"pagbank_credit_card-card-bin": cardBin,
							"pagbank_credit_card-installments": installments,
							...threedsFields,
							...(shouldSavePayment && {
								"wc-pagbank_credit_card-payment-token": "new",
								// WooCommerce overwrites its own field with the state of its checkbox.
								"pagbank_credit_card-save-card": "true",
							}),
						},
					},
				};
			} catch (error) {
				return {
					type: emitResponse.responseTypes.ERROR,
					message: getCustomerMessage(error, settings.messages.card_unavailable),
					messageContext: emitResponse.noticeContexts.PAYMENTS,
				};
			}
		});

		return unsubscribe;
	}, [authenticate, is3DSEnabled]);

	return (
		<div className="pagbank-credit-card-form">
			{settings.description && (
				<p className="pagbank-credit-card-description">
					{decodeEntities(settings.description)}
				</p>
			)}

			<CardForm
				holder={holder}
				onHolderChange={setHolder}
				number={number}
				onNumberChange={setNumber}
				expiry={expiry}
				onExpiryChange={setExpiry}
				cvc={cvc}
				onCvcChange={setCvc}
				logoUrl={settings.logo_url}
				sandboxCards={settings.sandbox_cards}
			>
				{settings.installments_enabled && !settings.cart_has_subscription && (
					<InstallmentsSelect
						id="pagbank-installments"
						value={installments}
						onChange={setInstallments}
						plans={installmentPlans}
						isLoading={isLoading}
						disabled={isAuthenticating}
						needsCardNumber={
							settings.transfer_of_interest_enabled ? cardBin.length < 6 : undefined
						}
					/>
				)}

				{canSaveCard && (
					<SaveCardCheckbox checked={isSaveChecked} onChange={setIsSaveChecked} />
				)}
			</CardForm>
		</div>
	);
};
