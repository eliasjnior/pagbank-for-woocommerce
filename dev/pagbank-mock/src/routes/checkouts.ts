import { Hono } from "hono";
import { authenticate, readJson, type Services } from "../context.ts";
import { STATUS } from "../contract.ts";
import { ApiError, notFound } from "../errors.ts";
import { checkoutPage, deepLinkPage, PAGE_INSTALLMENTS } from "../pages.ts";
import {
	addInterest,
	applyStatus,
	approvedResponse,
	changeStatus,
	link,
	now,
} from "../payments.ts";
import { type CheckoutInput, checkoutSchema, isCheckoutItemName, parse } from "../schemas.ts";
import { type Charge, type Checkout, newId, type Order } from "../store.ts";

const METHODS = ["CREDIT_CARD", "DEBIT_CARD", "PIX", "BOLETO"];

/** A charge made on PagBank's side, where the store never sent the payment data. */
export function externalCharge(order: Order, type: string, value: number): Charge {
	const id = newId("CHAR");
	const charge: Charge = {
		id,
		reference_id: order.reference_id,
		status: "WAITING",
		created_at: now(),
		amount: { value, currency: "BRL", summary: { total: value, paid: 0, refunded: 0 } },
		payment_method: { type },
		metadata: { ps_order_id: order.id },
		links: [link("SELF", `https://sandbox.api.pagseguro.com/charges/${id}`)],
	};

	order.charges = [charge];

	return charge;
}

/** /checkouts has its own error format, without a code. */
const CHECKOUT_ERRORS = {
	invalid_length: "Field with invalid length. Please check the documentation.",
	invalid_value: "Field has an invalid value. Please check the documentation.",
	field_cannot_be_empty: "Field cannot be empty.",
	invalid_discount_value: "Informed discount value is invalid. Please check the documentation.",
};

const invalidField = (error: keyof typeof CHECKOUT_ERRORS, parameter_name: string) =>
	new ApiError(400, [{ error, description: CHECKOUT_ERRORS[error], parameter_name }]);

