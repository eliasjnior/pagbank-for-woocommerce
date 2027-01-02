import axios from "axios";
import cardValidator from "card-validator";
import escapeHtml from "escape-html";
import jQuery from "jquery";
import parsePhoneNumber from "libphonenumber-js/mobile";
import { formatPreviewNumber } from "@/shared/card";
import {
	authenticateThreeDS,
	CustomerError,
	getCustomerMessage,
	getPagBankSdk,
	requestThreeDSSession,
} from "@/shared/card-payment";
import { getClosestInstallments } from "@/shared/installments";
import { readPhoneWithCountry } from "@/shared/linknacional-phone";
import {
	sanitizePagBankName,
	toPagBankCompanyName,
	toPagBankCustomerName,
} from "@/shared/pagbank-name";
import { mountSandboxCards, type SandboxCards } from "@/shared/sandbox-cards";
import { getUniqueParam } from "@/shared/unique-param";
import { initCardForm } from "./card-form";

type CardBin = {
	type: "card_bin";
	nonce: string;
	amount: string;
	cardBin: string;
};

type PaymentToken = {
	type: "payment_token";
	nonce: string;
	amount: string;
	paymentToken: string;
};

type GetInstallmentsDto = CardBin | PaymentToken;

interface ThreeDSSession {
	session: string;
	expires_at: number;
}

interface GatewayConfig {
	gateway_id: string;
	card_field_prefix: string;
	card_type: "CREDIT_CARD" | "DEBIT_CARD";
	messages: {
		inputs_not_found: string;
		card_unavailable: string;
		invalid_public_key: string;
		invalid_holder_name: string;
		invalid_card_number: string;
		invalid_card_expiry_date: string;
		invalid_security_code: string;
		invalid_encrypted_card: string;
		invalid_card_bin: string;
		threeds_unavailable: string;
		threeds_auth_error: string;
		threeds_change_payment_method: string;
		invalid_cellphone: string;
		threeds_not_supported: string;
		installments_error: string;
		installments_required: string;
	};
	settings: {
		installments_enabled: boolean;
		maximum_installments: number;
		transfer_of_interest_enabled: boolean;
		maximum_installments_interest_free: number;
		/** What the payment refused by this same request had, or zero. */
		chosen_installments: number;
		card_public_key: string;
		threeds_enabled: boolean;
		threeds_allow_unauthenticated: boolean;
		api_3ds_session_url: string;
		threeds_nonce: string;
		/** PagBank card id of the saved cards that must go through 3DS, by payment token id. */
		threeds_saved_cards: Record<string, string>;
		environment: "sandbox" | "production";
		/** Test cards, only in sandbox. */
		sandbox_cards: SandboxCards | null;
	};
}

declare global {
	interface Window {
		PagBankLegacyCheckoutGateways?: Record<string, GatewayConfig>;
	}
}

const sessionCache = new Map<string, ThreeDSSession>();

const wcForms = {
	checkout: jQuery("form.checkout"),
	orderReview: jQuery("form#order_review"),
	addPaymentMethod: jQuery("form#add_payment_method"),
};

/**
 * Form submitted by the browser instead of WooCommerce's AJAX: "Pay for order" and
 * "Add payment method" in My Account.
 */
const getStandaloneForm = (): JQuery | null =>
	[wcForms.orderReview, wcForms.addPaymentMethod].find(($form) => $form.length > 0) ?? null;

const scrollToNotices = (): void => {
	const $standaloneForm = getStandaloneForm();
	const $form = $standaloneForm ?? wcForms.checkout;

	let scrollElement = jQuery(
		$standaloneForm
			? ".woocommerce-notices-wrapper"
			: ".woocommerce-NoticeGroup-updateOrderReview, .woocommerce-NoticeGroup-checkout",
	);

	const hasScrollElements = scrollElement.length > 0;

	if (!hasScrollElements) {
		scrollElement = $form;
	}

	if (scrollElement.length > 0) {
		jQuery("html, body").animate(
			{
				scrollTop: (scrollElement.offset()?.top ?? 0) - 100,
			},
			1000,
		);
	}
};

/** Only our own error: another gateway may have just written its own in the same place. */
const clearCheckoutErrors = (): void => {
	jQuery(".woocommerce-notices-wrapper .pagbank-checkout-error").remove();
};

// PagBank sessions last 30 minutes. Treat one as expired a bit early so a
// session that is valid now but dies mid-flow is never used: the 3DS flow
// (fingerprint, Songbird load, bank challenge) can take tens of seconds.
const SESSION_EXPIRY_MARGIN_MS = 60 * 1000;

