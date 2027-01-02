import { createHash } from "node:crypto";
import { Hono } from "hono";
import type { ContentfulStatusCode } from "hono/utils/http-status";
import { type Config, type Services, takeFault } from "./context.ts";
import { ApiError } from "./errors.ts";
import { placeholderImage } from "./pages.ts";
import { readOrder } from "./payments.ts";
import { checkoutRoutes } from "./routes/checkouts.ts";
import { controlRoutes } from "./routes/control.ts";
import { oauthRoutes } from "./routes/oauth.ts";
import { orderRoutes } from "./routes/orders.ts";
import { postcodeRoutes } from "./routes/postcodes.ts";
import { threedsRoutes } from "./routes/threeds.ts";
import type { Order, Store } from "./store.ts";
import { type WebhookOptions, Webhooks } from "./webhooks.ts";

/** Paths PagBank and the postal code services serve; the rest are the mock's own pages. */
const API_PATHS =
	/^\/(orders|charges|checkouts|splits|public-keys|oauth2|checkout-sdk|viacep|brasilapi)(\/|$)/;

/** PagBank's firewall answers 403 to what looks like an attack, product names included. */
const API_REFUSED =
	/<(script|iframe|img)\b|\bon\w+=\w+\(|\bunion select\b|\bdrop table\b|\bor 1=1\b/i;

const parseBody = (text: string): unknown => {
	try {
		return JSON.parse(text);
	} catch {
		return text;
	}
};

/** PagBank answers an empty 500 when a text within its length limit has more than 255 bytes. */
const hasOversizedText = (requestBody: string) => {
	const { items, shipping } = (parseBody(requestBody) ?? {}) as {
		items?: Array<{ name?: string }>;
		shipping?: { address?: { street?: string } };
	};
	const texts = [
		...(Array.isArray(items) ? items.map(({ name }) => name) : []),
		shipping?.address?.street,
	];

	return texts.some(
		(text) => typeof text === "string" && text.length <= 200 && Buffer.byteLength(text) > 255,
	);
};

export function createApp(store: Store, config: Config, webhookOptions: WebhookOptions) {
	const webhooks = new Webhooks(store, webhookOptions);
	const services: Services = { store, webhooks, config };
	const app = new Hono();

	app.use("*", async (c, next) => {
		const { path, method } = c.req;

		if (!API_PATHS.test(path) || method === "OPTIONS") {
			return next();
		}

		const requestBody = await c.req.text();
		const key = c.req.header("x-idempotency-key");
		const idempotencyKey = key && method === "POST" ? `${path}|${key}` : undefined;
		const hash = createHash("sha256").update(requestBody).digest("hex");
		const previous = idempotencyKey ? store.state.idempotency[idempotencyKey] : undefined;
		const isRefund = path.endsWith("/cancel");
		const fault = previous ? undefined : takeFault(store, method, path, false);

		if (fault?.delay_ms) {
			await new Promise((resolve) => setTimeout(resolve, fault.delay_ms));
		}

		if (previous && isRefund) {
			c.res = c.json(
				new ApiError(409, [
					{
						code: "40005",
						message: "Charge already exists",
						error: "Charge already exists",
						description: "idempotency_key_in_use",
						parameter_name: "x-idempotency-key",
					},
				]).body,
				409,
			);
		} else if (API_REFUSED.test(requestBody)) {
			c.res = c.json({ message: "Forbidden" }, 403);
		} else if (path === "/orders" && method === "POST" && hasOversizedText(requestBody)) {
			c.res = c.body(null, 500);
		} else if (previous && previous.hash !== hash) {
			c.res = c.json(
				new ApiError(409, [
					{
						code: "IDEMPOTENCY_CONFLICT",
						description: "request body must be the same as the original request",
						parameter_name: "x-idempotency-key",
					},
				]).body,
				409,
			);
		} else if (previous) {
			const body = path === "/orders" ? readOrder(previous.body as Order) : previous.body;

			c.res = c.json(body as object, previous.status as ContentfulStatusCode);
		} else if (fault?.status) {
			c.res = c.json((fault.body ?? {}) as object, fault.status as ContentfulStatusCode);
		} else {
			await next();
		}

		const responseBody = parseBody(await c.res.clone().text());

		// Only a refund uses up its key when it fails; an order accepts the corrected request.
		if (idempotencyKey && !previous && (c.res.ok || isRefund)) {
			store.state.idempotency[idempotencyKey] = {
				hash,
				status: c.res.status,
				body: responseBody,
			};
		}

		store.log({
			kind: "api",
			method,
			path: path + new URL(c.req.url).search,
			status: c.res.status,
			request: parseBody(requestBody),
			response: responseBody,
		});
	});

	app.onError((error, c) => {
		if (error instanceof ApiError) {
			return c.json(error.body, error.status);
		}

		console.error(error);

		return c.json({ error_messages: [{ code: "50000", description: String(error) }] }, 500);
	});

	app.get("/images/:kind/:id/base64", (c) =>
		c.text(Buffer.from(placeholderImage("QR code")).toString("base64")),
	);
	app.get("/images/:kind/:id", (c) =>
		c.body(placeholderImage(c.req.param("kind") === "boleto" ? "Boleto" : "QR code"), 200, {
			"Content-Type": "image/svg+xml",
		}),
	);

	app.route("/", controlRoutes(services));
	app.route("/", orderRoutes(services));
	app.route("/", checkoutRoutes(services));
	app.route("/", oauthRoutes(services));
	app.route("/", threedsRoutes(services));
	app.route("/", postcodeRoutes());

	return app;
}
