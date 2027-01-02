/**
 * Input masks for the PagBank additional checkout fields in the Blocks checkout.
 *
 * Mirrors the classic checkout masks and its address lookup. The Blocks
 * inputs are React-controlled, so the value is written through the native
 * HTMLInputElement value setter and an `input` event is dispatched — this is
 * the standard way to update a controlled input from outside React (setting
 * `input.value` directly would desync the React state).
 *
 * Fields are matched by their wrapper class
 * (`wc-block-components-address-form__pagbank-*`) via a delegated listener,
 * so the masks survive React re-renders.
 */

import { createAddressLookup, type LookupConfig } from "@/shared/address-lookup";
import { isValidCnpj, isValidCpf } from "@/shared/documents";
import { applyFieldMask, type Mask, maskDocumentForDisplay } from "@/shared/masks";
import { syncNoNumber } from "@/shared/no-number";
import { type PhoneCountryConfig, syncPhoneCountry } from "@/shared/phone-country";

interface BlocksCheckoutFieldsConfig {
	alphanumeric_cnpj: boolean;
	/** The fields formatted while the customer types. */
	masks: Mask[];
	/** How to look an address up by postal code, or null when the store does not. */
	lookup: LookupConfig | null;
	/** The country selector of the phones, or null without it. */
	phone: PhoneCountryConfig | null;
	/** Label of the checkbox of an address without number, or empty without it. */
	no_number: string;
	/** What to say about an invalid document, only when the fields are ours. */
	errors: Partial<Record<"cpf" | "cnpj", string>>;
}

type StoreAddress = Record<string, string | undefined>;

interface WcCartStoreSelect {
	getCustomerData?: () => {
		billingAddress?: StoreAddress;
		shippingAddress?: StoreAddress;
	};
}

interface WcValidationStoreDispatch {
	setValidationErrors?: (errors: Record<string, { message: string; hidden: boolean }>) => void;
}

interface WpData {
	dispatch?: (store: string) => WcValidationStoreDispatch | undefined;
	select?: (store: string) => WcCartStoreSelect | undefined;
	subscribe?: (callback: () => void) => void;
}

declare global {
	interface Window {
		PagBankBlocksCheckoutFieldsConfig?: BlocksCheckoutFieldsConfig;
		wp?: {
			data?: WpData;
		};
	}
}

// The fallback mirrors the PHP defaults (the alphanumeric CNPJ feature flag
// defaults to enabled), in case the inline config script is stripped by an
// optimizer plugin.
const config: BlocksCheckoutFieldsConfig = window.PagBankBlocksCheckoutFieldsConfig ?? {
	alphanumeric_cnpj: true,
	masks: ["cpf", "cnpj", "cellphone"],
	lookup: null,
	phone: null,
	no_number: "",
	errors: {},
};

const nativeValueSetter = Object.getOwnPropertyDescriptor(
	window.HTMLInputElement.prototype,
	"value",
)?.set;

/**
 * Write a value into a React-controlled input and notify React.
 */
const setReactInputValue = (input: HTMLInputElement, value: string): void => {
	if (!nativeValueSetter) {
		return;
	}

	nativeValueSetter.call(input, value);
	input.dispatchEvent(new Event("input", { bubbles: true }));
};

const MASK_CLASSES: Record<Mask, string> = {
	cpf: "pagbank-cpf",
	cnpj: "pagbank-cnpj",
	cellphone: "pagbank-cellphone",
	postcode: "postcode",
	phone: "phone",
};

const addressField = (type: string, name: string): HTMLInputElement | HTMLSelectElement | null =>
	document.querySelector(`#${type}-pagbank-${name}, #${type}-${name}`);

/** The address of an input: its id starts with "billing-" or "shipping-". */
const addressType = (input: HTMLInputElement): string => input.id.split("-")[0];

const isBrazil = (type: string): boolean => (addressField(type, "country")?.value ?? "BR") === "BR";

/**
 * Write a value into a React-controlled field of any kind.
 */
const setFieldValue = (field: HTMLInputElement | HTMLSelectElement, value: string): void => {
	if (field instanceof HTMLInputElement) {
		setReactInputValue(field, value);
		return;
	}

	Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, "value")?.set?.call(field, value);
	field.dispatchEvent(new Event("change", { bubbles: true }));
};

const addressLookup = config.lookup ? createAddressLookup(config.lookup) : null;

const withAddress = (action: "lookUp" | "sync" | "show", type: string): void => {
	const postcode = addressField(type, "postcode");
	const form = postcode?.closest(".wc-block-components-address-form");

	if (!(postcode instanceof HTMLInputElement) || !form) {
		return;
	}

	addressLookup?.[action](type, {
		postcode,
		isBrazil: () => isBrazil(type),
		field: (name) => addressField(type, name === "number" ? "address-number" : name),
		// The complement also has a button that opens it, named after the field.
		rows: (name) => [
			...form.querySelectorAll<HTMLElement>(
				`[class*="address-form__${name}"], .wc-block-components-address-form__pagbank-${name === "number" ? "address-number" : name}`,
			),
		],
		setValue: setFieldValue,
	});
};

