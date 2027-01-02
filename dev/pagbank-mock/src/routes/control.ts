import { randomUUID } from "node:crypto";
import { type Context, Hono } from "hono";
import { z } from "zod";
import { APPLICATIONS, MAIN_ACCOUNT, SCOPES } from "../accounts.ts";
import { readJson, type Services } from "../context.ts";
import { CONTRACT } from "../contract.ts";
import { notFound } from "../errors.ts";
import { publicKeyOf } from "../keys.ts";
import { dashboardPage } from "../pages.ts";
import { changeStatus, refund } from "../payments.ts";
import { parse } from "../schemas.ts";
import { DEFAULT_SETTINGS, type Fault } from "../store.ts";
import { payExternally } from "./checkouts.ts";

const chargeStatus = z.enum([
	"AUTHORIZED",
	"PAID",
	"IN_ANALYSIS",
	"DECLINED",
	"CANCELED",
	"WAITING",
]);

const faultSchema = z.object({
	label: z.string().default("Custom"),
	method: z.string().default("POST"),
	path: z.string().default("^/orders$"),
	remaining: z.int().min(1).default(1),
	status: z.int().min(200).max(599).optional(),
	body: z.unknown().optional(),
	delay_ms: z.int().min(0).max(60_000).optional(),
	charge: z
		.object({
			status: chargeStatus,
			code: z.string(),
			message: z.string().optional(),
			reason_code: z.string().optional(),
		})
		.optional(),
});

const settingsSchema = z
	.object({
		simulator: z.boolean(),
		webhooks: z.boolean(),
		charge_lookup_fails: z.boolean(),
		max_split_receivers: z.int().min(0),
		threeds: z.enum([
			"card",
			"frictionless",
			"challenge",
			"not_authenticated",
			"not_supported",
			"change_payment_method",
		]),
	})
	.partial();

const error = (code: string, name: string, description: string, parameter_name?: string) => ({
	error_messages: [{ code, error: name, description, parameter_name }],
});

const refundUnavailable = (description: string) => ({
	error_messages: [
		{
			code: "40008",
			message: "refund_temporarily_unavailable",
			description,
			error: "refund_temporarily_unavailable",
		},
	],
});

const decline = (code: string, message: string, reason_code?: string) => ({
	charge: { status: "DECLINED" as const, code, message, reason_code },
});

/** Situations the plugin treats differently, one click away on the dashboard. */
export const PRESETS: Record<string, z.input<typeof faultSchema>> = {
	"card-in-review": { label: "Card in review", charge: { status: "IN_ANALYSIS", code: "20000" } },
	"card-antifraud": {
		label: "Card declined by antifraud",
		...decline("10000", "NAO AUTORIZADO"),
	},
	"card-3ds-refused": {
		label: "Card declined after a refused 3DS",
		...decline("10000", "NAO AUTORIZADO PELO PAGSEGURO"),
	},
	"card-no-funds": { label: "Card without funds", ...decline("20003", "SALDO INSUFICIENTE") },
	"card-merchant": {
		label: "Card declined: store problem",
		...decline("10004", "TRANSACAO NAO PERMITIDA"),
	},
	"card-lost": { label: "Card reported lost", ...decline("20017", "NAO AUTORIZADO", "41") },
	"pix-key": {
		label: "Account without a Pix key",
		status: 400,
		body: error("40010", "pix_key_not_found", "Pix key not found"),
	},
	"invalid-tax-id": {
		label: "Invalid CPF/CNPJ",
		status: 400,
		body: error("40002", "invalid_parameter", "must be a valid CPF or CNPJ", "customer.tax_id"),
	},
	unauthorized: {
		label: "Token refused (401)",
		status: 401,
		body: error("UNAUTHORIZED", "unauthorized", "Invalid credential"),
	},
	forbidden: {
		label: "Forbidden (403)",
		status: 403,
		body: error("40300", "forbidden", "Access denied"),
	},
	"server-error": {
		label: "PagBank down (500)",
		status: 500,
		body: error("50000", "internal_server_error", "Internal server error"),
	},
	timeout: { label: "Timeout (20 s)", delay_ms: 20_000 },
	"refund-too-early": {
		label: "Refund right after the payment",
		path: "^/charges/[^/]+/cancel$",
		status: 400,
		body: refundUnavailable("Transaction is not found."),
	},
	"refund-in-progress": {
		label: "Refund while another is in progress",
		path: "^/charges/[^/]+/cancel$",
		status: 400,
		body: refundUnavailable("There is a refund in progress. Try again in a few minutes."),
	},
	"refund-balance": {
		label: "Refund without balance",
		path: "^/charges/[^/]+/cancel$",
		status: 400,
		body: refundUnavailable("Insufficient balance to refund transaction."),
	},
	"refresh-refused": {
		label: "Token refresh refused",
		path: "^/oauth2/refresh$",
		status: 400,
		body: error("41004", "invalid_grant", "Invalid refresh token"),
	},
};

