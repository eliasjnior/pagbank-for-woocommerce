import assert from "node:assert/strict";
import { constants, createHash, createPublicKey, publicEncrypt } from "node:crypto";
import { readFileSync } from "node:fs";
import { createServer, type Server } from "node:http";
import type { AddressInfo } from "node:net";
import { join } from "node:path";
import { after, before, beforeEach, test } from "node:test";
import { createApp } from "../src/app.ts";
import { Store } from "../src/store.ts";

const PUBLIC_URL = "http://mock.test";
const HOLDER = "Cliente Teste";
const store = new Store();
let app: ReturnType<typeof createApp>;
let receiver: Server;
let connection: {
	access_token: string;
	refresh_token: string;
	public_key: string;
	account_id: string;
};
let webhooks: Array<{ url?: string; host?: string; type?: string; body: Record<string, never> }> =
	[];

// biome-ignore lint/suspicious/noExplicitAny: response bodies are asserted field by field
type Json = any;

async function call(method: string, path: string, body?: unknown, headers: HeadersInit = {}) {
	const response = await app.request(path, {
		method,
		headers: { Authorization: connection?.access_token ?? "", ...headers },
		body: body === undefined ? undefined : JSON.stringify(body),
	});
	const text = await response.text();
	let json: Json = text;

	try {
		json = JSON.parse(text);
	} catch {}

	return { status: response.status, json, headers: response.headers };
}

const encrypt = (number: string) =>
	publicEncrypt(
		{
			key: createPublicKey({
				key: Buffer.from(connection.public_key, "base64"),
				format: "der",
				type: "spki",
			}),
			padding: constants.RSA_PKCS1_PADDING,
		},
		Buffer.from(`${number};123;12;2030;${HOLDER};${Date.now()}`),
	).toString("base64");

const APPROVED = "4539620659922097";
const DECLINED = "4929291898380766";

const order = (charge?: object, extra: object = {}) => ({
	reference_id: "10:0123456789abcdef0123456789abcdef",
	customer: { name: HOLDER, email: "customer@example.com", tax_id: "52998224725" },
	items: [{ name: "Caneca", quantity: 1, unit_amount: 24_000 }],
	notification_urls: ["https://tunnel.example/wc-api/pagbank_woocommerce_handler"],
	...(charge ? { charges: [{ amount: { value: 24_000, currency: "BRL" }, ...charge }] } : {}),
	...extra,
});

const card = (number: string, extra: object = {}) => ({
	payment_method: {
		type: "CREDIT_CARD",
		installments: 1,
		capture: true,
		card: { encrypted: encrypt(number), ...extra },
	},
});

const pix = { payment_method: { type: "PIX", pix: { expiration_date: "2030-01-01T00:00:00Z" } } };

/** Webhooks of one order: a late one from the previous test can still arrive. */
const received = (reference: string) =>
	webhooks.filter(({ body }) => (body as Json).reference_id === reference);

async function until(condition: () => boolean) {
	for (let i = 0; i < 100 && !condition(); i++) {
		await new Promise((resolve) => setTimeout(resolve, 10));
	}

	assert.ok(condition(), "Timed out");
}

before(async () => {
	receiver = createServer((req, res) => {
		let body = "";

		req.on("data", (chunk) => {
			body += chunk;
		});
		req.on("end", () => {
			webhooks.push({
				url: req.url,
				host: req.headers.host,
				type: req.headers["content-type"],
				body: JSON.parse(body),
			});
			res.end("{}");
		});
	});
	await new Promise<void>((resolve) => receiver.listen(0, "127.0.0.1", resolve));

	app = createApp(
		store,
		{ publicUrl: PUBLIC_URL },
		{
			target: `http://127.0.0.1:${(receiver.address() as AddressInfo).port}`,
			host: "store.test",
			delayMs: 0,
		},
	);
	connection = (await call("POST", "/__mock/connection")).json;
});

after(() => receiver.close());

beforeEach(() => {
	store.reset();
	webhooks = [];
});

test("refuses unknown tokens", async () => {
	const { status, json } = await call("POST", "/orders", order(pix), { Authorization: "nope" });

	assert.equal(status, 401);
	assert.ok(json.error_messages[0].description);
});

