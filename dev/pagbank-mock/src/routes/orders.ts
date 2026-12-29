import { Hono } from "hono";
import { brandOf } from "../cards.ts";
import { authenticate, readJson, type Services } from "../context.ts";
import { STATUS } from "../contract.ts";
import { ApiError, invalidParameter, notFound } from "../errors.ts";
import {
	createCharge,
	link,
	now,
	pixText,
	qrCodeLinks,
	readCharge,
	readOrder,
	refund,
	refundedCharge,
	simulate,
} from "../payments.ts";
import { cancelSchema, orderSchema, parse } from "../schemas.ts";
import { newId, type Order } from "../store.ts";

/** What the buyer pays by number of installments with interest, as a production account answered. */
const INTEREST = [
	1, 1.0349, 1.0526, 1.0706, 1.0887, 1.1071, 1.1256, 1.1444, 1.1633, 1.1825, 1.2018, 1.2213,
	1.2411,
];
const MINIMUM_INSTALLMENT = 500;
/** What the seller pays without installments, in cents, as the same account answered. Debit cards have no quote. */
const SELLER_FEES: Record<string, (value: number) => number> = {
	CREDIT_CARD: (value) => Math.round(value * 0.0439 + 40),
	PIX: (value) => Math.round(value * 0.0099),
	BOLETO: () => 299,
};
/** What each number of installments adds to that fee, less the interest of the buyer; 11 and 12 are extrapolated. */
const INSTALLMENTS_COST = [
	0, 0, 0.0432, 0.057, 0.0705, 0.0838, 0.0968, 0.1097, 0.1222, 0.1345, 0.1465, 0.1583, 0.17,
];
const API = "https://sandbox.api.pagseguro.com";

