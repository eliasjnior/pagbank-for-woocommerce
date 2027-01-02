/**
 * Person type toggle and input masks for the native classic-checkout fields.
 *
 * - The document fields (person type, CPF, CNPJ, Razão Social) are only
 *   visible when the billing country is Brazil, mirroring the Blocks
 *   checkout behavior.
 * - The `billing_persontype` selector toggles between the CPF field (Pessoa
 *   física) and the CNPJ + Razão Social fields (Pessoa jurídica).
 * - The optional fields (IE, IM, RG, date of birth, gender) follow the country,
 *   the person type and, for the IE, whether the company is a taxpayer.
 * - CPF, CNPJ, cellphone and, if the store wants it, postal code and phone are
 *   masked as the customer types, and prefilled values are formatted on load.
 * - The postal code fills in the address, if the store wants it.
 * - An invalid CPF, CNPJ or postal code is pointed out right away, as on the
 *   Blocks checkout. The server still has the last word.
 *
 * Uses delegated listeners so the behavior survives the classic checkout DOM
 * churn (`updated_checkout` fragment replacements).
 */

import jQuery from "jquery";

import { createAddressLookup, type LookupConfig } from "@/shared/address-lookup";
import { isValidCnpj, isValidCpf } from "@/shared/documents";
import { applyFieldMask, type Mask } from "@/shared/masks";
import { syncNoNumber } from "@/shared/no-number";
import { type PhoneCountryConfig, syncPhoneCountry } from "@/shared/phone-country";

interface CheckoutFieldsConfig {
	alphanumeric_cnpj: boolean;
	document: boolean;
	/** The fields formatted while the customer types. */
	masks: Mask[];
	/** How to look an address up by postal code, or null when the store does not. */
	lookup: LookupConfig | null;
	/** The country selector of the phones, or null without it. */
	phone: PhoneCountryConfig | null;
	/** The only person type the store sells to, or empty when the customer chooses. */
	person_type: "" | "1" | "2";
	/** Suffixes of the address fields that are ours. */
	address_fields: string[];
	/** Whether the company name is only for companies. */
	company: boolean;
	/** The optional fields that are ours, by suffix. */
	extras: Record<string, { person_type: "" | "1" | "2"; required: boolean }>;
	/** Label of the checkbox of an address without number, or empty without it. */
	no_number: string;
	/** What to say about an invalid value, only for the fields that are ours to check. */
	errors: Partial<Record<CheckedField, string>>;
}

type CheckedField = "cpf" | "cnpj" | "postcode";

declare global {
	interface Window {
		PagBankCheckoutFieldsConfig?: CheckoutFieldsConfig;
	}
}

// The fallback mirrors the PHP defaults (the alphanumeric CNPJ feature flag
// defaults to enabled), in case the inline config script is stripped by an
// optimizer plugin.
const config: CheckoutFieldsConfig = window.PagBankCheckoutFieldsConfig ?? {
	alphanumeric_cnpj: true,
	document: true,
	masks: ["cpf", "cnpj", "cellphone"],
	lookup: null,
	phone: null,
	person_type: "",
	address_fields: ["number", "neighborhood", "cellphone"],
	company: true,
	extras: {},
	no_number: "",
	errors: {},
};

const setPlainValue = (input: HTMLInputElement, value: string): void => {
	input.value = value;
};

/** The mask of an input, if it is ours to format and the address is in Brazil. */
const maskFor = (id: string): Mask | undefined => {
	const [, type, field] = id.match(/^(billing|shipping)_(.+)$/) ?? [];
	const mask = config.masks.find((candidate) => candidate === field);

	return mask && countryIsBrazil(type as "billing" | "shipping") ? mask : undefined;
};

/**
 * Show or hide a checkout field wrapper and toggle its required marker.
 */
const toggleFieldVisibility = (wrapperId: string, visible: boolean, required: boolean): void => {
	const wrapper = document.getElementById(wrapperId);

	if (!wrapper) {
		return;
	}

	wrapper.style.display = visible ? "" : "none";

	const label = wrapper.querySelector("label");

	if (!label) {
		return;
	}

	// Modern WooCommerce renders the marker as span.required; older versions
	// and some themes use abbr.required. Optional fields get span.optional.
	const marker = label.querySelector("abbr.required, span.required, span.optional");
	const isRequiredMarker = marker?.classList.contains("required") ?? false;

	if (required && visible) {
		if (!isRequiredMarker) {
			marker?.remove();
			label.insertAdjacentHTML(
				"beforeend",
				' <span class="required" aria-hidden="true">*</span>',
			);
		}
	} else if (isRequiredMarker) {
		marker?.remove();
	}
};

/**
 * Check if the selected country of an address is Brazil.
 *
 * When the store sells to a single country, WooCommerce renders
 * `#{type}_country` as a hidden input instead of a select. When the field
 * is absent entirely, assume Brazil (fail open — server-side validation only
 * applies to Brazil anyway).
 */