test("approves and declines by test card", async () => {
	const approved = await call("POST", "/orders", order(card(APPROVED, { store: true })));
	const [charge] = approved.json.charges;

	assert.equal(approved.status, 201);
	assert.equal(charge.status, "PAID");
	assert.equal(charge.payment_method.card.last_digits, "2097");
	assert.match(charge.payment_method.card.id, /^CARD_/);

	const reused = await call(
		"POST",
		"/orders",
		order({
			payment_method: {
				type: "CREDIT_CARD",
				installments: 1,
				capture: true,
				card: { id: charge.payment_method.card.id },
			},
		}),
	);
	assert.equal(reused.json.charges[0].status, "PAID");

	const again = await call("POST", "/orders", order(card(APPROVED, { store: true })));
	assert.equal(
		again.json.charges[0].payment_method.card.id,
		charge.payment_method.card.id,
		"the same card keeps its id",
	);

	const declined = await call("POST", "/orders", order(card(DECLINED)));
	assert.equal(declined.status, 201);
	assert.equal(declined.json.charges[0].status, "DECLINED");
	assert.equal(declined.json.charges[0].payment_response.code, "10002");
});

test("reports every invalid field with its parameter name", async () => {
	const body = order(pix, {
		customer: { name: HOLDER, email: "x", tax_id: "1" },
		items: undefined,
	});
	const { status, json } = await call("POST", "/orders", body);

	assert.equal(status, 400);
	assert.deepEqual(
		json.error_messages.map(({ code, parameter_name }: Json) => [code, parameter_name]).sort(),
		[
			["40001", "items"],
			["40002", "customer.email"],
			["40002", "customer.email"],
			["40002", "customer.tax_id"],
		],
	);
});

test("refuses a card encrypted with another key", async () => {
	const { status, json } = await call(
		"POST",
		"/orders",
		order({
			payment_method: {
				type: "CREDIT_CARD",
				installments: 1,
				capture: true,
				card: { encrypted: Buffer.alloc(256, 7).toString("base64") },
			},
		}),
	);

	assert.equal(status, 400);
	assert.equal(json.error_messages[0].code, "40002");
});

test("pays a Pix and tells the store at its internal address", async () => {
	const created = await call("POST", "/orders", order(pix, { reference_id: "21:x" }));
	const [charge] = created.json.charges;

	assert.equal(charge.status, "WAITING");
	assert.ok(charge.qr_code.text);
	assert.ok(
		charge.links.find(({ rel }: Json) => rel === "QRCODE.PNG").href.startsWith(PUBLIC_URL),
	);

	await call("POST", `/__mock/orders/${created.json.id}/paid`);
	await until(() =>
		received("21:x").some(({ body }) => (body as Json).charges[0].status === "PAID"),
	);

	const webhook = received("21:x").at(-1) as (typeof webhooks)[number];

	assert.equal(webhook.url, "/wc-api/pagbank_woocommerce_handler");
	assert.equal(webhook.host, "store.test");
	assert.equal(webhook.type, "application/json");
	assert.equal((webhook.body as Json).charges[0].status, "PAID");
	assert.equal((await call("GET", `/orders/${created.json.id}`)).json.charges[0].status, "PAID");
});

test("puts the boleto PDF and PNG first", async () => {
	const address = {
		street: "Avenida Paulista",
		number: "1000",
		locality: "Bela Vista",
		city: "São Paulo",
		region: "SP",
		region_code: "SP",
		country: "BRA",
		postal_code: "01310100",
	};
	const { json } = await call(
		"POST",
		"/orders",
		order({
			payment_method: {
				type: "BOLETO",
				boleto: {
					due_date: "2030-01-01",
					holder: {
						name: HOLDER,
						tax_id: "52998224725",
						email: "a@example.com",
						address,
					},
				},
			},
		}),
	);

	assert.deepEqual(
		json.charges[0].links.slice(0, 2).map(({ media }: Json) => media),
		["application/pdf", "image/png"],
	);
	assert.ok(json.charges[0].payment_method.boleto.barcode);
});