export function checkoutRoutes(services: Services) {
	const { store, config, webhooks } = services;
	const app = new Hono();

	const present = (checkout: Checkout) => ({
		id: checkout.id,
		customer_modifiable: true,
		additional_amount: 0,
		discount_amount: 0,
		origin: "CHECKOUT_WEB",
		...checkout.request,
		created_at: checkout.created_at,
		status: checkout.status,
		...(checkout.order_id ? { orders: [{ id: checkout.order_id }] } : {}),
		links: [
			{
				rel: "PAY",
				href: `${config.publicUrl}/pagamento?code=${checkout.id}`,
				method: "GET",
			},
			{
				rel: "SELF",
				href: `https://sandbox.api.pagseguro.com/checkouts/${checkout.id}`,
				method: "GET",
			},
			{
				rel: "INACTIVATE",
				href: `https://sandbox.api.pagseguro.com/checkouts/${checkout.id}/inactivate`,
				method: "POST",
			},
		],
	});

	const find = (id: string | undefined) => {
		const checkout = store.state.checkouts[id ?? ""];

		if (!checkout) {
			throw notFound("Checkout");
		}

		return checkout;
	};

	app.post("/checkouts", async (c) => {
		authenticate(c, store, true);

		const body = await readJson(c);

		if (Array.isArray((body as CheckoutInput).items) && !(body as CheckoutInput).items.length) {
			throw invalidField("field_cannot_be_empty", "items");
		}

		const input = parse(checkoutSchema, body);
		const items = input.items.reduce((sum, item) => sum + item.unit_amount * item.quantity, 0);
		const total =
			items +
			(input.shipping?.amount ?? 0) +
			(input.additional_amount ?? 0) -
			(input.discount_amount ?? 0);

		const refused = input.items.findIndex(({ name }) => !isCheckoutItemName(name));

		if (refused >= 0) {
			throw invalidField(
				input.items[refused].name.length > 100 ? "invalid_length" : "invalid_value",
				`items[${refused}].name`,
			);
		}

		// Shipping does not count: a coupon that pays for every item is refused.
		if (input.discount_amount && input.discount_amount >= items) {
			throw invalidField("invalid_discount_value", "discount_amount");
		}

		const checkout: Checkout = {
			id: newId("CHEC"),
			status: "ACTIVE",
			total,
			request: input,
			created_at: now(),
		};

		store.state.checkouts[checkout.id] = checkout;
		store.save();

		return c.json(present(checkout), STATUS.checkout);
	});

	app.get("/checkouts/:id", (c) => {
		authenticate(c, store, true);

		return c.json(present(find(c.req.param("id"))));
	});

	app.post("/checkouts/:id/inactivate", (c) => {
		authenticate(c, store, true);

		const checkout = find(c.req.param("id"));

		checkout.status = "INACTIVE";
		store.save();

		const url = `https://sandbox.api.pagseguro.com/checkouts/${checkout.id}`;

		return c.json({
			id: checkout.id,
			status: checkout.status,
			links: [
				{ rel: "SELF", href: url, method: "GET" },
				{ rel: "ACTIVATE", href: `${url}/activate`, method: "POST" },
			],
		});
	});

	app.get("/pagamento", (c) => c.html(checkoutPage(find(c.req.query("code")))));

	app.post("/pagamento", async (c) => {
		const checkout = find(c.req.query("code"));
		const form = await c.req.parseBody();
		const method = String(form.method);
		const outcome = String(form.outcome);
		const input = checkout.request as CheckoutInput;

		if (checkout.status !== "ACTIVE" || !METHODS.includes(method)) {
			return c.html(checkoutPage(checkout), 409);
		}

		const id = newId("ORDE");
		const order: Order = {
			id,
			reference_id: input.reference_id,
			created_at: now(),
			customer: input.customer,
			items: input.items,
			shipping: input.shipping,
			checkout_id: checkout.id,
			notification_urls: input.payment_notification_urls ?? input.notification_urls ?? [],
			links: [link("SELF", `https://sandbox.api.pagseguro.com/orders/${id}`)],
		};
		const installments = method === "CREDIT_CARD" ? Number(form.installments ?? 1) : 1;

		if (!PAGE_INSTALLMENTS.includes(installments)) {
			return c.html(checkoutPage(checkout), 400);
		}

		const value = installments > 1 ? addInterest(checkout.total, installments) : checkout.total;
		const charge = externalCharge(order, method, value);

		if (method === "CREDIT_CARD") {
			charge.payment_method.installments = installments;
		}

		if (installments > 1) {
			charge.amount.fees = {
				buyer: { interest: { total: value - checkout.total, installments } },
			};
		}

		store.state.orders[id] = order;
		checkout.order_id = id;

		if (outcome === "WAITING") {
			charge.payment_response = approvedResponse();
			webhooks.schedule(order);
		} else {
			changeStatus(services, order, charge, outcome === "DECLINED" ? "DECLINED" : "PAID");
		}

		// PagBank lets the customer try again after a decline.
		checkout.status = outcome === "DECLINED" ? "ACTIVE" : "PAID";
		store.save();

		return c.redirect(input.redirect_url ?? input.return_url ?? config.publicUrl, 303);
	});

	app.get("/deeplink/:id", (c) => {
		const order = store.state.orders[c.req.param("id")];

		if (!order) {
			throw notFound("Order");
		}

		return c.html(deepLinkPage(order));
	});

	app.post("/deeplink/:id", (c) => {
		const order = store.state.orders[c.req.param("id")];

		if (!order) {
			throw notFound("Order");
		}

		payExternally(services, order);

		const [deepLink] = (order.deep_links ?? []) as Array<{ redirect_url?: string }>;

		return c.redirect(deepLink?.redirect_url ?? config.publicUrl, 303);
	});

	return app;
}

/** Pays an order created with a QR code or a deep link, which has no charge until then. */
export function payExternally(services: Services, order: Order) {
	if (order.charges) {
		return;
	}

	const [source] = (order.qr_codes ?? order.deep_links ?? []) as Array<{
		amount: { value: number };
		arrangements?: string[];
	}>;
	const charge = externalCharge(
		order,
		source.arrangements?.includes("PIX") ? "PIX" : "PAGBANK",
		source.amount.value,
	);

	applyStatus(charge, "PAID", approvedResponse());
	services.store.save();
	services.webhooks.schedule(order);
}