const countryIsBrazil = (type: "billing" | "shipping"): boolean => {
	const country = document.getElementById(`${type}_country`) as
		| HTMLSelectElement
		| HTMLInputElement
		| null;

	return !country || country.value === "BR";
};

/**
 * Apply the document fields visibility.
 *
 * The whole group (person type, CPF, CNPJ, Razão Social) only appears when
 * the billing country is Brazil — mirroring the Blocks checkout, where the
 * `pagbank/*` document fields are hidden for other countries. For Brazil,
 * Pessoa física shows CPF; Pessoa jurídica shows CNPJ and Razão Social.
 */
const fieldValue = (id: string): string =>
	(document.getElementById(id) as HTMLSelectElement | HTMLInputElement | null)?.value ?? "";

const isLegalPerson = (): boolean =>
	(config.person_type || fieldValue("billing_persontype")) === "2";

const applyPersonTypeVisibility = (): void => {
	if (!document.getElementById("billing_persontype")) {
		return;
	}

	if (!countryIsBrazil("billing")) {
		toggleFieldVisibility("billing_persontype_field", false, false);
		toggleFieldVisibility("billing_cpf_field", false, false);
		toggleFieldVisibility("billing_cnpj_field", false, false);

		if (config.company) {
			toggleFieldVisibility("billing_company_field", false, false);
		}

		return;
	}

	toggleFieldVisibility("billing_persontype_field", true, true);
	toggleFieldVisibility("billing_cpf_field", !isLegalPerson(), true);
	toggleFieldVisibility("billing_cnpj_field", isLegalPerson(), true);

	if (config.company) {
		toggleFieldVisibility("billing_company_field", isLegalPerson(), true);
	}
};

/**
 * Show the optional fields to whom they belong. The number of the state
 * registration only exists for a company that says it is a taxpayer.
 */
const applyExtrasVisibility = (): void => {
	for (const [key, { person_type, required }] of Object.entries(config.extras)) {
		const visible =
			countryIsBrazil("billing") &&
			(person_type === "" || (person_type === "2") === isLegalPerson()) &&
			(key !== "ie" || fieldValue("billing_ie_indicator") === "1");

		toggleFieldVisibility(`billing_${key}_field`, visible, required);
	}
};

const applyNoNumber = (): void => {
	if (!config.no_number) {
		return;
	}

	for (const type of ["billing", "shipping"]) {
		const input = document.getElementById(`${type}_number`);
		const wrapper = document.getElementById(`${type}_number_field`);

		if (input instanceof HTMLInputElement && wrapper) {
			syncNoNumber(input, wrapper, config.no_number, (value) => {
				input.value = value;
				input.dispatchEvent(new Event("input", { bubbles: true }));
				input.dispatchEvent(new Event("change", { bubbles: true }));
			});
		}
	}
};

/**
 * Hide the address fields that only exist in Brazil from the other countries.
 */
const applyAddressVisibility = (): void => {
	for (const type of ["billing", "shipping"] as const) {
		for (const field of config.address_fields) {
			const wrapper = document.getElementById(`${type}_${field}_field`);

			if (wrapper) {
				wrapper.style.display = countryIsBrazil(type) ? "" : "none";
			}
		}
	}
};

const applyVisibility = (): void => {
	if (config.document) {
		applyPersonTypeVisibility();
	}

	applyAddressVisibility();
	applyExtrasVisibility();
	applyNoNumber();
	withAddresses("sync");
};

/**
 * Format prefilled values (e.g. from customer meta) on load.
 */
const formatPrefilledValues = (): void => {
	for (const type of ["billing", "shipping"]) {
		for (const field of config.masks) {
			const input = document.getElementById(`${type}_${field}`);
			const mask = maskFor(`${type}_${field}`);

			if (input instanceof HTMLInputElement && input.value && mask) {
				applyFieldMask(input, mask, config.alphanumeric_cnpj, setPlainValue);
			}
		}
	}
};

const addressLookup = config.lookup ? createAddressLookup(config.lookup) : null;

const withAddress = (action: "lookUp" | "sync" | "show", type: "billing" | "shipping"): void => {
	const postcode = document.getElementById(`${type}_postcode`);

	if (!(postcode instanceof HTMLInputElement)) {
		return;
	}

	addressLookup?.[action](type, {
		postcode,
		isBrazil: () => countryIsBrazil(type),
		field: (name) =>
			document.getElementById(`${type}_${name}`) as
				| HTMLInputElement
				| HTMLSelectElement
				| null,
		rows: (name) => {
			const row = document.getElementById(`${type}_${name}_field`);

			return row ? [row] : [];
		},
		setValue: (field, value) => {
			field.value = value;
			// WooCommerce and its state selector only listen through jQuery.
			jQuery(field).trigger("change");
		},
	});
};

const withAddresses = (action: "sync" | "show"): void => {
	withAddress(action, "billing");
	withAddress(action, "shipping");
};