test("follows the amount simulator when it is on", async () => {
	await call("PUT", "/__mock/settings", { simulator: true });

	const created = await call(
		"POST",
		"/orders",
		order({ ...pix, amount: { value: 9_000, currency: "BRL" } }, { reference_id: "20:x" }),
	);

	await until(() => received("20:x").length === 2);
	assert.equal((await call("GET", `/orders/${created.json.id}`)).json.charges[0].status, "PAID");
});

test("refunds in parts, then cancels the charge", async () => {
	const { json } = await call("POST", "/orders", order(card(APPROVED)));
	const path = `/charges/${json.charges[0].id}/cancel`;
	const partial = await call("POST", path, { amount: { value: 4_000 } });

	assert.equal(partial.status, 201);
	assert.equal(partial.json.status, "PAID");
	assert.equal(partial.json.amount.summary.refunded, 4_000);
	assert.equal((await call("POST", path, { amount: { value: 20_001 } })).status, 400);
	assert.equal((await call("POST", path, { amount: { value: 20_000 } })).json.status, "CANCELED");
	assert.equal(
		(await call("POST", path, { amount: { value: 1 } })).json.error_messages[0].code,
		"40007",
	);
});

test("replays an idempotent request and refuses the key with another body", async () => {
	const headers = { "x-idempotency-key": "key-1" };
	const body = order(pix);
	const first = await call("POST", "/orders", body, headers);
	const second = await call("POST", "/orders", body, headers);

	assert.equal(second.json.id, first.json.id);

	const conflict = await call("POST", "/orders", { ...body, reference_id: "11:x" }, headers);
	assert.equal(conflict.status, 409);
	assert.equal(conflict.json.error_messages[0].code, "IDEMPOTENCY_CONFLICT");
});

test("forces the next result once", async () => {
	await call("POST", "/__mock/faults/card-no-funds");
	await call("POST", "/__mock/faults/pix-key");

	assert.equal((await call("POST", "/orders", order(pix))).json.error_messages[0].code, "40010");

	const declined = await call("POST", "/orders", order(card(APPROVED)));
	assert.equal(declined.json.charges[0].payment_response.code, "20003");
	assert.equal(
		(await call("POST", "/orders", order(card(APPROVED)))).json.charges[0].status,
		"PAID",
	);
});

const VENDORS = [1, 2].map((n) => `ACCO_00000000-0000-0000-0000-00000000000${n}`);
const splits = (amounts: Array<[string, number]>) => ({
	splits: {
		method: "FIXED",
		receivers: amounts.map(([id, value]) => ({ account: { id }, amount: { value } })),
	},
});

test("splits a charge between the store and two vendors", async () => {
	const { status, json } = await call(
		"POST",
		"/orders",
		order({
			...pix,
			...splits([
				[connection.account_id, 2_400],
				[VENDORS[0], 10_800],
				[VENDORS[1], 10_800],
			]),
		}),
	);

	assert.equal(status, 201);

	const { href } = json.charges[0].links.find(({ rel }: Json) => rel === "SPLIT");
	const split = await call("GET", new URL(href).pathname);

	assert.deepEqual(
		split.json.receivers.map(({ type, amount }: Json) => [type, amount.value]),
		[
			["PRIMARY", 2_400],
			["SECONDARY", 10_800],
			["SECONDARY", 10_800],
		],
	);
});

test("debits a refund from who it names, or from everyone in proportion", async () => {
	const { json } = await call(
		"POST",
		"/orders",
		order({
			...card(APPROVED),
			...splits([
				[connection.account_id, 2_400],
				[VENDORS[0], 10_800],
				[VENDORS[1], 10_800],
			]),
		}),
	);
	const cancel = (value: number, amounts?: Array<[string, number]>) =>
		call("POST", `/charges/${json.charges[0].id}/cancel`, {
			amount: { value },
			...(amounts && splits(amounts)),
		});
	const refunded = async () =>
		(await call("GET", "/__mock/splits")).json
			.find(({ charge_id }: Json) => charge_id === json.charges[0].id)
			.receivers.map((receiver: Json) => receiver.refunded);

	assert.equal((await cancel(2_400)).status, 201);
	assert.deepEqual(await refunded(), [240, 1_080, 1_080]);

	assert.equal((await cancel(6_000, [[VENDORS[0], 5_000]])).status, 400);
	assert.equal(
		(
			await cancel(6_000, [
				[connection.account_id, 600],
				[VENDORS[0], 5_400],
			])
		).status,
		201,
	);
	assert.deepEqual(await refunded(), [840, 6_480, 1_080]);

	assert.equal((await cancel(1_000)).status, 400);
	assert.equal((await cancel(15_600)).json.status, "CANCELED");
	assert.deepEqual(await refunded(), [2_400, 10_800, 10_800]);
});

