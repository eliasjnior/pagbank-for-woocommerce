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
 * - CPF, CNPJ and cellphone inputs are masked as the customer types, and
 *   prefilled values are formatted on load.
 *
 * Uses delegated listeners so the behavior survives the classic checkout DOM
 * churn (`updated_checkout` fragment replacements).
 */

import jQuery from "jquery";

import {
	caretPositionForCount,
	countSignificantChars,
	formatCellphone,
	formatCnpj,
	formatCpf,
} from "@/shared/masks";
import { syncNoNumber } from "@/shared/no-number";

interface CheckoutFieldsConfig {
	alphanumeric_cnpj: boolean;
	document: boolean;
	cellphone: boolean;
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
}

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
	cellphone: true,
	person_type: "",
	address_fields: ["number", "neighborhood", "cellphone"],
	company: true,
	extras: {},
	no_number: "",
};

const applyMask = (
	input: HTMLInputElement,
	format: (value: string) => string,
	isAlphanumeric: boolean,
): void => {
	const caret = input.selectionStart ?? input.value.length;
	const significantBefore = countSignificantChars(input.value, caret, isAlphanumeric);
	const formatted = format(input.value);

	if (formatted === input.value) {
		return;
	}

	input.value = formatted;

	const newCaret = caretPositionForCount(formatted, significantBefore, isAlphanumeric);
	input.setSelectionRange(newCaret, newCaret);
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
};

/**
 * Format prefilled values (e.g. from customer meta) on load.
 */
const formatPrefilledValues = (): void => {
	if (config.document) {
		const cpf = document.getElementById("billing_cpf") as HTMLInputElement | null;
		if (cpf?.value) {
			cpf.value = formatCpf(cpf.value);
		}

		const cnpj = document.getElementById("billing_cnpj") as HTMLInputElement | null;
		if (cnpj?.value) {
			cnpj.value = formatCnpj(cnpj.value, config.alphanumeric_cnpj);
		}
	}

	if (config.cellphone) {
		const cellphone = document.getElementById("billing_cellphone") as HTMLInputElement | null;
		if (cellphone?.value) {
			cellphone.value = formatCellphone(cellphone.value);
		}
	}
};

const init = (): void => {
	applyVisibility();

	formatPrefilledValues();
};

document.addEventListener("input", (event) => {
	const target = event.target;

	if (!(target instanceof HTMLInputElement)) {
		return;
	}

	if (config.document && target.id === "billing_cpf") {
		applyMask(target, formatCpf, false);
		return;
	}

	if (config.document && target.id === "billing_cnpj") {
		applyMask(
			target,
			(value) => formatCnpj(value, config.alphanumeric_cnpj),
			config.alphanumeric_cnpj,
		);
		return;
	}

	if (config.cellphone && target.id === "billing_cellphone") {
		applyMask(target, formatCellphone, false);
		return;
	}

	if (["billing_number", "shipping_number"].includes(target.id)) {
		applyNoNumber();
	}
});

document.addEventListener("change", (event) => {
	const target = event.target;

	const isWatchedField =
		(target instanceof HTMLSelectElement || target instanceof HTMLInputElement) &&
		[
			"billing_persontype",
			"billing_ie_indicator",
			"billing_country",
			"shipping_country",
		].includes(target.id);

	if (isWatchedField) {
		applyVisibility();
	}
});

if (document.readyState === "loading") {
	document.addEventListener("DOMContentLoaded", init);
} else {
	init();
}

// Re-apply after WooCommerce re-renders checkout fragments or address fields.
jQuery(document.body).on("updated_checkout country_to_state_changed", applyVisibility);
