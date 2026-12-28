/**
 * Mirror of ApiHelpers::sanitize_pagbank_name and pick_pagbank_full_name (PHP),
 * so the 3DS payload built in the browser carries the same names the order API
 * receives.
 */

const PERSON_RULES: [RegExp, string][] = [
	[/’/g, "'"],
	[/\p{N}+/gu, ""],
	[/[^\p{L}\p{M}\s'-]+/gu, " "],
	// Apostrophes and hyphens only count inside a word.
	[/(?<![\p{L}\p{M}])['-]+|['-]+(?![\p{L}\p{M}])/gu, " "],
	[/\s+/gu, " "],
];

/** A company may have digits in its name, such as "3M do Brasil". */
const COMPANY_RULES: [RegExp, string][] = [
	[/’/g, "'"],
	[/[^\p{L}\p{M}\p{N}\s'-]+/gu, " "],
	[/(?<![\p{L}\p{M}\p{N}])['-]+|['-]+(?![\p{L}\p{M}\p{N}])/gu, " "],
	[/\s+/gu, " "],
];

export const sanitizePagBankName = (name: string, isCompany = false): string =>
	(isCompany ? COMPANY_RULES : PERSON_RULES)
		.reduce((value, [pattern, replacement]) => value.replace(pattern, replacement), name)
		.trim();

/**
 * Sanitize each candidate and return the first with a first name and a surname,
 * which PagBank requires, or else the first non-empty one.
 */
export const toPagBankCustomerName = (...candidates: (string | undefined)[]): string => {
	const names = candidates.map((name) => sanitizePagBankName(name ?? "")).filter(Boolean);

	return names.find((name) => name.includes(" ")) ?? names[0] ?? "";
};

interface Buyer {
	/** "1" (CPF), "2" (CNPJ) or empty in a store that asks for only one of them. */
	personType?: string;
	/** Whatever document the customer typed, when it may be a CNPJ. */
	document?: string;
	company?: string;
}

/** The name of the company that buys, or empty when a person does. */
export const toPagBankCompanyName = ({ personType, document, company }: Buyer): string => {
	const isCompany = personType
		? personType === "2"
		: (document ?? "").replace(/[^0-9A-Za-z]/g, "").length === 14;

	return isCompany ? sanitizePagBankName(company ?? "", true) : "";
};