test("refuses splits that do not close or leave the store without the fees", async () => {
	const error = async (amounts: Array<[string, number]>) =>
		(await call("POST", "/orders", order({ ...pix, ...splits(amounts) }))).json
			.error_messages[0].error;

	assert.equal(await error([[connection.account_id, 24_000]]), "INVALID_MIN_RECEIVERS");
	assert.equal(
		await error([
			[connection.account_id, 1],
			[VENDORS[0], 24_000],
		]),
		"AMOUNT_TOO_LARGE",
	);
	assert.equal(
		await error([
			[connection.account_id, 1],
			[VENDORS[0], 2],
		]),
		"AMOUNT_TOO_SMALL",
	);
	assert.equal(
		await error([
			[VENDORS[1], 12_000],
			[VENDORS[0], 12_000],
		]),
		"INVALID_RECEIVERS_LIST",
	);

	assert.equal(
		await error([
			[connection.account_id, 9],
			[VENDORS[0], 23_991],
		]),
		"AMOUNT_TOO_SMALL",
	);

	await call("PUT", "/__mock/settings", { max_split_receivers: 2 });
	assert.equal(
		await error([
			[connection.account_id, 2_400],
			[VENDORS[0], 10_800],
			[VENDORS[1], 10_800],
		]),
		"INVALID_MAX_RECEIVERS",
	);
});

test("runs the OAuth flow with PKCE and rotates the refresh token", async () => {
	const verifier = "a".repeat(64);
	const redirect_uri = "http://store.test/callback?environment=sandbox";
	const query = new URLSearchParams({
		client_id: "app",
		redirect_uri,
		scope: "payments.read",
		state: "nonce",
		code_challenge: createHash("sha256").update(verifier).digest("base64url"),
	});
	const headers = { Authorization: "Pub token" };
	const authorize = async () => {
		const response = await app.request(`/connect/oauth2/authorize?${query}`, {
			method: "POST",
			body: new URLSearchParams({ decision: "allow", account: VENDORS[0] }),
		});
		const location = new URL(response.headers.get("location") ?? "");

		assert.equal(location.searchParams.get("state"), "nonce");
		assert.equal(location.searchParams.get("environment"), "sandbox");

		return {
			grant_type: "authorization_code",
			redirect_uri,
			code: location.searchParams.get("code"),
		};
	};

	const refused = await call(
		"POST",
		"/oauth2/token",
		{ ...(await authorize()), code_verifier: "b" },
		headers,
	);
	assert.equal(refused.json.error_messages[0].error, "invalid_grant");

	const token = await call(
		"POST",
		"/oauth2/token",
		{ ...(await authorize()), code_verifier: verifier },
		headers,
	);
	assert.equal(token.json.account_id, VENDORS[0]);

	const refresh = { grant_type: "refresh_token", refresh_token: token.json.refresh_token };
	assert.equal((await call("POST", "/oauth2/refresh", refresh, headers)).status, 201);
	assert.equal((await call("POST", "/oauth2/refresh", refresh, headers)).status, 400);
});

test("prices installments and keeps the interest-free ones at the order total", async () => {
	const { json } = await call(
		"GET",
		"/charges/fees/calculate?payment_methods=CREDIT_CARD&value=30000&max_installments=6&max_installments_no_interest=3&credit_card_bin=453962",
	);
	const plans = json.payment_methods.credit_card.visa.installment_plans;

	assert.equal(plans.length, 6);
	assert.deepEqual([plans[2].installment_value, plans[2].amount.value], [10_000, 30_000]);
	assert.equal(plans[5].interest_free, false);
	assert.ok(plans[5].amount.value > 30_000);
});