const fetch3DSSession = async (gateway: GatewayConfig): Promise<ThreeDSSession> => {
	const cached = sessionCache.get(gateway.gateway_id);
	// `expires_at` is a Unix timestamp in MILLISECONDS (PagBank's
	// checkout-sdk/sessions response), so it compares against Date.now()
	// directly. Dividing by 1000 here made every cached session look valid
	// forever, so a page left open past the 30-minute window would keep
	// reusing a dead session and fail authentication.
	if (cached && cached.expires_at - SESSION_EXPIRY_MARGIN_MS > Date.now()) {
		return cached;
	}

	const session = await requestThreeDSSession<ThreeDSSession>(
		async (signal) =>
			(
				await axios.get(gateway.settings.api_3ds_session_url, {
					signal,
					params: {
						nonce: gateway.settings.threeds_nonce,
						...getUniqueParam(),
					},
				})
			).data,
		gateway.messages,
	);

	sessionCache.set(gateway.gateway_id, session);
	return session;
};

/**
 * Amount charged and refunded right away when the order total is zero, such as
 * on a subscription with a free trial.
 */
const CARD_CHECK_AMOUNT = 100;

interface ThreeDSBillingAddress {
	street: string;
	number: string;
	regionCode: string;
	country: string;
	city: string;
	postalCode: string;
}

interface ThreeDSCustomerPhone {
	country: string;
	area: string;
	number: string;
	type: "MOBILE" | "HOME" | "BUSINESS";
}

interface ThreeDSAuthParams {
	card: { number: string; expMonth: string; expYear: string } | { id: string };
	cardHolder: string;
	amount: number;
	installments: number;
	customer: {
		name: string;
		email: string;
		phones: ThreeDSCustomerPhone[];
	};
	billingAddress: ThreeDSBillingAddress;
}

// Mirror of ApiHelpers::sanitize_pagbank_email (PHP). PagBank rejects e-mails
// with capital letters on some parameters.
const sanitizePagBankEmail = (email: string): string => email.trim().toLowerCase();

const authenticate3DS = async (
	gateway: GatewayConfig,
	params: ThreeDSAuthParams,
): Promise<PagSeguro3DSAuthenticationResponse> => {
	const { session } = await fetch3DSSession(gateway);

	// Same cleaning the order API applies to the holder (ApiHelpers::get_card_holder_name).
	const sanitizedCardHolder = sanitizePagBankName(params.cardHolder) || params.customer.name;

	try {
		return await authenticateThreeDS(
			{ session, env: gateway.settings.environment === "production" ? "PROD" : "SANDBOX" },
			{
				customer: {
					name: params.customer.name,
					email: sanitizePagBankEmail(params.customer.email),
					phones: params.customer.phones,
				},
				paymentMethod: {
					type: gateway.card_type,
					installments: gateway.card_type === "DEBIT_CARD" ? 1 : params.installments,
					card:
						"id" in params.card
							? params.card
							: { ...params.card, holder: { name: sanitizedCardHolder } },
				},
				amount: {
					value: params.amount,
					currency: "BRL",
				},
				billingAddress: params.billingAddress,
				dataOnly: false,
			},
			gateway.messages,
		);
	} catch (error) {
		// The session may be what failed, and the customer is told to try again.
		sessionCache.delete(gateway.gateway_id);
		throw error;
	}
};

interface ThreeDSSnapshot {
	amount_cents: number;
	customer: { name: string; email: string; phone: string };
	billingAddress: ThreeDSBillingAddress;
}

const readThreeDSSnapshot = (prefix: string): ThreeDSSnapshot | null => {
	const input = document.getElementById(`${prefix}-threeds-snapshot`) as HTMLInputElement | null;
	if (!input?.value) {
		return null;
	}
	try {
		return JSON.parse(input.value) as ThreeDSSnapshot;
	} catch {
		return null;
	}
};

const readFieldValue = (id: string): string => {
	const el = document.getElementById(id) as HTMLInputElement | HTMLSelectElement | null;
	return el?.value?.trim() ?? "";
};

const buildCustomerPhones = (raw: string, cellphoneErrorMsg: string): ThreeDSCustomerPhone[] => {
	// PagBank's 3DS endpoint requires at least one phone in customer.phones —
	// an empty array makes the authentication call fail. Treat "no phone" the
	// same as "invalid phone" so the user gets a clear error and fills it in.
	if (!raw) {
		throw new CustomerError(cellphoneErrorMsg);
	}
	const parsed = parsePhoneNumber(raw, "BR");
	if (!parsed) {
		throw new CustomerError(cellphoneErrorMsg);
	}
	if (parsed.getType() !== "MOBILE") {
		throw new CustomerError(cellphoneErrorMsg);
	}
	const national = parsed.nationalNumber.replace(/\D/g, "");
	return [
		{
			country: parsed.countryCallingCode,
			area: national.substring(0, 2),
			number: national.substring(2),
			type: "MOBILE",
		},
	];
};

