import { findTestCard } from "./cards.ts";
import { type Services, takeFault } from "./context.ts";
import { ApiError, invalidParameter } from "./errors.ts";
import { type CardData, decryptCard } from "./keys.ts";
import type { ChargeInput, SplitsInput } from "./schemas.ts";
import {
	type Charge,
	type ChargeStatus,
	type Link,
	newId,
	type Order,
	type Split,
} from "./store.ts";

const API = "https://sandbox.api.pagseguro.com";
const SIMULATOR_DELAY_MS = 5 * 60 * 1000;

const PIX_TEXT =
	"00020101021226580014br.gov.bcb.pix0136mock5204000053039865802BR5909MOCK6009SAO PAULO6304";
/** Cents. R$ 250,000 was accepted and R$ 1,000,000 refused; the exact maximum is unknown. */
const BOLETO_LIMITS = [20, 25_000_000];
const BOLETO_BARCODE = "03399853012970000024227020901016278150000015000";

/** What the buyer pays by number of installments with interest, as a production account answered. */
export const INTEREST = [
	1, 1.0349, 1.0526, 1.0706, 1.0887, 1.1071, 1.1256, 1.1444, 1.1633, 1.1825, 1.2018, 1.2213,
	1.2411,
];

/** Rounded first: 1.0349 * 120000 is not exact in floating point. */
export const addInterest = (value: number, installments: number) =>
	Math.round(Number((value * INTEREST[installments]).toFixed(4)));

export const now = () => new Date().toISOString();

export const link = (
	rel: string,
	href: string,
	media = "application/json",
	type = "GET",
): Link => ({
	rel,
	href,
	media,
	type,
});

export const approvedResponse = () => ({
	code: "20000",
	message: "SUCESSO",
});

/** Only card charges carry the acquirer's data. */
const cardResponse = (code: string, message: string, reason: string) => {
	const nsu = String(Date.now());

	return {
		code,
		message,
		reference: nsu,
		raw_data: { authorization_code: nsu.slice(-6), nsu, reason_code: reason },
	};
};

const declinedResponse = (
	code = "10002",
	message = "NAO AUTORIZADO PELO EMISSOR DO CARTAO",
	reason = "70",
) => cardResponse(code, message, reason);

const summary = (total: number, paid = 0, refunded = 0) => ({ total, paid, refunded });

export function qrCodeLinks({ config }: Services, id: string): Link[] {
	return [
		link("QRCODE.PNG", `${config.publicUrl}/images/qrcode/${id}`, "image/png"),
		link("QRCODE.BASE64", `${config.publicUrl}/images/qrcode/${id}/base64`, "text/plain"),
	];
}

export const pixText = (id: string) => `${PIX_TEXT}${id.slice(-4)}`;

/** Reads and idempotent replays differ from the creation: a counter, and no empty description. */
export function readOrder(order: Order): Order {
	if (!order.charges) {
		return order;
	}

	return {
		...order,
		charges: order.charges.map(readCharge),
	};
}

export const readCharge = (charge: Charge) => ({
	...withCounter(charge),
	description: charge.description || undefined,
});

const withCounter = (charge: Charge) => ({
	...charge,
	amount: { ...charge.amount, summary: { ...charge.amount.summary, incremented: 0 } },
});

/** What a refund answers: a read that keeps the empty description and drops the ids of a Pix. */
export const refundedCharge = (charge: Charge) => {
	const { pix } = charge.payment_method as { pix?: Record<string, unknown> };

	return {
		...withCounter(charge),
		...(pix && {
			payment_method: {
				...charge.payment_method,
				pix: { ...pix, txid: undefined, end_to_end_id: undefined },
			},
		}),
	};
};

