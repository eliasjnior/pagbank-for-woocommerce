/**
 * Mirror of ApiHelpers::sanitize_pagbank_name and pick_pagbank_full_name (PHP),
 * so the 3DS payload built in the browser carries the same names the order API
 * receives.
 */

const RULES: [RegExp, string][] = [
	[/’/g, "'"],
	[/\p{N}+/gu, ""],
	[/[^\p{L}\p{M}\s'-]+/gu, " "],
	// Apostrophes and hyphens only count inside a word.
	[/(?<![\p{L}\p{M}])['-]+|['-]+(?![\p{L}\p{M}])/gu, " "],
	[/\s+/gu, " "],
];

export const sanitizePagBankName = (name: string): string =>
	RULES.reduce(
		(value, [pattern, replacement]) => value.replace(pattern, replacement),
		name,
	).trim();

/**
 * Sanitize each candidate and return the first with a first name and a surname,
 * which PagBank requires, or else the first non-empty one.
 */
export const toPagBankCustomerName = (...candidates: (string | undefined)[]): string => {
	const names = candidates.map((name) => sanitizePagBankName(name ?? "")).filter(Boolean);

	return names.find((name) => name.includes(" ")) ?? names[0] ?? "";
};