const collectThreeDSData = (
	gateway: GatewayConfig,
	cardHolder: string,
): {
	customer: ThreeDSAuthParams["customer"];
	billingAddress: ThreeDSBillingAddress;
	amount: number;
} => {
	const snapshot = readThreeDSSnapshot(gateway.card_field_prefix);

	const email = readFieldValue("billing_email") || snapshot?.customer.email || "";
	// Prefer the (non-standard) cellphone field added by Brazilian Market on
	// WooCommerce; fall back to the default phone and finally the snapshot.
	// LinkNacional can add a hidden cellphone that mirrors the phone, without its country.
	const isMirror = readFieldValue("billing_cellphone") === readFieldValue("billing_phone");
	const rawPhone =
		(!isMirror && readPhoneWithCountry("billing_cellphone")) ||
		readPhoneWithCountry("billing_phone") ||
		snapshot?.customer.phone ||
		"";

	const phones = buildCustomerPhones(rawPhone, gateway.messages.invalid_cellphone);

	const billingAddress: ThreeDSBillingAddress = {
		street: readFieldValue("billing_address_1") || snapshot?.billingAddress.street || "",
		number: readFieldValue("billing_number") || snapshot?.billingAddress.number || "",
		regionCode: readFieldValue("billing_state") || snapshot?.billingAddress.regionCode || "",
		country: "BRA",
		city: readFieldValue("billing_city") || snapshot?.billingAddress.city || "",
		postalCode: (
			readFieldValue("billing_postcode") ||
			snapshot?.billingAddress.postalCode ||
			""
		).replace(/\D/g, ""),
	};

	const firstName = readFieldValue("billing_first_name");
	const lastName = readFieldValue("billing_last_name");
	const formName = `${firstName} ${lastName}`.trim();
	const companyName = toPagBankCompanyName({
		personType: readFieldValue("billing_persontype"),
		// LinkNacional has a single field for both documents.
		document: readFieldValue("billing_cnpj") || readFieldValue("billing_document"),
		company: readFieldValue("billing_company"),
	});
	// Without the form, on order-pay, the snapshot already has the name of the company.
	const customerName =
		companyName ||
		(formName
			? toPagBankCustomerName(formName, snapshot?.customer.name, cardHolder)
			: snapshot?.customer.name || toPagBankCustomerName(cardHolder));

	return {
		customer: { name: customerName, email, phones },
		billingAddress,
		amount: snapshot?.amount_cents ?? 0,
	};
};

const submitCheckoutError = (errorMessage: string): void => {
	const $form = getStandaloneForm();

	if ($form) {
		const $container = jQuery(".woocommerce-notices-wrapper").first();

		$container.empty();

		$container.append(
			'<div class="woocommerce-NoticeGroup woocommerce-NoticeGroup-checkout pagbank-checkout-error">' +
				'<ul class="woocommerce-error" role="alert">' +
				"<li>" +
				escapeHtml(errorMessage) +
				"</li>" +
				"</ul>" +
				"</div>",
		);

		// Needs to trigger in the next tick, because WooCommerce blocks the form on submit too.
		setTimeout(() => {
			$form.removeClass("processing").unblock();
		}, 500);

		$form.find(".input-text, select, input:checkbox").trigger("validate").trigger("blur");

		scrollToNotices();
	} else {
		jQuery(
			".woocommerce-NoticeGroup-checkout, .woocommerce-error, .woocommerce-message",
		).remove();

		const $checkoutForm = jQuery("form.checkout");

		$checkoutForm.prepend(
			'<div class="woocommerce-NoticeGroup woocommerce-NoticeGroup-checkout">' +
				'<ul class="woocommerce-error" role="alert">' +
				"<li>" +
				escapeHtml(errorMessage) +
				"</li>" +
				"</ul>" +
				"</div>",
		);
		$checkoutForm.removeClass("processing").unblock();
		$checkoutForm
			.find(".input-text, select, input:checkbox")
			.trigger("validate")
			.trigger("blur");

		scrollToNotices();

		jQuery(document.body).trigger("checkout_error", [escapeHtml(errorMessage)]);
	}
};

/**
 * Run 3DS for the payment and write its outcome in the hidden fields.
 *
 * Throws the message to show when the payment cannot go on.
 */