test("keeps the interest of a charge and refuses the one that does not fit", async () => {
	const pay = (total: number, installments: number) => {
		const { payment_method } = card(APPROVED);

		return call(
			"POST",
			"/orders",
			order({
				payment_method: { ...payment_method, installments: 8 },
				amount: {
					value: 10_887,
					fees: { buyer: { interest: { total, installments } } },
					currency: "BRL",
				},
			}),
		);
	};
	const paid = await pay(887, 4);

	assert.equal(paid.status, 201);
	assert.deepEqual(paid.json.charges[0].amount, {
		value: 10_887,
		fees: { buyer: { interest: { total: 887, installments: 4 } } },
		currency: "BRL",
		summary: { total: 10_887, paid: 10_887, refunded: 0 },
	});

	for (const [total, installments, field] of [
		[10_887, 4, "total"],
		[887, 9, "installments"],
	] as const) {
		const { status, json } = await pay(total, installments);

		assert.equal(status, 400);
		assert.equal(
			json.error_messages[0].parameter_name,
			`charges[0].amount.fees.buyer.interest.${field}`,
		);
	}
});

test("authenticates 3DS with a challenge and carries the result to the charge", async () => {
	const { json: session } = await call("POST", "/checkout-sdk/sessions");
	const headers = { Authorization: session.session };
	const mastercard = "5200000000001096";
	const started = await call(
		"POST",
		"/checkout-sdk/3ds/authentications",
		{
			customer: { phones: [{ country: "55", area: "11", number: "998765432" }] },
			amount: { value: 24_000, currency: "BRL" },
			paymentMethod: { card: { encrypted: encrypt(mastercard) } },
		},
		headers,
	);
	const path = `/checkout-sdk/3ds/authentications/${started.json.id}`;

	assert.equal(started.json.status, "REQUIRE_INITIALIZATION");

	const challenge = await call("POST", path, undefined, headers);
	assert.equal(challenge.json.status, "REQUIRE_CHALLENGE");

	const completed = await call("PATCH", path, { jwt: challenge.json.challenge.payload }, headers);
	assert.equal(completed.json.status, "AUTH_FLOW_COMPLETED");

	const charge = card(mastercard);
	const { json } = await call(
		"POST",
		"/orders",
		order({
			payment_method: {
				...charge.payment_method,
				authentication_method: { type: "THREEDS", id: started.json.id },
			},
		}),
	);
	assert.equal(json.charges[0].payment_method.authentication_method.status, "AUTHENTICATED");
});

test("tells the wallet of a charge without its key", async () => {
	const { json } = await call(
		"POST",
		"/orders",
		order({
			payment_method: {
				type: "CREDIT_CARD",
				installments: 1,
				capture: true,
				card: { wallet: { type: "GOOGLE_PAY", key: "{}" } },
			},
		}),
	);

	assert.equal(json.charges[0].status, "PAID");
	assert.deepEqual(json.charges[0].payment_method.card.wallet, { type: "GOOGLE_PAY" });
});

test("authenticates a stored card by its id", async () => {
	const { json: session } = await call("POST", "/checkout-sdk/sessions");
	const headers = { Authorization: session.session };
	const { json: paid } = await call(
		"POST",
		"/orders",
		order(card("4000000000002701", { store: true })),
	);
	const start = (id: string) =>
		call(
			"POST",
			"/checkout-sdk/3ds/authentications",
			{
				customer: { phones: [{ country: "55", area: "11", number: "998765432" }] },
				amount: { value: 24_000, currency: "BRL" },
				paymentMethod: { card: { id } },
			},
			headers,
		);
	const started = await start(paid.charges[0].payment_method.card.id);
	const completed = await call(
		"POST",
		`/checkout-sdk/3ds/authentications/${started.json.id}`,
		undefined,
		headers,
	);

	assert.equal(completed.json.authenticationStatus, "AUTHENTICATED");
	assert.equal((await start("CARD_UNKNOWN")).status, 400);
});