/** Creates a charge and everything it depends on: card, 3DS result and split. */
export function createCharge(
	services: Services,
	input: ChargeInput,
	accountId: string,
	orderId: string,
): Charge {
	const id = newId("CHAR");
	const method = input.payment_method;
	const { value } = input.amount;
	const charge: Charge = {
		id,
		reference_id: input.reference_id,
		status: "WAITING",
		created_at: now(),
		description: input.description ?? "",
		amount: { ...input.amount, summary: summary(value) },
		payment_method: { type: method.type },
		metadata: { ps_order_id: orderId },
		links: [link("SELF", `${API}/charges/${id}`)],
	};

	// Validated first, so a refused split never leaves a stored card behind.
	const receivers =
		input.splits && validateSplits(services, input.splits, value, accountId, method.type);

	if (method.type === "BOLETO" && (value < BOLETO_LIMITS[0] || value > BOLETO_LIMITS[1])) {
		throw new ApiError(400, [
			{
				code: "40002",
				error: "THIS CHARGE DOES NOT COMPLY WITH THE MIN AND MAX AMOUNT VALUE REQUIREMENTS",
				description: "invalid_parameter",
				parameter_name: "charges[0].amount.value",
			},
		]);
	}

	if (method.type === "PIX") {
		charge.payment_method = { type: "PIX", pix: { ...method.pix, txid: `${Date.now()}` } };
		charge.qr_code = { id: newId("QRCO"), text: pixText(id) };
		charge.payment_response = approvedResponse();
		charge.links.unshift(...qrCodeLinks(services, id));
	} else if (method.type === "BOLETO") {
		const boletoUrl = `${services.config.publicUrl}/images/boleto/${id}`;

		charge.payment_method = {
			type: "BOLETO",
			boleto: {
				...method.boleto,
				id: id.replace("CHAR_", ""),
				barcode: BOLETO_BARCODE,
				formatted_barcode: "03399.85301 29700.000242 27020.901016 2 78150000015000",
				bank_number: "0000024270209",
			},
		};
		charge.payment_response = approvedResponse();
		charge.links.unshift(
			link("SELF", `${boletoUrl}.pdf`, "application/pdf"),
			link("SELF", `${boletoUrl}.png`, "image/png"),
		);
	} else {
		chargeCard(services, charge, method);
	}

	if (input.recurring) {
		charge.recurring = input.recurring;
	}

	if (input.splits && receivers) {
		const splitId = newId("SPLI");

		services.store.state.splits[splitId] = {
			id: splitId,
			charge_id: id,
			method: input.splits.method,
			receivers,
		};
		charge.links.push(link("SPLIT", `${API}/splits/${splitId}`));
	}

	return charge;
}

type CardMethod = Extract<ChargeInput["payment_method"], { type: "CREDIT_CARD" | "DEBIT_CARD" }>;