const authenticatePayment = async (
	gateway: GatewayConfig,
	card: ThreeDSAuthParams["card"],
	cardHolder: string,
): Promise<void> => {
	const prefix = gateway.card_field_prefix;

	const threedsIdInput = document.getElementById(
		`${prefix}-threeds-id`,
	) as HTMLInputElement | null;

	const threedsStatusInput = document.getElementById(
		`${prefix}-threeds-status`,
	) as HTMLInputElement | null;

	const installmentsSelect = document.getElementById(
		`${prefix}-installments`,
	) as HTMLSelectElement | null;

	const installments = installmentsSelect ? Number.parseInt(installmentsSelect.value, 10) : 1;

	// PagBank's 3DS SDK expects amount.value in cents, matching the order POST.
	// Prefer the selected option's data-amount-cents (set per-plan in
	// setInstallments for transfer-of-interest, so the WITH-interest total is
	// authenticated). Fall back to the select-level data-amount-cents (cart
	// total in cents) and finally to the PHP-rendered snapshot — the
	// snapshot is the only source for debit and for the order-pay page.
	const selectedOption = installmentsSelect?.options[installmentsSelect.selectedIndex];
	const optionAmountCents = selectedOption?.getAttribute("data-amount-cents");
	const selectAmountCents = installmentsSelect?.getAttribute("data-amount-cents");

	const threeDSContext = collectThreeDSData(gateway, cardHolder);
	const amount =
		Number.parseInt(optionAmountCents || selectAmountCents || "0", 10) ||
		threeDSContext.amount ||
		CARD_CHECK_AMOUNT;

	const result = await authenticate3DS(gateway, {
		card,
		cardHolder,
		amount,
		installments,
		customer: threeDSContext.customer,
		billingAddress: threeDSContext.billingAddress,
	});

	if (result.status !== "AUTH_FLOW_COMPLETED") {
		console.warn("PagBank 3DS authentication status:", result.status);
	}

	if (result.status === "CHANGE_PAYMENT_METHOD") {
		throw new CustomerError(gateway.messages.threeds_change_payment_method);
	}

	if (result.status === "AUTH_NOT_SUPPORTED") {
		if (!gateway.settings.threeds_allow_unauthenticated || !threedsStatusInput) {
			throw new CustomerError(gateway.messages.threeds_not_supported);
		}

		threedsStatusInput.value = result.status;
	}

	if (result.status === "AUTH_FLOW_COMPLETED" && result.id && threedsIdInput) {
		threedsIdInput.value = result.id;
	}
};

// They outlive bootstrapCheckout(), which runs again each time WooCommerce prints the form.
let installmentsRequest: AbortController | null = null;
let loadInstallments: (() => void) | null = null;
// Not what is selected, which may be the closest plan of a lower total.
let chosenInstallments: number | null = null;

const selectChosenInstallments = (select: HTMLSelectElement): void => {
	const offered = Array.from(select.options, ({ value }) => Number(value));

	select.value = String(getClosestInstallments(offered, chosenInstallments ?? 1));
};

/** Refuses a payment without a chosen plan, and asks for the plans again when they could not be loaded. */
const requireInstallments = (gateway: GatewayConfig): void => {
	const select = document.getElementById(
		`${gateway.card_field_prefix}-installments`,
	) as HTMLSelectElement | null;

	// Not printed when there is nothing to choose.
	if (select === null || select.value !== "") {
		return;
	}

	if (installmentsRequest === null) {
		loadInstallments?.();
	}

	throw new CustomerError(gateway.messages.installments_error);
};