export function orderRoutes(services: Services) {
	const { store, webhooks, config } = services;
	const app = new Hono();

	app.post("/orders", async (c) => {
		const { account_id } = authenticate(c, store);
		const input = parse(orderSchema, await readJson(c));
		const id = newId("ORDE");
		const { charges, qr_codes, deep_links, notification_urls = [], ...rest } = input;
		const order: Order = {
			...rest,
			id,
			reference_id: input.reference_id,
			created_at: now(),
			notification_urls,
			links: [
				link("SELF", `${API}/orders/${id}`),
				link("PAY", `${API}/orders/${id}/pay`, "application/json", "POST"),
			],
		};
		const expiration = new Date(Date.now() + 24 * 60 * 60 * 1000).toISOString();

		if (charges) {
			order.charges = charges.map((charge) => createCharge(services, charge, account_id, id));
		}

		if (qr_codes) {
			order.qr_codes = qr_codes.map((qrCode) => {
				const qrCodeId = newId("QRCO");

				return {
					arrangements: ["PIX"],
					...qrCode,
					id: qrCodeId,
					expiration_date: expiration,
					text: pixText(qrCodeId),
					links: qrCodeLinks(services, id),
				};
			});
		}

		if (deep_links) {
			order.deep_links = deep_links.map((deepLink) => ({
				...deepLink,
				url: `${config.publicUrl}/deeplink/${id}`,
			}));
		}

		store.state.orders[id] = order;
		store.save();

		for (const charge of order.charges ?? []) {
			webhooks.schedule(order);

			if (charge.status === "WAITING" && store.state.settings.simulator) {
				simulate(services, order, charge);
			}
		}

		return c.json(order, STATUS.order);
	});

	app.get("/orders/:id", (c) => {
		authenticate(c, store);

		const order = store.state.orders[c.req.param("id")];

		if (!order) {
			throw notFound("Order");
		}

		return c.json(readOrder(order));
	});

	app.get("/charges/fees/calculate", (c) => {
		authenticate(c, store);

		const number = (name: string, fallback: number) => {
			const raw = c.req.query(name);
			const value = raw === undefined || raw === "" ? fallback : Number(raw);

			if (!Number.isInteger(value) || value < 0) {
				throw invalidParameter(name);
			}

			return value;
		};
		const value = number("value", 0);
		const max = number("max_installments", 12);
		const free = number("max_installments_no_interest", 0);

		if (value < 1) {
			throw invalidParameter("value");
		}

		if (free === 1) {
			throw new ApiError(400, [
				{
					error: "max_installments_no_interest_must_not_be_1",
					description:
						"Parameter max_installments_no_interest should be equal 0 or greater than 1.",
					parameter_name: "max_installments_no_interest",
				},
			]);
		}

		if (max >= INTEREST.length) {
			throw new ApiError(404, [
				{
					error: "fees_not_configured",
					description:
						"User does not have configured fees for these parameters, contact your account manager.",
					parameter_name: "payment_methods",
				},
			]);
		}

		const method = c.req.query("payment_methods") ?? "CREDIT_CARD";
		const showsSeller = c.req.query("show_seller_fees") === "true";

		if (!SELLER_FEES[method] && method !== "DEBIT_CARD") {
			throw invalidParameter("payment_methods");
		}

		if (method === "DEBIT_CARD") {
			return c.json({ payment_methods: {} });
		}

		const sellerFee = SELLER_FEES[method](value);

		if (method !== "CREDIT_CARD") {
			const fees = showsSeller ? { fees: { seller: { total: sellerFee } } } : {};

			return c.json({
				payment_methods: {
					[method.toLowerCase()]: { amount: { value, ...fees, currency: "BRL" } },
				},
			});
		}

		const plans = Array.from({ length: Math.max(1, max) }, (_, index) => {
			const installments = index + 1;
			const charged = installments === 1 ? 0 : Math.max(0, installments - free);
			// Rounded first: 1.0349 * 120000 is not exact in floating point.
			const total = Math.round(Number((value * INTEREST[charged]).toFixed(4)));
			const cost = Math.round(value * INSTALLMENTS_COST[installments]);
			const seller = sellerFee + Math.max(0, cost - (total - value));
			const fees = {
				...(charged > 0
					? { buyer: { interest: { total: total - value, installments: charged } } }
					: {}),
				...(showsSeller ? { seller: { total: seller } } : {}),
			};

			return {
				installments,
				installment_value: Math.round(total / installments),
				interest_free: charged === 0,
				amount: {
					value: total,
					...(Object.keys(fees).length ? { fees } : {}),
					currency: "BRL",
				},
			};
		}).filter(
			({ installments, installment_value }) =>
				installments === 1 || installment_value >= MINIMUM_INSTALLMENT,
		);

		return c.json({
			payment_methods: {
				credit_card: {
					[brandOf(c.req.query("credit_card_bin") ?? "")]: { installment_plans: plans },
				},
			},
		});
	});

	app.get("/charges/:id", (c) => {
		if (store.state.settings.charge_lookup_fails) {
			return c.body(null, 400);
		}

		authenticate(c, store);

		const found = store.findCharge(c.req.param("id"));

		if (!found) {
			throw new ApiError(404, [
				{ code: "resource_not_found", message: "Resource not found." },
			]);
		}

		return c.json(readCharge(found.charge));
	});

	app.post("/charges/:id/cancel", async (c) => {
		authenticate(c, store);

		const { amount } = parse(cancelSchema, await readJson(c));
		const found = store.findCharge(c.req.param("id"));

		if (!found) {
			return c.body(null, 404);
		}

		refund(found.charge, amount?.value);
		store.save();
		webhooks.schedule(found.order);

		return c.json(refundedCharge(found.charge), STATUS.cancel);
	});

	app.get("/splits/:id", (c) => {
		authenticate(c, store);

		const split = store.state.splits[c.req.param("id")];

		if (!split) {
			throw notFound("Split");
		}

		return c.json({
			id: split.id,
			method: split.method,
			receivers: split.receivers.map(({ custody: _, ...receiver }) => ({
				payment: { id: split.charge_id },
				...receiver,
			})),
			links: [link("SELF", `${API}/splits/${split.id}`)],
		});
	});

	app.post("/splits/:id/custody/release", async (c) => {
		const { account_id } = authenticate(c, store);
		const split = store.state.splits[c.req.param("id")];
		const body = (await readJson(c)) as { receivers?: Array<{ account?: { id?: string } }> };

		if (!split) {
			throw notFound("Split");
		}

		const owner = split.receivers.find(({ type }) => type === "PRIMARY");

		if (owner?.account.id.toUpperCase() !== account_id.toUpperCase()) {
			throw new ApiError(403, [
				{
					code: "40300",
					error: "forbidden",
					description: "Only the charge owner can release it",
				},
			]);
		}

		for (const { account } of body.receivers ?? []) {
			const receiver = split.receivers.find(({ account: { id } }) => id === account?.id);

			if (receiver?.custody !== "HELD") {
				throw invalidParameter("receivers.account.id", "No amount held for this receiver");
			}

			receiver.custody = "RELEASED";
		}

		store.save();

		return c.body(null, 200);
	});

	return app;
}
