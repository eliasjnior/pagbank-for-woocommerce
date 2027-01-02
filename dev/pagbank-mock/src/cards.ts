/**
 * PagBank's sandbox test cards. Only the ones made for 3DS can be authenticated, and those are
 * declined by amount: https://developer.pagbank.com.br/reference/cartoes-de-teste and
 * https://developer.pagbank.com.br/reference/criar-pagar-pedido-com-3ds-validacao-pagbank
 */
export type ThreeDSBehaviour =
	"frictionless" | "challenge" | "not_authenticated" | "not_supported" | "change_payment_method";

export interface TestCard {
	number: string;
	brand: string;
	approved: boolean;
	threeds: ThreeDSBehaviour;
	/** Amount that declines a charge authenticated by 3DS; without 3DS it is approved. */
	declinedAmount?: number;
}

export const TEST_CARDS: TestCard[] = [
	{ number: "4539620659922097", brand: "visa", approved: true, threeds: "not_supported" },
	{ number: "4929291898380766", brand: "visa", approved: false, threeds: "not_supported" },
	{ number: "5240082975622454", brand: "mastercard", approved: true, threeds: "not_supported" },
	{ number: "5530062640663264", brand: "mastercard", approved: false, threeds: "not_supported" },
	{ number: "345817690311361", brand: "amex", approved: true, threeds: "not_supported" },
	{ number: "372938001199778", brand: "amex", approved: false, threeds: "not_supported" },
	{ number: "4514161122113757", brand: "elo", approved: true, threeds: "not_supported" },
	{ number: "4389350446134811", brand: "elo", approved: false, threeds: "not_supported" },
	{ number: "6062828598919021", brand: "hipercard", approved: true, threeds: "not_supported" },
	{ number: "6062822916014409", brand: "hipercard", approved: false, threeds: "not_supported" },
	{
		number: "4000000000002701",
		brand: "visa",
		approved: true,
		threeds: "frictionless",
		declinedAmount: 4001,
	},
	{
		number: "5200000000001005",
		brand: "mastercard",
		approved: true,
		threeds: "frictionless",
		declinedAmount: 5201,
	},
	{
		number: "6505050000001000",
		brand: "elo",
		approved: true,
		threeds: "frictionless",
		declinedAmount: 4001,
	},
	{
		number: "4000000000002503",
		brand: "visa",
		approved: true,
		threeds: "challenge",
		declinedAmount: 4003,
	},
	{
		number: "5200000000001096",
		brand: "mastercard",
		approved: true,
		threeds: "challenge",
		declinedAmount: 5206,
	},
	{
		number: "6505050000001091",
		brand: "elo",
		approved: true,
		threeds: "challenge",
		declinedAmount: 6501,
	},
	{
		number: "4000000000002370",
		brand: "visa",
		approved: true,
		threeds: "not_authenticated",
		declinedAmount: 4000,
	},
	{
		number: "5200000000001104",
		brand: "mastercard",
		approved: true,
		threeds: "not_authenticated",
		declinedAmount: 5204,
	},
	{
		number: "6505050000001109",
		brand: "elo",
		approved: true,
		threeds: "not_authenticated",
		declinedAmount: 6509,
	},
	{ number: "4000000000002925", brand: "visa", approved: true, threeds: "not_supported" },
	{ number: "5200000000001013", brand: "mastercard", approved: true, threeds: "not_supported" },
	{ number: "6505050000001018", brand: "elo", approved: true, threeds: "not_supported" },
];

export function findTestCard(number: string): TestCard {
	return (
		TEST_CARDS.find((card) => card.number === number) ?? {
			number,
			brand: brandOf(number),
			approved: true,
			threeds: "not_supported",
		}
	);
}

export function brandOf(number: string): string {
	const known = TEST_CARDS.find((card) => card.number.startsWith(number.slice(0, 6)));

	if (known) {
		return known.brand;
	}

	if (/^3[47]/.test(number)) {
		return "amex";
	}

	return /^(5[1-5]|2[2-7])/.test(number) ? "mastercard" : "visa";
}