function chargeCard({ store }: Services, charge: Charge, method: CardMethod) {
	const { card: input } = method;
	let card: CardData;

	if (input.id) {
		const stored = store.state.cards[input.id];

		if (!stored) {
			throw invalidParameter("charges[0].payment_method.card.id", "Card not found");
		}

		card = {
			number: stored.number,
			securityCode: "",
			expMonth: stored.exp_month,
			expYear: stored.exp_year,
			holder: stored.holder,
		};
	} else if (input.wallet) {
		// Only Google or Apple's keys open the token, so every wallet pays with the same approved card.
		card = {
			number: "4539620659922097",
			securityCode: "",
			expMonth: "12",
			expYear: "2030",
			holder: "Wallet Mock",
		};
	} else {
		card = decryptCard(store.state.private_key, input.encrypted ?? "");
	}

	if (method.type === "DEBIT_CARD" && !method.authentication_method) {
		throw new ApiError(400, [
			{
				code: "40002",
				error: "AUTHENTICATION IS REQUIRED FOR DEBIT CARD TRANSACTION",
				description: "invalid_parameter",
				parameter_name: "charges[0].payment_method.authentication_method",
			},
		]);
	}

	const { brand, approved, declinedAmount } = findTestCard(card.number);
	let authenticationStatus: string | undefined;
	const holder = method.holder?.name ?? card.holder;
	const responseCard: Record<string, unknown> = {
		brand,
		first_digits: card.number.slice(0, 6),
		last_digits: card.number.slice(-4),
		exp_month: card.expMonth,
		exp_year: card.expYear,
		holder: { name: holder },
		issuer: {},
		country: "BRA",
		...(input.store ? { store: true } : {}),
		...(input.wallet ? { wallet: { type: input.wallet.type } } : {}),
	};

	if (input.id || input.store) {
		const known = Object.values(store.state.cards).find(
			({ number, exp_month, exp_year }) =>
				number === card.number && exp_month === card.expMonth && exp_year === card.expYear,
		);
		const cardId = input.id ?? known?.id ?? newId("CARD");

		responseCard.id = cardId;
		store.state.cards[cardId] ??= {
			id: cardId,
			number: card.number,
			brand,
			exp_month: card.expMonth,
			exp_year: card.expYear,
			holder,
		};
	}

	charge.payment_method = {
		type: method.type,
		...(method.type === "CREDIT_CARD"
			? { installments: method.installments, capture: method.capture }
			: {}),
		card: responseCard,
		soft_descriptor: "PAGBANKMOCK",
	};

	if (method.authentication_method) {
		const authentication = store.state.threeds[method.authentication_method.id ?? ""];

		if (!authentication) {
			throw invalidParameter(
				"charges[0].payment_method.authentication_method.id",
				"3DS authentication not found",
			);
		}

		charge.payment_method.authentication_method = {
			type: "THREEDS",
			status: authentication.status,
		};
		authenticationStatus = authentication.status;
	}

	const forced = takeFault(store, "POST", "/orders", true)?.charge;

	if (forced) {
		const response =
			forced.status === "DECLINED"
				? declinedResponse(forced.code, forced.message, forced.reason_code)
				: cardResponse(forced.code, "SUCESSO", "00");

		applyStatus(charge, forced.status, response);
	} else if (method.type === "DEBIT_CARD" && authenticationStatus === "NOT_AUTHENTICATED") {
		applyStatus(charge, "DECLINED", {
			code: "20017",
			message: "TRANSACAO NAO PERMITIDA - NAO TENTE NOVAMENTE",
		});
	} else if (approved && !(authenticationStatus && charge.amount.value === declinedAmount)) {
		applyStatus(
			charge,
			method.capture ? "PAID" : "AUTHORIZED",
			cardResponse("20000", "SUCESSO", "00"),
		);
	} else {
		applyStatus(charge, "DECLINED", declinedResponse());
	}
}

export function applyStatus(
	charge: Charge,
	status: ChargeStatus,
	response?: Record<string, unknown>,
) {
	const { value } = charge.amount;

	charge.status = status;
	charge.payment_response = response ?? charge.payment_response;

	if (status === "PAID") {
		charge.paid_at = now();
		charge.amount.summary = summary(value, value);

		const { type, pix } = charge.payment_method as { type: string; pix?: object };

		if (type === "PIX") {
			charge.payment_method.pix = {
				...pix,
				end_to_end_id: `E${Date.now()}`,
				holder: { name: "API-PIX Payer Mock", tax_id: "***931180**" },
			};
		}
	}

	const { boleto } = charge.payment_method as { boleto?: object };

	if (boleto && (status === "PAID" || status === "CANCELED")) {
		charge.payment_method.boleto = { ...boleto, days_until_expiration: 10 };
	}

	// A boleto cannot be refunded, and nothing else can before it is paid.
	const cancel = `${API}/charges/${charge.id}/cancel`;

	charge.links = charge.links.filter(({ rel }) => rel !== "CHARGE.CANCEL");

	if (["PAID", "AUTHORIZED"].includes(status) && charge.payment_method.type !== "BOLETO") {
		charge.links.push(link("CHARGE.CANCEL", cancel, "application/json", "POST"));
	}
}

