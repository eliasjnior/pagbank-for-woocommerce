import { z } from "zod";
import { ApiError } from "./errors.ts";

const REFUSED = "invalid_parameter";
const RANGE = "must be between 1 and 99999";
const cents = z.int().min(0);
const positiveCents = z.int().min(1);
export const ACCOUNT_ID = /^ACCO_[0-9A-F]{8}(-[0-9A-F]{4}){3}-[0-9A-F]{12}$/i;

const url = z.url({ protocol: /^https?$/ });

/** CPF or CNPJ check digits; letters of the alphanumeric CNPJ count as their ASCII code minus 48. */
function isTaxId(value: string): boolean {
	if (!/^(\d{11}|[0-9A-Z]{12}\d{2})$/.test(value) || /^(.)\1+$/.test(value)) {
		return false;
	}

	const maxWeight = value.length === 11 ? 11 : 9;

	return [value.length - 2, value.length - 1].every((position) => {
		let sum = 0;

		for (let i = 0; i < position; i++) {
			sum += (value.charCodeAt(i) - 48) * (2 + ((position - 1 - i) % (maxWeight - 1)));
		}

		const digit = 11 - (sum % 11);

		return Number(value[position]) === (digit > 9 ? 0 : digit);
	});
}

const taxId = z.string().refine(isTaxId, { message: "must be a valid CPF or CNPJ" });

const address = z.looseObject({
	street: z.string().min(1).max(160),
	number: z.string().min(1).max(20),
	complement: z.string().min(1).max(40).optional(),
	locality: z.string().min(1).max(60),
	city: z.string().min(1).max(90),
	region_code: z.string().length(2),
	country: z.literal("BRA"),
	postal_code: z.string().regex(/^\d{8}$/),
});

const customer = z.looseObject({
	name: z.string().min(1).max(120, "must have at most 120 characters"),
	email: z.email().min(5).max(60),
	tax_id: taxId,
	phones: z
		.array(
			z.looseObject({
				country: z.string().regex(/^\d{1,3}$/),
				area: z.string().regex(/^\d{2}$/),
				number: z.string().regex(/^\d{8,9}$/),
			}),
		)
		.optional(),
});

const item = z.looseObject({
	name: z.string().min(1).max(200, "must have at most 200 characters"),
	quantity: z.int(RANGE).min(1, RANGE).max(99_999, RANGE),
	unit_amount: positiveCents,
});

const items = z.array(item).min(1, "must have at least 1 element");

const splits = z.looseObject({
	method: z.enum(["FIXED", "PERCENTAGE"]),
	receivers: z.array(
		z.looseObject({
			account: z.looseObject({ id: z.string().regex(ACCOUNT_ID) }),
			// Zero has an error of its own, in validateSplits().
			amount: z.looseObject({ value: z.int().min(0) }),
		}),
	),
});

export type SplitsInput = z.infer<typeof splits>;

const card = z
	.looseObject({
		encrypted: z.string().min(1).optional(),
		id: z.string().min(1).optional(),
		store: z.boolean().optional(),
		wallet: z
			.looseObject({ type: z.enum(["GOOGLE_PAY", "APPLE_PAY"]), key: z.string().min(1) })
			.optional(),
	})
	.refine(({ encrypted, id, wallet }) => [encrypted, id, wallet].filter(Boolean).length === 1, {
		message: "Send either encrypted, id or wallet",
	});

const holder = z.looseObject({ name: z.string().min(1).optional(), tax_id: z.string().optional() });

const cardMethod = {
	installments: z.int().min(1).max(18),
	capture: z.boolean(),
	card,
	holder: holder.optional(),
	authentication_method: z
		.looseObject({ type: z.enum(["THREEDS", "INAPP"]), id: z.string().optional() })
		.optional(),
};

const paymentMethod = z.discriminatedUnion("type", [
	z.looseObject({ type: z.literal("CREDIT_CARD"), ...cardMethod }),
	z.looseObject({ type: z.literal("DEBIT_CARD"), ...cardMethod }),
	z.looseObject({
		type: z.literal("PIX"),
		pix: z.looseObject({ expiration_date: z.string().min(1) }),
	}),
	z.looseObject({
		type: z.literal("BOLETO"),
		boleto: z.looseObject({
			due_date: z.iso.date(),
			instruction_lines: z.looseObject({ line_1: z.string().max(75, REFUSED) }).optional(),
			holder: z.looseObject({
				name: z.string().min(1).max(100, REFUSED),
				tax_id: taxId,
				// Required, with neither capital letters nor "+", which customer.email accepts.
				email: z.preprocess(
					(email) => email ?? "",
					z.string().regex(/^[a-z0-9._-]+@[a-z0-9.-]+$/, REFUSED),
				),
				address: address.extend({
					street: z.string().min(1).max(100, REFUSED),
					region: z.string().min(1),
				}),
			}),
		}),
	}),
]);