const processEncryptedCard = async (gateway: GatewayConfig): Promise<boolean> => {
	const prefix = gateway.card_field_prefix;

	const selectedPaymentToken = document.querySelector(
		`[name=wc-${gateway.gateway_id}-payment-token]:checked`,
	) as HTMLInputElement | null;

	try {
		if (selectedPaymentToken !== null && selectedPaymentToken.value !== "new") {
			requireInstallments(gateway);

			const cardId = gateway.settings.threeds_saved_cards[selectedPaymentToken.value];

			if (cardId) {
				await authenticatePayment(gateway, { id: cardId }, "");
			}

			return true;
		}

		const cardHolderInput = document.getElementById(
			`${prefix}-card-holder`,
		) as HTMLInputElement | null;
		const cardNumberInput = document.getElementById(
			`${prefix}-card-number`,
		) as HTMLInputElement | null;
		const cardExpiryInput = document.getElementById(
			`${prefix}-card-expiry`,
		) as HTMLInputElement | null;
		const cardCvcInput = document.getElementById(
			`${prefix}-card-cvc`,
		) as HTMLInputElement | null;

		if (
			cardHolderInput == null ||
			cardNumberInput == null ||
			cardExpiryInput == null ||
			cardCvcInput == null
		) {
			throw new CustomerError(gateway.messages.inputs_not_found);
		}

		const convertTwoDigitsYearToFourDigits = (year: string): string => {
			if (year.length === 2) {
				return `20${year}`;
			}

			return year;
		};

		const validateCard = ({
			holder,
			number,
			expiryDate,
			cvc,
		}: {
			holder: string;
			number: string;
			expiryDate: string;
			cvc: string;
		}): {
			holder: string;
			number: string;
			expirationDate: {
				month: string;
				year: string;
			};
			cvc: string;
		} => {
			const cardHolderValidation = cardValidator.cardholderName(holder);
			if (!cardHolderValidation.isValid) {
				throw new CustomerError(gateway.messages.invalid_holder_name);
			}

			const cardNumberValidation = cardValidator.number(number);
			if (cardNumberValidation.card == null || !cardNumberValidation.isValid) {
				throw new CustomerError(gateway.messages.invalid_card_number);
			}

			const cardExpirationDateValidation = cardValidator.expirationDate(expiryDate);
			if (!cardExpirationDateValidation.isValid) {
				throw new CustomerError(gateway.messages.invalid_card_expiry_date);
			}

			const cardCvcValidation = cardValidator.cvv(cvc);
			if (!cardCvcValidation.isValid) {
				throw new CustomerError(gateway.messages.invalid_security_code);
			}

			return {
				holder: holder.trim(),
				number: number.replace(/\s/g, ""),
				expirationDate: {
					month: cardExpirationDateValidation.month as string,
					year: convertTwoDigitsYearToFourDigits(
						cardExpirationDateValidation.year as string,
					),
				},
				cvc: cvc.trim(),
			};
		};

		const card = validateCard({
			holder: cardHolderInput.value,
			number: cardNumberInput.value,
			expiryDate: cardExpiryInput.value,
			cvc: cardCvcInput.value,
		});

		requireInstallments(gateway);

		const encryptedCard = getPagBankSdk(gateway.messages).encryptCard({
			publicKey: gateway.settings.card_public_key,
			holder: card.holder,
			number: card.number,
			expMonth: card.expirationDate.month,
			expYear: card.expirationDate.year,
			securityCode: card.cvc,
		});

		const messages: Record<PagSeguroEncryptCardErrorCode, string> = {
			INVALID_NUMBER: gateway.messages.invalid_card_number,
			INVALID_SECURITY_CODE: gateway.messages.invalid_security_code,
			INVALID_EXPIRATION_MONTH: gateway.messages.invalid_card_expiry_date,
			INVALID_EXPIRATION_YEAR: gateway.messages.invalid_card_expiry_date,
			INVALID_PUBLIC_KEY: gateway.messages.invalid_public_key,
			INVALID_HOLDER: gateway.messages.invalid_holder_name,
		};

		if (encryptedCard.hasErrors) {
			const errors = encryptedCard.errors.map((item) => messages[item.code]);

			throw new CustomerError(errors[0]);
		}

		const encryptedCardInput = document.getElementById(
			`${prefix}-encrypted-card`,
		) as HTMLInputElement | null;

		const cardBinInput = document.getElementById(
			`${prefix}-card-bin`,
		) as HTMLInputElement | null;

		if (!encryptedCardInput) {
			throw new CustomerError(gateway.messages.invalid_encrypted_card);
		} else if (!cardBinInput) {
			throw new CustomerError(gateway.messages.invalid_card_bin);
		} else if (!encryptedCard.encryptedCard) {
			throw new CustomerError(gateway.messages.invalid_encrypted_card);
		}

		encryptedCardInput.value = encryptedCard.encryptedCard;
		cardBinInput.value = card.number.substring(0, 6);

		if (gateway.settings.threeds_enabled) {
			await authenticatePayment(
				gateway,
				{
					number: card.number,
					expMonth: card.expirationDate.month,
					expYear: card.expirationDate.year,
				},
				card.holder,
			);
		}

		return true;
	} catch (error: unknown) {
		submitCheckoutError(getCustomerMessage(error, gateway.messages.card_unavailable));

		return false;
	}
};