/** Follows PagBank's simulator table, where the amount decides what happens to a Pix or boleto. */
export function simulate(services: Services, order: Order, charge: Charge) {
	const { value } = charge.amount;
	const isPix = charge.payment_method.type === "PIX";
	const settle = (status: ChargeStatus, delay: number) =>
		setTimeout(() => {
			if (charge.status === "WAITING") {
				changeStatus(services, order, charge, status);
			}
		}, delay).unref();

	if (value <= 10_000) {
		settle("PAID", 0);
	} else if (value <= 20_000) {
		settle("PAID", SIMULATOR_DELAY_MS);
	} else if (value <= 30_000 && !isPix) {
		settle("CANCELED", SIMULATOR_DELAY_MS);
	} else if (value > 30_000 && value <= 40_000) {
		settle(isPix ? "DECLINED" : "CANCELED", 0);
	}
}

export function changeStatus(
	services: Services,
	order: Order,
	charge: Charge,
	status: ChargeStatus,
) {
	const isCard = "card" in charge.payment_method;
	const approved = isCard ? cardResponse("20000", "SUCESSO", "00") : approvedResponse();

	applyStatus(charge, status, status === "DECLINED" ? declinedResponse() : approved);
	services.store.save();
	services.webhooks.schedule(order);
}

export function refund(
	{ store }: Services,
	charge: Charge,
	amount: number | undefined,
	debits?: SplitsInput,
) {
	const { summary: current } = charge.amount;
	const remaining = current.paid - current.refunded;

	if (charge.status !== "PAID" && charge.status !== "AUTHORIZED") {
		throw new ApiError(400, [
			{
				code: "40007",
				message: "unable_refund",
				error: "unable_refund",
				description: "Invalid transaction status to refund.",
				parameter_name: `charges/${charge.id.replace("CHAR_", "").toLowerCase()}`,
			},
		]);
	}

	if (charge.status === "AUTHORIZED") {
		charge.status = "CANCELED";
		return;
	}

	const value = amount ?? remaining;

	if (value > remaining) {
		throw invalidParameter("amount.value", `The refundable amount is ${remaining}`);
	}

	const split = Object.values(store.state.splits).find(
		({ charge_id }) => charge_id === charge.id,
	);

	if (split) {
		debitReceivers(split, value, charge.amount.value, value === remaining, debits);
	}

	current.refunded += value;

	if (current.refunded === current.paid) {
		charge.status = "CANCELED";
		charge.links = charge.links.filter(({ rel }) => rel !== "CHARGE.CANCEL");
	}
}

/** Debits a refund from who the request names, or from every receiver in proportion, the store taking the rounding. */
function debitReceivers(
	split: Split,
	value: number,
	total: number,
	isLast: boolean,
	debits?: SplitsInput,
) {
	const fail = (error: string, description: string) =>
		new ApiError(400, [{ code: "40002", error, description }]);
	const same = (a: string, b: string) => a.toUpperCase() === b.toUpperCase();

	if (!debits) {
		if (split.customized && !isLast) {
			throw fail(
				"INVALID_RECEIVERS_LIST",
				"The receivers must be informed after a customized refund.",
			);
		}

		let rest = value;

		for (const receiver of split.receivers) {
			if (receiver.type === "SECONDARY") {
				const left = receiver.amount.value - (receiver.refunded ?? 0);
				const debit = isLast ? left : Math.floor((value * receiver.amount.value) / total);

				receiver.refunded = (receiver.refunded ?? 0) + debit;
				rest -= debit;
			}
		}

		for (const receiver of split.receivers) {
			if (receiver.type === "PRIMARY") {
				receiver.refunded = (receiver.refunded ?? 0) + rest;
			}
		}

		return;
	}

	const sum = debits.receivers.reduce((carry, { amount }) => carry + amount.value, 0);

	if (sum !== value) {
		throw fail(
			sum > value ? "AMOUNT_TOO_LARGE" : "AMOUNT_TOO_SMALL",
			"The sum of the amounts of each receiver must equal the total amount of the transaction.",
		);
	}

	const targets = debits.receivers.map(({ account, amount }) => ({
		receiver: split.receivers.find((candidate) => same(candidate.account.id, account.id)),
		value: amount.value,
	}));

	if (
		debits.method !== "FIXED" ||
		targets.some(({ receiver, value: debit }) => !receiver || debit <= 0) ||
		new Set(targets.map(({ receiver }) => receiver)).size !== targets.length
	) {
		throw fail("INVALID_RECEIVERS_LIST", "The receivers must be the ones of the split.");
	}

	for (const { receiver, value: debit } of targets) {
		if (receiver) {
			receiver.refunded = (receiver.refunded ?? 0) + debit;
		}
	}

	split.customized = true;
}