test("pays a hosted checkout and sends the customer back", async () => {
	const { status, json } = await call(
		"POST",
		"/checkouts",
		{
			...order(),
			reference_id: "22:x",
			shipping: { type: "FIXED", amount: 1_500 },
			discount_amount: 500,
			redirect_url: "http://store.test/thanks",
			payment_notification_urls: ["http://store.test/hook"],
		},
		{ Authorization: `Bearer ${connection.access_token}` },
	);
	const pay = json.links.find(({ rel }: Json) => rel === "PAY").href;
	const response = await app.request(pay.replace(PUBLIC_URL, ""), {
		method: "POST",
		body: new URLSearchParams({ method: "PIX", outcome: "PAID" }),
	});

	assert.equal(status, 201);
	assert.equal(response.headers.get("location"), "http://store.test/thanks");
	await until(() => received("22:x").length === 1);
	assert.equal((received("22:x")[0].body as Json).charges[0].amount.value, 25_000);
	assert.match((received("22:x")[0].body as Json).id, /^ORDE_/);
});

test("charges interest for the installments of a hosted checkout", async () => {
	const { json } = await call(
		"POST",
		"/checkouts",
		{
			reference_id: "23:x",
			items: [{ name: "Item", quantity: 1, unit_amount: 6_000 }],
			payment_notification_urls: ["http://store.test/hook"],
		},
		{ Authorization: `Bearer ${connection.access_token}` },
	);
	const pay = json.links.find(({ rel }: Json) => rel === "PAY").href.replace(PUBLIC_URL, "");
	const send = (installments: string) =>
		app.request(pay, {
			method: "POST",
			body: new URLSearchParams({ method: "CREDIT_CARD", installments, outcome: "PAID" }),
		});

	assert.equal((await send("99")).status, 400);
	await send("12");
	await until(() => received("23:x").length === 1);

	const [charge] = (received("23:x")[0].body as Json).charges;

	// What production answered for R$ 60.00 in 12 installments.
	assert.equal(charge.amount.value, 7_447);
	assert.deepEqual(charge.amount.fees, {
		buyer: { interest: { total: 1_447, installments: 12 } },
	});
	assert.equal(charge.payment_method.installments, 12);
});

test("escapes order data on the dashboard", async () => {
	await call("POST", "/orders", order(pix, { reference_id: "<script>x</script>" }));

	const { json } = await call("GET", "/");
	assert.ok(!json.includes("<script>x"));
	assert.ok(json.includes("&lt;script&gt;x"));
});

test("checks the CPF and CNPJ digits, alphanumeric CNPJ included", async () => {
	const status = async (tax_id: string) =>
		(
			await call(
				"POST",
				"/orders",
				order(pix, { customer: { name: HOLDER, email: "customer@example.com", tax_id } }),
			)
		).status;

	for (const valid of ["52998224725", "11222333000181", "12ABC34501DE35"]) {
		assert.equal(await status(valid), 201, valid);
	}

	for (const invalid of ["11111111111", "52998224724", "11222333000180", "12ABC34501DE34"]) {
		assert.equal(await status(invalid), 400, invalid);
	}
});

test("postal codes: both services, and what each one does not know", async () => {
	const viacep = (cep: string) => call("GET", `/viacep/ws/${cep}/json/`);
	const brasilapi = (cep: string) => call("GET", `/brasilapi/api/cep/v1/${cep}`);

	assert.equal((await viacep("01310100")).json.logradouro, "Avenida Paulista");
	assert.deepEqual((await viacep("13920000")).json, { erro: "true" });
	assert.equal((await brasilapi("01310100")).json.street, "Avenida Paulista");
	assert.equal((await brasilapi("13920000")).json.city, "Pedreira");
	assert.equal((await brasilapi("99999999")).status, 404);

	await call("POST", "/__mock/faults", { method: "GET", path: "^/viacep", status: 500 });
	assert.equal((await viacep("01310100")).status, 500);
	assert.equal((await viacep("01310100")).status, 200);
});

test("quotes the fees of the seller that production answered", async () => {
	const file = join(import.meta.dirname, "../fixtures/seller-fees.json");
	const { exchanges } = JSON.parse(readFileSync(file, "utf8"));

	for (const { step, path, response } of exchanges) {
		assert.deepEqual((await call("GET", path)).json, response, step);
	}

	const { json } = await call("GET", exchanges[0].path.replace("&show_seller_fees=true", ""));

	assert.ok(!JSON.stringify(json).includes("seller"), "only when asked");
});
