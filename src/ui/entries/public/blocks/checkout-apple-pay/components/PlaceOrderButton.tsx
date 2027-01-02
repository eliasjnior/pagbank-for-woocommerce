/**
 * Official Apple Pay button, shown in place of the "Place Order" button.
 *
 * @package PagBank_WooCommerce
 */

import type { PlaceOrderButtonProps } from "@woocommerce/types";
import { createElement, useEffect, useRef, useState } from "react";
import { createSubmissionId, SUBMISSION_ID_FIELD } from "@/shared/submission-id";
import { getCartTotal } from "../../shared/cart-total";
import { createSession, requestMerchantSession } from "../apple-pay";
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
	waitingForProcessing,
	waitingForRedirect,
}: PlaceOrderButtonProps): JSX.Element => {
	const buttonRef = useRef<HTMLElement>(null);
	const tokenRef = useRef<string | null>(null);
	// Session whose sheet waits for the outcome of the charge.
	const authorizedSessionRef = useRef<ApplePayJS.ApplePaySession | null>(null);
	const hasStartedProcessingRef = useRef(false);
	const [isSheetOpen, setIsSheetOpen] = useState(false);
	const isInactive = disabled || isSheetOpen || isEditor || isPreview;

	const submit = (token: string | null) => {
		// Submitting without a token makes onPaymentSetup show the error in the checkout.
		tokenRef.current = token;
		onSubmit();
	};

	// Safari only opens the sheet directly in the click, so nothing may be awaited before begin().
	const handleClick = () => {
		if (isInactive) {
			return;
		}

		let session: ApplePayJS.ApplePaySession;

		try {
			const { cartTotal, currency } = billing;
			session = createSession(
				(getCartTotal(cartTotal.value) / 10 ** currency.minorUnit).toFixed(2),
			);
		} catch (error) {
			console.error("Apple Pay session error:", error);
			submit(null);

			return;
		}

		const validation = validate();
		let isOpen = true;

		const close = () => {
			if (isOpen) {
				isOpen = false;
				session.abort();
				setIsSheetOpen(false);
			}
		};

		session.oncancel = () => {
			isOpen = false;
			authorizedSessionRef.current = null;
			setIsSheetOpen(false);
		};

		session.onvalidatemerchant = async ({ validationURL }) => {
			try {
				const { hasError } = await validation;

				if (hasError) {
					close();

					return;
				}

				const merchantSession = await requestMerchantSession(validationURL);

				if (isOpen) {
					session.completeMerchantValidation(merchantSession);
				}
			} catch (error) {
				console.error("Apple Pay merchant validation error:", error);

				if (isOpen) {
					close();
					submit(null);
				}
			}
		};

		session.onpaymentauthorized = ({ payment }) => {
			isOpen = false;
			authorizedSessionRef.current = session;
			hasStartedProcessingRef.current = false;
			setIsSheetOpen(false);
			submit(JSON.stringify(payment.token.paymentData));
		};

		setIsSheetOpen(true);
		session.begin();
	};

	const handleClickRef = useRef(handleClick);
	handleClickRef.current = handleClick;

	// Apple's button stops the click from bubbling, so React's onClick never sees it.
	useEffect(() => {
		const button = buttonRef.current;
		const onClick = () => handleClickRef.current();
		button?.addEventListener("click", onClick);

		return () => button?.removeEventListener("click", onClick);
	}, []);

	// The sheet reports success only once WooCommerce confirmed the order.
	useEffect(() => {
		const session = authorizedSessionRef.current;

		if (!session) {
			return;
		}

		if (waitingForProcessing) {
			hasStartedProcessingRef.current = true;

			return;
		}

		if (!waitingForRedirect && !hasStartedProcessingRef.current) {
			return;
		}

		authorizedSessionRef.current = null;
		session.completePayment(
			waitingForRedirect ? ApplePaySession.STATUS_SUCCESS : ApplePaySession.STATUS_FAILURE,
		);
	}, [waitingForProcessing, waitingForRedirect]);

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
							"pagbank_apple_pay-token": token,
						},
					},
				};
			}),
		[onPaymentSetup, ERROR, SUCCESS, PAYMENTS],
	);

	return (
		<div
			className="pagbank-apple-pay-button"
			aria-busy={isInactive}
			style={{
				flex: "1 1 auto",
				opacity: isInactive ? 0.5 : 1,
				pointerEvents: isInactive ? "none" : undefined,
			}}
		>
			{createElement("apple-pay-button", {
				ref: buttonRef,
				buttonstyle: "black",
				type: "pay",
				locale: document.documentElement.lang || "pt-BR",
				style: {
					"--apple-pay-button-width": "100%",
					"--apple-pay-button-height": "48px",
					"--apple-pay-button-border-radius": "4px",
					display: "block",
				},
			})}
		</div>
	);
};