/** Not part of PagBank: how the dashboard and the tests drive the mock. */
export function controlRoutes(services: Services) {
	const { store, webhooks } = services;
	const app = new Hono();

	const done = (c: Context, body: object = { ok: true }) =>
		c.req.header("accept")?.includes("text/html") ? c.redirect("/", 303) : c.json(body);

	const addFault = (input: unknown): Fault => {
		const fault = { id: randomUUID(), ...parse(faultSchema, input) };

		store.state.faults.push(fault);
		store.save();

		return fault;
	};

	const findOrder = (id: string) => {
		const order = store.state.orders[id];

		if (!order) {
			throw notFound("Order");
		}

		return order;
	};

	app.get("/", (c) => c.html(dashboardPage(store.state, PRESETS)));
	app.get("/__mock/health", (c) => c.json({ ok: true }));
	app.get("/__mock/contract", (c) => c.json(CONTRACT));
	app.get("/__mock/orders", (c) => c.json(Object.values(store.state.orders).reverse()));
	app.get("/__mock/splits", (c) => c.json(Object.values(store.state.splits).reverse()));
	app.get("/__mock/log", (c) => c.json(store.state.log));

	/** What the plugin stores after a successful OAuth, ready for its option. */
	app.post("/__mock/connection", (c) => {
		const environment = c.req.query("environment") === "production" ? "production" : "sandbox";
		const token = store.issueToken(MAIN_ACCOUNT.id, SCOPES);

		return c.json({
			application_id: APPLICATIONS[environment],
			environment,
			token_type: "Bearer",
			access_token: token.access_token,
			expiration_date: new Date(token.expires_at).toISOString().replace(/\.\d+Z$/, "Z"),
			refresh_token: token.refresh_token,
			scope: token.scope,
			account_id: token.account_id,
			public_key: publicKeyOf(store.state.private_key),
		});
	});

	app.post("/__mock/reset", (c) => {
		store.reset();

		return done(c);
	});

	app.get("/__mock/settings", (c) => c.json(store.state.settings));

	app.put("/__mock/settings", async (c) => {
		Object.assign(store.state.settings, parse(settingsSchema, await readJson(c)));
		store.save();

		return c.json(store.state.settings);
	});

	app.post("/__mock/settings", async (c) => {
		const form = await c.req.parseBody();

		store.state.settings = {
			...DEFAULT_SETTINGS,
			...parse(settingsSchema, {
				simulator: form.simulator === "on",
				webhooks: form.webhooks === "on",
				charge_lookup_fails: form.charge_lookup_fails === "on",
				max_split_receivers: Number(form.max_split_receivers),
				threeds: form.threeds,
			}),
		};
		store.save();

		return done(c);
	});

	app.get("/__mock/faults", (c) => c.json(store.state.faults));

	app.post("/__mock/faults", async (c) => c.json(addFault(await readJson(c)), 201));

	app.post("/__mock/faults/clear", (c) => {
		store.state.faults = [];
		store.save();

		return done(c);
	});

	app.post("/__mock/faults/:preset", (c) => {
		const preset = PRESETS[c.req.param("preset")];

		if (!preset) {
			throw notFound("Preset");
		}

		return done(c, addFault(preset));
	});

	app.post("/__mock/orders/:id/webhook", async (c) => {
		const statuses = await webhooks.send(findOrder(c.req.param("id")));

		return done(c, { statuses });
	});

	app.post("/__mock/orders/:id/refund", (c) => {
		const order = findOrder(c.req.param("id"));

		for (const charge of order.charges ?? []) {
			refund(services, charge, undefined);
		}

		store.save();
		webhooks.schedule(order);

		return done(c, order);
	});

	app.post("/__mock/orders/:id/:status", (c) => {
		const order = findOrder(c.req.param("id"));
		const status = parse(chargeStatus, c.req.param("status").toUpperCase());

		if (!order.charges && status === "PAID") {
			payExternally(services, order);
		}

		for (const charge of order.charges ?? []) {
			if (charge.status !== status) {
				changeStatus(services, order, charge, status);
			}
		}

		return done(c, order);
	});

	return app;
}