/** When each field is complete, and whether its value is right. */
const CHECKS: Record<CheckedField, { length: number; isValid: (value: string) => boolean }> = {
	cpf: { length: 11, isValid: isValidCpf },
	cnpj: { length: 14, isValid: (value) => isValidCnpj(value, config.alphanumeric_cnpj) },
	postcode: { length: 8, isValid: (value) => /^\d{5}-?\d{3}$/.test(value.trim()) },
};

const ERROR_CLASS = "pagbank-field-error";
// Names of WooCommerce, which removes the message and the mark by itself when the customer types.
const INLINE_ERROR_CLASS = "checkout-inline-error-message";

/**
 * Point out an invalid value below its field. While the customer types, only
 * once there is nothing left to type.
 */
const checkField = (input: HTMLInputElement, isTyping: boolean): void => {
	const [, type, name] = input.id.match(/^(billing|shipping)_(cpf|cnpj|postcode)$/) ?? [];
	const message = config.errors[name as CheckedField];
	const row = input.closest(".form-row");

	if (!message || !row) {
		return;
	}

	const { length, isValid } = CHECKS[name as CheckedField];
	const typed = input.value.replace(/[^0-9a-z]/gi, "").length;
	const isWrong =
		typed > 0 &&
		(!isTyping || typed >= length) &&
		countryIsBrazil(type as "billing" | "shipping") &&
		!isValid(input.value);
	const shown = row.querySelector(`.${ERROR_CLASS}`);

	if (!isWrong) {
		if (shown) {
			shown.remove();
			row.classList.remove("woocommerce-invalid");
			input.removeAttribute("aria-invalid");
			input.removeAttribute("aria-describedby");
		}

		return;
	}

	row.classList.remove("woocommerce-validated");
	row.classList.add("woocommerce-invalid");
	input.setAttribute("aria-invalid", "true");
	input.setAttribute("aria-describedby", `${input.id}_description`);

	if (!shown) {
		// The one of the server, after a refused order, says the same.
		row.querySelector(`.${INLINE_ERROR_CLASS}`)?.remove();

		const error = document.createElement("p");

		error.id = `${input.id}_description`;
		error.className = `${INLINE_ERROR_CLASS} ${ERROR_CLASS}`;
		error.setAttribute("role", "alert");
		error.textContent = message;
		row.append(error);
	}
};

const applyPhoneCountry = (): void => {
	for (const type of ["billing", "shipping"] as const) {
		for (const field of config.phone?.fields ?? []) {
			const input = document.getElementById(`${type}_${field}`);

			if (config.phone && input instanceof HTMLInputElement && input.type !== "hidden") {
				syncPhoneCountry(input, config.phone, {
					addressCountry: () =>
						(document.getElementById(`${type}_country`) as HTMLSelectElement | null)
							?.value || "BR",
					isFormatted: config.masks.includes(field),
					setValue: (element, value) => {
						element.value = value;
						element.dispatchEvent(new Event("input", { bubbles: true }));
					},
				});
			}
		}
	}
};

const init = (): void => {
	applyVisibility();

	formatPrefilledValues();
	applyPhoneCountry();
};

document.addEventListener("input", (event) => {
	const target = event.target;

	if (!(target instanceof HTMLInputElement)) {
		return;
	}

	const mask = maskFor(target.id);

	if (mask) {
		applyFieldMask(target, mask, config.alphanumeric_cnpj, setPlainValue);
	}

	if (target.id === "billing_postcode" || target.id === "shipping_postcode") {
		withAddress("lookUp", target.id === "billing_postcode" ? "billing" : "shipping");
	}

	if (["billing_number", "shipping_number"].includes(target.id)) {
		applyNoNumber();
	}

	checkField(target, true);
});

// Reaches the document after WooCommerce, on the form, marked any filled field as valid.
jQuery(document).on(
	"focusout change validate",
	"#billing_cpf, #billing_cnpj, #billing_postcode, #shipping_postcode",
	({ target }) => checkField(target as HTMLInputElement, false),
);

// SelectWoo triggers its changes through jQuery, which native listeners never get.
jQuery(document).on(
	"change",
	"#billing_persontype, #billing_ie_indicator, #billing_country, #shipping_country",
	() => {
		applyVisibility();
		applyPhoneCountry();

		// The postal code of another country has its own rules.
		for (const type of ["billing", "shipping"]) {
			const postcode = document.getElementById(`${type}_postcode`);

			if (postcode instanceof HTMLInputElement) {
				checkField(postcode, false);
			}
		}
	},
);

if (document.readyState === "loading") {
	document.addEventListener("DOMContentLoaded", init);
} else {
	init();
}

// Re-apply after WooCommerce re-renders checkout fragments or address fields.
jQuery(document.body).on("updated_checkout country_to_state_changed", applyVisibility);

// The errors name the fields that are missing, so the customer must see them.
jQuery(document.body).on("checkout_error", () => withAddresses("show"));