/** The least the store must keep in the sandbox, in cents. Production charges the fees of the account's plan. */
const SPLIT_FEES = { CREDIT_CARD: 6, DEBIT_CARD: 6, PIX: 10, BOLETO: 114 };

function validateSplits(
	{ store }: Services,
	{ method, receivers }: SplitsInput,
	total: number,
	accountId: string,
	paymentType: keyof typeof SPLIT_FEES,
) {
	const fail = (error: string, description: string, parameter?: string) =>
		new ApiError(400, [
			{
				code: "40002",
				error,
				description,
				...(parameter && { parameter_name: parameter }),
			},
		]);
	const max = store.state.settings.max_split_receivers;
	const ids = receivers.map(({ account }) => account.id.toUpperCase());
	const sum = receivers.reduce((carry, { amount }) => carry + amount.value, 0);
	const expected = method === "FIXED" ? total : 100;
	const empty = receivers.findIndex(({ amount }) => amount.value <= 0);
	const unknown = receivers.find(({ account }) => /^ACCO_[9-]+$/i.test(account.id));
	const primary = receivers.find(
		({ account }) => account.id.toUpperCase() === accountId.toUpperCase(),
	);

	if (empty >= 0) {
		throw fail(
			"INVALID_AMOUNT",
			"Receivers amount must be positive and non-zero.",
			`charges[0].splits.receivers[${empty}].amount.value`,
		);
	}

	if (receivers.length < 2) {
		throw fail(
			"INVALID_MIN_RECEIVERS",
			"At least two receivers must be informed in a split payment.",
		);
	}

	if (max > 0 && receivers.length > max) {
		throw fail("INVALID_MAX_RECEIVERS", `At most ${max} receivers are allowed`);
	}

	if (new Set(ids).size !== ids.length) {
		throw fail("INVALID_RECEIVERS_LIST", "Each split receiver must be informed only once.");
	}

	if (!primary) {
		throw fail(
			"INVALID_RECEIVERS_LIST",
			"Primary seller must be informed in the receivers list.",
		);
	}

	if (sum !== expected) {
		throw fail(
			sum > expected ? "AMOUNT_TOO_LARGE" : "AMOUNT_TOO_SMALL",
			"The sum of the amounts of each receiver must equal the total amount of the transaction.",
		);
	}

	if (unknown) {
		throw fail(
			"INVALID_ID",
			`The receiver ${unknown.account.id} was not found.`,
			"charges[0].receivers.account.id",
		);
	}

	if (method === "FIXED" && primary.amount.value < SPLIT_FEES[paymentType]) {
		throw fail(
			"AMOUNT_TOO_SMALL",
			"PagSeguro fees are charged from the primary receiver, who must has enough value to cover these fees in the transaction.",
		);
	}

	return receivers.map(({ account, amount, configurations }) => {
		const custody = (configurations as { custody?: { apply?: boolean } } | undefined)?.custody;

		return {
			account: { id: account.id },
			amount: { value: amount.value },
			type:
				account.id.toUpperCase() === accountId.toUpperCase()
					? ("PRIMARY" as const)
					: ("SECONDARY" as const),
			custody: custody?.apply ? ("HELD" as const) : ("NONE" as const),
		};
	});
}
