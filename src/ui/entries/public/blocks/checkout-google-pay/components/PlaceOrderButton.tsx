/**
 * Official Google Pay button, shown in place of the "Place Order" button.
 *
 * @package PagBank_WooCommerce
 */

import type { PlaceOrderButtonProps } from "@woocommerce/types";
import { useEffect, useRef, useState } from "react";
import { createSubmissionId, SUBMISSION_ID_FIELD } from "@/shared/submission-id";
import { getCartTotal } from "../../shared/cart-total";
import { cardPaymentMethod, getPaymentsClient, requestToken } from "../google-pay";
import { settings } from "../settings";

export const PlaceOrderButton = ({
	billing,
	disabled,
	emitResponse,
	eventRegistration,
	isEditor,
	isPreview,
	onSubmit,
	validate,
}: PlaceOrderButtonProps): JSX.Element => {
	const containerRef = useRef<HTMLDivElement>(null);
	const tokenRef = useRef<string | null>(null);
	const [isSheetOpen, setIsSheetOpen] = useState(false);
	const isInactive = disabled || isSheetOpen || isEditor || isPreview;

	const handleClick = async () => {
		if (isInactive) {
			return;
		}

		setIsSheetOpen(true);

		try {
			const { hasError } = await validate();

			if (hasError) {
				return;
			}

			const { cartTotal, currency } = billing;
			tokenRef.current = await requestToken(
				(getCartTotal(cartTotal.value) / 10 ** currency.minorUnit).toFixed(2),
			);
			onSubmit();
		} catch (error) {
			if ((error as { statusCode?: string }).statusCode === "CANCELED") {
				return;
			}

			console.error("Google Pay payment error:", error);
			// Submitting without a token makes onPaymentSetup show the error in the checkout.
			tokenRef.current = null;
			onSubmit();
		} finally {
			setIsSheetOpen(false);
		}
	};

	// Google's button keeps the first handler it gets.
	const handleClickRef = useRef(handleClick);
	handleClickRef.current = handleClick;

	useEffect(() => {
		const button = getPaymentsClient()?.createButton({
			onClick: () => handleClickRef.current(),
			allowedPaymentMethods: [cardPaymentMethod],
			buttonType: "pay",
			buttonSizeMode: "fill",
			buttonLocale: document.documentElement.lang.slice(0, 2) || "pt",
		});

		if (button) {
			containerRef.current?.replaceChildren(button);
		}
	}, []);

	const { onPaymentSetup } = eventRegistration;
	const { ERROR, SUCCESS } = emitResponse.responseTypes;
	const { PAYMENTS } = emitResponse.noticeContexts;

	useEffect(
		() =>
			onPaymentSetup(async () => {
				const token = tokenRef.current;
				// A token pays once, so a retry must go through the payment sheet again.
				tokenRef.current = null;

				if (!token) {
					return {
						type: ERROR,
						message: settings.messages.token_error,
						messageContext: PAYMENTS,
					};
				}

				return {
					type: SUCCESS,
					meta: {
						paymentMethodData: {
							[SUBMISSION_ID_FIELD]: createSubmissionId(),
							"pagbank_google_pay-token": token,
						},
					},
				};
			}),
		[onPaymentSetup, ERROR, SUCCESS, PAYMENTS],
	);

	return (
		<div
			ref={containerRef}
			className="pagbank-google-pay-button"
			aria-busy={isInactive}
			style={{
				flex: "1 1 auto",
				height: 48,
				opacity: isInactive ? 0.5 : 1,
				pointerEvents: isInactive ? "none" : undefined,
			}}
		/>
	);
};