/** Interest the buyer pays, which `amount.value` already includes. */
const fees = z.looseObject({
	buyer: z.looseObject({
		interest: z.looseObject({ total: positiveCents, installments: z.int().min(1) }),
	}),
});

const charge = z
	.looseObject({
		reference_id: z.string().max(200).optional(),
		description: z.string().max(100, REFUSED).optional(),
		amount: z.looseObject({
			value: positiveCents,
			currency: z.literal("BRL"),
			fees: fees.optional(),
		}),
		payment_method: paymentMethod,
		recurring: z.looseObject({ type: z.enum(["INITIAL", "SUBSEQUENT"]) }).optional(),
		splits: splits.optional(),
	})
	.superRefine(({ amount, payment_method }, context) => {
		const interest = amount.fees?.buyer.interest;

		if (!interest) {
			return;
		}

		const installments =
			payment_method.type === "CREDIT_CARD" ? payment_method.installments : 1;
		const refuse = (field: string) =>
			context.addIssue({
				code: "custom",
				message: REFUSED,
				path: ["amount", "fees", "buyer", "interest", field],
			});

		if (interest.total >= amount.value) {
			refuse("total");
		}

		// Equal when the store pays the interest of none of them.
		if (interest.installments > installments) {
			refuse("installments");
		}
	});

export type ChargeInput = z.infer<typeof charge>;

const amount = z.looseObject({ value: positiveCents });

export const orderSchema = z
	.looseObject({
		reference_id: z.string().max(200),
		customer,
		items,
		shipping: z.looseObject({ address }).optional(),
		charges: z.array(charge).min(1).optional(),
		qr_codes: z.array(z.looseObject({ amount })).min(1).optional(),
		deep_links: z
			.array(z.looseObject({ amount, redirect_url: url }))
			.min(1)
			.optional(),
		notification_urls: z.array(url).optional(),
	})
	.refine((order) => order.charges || order.qr_codes || order.deep_links, {
		message: "required_parameter",
		path: ["charges"],
	});

export type OrderInput = z.infer<typeof orderSchema>;

export const checkoutSchema = z.looseObject({
	reference_id: z.string().max(200),
	customer: customer.optional(),
	items,
	expiration_date: z.string().optional(),
	additional_amount: cents.optional(),
	discount_amount: cents.optional(),
	shipping: z
		.looseObject({
			type: z.enum(["FIXED", "FREE", "CALCULATE"]),
			amount: cents.optional(),
			address: address.optional(),
		})
		.optional(),
	redirect_url: url.optional(),
	return_url: url.optional(),
	notification_urls: z.array(url).optional(),
	payment_notification_urls: z.array(url).optional(),
});

export type CheckoutInput = z.infer<typeof checkoutSchema>;

export const cancelSchema = z.looseObject({
	amount: amount.optional(),
	splits: splits.optional(),
});

const parameterName = (path: PropertyKey[]) =>
	path.reduce<string>(
		(name, key) =>
			typeof key === "number"
				? `${name}[${key}]`
				: name
					? `${name}.${String(key)}`
					: String(key),
		"",
	);

/** Name of an item PagBank takes in /orders and refuses in /checkouts. */
export const isCheckoutItemName = (name: string) => name.length <= 100 && !/<[^>]*>/.test(name);

/** Validates a body, answering like PagBank: one error_messages entry per invalid field. */
export function parse<T>(schema: z.ZodType<T>, body: unknown): T {
	const result = schema.safeParse(body);

	if (result.success) {
		return result.data;
	}

	throw new ApiError(
		400,
		result.error.issues.map((issue) => {
			const missing = issue.code === "invalid_type" && issue.message.includes("undefined");

			return {
				code: missing ? "40001" : "40002",
				description: missing ? "must not be null" : issue.message,
				parameter_name: parameterName(issue.path),
			};
		}),
	);
}