/** Once the checkout complains about a hidden field, the customer must see it. */
const syncAddresses = (): void => {
	for (const type of ["billing", "shipping"]) {
		const hasError = document.querySelector(
			`#${type} [data-pagbank-address="hidden"].has-error, #${type} [data-pagbank-address="hidden"] .has-error`,
		);

		withAddress(hasError ? "show" : "sync", type);
	}
};

/**
 * Point out an invalid CPF or CNPJ, which WooCommerce only learns from the server when the order
 * is placed. While the customer types, only once there is nothing left to type.
 */
const checkDocument = (input: HTMLInputElement, isTyping: boolean): void => {
	const [, type, name] = input.id.match(/^(billing|shipping)-pagbank-(cpf|cnpj)$/) ?? [];
	const message = config.errors[name as "cpf" | "cnpj"];

	if (!message) {
		return;
	}

	// WooCommerce validates the field on the same events, and would clear the error.
	window.setTimeout(() => {
		const { value } = input;
		const typed = value.replace(/[^0-9a-z]/gi, "").length;
		const isValid =
			name === "cpf" ? isValidCpf(value) : isValidCnpj(value, config.alphanumeric_cnpj);

		if (
			input.isConnected &&
			typed > 0 &&
			(!isTyping || typed >= (name === "cpf" ? 11 : 14)) &&
			!isValid
		) {
			window.wp?.data?.dispatch?.("wc/store/validation")?.setValidationErrors?.({
				[`${type}_pagbank/${name}`]: { message, hidden: false },
			});
		}
	});
};

document.addEventListener("focusout", ({ target }) => {
	if (target instanceof HTMLInputElement) {
		checkDocument(target, false);
	}
});

document.addEventListener("input", (event) => {
	const target = event.target;

	if (!(target instanceof HTMLInputElement)) {
		return;
	}

	const type = addressType(target);
	const mask = config.masks.find((candidate) =>
		target.closest(`.wc-block-components-address-form__${MASK_CLASSES[candidate]}`),
	);

	if (mask && isBrazil(type)) {
		applyFieldMask(target, mask, config.alphanumeric_cnpj, setReactInputValue);
	}

	if (target.closest(".wc-block-components-address-form__postcode")) {
		withAddress("lookUp", type);
	}

	checkDocument(target, true);
});

// =============================================================================
// Address card enhancement
// =============================================================================
//
// The collapsed address card renders the address through a formatter with a
// hardcoded placeholder list, so the additional fields (number, neighborhood,
// CPF/CNPJ) never appear on it and WooCommerce offers no extension point.
// As a workaround the card DOM is post-processed with the values read from
// the cart data store: the number/neighborhood/cellphone are woven into the
// summary text and an obfuscated document line (with the Razão Social for
// legal persons) is appended. React re-renders discard the changes, so a
// MutationObserver (plus a data-store subscription)
// re-applies them; every write is equality-guarded to avoid observer loops.
// If WooCommerce changes the card markup this degrades gracefully back to
// the default summary.

const EXTRA_LINE_CLASS = "pagbank-address-card-extra";

const getCustomerData = (): {
	billingAddress?: StoreAddress;
	shippingAddress?: StoreAddress;
} => window.wp?.data?.select?.("wc/store/cart")?.getCustomerData?.() ?? {};

const cardTarget = (card: HTMLElement): "billing" | "shipping" => {
	const controls = card
		.querySelector(".wc-block-components-address-card__edit")
		?.getAttribute("aria-controls");

	if ("shipping" === controls || "billing" === controls) {
		return controls;
	}

	return card.closest("#shipping-fields, .wc-block-checkout__shipping-fields")
		? "shipping"
		: "billing";
};

/**
 * Weave the address number (after the street), the neighborhood (before the
 * city) and the cellphone (at the end) into the card summary text.
 */
const enhanceSummaryText = (text: string, address: StoreAddress): string => {
	let result = text;

	const address1 = address.address_1 ?? "";
	const number = address["pagbank/address-number"] ?? "";

	if (address1 && number) {
		const withNumber = `${address1}, ${number}`;

		if (!result.includes(withNumber) && result.startsWith(address1)) {
			result = withNumber + result.slice(address1.length);
		}
	}

	const neighborhood = address["pagbank/neighborhood"] ?? "";
	const city = address.city ?? "";

	if (neighborhood && city && !result.includes(neighborhood)) {
		const cityIndex = result.lastIndexOf(`, ${city}`);

		if (cityIndex >= 0) {
			result = `${result.slice(0, cityIndex)}, ${neighborhood}${result.slice(cityIndex)}`;
		}
	}

	// The cellphone goes at the end of the summary, the same way WooCommerce
	// appends the core phone field.
	const cellphone = address["pagbank/cellphone"] ?? "";

	if (cellphone && !result.includes(cellphone)) {
		result = `${result}, ${cellphone}`;
	}

	return result;
};

