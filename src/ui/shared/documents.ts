/**
 * Check digits of the CPF and of the CNPJ, by the rules of `src/core/Validators`.
 */

import { sanitizeCnpj, sanitizeCpf } from "./masks";

/** Weights go from 2 upwards, from right to left, and start over after `maxWeight`. */
const checkDigit = (base: string, maxWeight: number): string => {
	const sum = [...base].reverse().reduce(
		// Letters count as their ASCII code minus 48, as the digits do.
		(total, char, index) => total + (char.charCodeAt(0) - 48) * ((index % (maxWeight - 1)) + 2),
		0,
	);
	const remainder = sum % 11;

	return String(remainder < 2 ? 0 : 11 - remainder);
};

const hasCheckDigits = (value: string, length: number, maxWeight: number): boolean => {
	if (value.length !== length || /^(.)\1+$/.test(value)) {
		return false;
	}

	const base = value.slice(0, -2);
	const first = checkDigit(base, maxWeight);

	return value === base + first + checkDigit(base + first, maxWeight);
};

export const isValidCpf = (value: string): boolean => hasCheckDigits(sanitizeCpf(value), 11, 11);

export const isValidCnpj = (value: string, alphanumeric: boolean): boolean =>
	hasCheckDigits(sanitizeCnpj(value, alphanumeric), 14, 9);