const offerSandboxCards = ({
	gateway_id: id,
	settings: { sandbox_cards: cards },
}: GatewayConfig): void => {
	const container = document.querySelector<HTMLElement>(
		`.pagbank-sandbox-cards[data-gateway="${id}"]`,
	);

	// The checkout replaces the form on every update, and then the container is empty again.
	if (!cards || !container || container.hasChildNodes()) {
		return;
	}

	mountSandboxCards(container, cards, ({ number, holder, expiry, cvc }) => {
		const values = { number: formatPreviewNumber(number), holder, expiry, cvc };

		for (const [field, value] of Object.entries(values)) {
			jQuery(`#${id}-card-${field}`).val(value).trigger("input").trigger("change");
		}
	});
};

const bootstrapCheckout = (gateway: GatewayConfig): void => {
	offerSandboxCards(gateway);

	try {
		if (!gateway.settings.installments_enabled) {
			return;
		}

		const prefix = gateway.card_field_prefix;
		const $container = jQuery("#order_review");

		const installmentsSelect = document.getElementById(
			`${prefix}-installments`,
		) as HTMLSelectElement | null;

		const cardNumberInput = document.getElementById(
			`${prefix}-card-number`,
		) as HTMLInputElement | null;

		// Not printed for subscriptions, nor when only the card is checked.
		if (installmentsSelect === null) {
			return;
		}

		// The server prints the plans without interest.
		if (!gateway.settings.transfer_of_interest_enabled) {
			// The browser may have restored a choice by itself, on the order-pay page.
			if (chosenInstallments !== null) {
				selectChosenInstallments(installmentsSelect);
			}

			return;
		}

		if (cardNumberInput === null) {
			throw new Error("Card number input not found");
		}

		const nonce = installmentsSelect.getAttribute("data-nonce");
		const amount = installmentsSelect.getAttribute("data-amount");
		const url = installmentsSelect.getAttribute("data-url");

		if (nonce === null || amount === null || url === null) {
			throw new Error("Invalid nonce, amount or url");
		}

		const paymentTokensInputs = document.querySelectorAll(
			`[name=wc-${gateway.gateway_id}-payment-token]`,
		);

		const setContainerLoading = (state: boolean): void => {
			if (state) {
				$container.addClass("processing").block({
					message: null,
					overlayCSS: {
						background: "#fff",
						opacity: 0.6,
					},
				});
			} else {
				$container.removeClass("processing").unblock();
			}
		};

		const setInstallments = (
			plans: Array<{
				installments: number;
				installment_value: number;
				interest_free: number;
				title: string;
				amount: number;
			}>,
		): void => {
			installmentsSelect.innerHTML = "";

			plans.forEach((plan) => {
				const option = new Option(plan.title, plan.installments.toString());
				// Backend returns plan.amount in cents (charge_fees response). Carry it
				// per-option so 3DS authentication uses the WITH-interest amount that
				// will actually be charged.
				option.setAttribute("data-amount-cents", plan.amount.toString());
				installmentsSelect.appendChild(option);
			});

			selectChosenInstallments(installmentsSelect);
			installmentsSelect.removeAttribute("disabled");
		};

		// Nothing is selected, so a single installment is only charged when the customer picks it.
		const setFailedInstallments = (): void => {
			installmentsSelect.replaceChildren(
				new Option(gateway.messages.installments_required, "", true, true),
				new Option("1x", "1"),
			);
			installmentsSelect.removeAttribute("disabled");
		};

		let hasFailed = false;

		const getInstallments = async (data: GetInstallmentsDto): Promise<void> => {
			const request = new AbortController();

			installmentsRequest = request;
			setContainerLoading(true);

			try {
				const { data: result } = await axios.get<{
					success: boolean;
					data: Array<{
						installments: number;
						installment_value: number;
						interest_free: number;
						title: string;
						amount: number;
					}>;
				}>(url, {
					signal: request.signal,
					params: {
						nonce: data.nonce,
						amount: data.amount,
						card_bin: data.type === "card_bin" ? data.cardBin : undefined,
						payment_token:
							data.type === "payment_token" ? data.paymentToken : undefined,
						...getUniqueParam(),
					},
				});

				if (!result.data?.length) {
					throw new Error("No installment plans");
				}

				setInstallments(result.data);
			} catch (error) {
				if (request.signal.aborted) {
					return;
				}

				console.error(error);

				hasFailed = true;
				setFailedInstallments();

				// The error would take the focus away from who is typing. Leaving the field tries again.
				if (document.activeElement !== cardNumberInput) {
					submitCheckoutError(gateway.messages.installments_error);
				}
			} finally {
				// A newer request keeps the form blocked.
				if (installmentsRequest === request) {
					installmentsRequest = null;
					setContainerLoading(false);
				}
			}
		};

		const readCardBin = (): string => cardNumberInput.value.replace(/\D/g, "").substring(0, 6);
		const hint = document.getElementById(`${prefix}-installments-hint`);
		// Digits the plans on the screen, or the ones being loaded, are of.
		let currentBin: string | null = null;

		const handleChangePaymentToken = async (paymentToken: string): Promise<void> => {
			installmentsRequest?.abort();
			hasFailed = false;
			installmentsSelect.innerHTML = "";
			installmentsSelect.setAttribute("disabled", "disabled");
			currentBin = paymentToken === "new" ? readCardBin() : null;
			hint?.classList.toggle("is-visible", currentBin !== null && currentBin.length < 6);

			if (currentBin !== null) {
				const cardBin = currentBin;

				if (cardBin.length === 6) {
					getInstallments({
						type: "card_bin",
						nonce,
						amount,
						cardBin,
					});
				}
			} else {
				getInstallments({
					type: "payment_token",
					nonce,
					amount,
					paymentToken,
				});
			}
		};

		paymentTokensInputs.forEach((paymentTokenInput) => {
			paymentTokenInput.addEventListener("change", (event) => {
				const target = event.target as HTMLInputElement;
				if (target.checked) {
					handleChangePaymentToken(target.value);
				}
			});
		});

		loadInstallments = () => {
			const selectedPaymentToken = document.querySelector(
				`[name=wc-${gateway.gateway_id}-payment-token]:checked`,
			) as HTMLInputElement | null;

			handleChangePaymentToken(
				selectedPaymentToken === null ? "new" : selectedPaymentToken.value,
			);
		};

		loadInstallments();

		// The mask of WooCommerce writes some digits by itself, which fires no `input`.
		for (const event of ["input", "keyup", "change"]) {
			cardNumberInput.addEventListener(event, () => {
				if (readCardBin() !== currentBin || (event === "change" && hasFailed)) {
					handleChangePaymentToken("new");
				}
			});
		}
	} catch (error) {
		// Only missing markup lands here: log the details and show the customer a translated message.
		console.error(error);
		submitCheckoutError(gateway.messages.installments_error);
	}
};

