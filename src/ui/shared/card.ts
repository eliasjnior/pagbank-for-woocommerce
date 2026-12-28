import cardValidator from "card-validator";

/** Brands with a logo in `styles/public/_card-brands.scss`; the others show a generic card. */
const BRANDS: Record<string, string> = {
	visa: "visa",
	mastercard: "mastercard",
	elo: "elo",
	"american-express": "amex",
	hipercard: "hipercard",
	"diners-club": "diners",
};

/** Brand of a full or partial card number, empty while unknown. */
export const detectCardBrand = (number: string): string => {
	const digits = number.replace(/\D/g, "");
	const type = digits === "" ? undefined : cardValidator.number(digits).card?.type;

	return (type && BRANDS[type]) || "";
};

/** Number of a saved card, with bullets in place of the digits that are not stored. */
export const formatSavedCardNumber = (brand: string, last4: string): string =>
	brand === "amex" ? `•••• •••••• •${last4}` : `•••• •••• •••• ${last4}`;

/** Card number as printed on the card, with bullets in place of the missing digits. */
export const formatPreviewNumber = (number: string): string => {
	const isAmex = detectCardBrand(number) === "amex";
	const digits = number
		.replace(/\D/g, "")
		.slice(0, isAmex ? 15 : 16)
		.padEnd(isAmex ? 15 : 16, "•");
	const groups = isAmex
		? [digits.slice(0, 4), digits.slice(4, 10), digits.slice(10)]
		: [digits.slice(0, 4), digits.slice(4, 8), digits.slice(8, 12), digits.slice(12)];

	return groups.join(" ");
};