/**
 * Build the extra billing card lines: the obfuscated CPF/CNPJ, with the
 * Razão Social alongside for legal persons.
 */
const buildExtraLines = (address: StoreAddress): string[] => {
	const persontype = address["pagbank/persontype"] ?? "";
	const cnpj = address["pagbank/cnpj"] ?? "";
	const cpf = address["pagbank/cpf"] ?? "";
	const isLegalPerson = "2" === persontype || ("" === persontype && "" !== cnpj);
	const lines: string[] = [];

	const documentValue = isLegalPerson ? cnpj : cpf;

	if (documentValue) {
		let documentLine = `${isLegalPerson ? "CNPJ" : "CPF"}: ${maskDocumentForDisplay(documentValue)}`;

		if (isLegalPerson) {
			// Razão Social lives in the pagbank/company field when the store
			// hides the core company field, otherwise in the core field itself.
			const company = address["pagbank/company"] || address.company || "";

			if (company) {
				documentLine += ` (${company})`;
			}
		}

		lines.push(documentLine);
	}

	return lines;
};

/**
 * Add (or update) the extra lines on the billing address card, one
 * address-section span per line (matching the card's own markup).
 */
const upsertExtraLines = (card: HTMLElement, address: StoreAddress): void => {
	const lines = buildExtraLines(address);
	const existing = Array.from(card.querySelectorAll<HTMLElement>(`.${EXTRA_LINE_CLASS}`));

	if (
		existing.length === lines.length &&
		existing.every((element, index) => element.textContent === lines[index])
	) {
		return;
	}

	for (const element of existing) {
		element.remove();
	}

	const addressElement = card.querySelector("address");

	if (!addressElement) {
		return;
	}

	for (const text of lines) {
		const line = document.createElement("span");
		line.className = `wc-block-components-address-card__address-section ${EXTRA_LINE_CLASS}`;
		line.textContent = text;
		addressElement.appendChild(line);
	}
};

const enhanceAddressCards = (): void => {
	const data = getCustomerData();

	document.querySelectorAll<HTMLElement>(".wc-block-components-address-card").forEach((card) => {
		const target = cardTarget(card);
		const address = "shipping" === target ? data.shippingAddress : data.billingAddress;

		if (!address) {
			return;
		}

		const summary = card.querySelector<HTMLElement>(
			".wc-block-components-address-card__address-section--secondary",
		);

		if (summary) {
			const enhanced = enhanceSummaryText(summary.textContent ?? "", address);

			if (enhanced !== summary.textContent) {
				summary.textContent = enhanced;
			}
		}

		if ("billing" === target) {
			upsertExtraLines(card, address);
		}
	});
};

const applyNoNumber = (): void => {
	if (!config.no_number) {
		return;
	}

	document
		.querySelectorAll<HTMLInputElement>(
			".wc-block-components-address-form__pagbank-address-number input[type=text]",
		)
		.forEach((input) => {
			const wrapper = input.closest(
				".wc-block-components-address-form__pagbank-address-number",
			);

			if (wrapper) {
				syncNoNumber(input, wrapper, config.no_number, (value) =>
					setReactInputValue(input, value),
				);
			}
		});
};

const applyPhoneCountry = (): void => {
	const { phone } = config;

	for (const type of ["billing", "shipping"]) {
		for (const field of phone?.fields ?? []) {
			const input = addressField(type, field);

			if (phone && input instanceof HTMLInputElement) {
				syncPhoneCountry(input, phone, {
					addressCountry: () => addressField(type, "country")?.value || "BR",
					isFormatted: config.masks.includes(field),
					setValue: setReactInputValue,
				});
			}
		}
	}
};

let enhanceScheduled = false;

const scheduleEnhance = (): void => {
	if (enhanceScheduled) {
		return;
	}

	enhanceScheduled = true;

	window.requestAnimationFrame(() => {
		enhanceScheduled = false;
		enhanceAddressCards();
		applyNoNumber();
		applyPhoneCountry();
		syncAddresses();
	});
};

const initAddressCardEnhancement = (): void => {
	if (!document.querySelector(".wp-block-woocommerce-checkout")) {
		return;
	}

	new MutationObserver(scheduleEnhance).observe(document.body, {
		childList: true,
		subtree: true,
		characterData: true,
	});

	window.wp?.data?.subscribe?.(scheduleEnhance);
	scheduleEnhance();
};

if ("loading" === document.readyState) {
	document.addEventListener("DOMContentLoaded", initAddressCardEnhancement);
} else {
	initAddressCardEnhancement();
}