/** Fields written by processEncryptedCard(). */
const getResultFieldIds = ({ card_field_prefix: prefix }: GatewayConfig): string[] => [
	`${prefix}-encrypted-card`,
	`${prefix}-card-bin`,
	`${prefix}-threeds-id`,
	`${prefix}-threeds-status`,
];

/** Everything the card result depends on, to tell whether it still fits what the form has now. */
const describePayment = (form: HTMLFormElement, gateway: GatewayConfig): string => {
	const resultIds = getResultFieldIds(gateway);
	const prefixes = [
		"payment_method",
		"billing_",
		`${gateway.card_field_prefix}-`,
		`wc-${gateway.gateway_id}-payment-token`,
	];

	const fields = Array.from(form.elements as HTMLCollectionOf<HTMLInputElement>)
		.filter(
			({ id, name, type, checked }) =>
				!resultIds.includes(id) &&
				(checked || !["radio", "checkbox"].includes(type)) &&
				prefixes.some((prefix) => id.startsWith(prefix) || name.startsWith(prefix)),
		)
		.map(({ id, value }) => [id, value]);

	const installments = document.getElementById(
		`${gateway.card_field_prefix}-installments`,
	) as HTMLSelectElement | null;

	return JSON.stringify([
		fields,
		installments?.selectedOptions[0]?.getAttribute("data-amount-cents") ||
			installments?.getAttribute("data-amount-cents"),
		readPhoneWithCountry("billing_cellphone"),
		readPhoneWithCountry("billing_phone"),
	]);
};

const resetEncryptedCardFields = (gateway: GatewayConfig): void => {
	getResultFieldIds(gateway).forEach((id) => {
		const input = document.getElementById(id) as HTMLInputElement | null;
		if (input) {
			input.value = "";
		}
	});
};

const init = (): void => {
	const gateways = Object.values(window.PagBankLegacyCheckoutGateways ?? {});

	if (gateways.length === 0) {
		return;
	}

	const gatewayById = new Map(gateways.map((g) => [g.gateway_id, g]));

	let isProcessing = false;
	// What the result in the hidden fields was made for, until it is sent.
	let processedPayment: string | null = null;
	const forgetProcessedPayment = (): void => {
		processedPayment = null;
	};

	// Single submit handler dispatches to the gateway matching the chosen
	// payment_method, so multiple PagBank card gateways can coexist without
	// stacking duplicate preventDefault() calls.
	getStandaloneForm()?.on("submit", async (event: JQuery.SubmitEvent) => {
		const form = event.currentTarget as HTMLFormElement;
		const selectedMethod = jQuery("input[name=payment_method]:checked", form).val() as
			| string
			| undefined;
		const selectedGateway = selectedMethod ? gatewayById.get(selectedMethod) : undefined;

		if (!selectedGateway) {
			clearCheckoutErrors();
			return;
		}

		// A prevented event belongs to a script that submits the form again when it is done.
		if (event.isDefaultPrevented()) {
			return;
		}

		const payment = describePayment(form, selectedGateway);

		// Our own submit, or the one of a script that stopped it: the customer authenticates only once.
		if (!isProcessing && payment === processedPayment) {
			// The handlers after this one decide whether the form is sent.
			setTimeout(() => {
				if (!event.isDefaultPrevented() && !event.originalEvent?.defaultPrevented) {
					forgetProcessedPayment();
				}
			});
			return;
		}

		event.preventDefault();

		if (isProcessing) {
			return;
		}

		isProcessing = true;
		forgetProcessedPayment();
		// A card that skips 3DS would otherwise carry the authentication of the previous one.
		resetEncryptedCardFields(selectedGateway);

		const submitter = (event.originalEvent as SubmitEvent | undefined)?.submitter;
		const shouldContinue = await processEncryptedCard(selectedGateway);

		// The browser ignores requestSubmit() while it is still dispatching this event.
		await new Promise((resolve) => setTimeout(resolve));
		isProcessing = false;

		if (!shouldContinue) {
			return;
		}

		processedPayment = payment;
		// A script can also send the form with form.submit(), which fires no submit event.
		window.addEventListener("beforeunload", forgetProcessedPayment, { once: true });

		// Unlike form.submit(), it runs the other submit handlers and sends the button.
		if (typeof form.requestSubmit === "function") {
			form.requestSubmit(submitter);
		} else {
			// Safari 15 and older.
			jQuery(form).trigger("submit");
		}
	});

	// Gateways whose encryption + 3DS finished and are cleared for WC's next
	// place_order trigger. WC's checkout.js checks the handler result sync
	// (`triggerHandler(...) !== false`), so we MUST return false synchronously
	// to block submission while async work is in flight — returning a Promise
	// is treated as truthy and WC submits with an empty threeds-id, failing
	// server-side validation.
	const readyForSubmit = new Set<string>();

	gateways.forEach((gateway) => {
		chosenInstallments ??= gateway.settings.chosen_installments || null;

		wcForms.checkout.on(`checkout_place_order_${gateway.gateway_id}`, () => {
			if (readyForSubmit.has(gateway.gateway_id)) {
				// Second pass triggered by us after async work completed.
				readyForSubmit.delete(gateway.gateway_id);
				return true;
			}

			// Show the same overlay WC uses, but DON'T add the `.processing`
			// class: WC's own submit() bails out early when `$form.is('.processing')`
			// is true, which would block the submission we re-trigger after 3DS.
			// `$form.block(...)` alone gives the same visual effect.
			wcForms.checkout.block({
				message: null,
				overlayCSS: {
					background: "#fff",
					opacity: 0.6,
				},
			});

			processEncryptedCard(gateway).then((success) => {
				if (!success) {
					wcForms.checkout.unblock();
					return;
				}
				readyForSubmit.add(gateway.gateway_id);
				wcForms.checkout.trigger("submit");
			});

			return false;
		});

		jQuery(document.body).on(
			"change",
			`#${gateway.card_field_prefix}-installments`,
			({ currentTarget }) => {
				// Empty while the plans cannot be calculated.
				if (currentTarget.value !== "") {
					chosenInstallments = Number(currentTarget.value);
				}
			},
		);
		jQuery(document.body).on("updated_checkout", () => bootstrapCheckout(gateway));
		jQuery(document.body).on("checkout_error updated_checkout", () => {
			resetEncryptedCardFields(gateway);
			forgetProcessedPayment();
			readyForSubmit.delete(gateway.gateway_id);
		});

		window.addEventListener("pageshow", (event) => {
			if (event.persisted) {
				resetEncryptedCardFields(gateway);
				forgetProcessedPayment();
				readyForSubmit.delete(gateway.gateway_id);
			}
		});
	});

	jQuery(() => {
		initCardForm();
		// My Account prints the form once, without the events of the checkout.
		gateways.forEach(offerSandboxCards);

		const isOrderReview = jQuery(document.body).hasClass("woocommerce-order-pay");

		if (isOrderReview) {
			gateways.forEach((gateway) => {
				bootstrapCheckout(gateway);
			});
		}
	});
};

init();
