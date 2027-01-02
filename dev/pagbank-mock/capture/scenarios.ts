import { randomUUID } from "node:crypto";
import { type Client, type Exchange, encryptCard, type Json, reference } from "./client.ts";

export interface Scenario {
	/** What the sandbox has to answer; the mock guesses it until then. */
	question: string;
	needsVendors?: boolean;
	/** Captured by hand in production, where the sandbox cannot answer; --sandbox leaves it alone. */
	production?: boolean;
	/** Fields that only production sends and the plugin does not read. */
	ignore?: RegExp;
	run: (client: Client) => Promise<void>;
}

const APPROVED = "4539620659922097";
const DECLINED = "4929291898380766";
const UNKNOWN_ACCOUNT = "ACCO_99999999-9999-9999-9999-999999999999";

const ADDRESS = {
	street: "Avenida Paulista",
	number: "1000",
	locality: "Bela Vista",
	city: "São Paulo",
	region_code: "SP",
	country: "BRA",
	postal_code: "01310100",
};

/** What the SDK sends when the customer refuses its sandbox confirm() challenge. */
const CHALLENGE_REFUSED =
	"eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.e30.Et9HFtf9R3GEMA0IICOfFMVXY7kkTX1wr4qCyhIf58U";

const THREEDS_CASES = [
	{ name: "ordinary card", number: APPROVED, type: "CREDIT_CARD", value: 5_000 },
	{ name: "frictionless", number: "4000000000002701", type: "DEBIT_CARD", value: 5_000 },
	{ name: "declined amount", number: "5200000000001005", type: "DEBIT_CARD", value: 5_201 },
	{ name: "challenge accepted", number: "6505050000001091", type: "DEBIT_CARD", value: 1_091 },
	{
		name: "challenge refused",
		number: "4000000000002503",
		type: "DEBIT_CARD",
		value: 2_503,
		refuse: true,
	},
	{ name: "unauthenticated debit", number: "5200000000001104", type: "DEBIT_CARD", value: 1_104 },
	{
		name: "unauthenticated credit",
		number: "4000000000002370",
		type: "CREDIT_CARD",
		value: 2_370,
	},
	{ name: "not supported", number: "4000000000002925", type: "DEBIT_CARD", value: 2_925 },
];

const threedsRequest = (encrypted: string, type: string, value: number) => ({
	customer: {
		name: "Cliente Teste",
		email: "customer@example.com",
		phones: [{ country: "55", area: "11", number: "998765432", type: "MOBILE" }],
	},
	paymentMethod: { type, installments: 1, card: { encrypted } },
	amount: { value, currency: "BRL" },
	billingAddress: {
		street: "Avenida Paulista",
		number: "1000",
		regionCode: "SP",
		country: "BRA",
		city: "São Paulo",
		postalCode: "01310100",
	},
	dataOnly: false,
	deviceInformation: {
		httpBrowserColorDepth: 24,
		httpBrowserJavaEnabled: false,
		httpBrowserJavaScriptEnabled: true,
		httpBrowserLanguage: "pt-BR",
		httpBrowserScreenHeight: 1080,
		httpBrowserScreenWidth: 1920,
		httpBrowserTimeDifference: 180,
		httpDeviceChannel: "Browser",
		userAgentBrowserValue: "Mozilla/5.0",
	},
});

const sleep = (ms: number) => new Promise((resolve) => setTimeout(resolve, ms));

const order = (client: Client, value: number, extra: object) => ({
	reference_id: reference(),
	customer: {
		name: "Cliente Teste",
		email: "customer@example.com",
		tax_id: "52998224725",
		phones: [{ type: "MOBILE", country: "55", area: "11", number: "998765432" }],
	},
	items: [{ name: "Caneca", quantity: 1, unit_amount: value }],
	shipping: { address: ADDRESS },
	...(client.target.webhookUrl ? { notification_urls: [client.target.webhookUrl] } : {}),
	...extra,
});

const charge = (client: Client, value: number, payment_method: object, extra: object = {}) =>
	order(client, value, {
		charges: [
			{
				reference_id: "capture",
				amount: { value, currency: "BRL" },
				payment_method,
				...extra,
			},
		],
	});

const pix = () => ({
	type: "PIX",
	pix: { expiration_date: new Date(Date.now() + 60 * 60 * 1000).toISOString() },
});

const boleto = () => ({
	type: "BOLETO",
	boleto: {
		// Like the plugin, the day in Brazil; en-CA formats it as YYYY-MM-DD.
		due_date: new Date(Date.now() + 3 * 24 * 60 * 60 * 1000).toLocaleDateString("en-CA", {
			timeZone: "America/Sao_Paulo",
		}),
		instruction_lines: { line_1: "Linha 1", line_2: "Linha 2" },
		holder: {
			name: "Cliente Teste",
			tax_id: "52998224725",
			email: "customer@example.com",
			address: { ...ADDRESS, region: "São Paulo" },
		},
	},
});

const publicKey = async (client: Client): Promise<string> =>
	(await client.api("public key", "POST", "/public-keys", { body: { type: "card" } })).response
		.public_key;

const card = (key: string, number: string, extra: object = {}) => ({
	type: "CREDIT_CARD",
	installments: 1,
	capture: true,
	card: { encrypted: encryptCard(key, number), ...extra },
	holder: { name: "Cliente Teste", tax_id: "52998224725" },
});

const chargeOf = ({ response }: Exchange): Json => {
	const [first] = response?.charges ?? [];

	if (!first) {
		throw new Error(`no charge in the answer: ${JSON.stringify(response).slice(0, 300)}`);
	}

	return first;
};

const createOrder = (
	client: Client,
	step: string,
	body: object,
	headers?: Record<string, string>,
) => client.api(step, "POST", "/orders", { body, headers });

/** Reads the order until it leaves WAITING; only the last answer is kept. */
async function settle(client: Client, id: string, minutes: number) {
	const deadline = Date.now() + (client.target.name === "mock" ? 1_000 : minutes * 60_000);
	const read = () => client.api("after settling", "GET", `/orders/${id}`);
	let last = await read();

	while (chargeOf(last).status === "WAITING" && Date.now() < deadline) {
		client.exchanges.pop();
		await sleep(client.target.name === "mock" ? 10 : 5_000);
		last = await read();
	}
}

export const SCENARIOS: Record<string, Scenario> = {
	"public-key": {
		question: "Is the status 200 or 201, and what does another key type answer?",
		run: async (client) => {
			await publicKey(client);
			await client.api("invalid type", "POST", "/public-keys", { body: { type: "none" } });
		},
	},
	"card-approved": {
		question: "Shape of a paid charge, GET /orders and GET /charges in the sandbox",
		run: async (client) => {
			const key = await publicKey(client);
			const created = await createOrder(
				client,
				"create",
				charge(client, 5_000, card(key, APPROVED)),
			);

			await client.api("read order", "GET", `/orders/${created.response.id}`);
			await client.api("read charge", "GET", `/charges/${chargeOf(created).id}`);
		},
	},
	"card-declined": {
		question: "HTTP status and payment_response of a declined card",
		run: async (client) => {
			const key = await publicKey(client);

			await createOrder(client, "create", charge(client, 5_000, card(key, DECLINED)));
		},
	},
	"card-saved": {
		question: "Shape of a stored card and of a recurring charge made with it",
		run: async (client) => {
			const key = await publicKey(client);
			const first = await createOrder(
				client,
				"store",
				charge(client, 5_000, card(key, APPROVED, { store: true }), {
					recurring: { type: "INITIAL" },
				}),
			);

			await createOrder(
				client,
				"charge again",
				charge(
					client,
					5_000,
					{
						type: "CREDIT_CARD",
						installments: 1,
						capture: true,
						card: { id: chargeOf(first).payment_method.card.id },
					},
					{ recurring: { type: "SUBSEQUENT" } },
				),
			);
		},
	},
	installments: {
		question: "Rates, brand key and errors of the installment calculator",
		production: true,
		run: async (client) => {
			const fees = (step: string, query: string) =>
				client.api(
					step,
					"GET",
					`/charges/fees/calculate?payment_methods=CREDIT_CARD&${query}`,
				);

			await fees(
				"three without interest",
				"value=120000&max_installments=12&max_installments_no_interest=3&credit_card_bin=223786",
			);
			await fees(
				"all with interest",
				"value=120000&max_installments=12&max_installments_no_interest=0&credit_card_bin=223786",
			);
			await fees(
				"one without interest",
				"value=120000&max_installments=12&max_installments_no_interest=1&credit_card_bin=223786",
			);
			await fees(
				"small amount",
				"value=1500&max_installments=12&max_installments_no_interest=2&credit_card_bin=223786",
			);
			await fees(
				"too many installments",
				"value=1000000&max_installments=19&max_installments_no_interest=0&credit_card_bin=223786",
			);
		},
	},
	"seller-fees": {
		question: "What does each method cost the seller, and who pays for the installments?",
		production: true,
		run: async (client) => {
			const fees = (step: string, query: string) =>
				client.api(step, "GET", `/charges/fees/calculate?${query}&show_seller_fees=true`);

			await fees(
				"twelve with three free",
				"payment_methods=CREDIT_CARD&value=6000&max_installments=12&max_installments_no_interest=3&credit_card_bin=223786",
			);
			await fees(
				"three free",
				"payment_methods=CREDIT_CARD&value=1500&max_installments=3&max_installments_no_interest=3&credit_card_bin=223786",
			);
			await fees(
				"one installment",
				"payment_methods=CREDIT_CARD&value=6000&max_installments=1&max_installments_no_interest=0&credit_card_bin=223786",
			);
			await fees("Pix", "payment_methods=PIX&value=6000");
			await fees("boleto", "payment_methods=BOLETO&value=6000");
			await fees(
				"debit card",
				"payment_methods=DEBIT_CARD&value=6000&credit_card_bin=223786",
			);
		},
	},
	"card-installments": {
		question:
			"Does a paid charge tell the interest of the buyer and the installments that have it?",
		// Captured without a webhook URL.
		ignore: /notification_urls/,
		run: async (client) => {
			const key = await publicKey(client);
			const pay = async (
				step: string,
				value: number,
				installments: number,
				fees?: object,
			) => {
				const body = order(client, 120_000, {
					charges: [
						{
							reference_id: "capture",
							amount: { value, currency: "BRL", ...(fees ? { fees } : {}) },
							payment_method: { ...card(key, APPROVED), installments },
						},
					],
				});
				const { response } = await createOrder(client, step, body);

				await client.api(`${step} read`, "GET", `/orders/${response.id}`);
			};

			await pay("12x buyer interest", 141_900, 12, {
				buyer: { interest: { total: 21_900, installments: 9 } },
			});
			await pay("3x no interest", 120_000, 3);
		},
	},
	"card-interest": {
		question: "Which values of the interest paid by the buyer are refused?",
		run: async (client) => {
			const key = await publicKey(client);
			// Valid in the docs: R$ 100 in 8 installments, 4 of them with R$ 8.87 of interest.
			const create = (step: string, total: number, installments: number) =>
				createOrder(
					client,
					step,
					charge(
						client,
						10_000,
						{ ...card(key, APPROVED), installments: 8 },
						{
							amount: {
								value: 10_887,
								fees: { buyer: { interest: { total, installments } } },
								currency: "BRL",
							},
						},
					),
				);

			await create("interest of the whole amount", 10_887, 4);
			await create("interest on more installments than the charge", 887, 9);
		},
	},
	refund: {
		question: "Partial and total refund, a repeated key and a charge that is already refunded",
		production: true,
		ignore: /security_level_indicator|issuer|card\.(store|id)|notification_urls|paid_at/,
		run: async (client) => {
			const key = await publicKey(client);
			const { id } = chargeOf(
				await createOrder(client, "create", charge(client, 100, card(key, APPROVED))),
			);
			const cancel = (step: string, value: number, idempotencyKey: string = randomUUID()) =>
				client.api(step, "POST", `/charges/${id}/cancel`, {
					body: { amount: { value } },
					headers: { "x-idempotency-key": idempotencyKey },
				});
			const repeated = randomUUID();

			await client.api("read charge", "GET", `/charges/${id}`);
			await cancel("partial refund", 40, repeated);
			await cancel("repeated key", 40, repeated);
			await cancel("refund the rest", 60);
			await cancel("already refunded", 10);
			await client.api(
				"unknown charge",
				"GET",
				"/charges/CHAR_00000000-0000-0000-0000-000000000000",
			);
		},
	},
	"refund-pix": {
		question: "Shape of a refunded Pix, which production only pays through a bank",
		production: true,
		ignore: /notification_urls/,
		run: async (client) => {
			const created = await createOrder(client, "create", charge(client, 100, pix()));

			await settle(client, created.response.id, 10);

			const { id } = chargeOf(client.exchanges.at(-1) as Exchange);

			await client.api("refund a Pix payment", "POST", `/charges/${id}/cancel`, {
				body: { amount: { value: 100 } },
				headers: { "x-idempotency-key": randomUUID() },
			});
		},
	},
	"unusual-orders": {
		question: "Which texts and amounts of a store PagBank refuses, by payment method",
		ignore: /notification_urls/,
		run: async (client) => {
			const token = { Authorization: `Bearer ${client.target.token}` };
			const item = (name: string, unit_amount = 5_000, quantity = 1) => ({
				items: [{ name, unit_amount, quantity }],
			});
			const customer = (change: object) => ({
				customer: {
					name: "Cliente Teste",
					email: "customer@example.com",
					tax_id: "52998224725",
					...change,
				},
			});
			const send = (step: string, change: object) =>
				createOrder(client, `pix: ${step}`, { ...charge(client, 5_000, pix()), ...change });
			const sendBoleto = (step: string, holder: object, value = 5_000) => {
				const method = boleto();

				Object.assign(method.boleto.holder, holder);

				return createOrder(client, `boleto: ${step}`, charge(client, value, method));
			};
			const sendCheckout = (step: string, change: object) =>
				client.api(`checkout: ${step}`, "POST", "/checkouts", {
					headers: token,
					body: {
						reference_id: reference(),
						...item("Caneca"),
						redirect_url: "https://example.com/return",
						...change,
					},
				});

			await send("emoji and quotes", item("Caneca ☕ «Edição» 100% “top” d'água"));
			await send("200 characters", item("a".repeat(200)));
			await send("201 characters", item("a".repeat(201)));
			await send("127 accented characters", item("ã".repeat(127)));
			await send("128 accented characters", item("ã".repeat(128)));
			await send("street of 128 accented characters", {
				shipping: { address: { ...ADDRESS, street: "ã".repeat(128) } },
			});
			await send("script tag", item("Camisa <script>"));
			await send("fractional quantity", item("Queijo (kg)", 4_000, 1.5));
			await send(
				"name of 121 characters",
				customer({ name: `${"a".repeat(60)} ${"b".repeat(60)}` }),
			);
			await send("e-mail with plus", customer({ email: "cliente+teste@example.com" }));

			await sendBoleto("e-mail with plus", { email: "cliente+teste@example.com" });
			await sendBoleto("name of 101 characters", {
				name: `${"a".repeat(50)} ${"b".repeat(50)}`,
			});
			await sendBoleto("street of 101 characters", {
				address: { ...ADDRESS, region: "São Paulo", street: "a".repeat(101) },
			});
			await sendBoleto("no e-mail", { email: undefined });
			await sendBoleto("street of 100 accented characters", {
				address: { ...ADDRESS, region: "São Paulo", street: "ã".repeat(100) },
			});
			await sendBoleto("19 cents", {}, 19);

			await sendCheckout("100 characters", item("a".repeat(100)));
			await sendCheckout("101 characters", item("a".repeat(101)));
			await sendCheckout("less than sign", item("Kit < 5 kg"));
			await sendCheckout("tag", item("Camisa <b>azul</b>"));
			await sendCheckout("signs that look like a tag", item("Kit < 5 kg > 2"));
			await sendCheckout("no tag signs", item("Kit ‹ 5 kg › 2"));
			await sendCheckout("no items", { items: [] });
			await sendCheckout("discount of every item", { discount_amount: 5_000 });
			await sendCheckout("discount of every item with shipping to pay", {
				discount_amount: 5_000,
				shipping: {
					type: "FIXED",
					amount: 1_550,
					address_modifiable: false,
					address: ADDRESS,
				},
			});
		},
	},
	pix: {
		question: "qr_code, links and expiration of a Pix charge, and who pays it in the sandbox",
		run: async (client) => {
			const created = await createOrder(client, "create", charge(client, 5_000, pix()));

			await settle(client, created.response.id, 1);
		},
	},
	"pix-pending": {
		question: "Does the docs' simulator by amount exist? R$ 250 should stay WAITING",
		run: async (client) => {
			const created = await createOrder(client, "create", charge(client, 25_000, pix()));

			await client.api("read order", "GET", `/orders/${created.response.id}`);
		},
	},
	boleto: {
		question: "Barcode and links of a boleto, and what the simulator does with it",
		run: async (client) => {
			const created = await createOrder(client, "create", charge(client, 5_000, boleto()));

			await settle(client, created.response.id, client.target.slow ? 6 : 1);
		},
	},
	"boleto-canceled": {
		question: "What the simulator answers for a boleto that expired without a payment",
		run: async (client) => {
			const created = await createOrder(client, "create", charge(client, 35_000, boleto()));

			await settle(client, created.response.id, 2);
		},
	},
	"pay-with-pagbank": {
		question: "Shape of qr_codes and deep_links",
		run: async (client) => {
			await createOrder(
				client,
				"QR code",
				order(client, 5_000, {
					qr_codes: [{ amount: { value: 5_000 }, arrangements: ["PAGBANK"] }],
				}),
			);
			await createOrder(
				client,
				"deep link",
				order(client, 5_000, {
					deep_links: [
						{ amount: { value: 5_000 }, redirect_url: "https://example.com/return" },
					],
				}),
			);
		},
	},
	checkout: {
		question: "Status of POST /checkouts (docs 200, plugin 201) and its links",
		run: async (client) => {
			// Unlike /orders, /checkouts refuses a token without the scheme.
			const headers = { Authorization: `Bearer ${client.target.token}` };
			const { response } = await client.api("create", "POST", "/checkouts", {
				headers,
				body: {
					reference_id: reference(),
					items: [{ name: "Caneca", quantity: 1, unit_amount: 5_000 }],
					redirect_url: "https://example.com/return",
					...(client.target.webhookUrl
						? {
								notification_urls: [client.target.webhookUrl],
								payment_notification_urls: [client.target.webhookUrl],
							}
						: {}),
				},
			});

			await client.api("read", "GET", `/checkouts/${response.id}`, { headers });
			await client.api("inactivate", "POST", `/checkouts/${response.id}/inactivate`, {
				headers,
			});
		},
	},
	idempotency: {
		question: "What the same x-idempotency-key answers with the same body and with another one",
		run: async (client) => {
			const headers = { "x-idempotency-key": randomUUID() };
			const body = charge(client, 25_000, pix());

			await createOrder(client, "first", body, headers);
			await createOrder(client, "same body", body, headers);
			await createOrder(client, "another body", charge(client, 26_000, pix()), headers);
		},
	},
	errors: {
		question: "Error codes and bodies the plugin turns into messages",
		run: async (client) => {
			const valid = () => charge(client, 5_000, pix());
			const invalid = (change: object) => {
				const body = valid();

				return { ...body, customer: { ...body.customer, ...change } };
			};

			await createOrder(client, "invalid CPF", invalid({ tax_id: "11111111111" }));
			await createOrder(client, "invalid e-mail", invalid({ email: "nope" }));
			await createOrder(client, "missing name", invalid({ name: undefined }));
			await createOrder(client, "no items", { ...valid(), items: [] });
			await createOrder(
				client,
				"card of another key",
				charge(client, 5_000, {
					type: "CREDIT_CARD",
					installments: 1,
					capture: true,
					card: { encrypted: "bm90IGEgY2FyZA==" },
				}),
			);
			await createOrder(client, "invalid token", valid(), { Authorization: "invalid" });
			await client.api(
				"unknown order",
				"GET",
				"/orders/ORDE_00000000-0000-0000-0000-000000000000",
			);
		},
	},
	"3ds": {
		question: "What each kind of 3DS test card answers, and what happens to its charge",
		run: async (client) => {
			const session = await client.sdk("session", "POST", "/sessions", client.target.token);
			const authorization = session.response?.session;

			if (!authorization) {
				throw new Error(`no 3DS session: HTTP ${session.status}`);
			}

			const sdkKey = (await client.sdk("SDK key", "GET", "/public-key", authorization))
				.response.publicKey;
			const key = await publicKey(client);

			for (const { name, number, type, value, refuse } of THREEDS_CASES) {
				const path = "/3ds/authentications";
				const { response: started } = await client.sdk(
					`${name}: start`,
					"POST",
					path,
					authorization,
					threedsRequest(encryptCard(sdkKey, number), type, value),
				);
				let { response } = await client.sdk(
					`${name}: continue`,
					"POST",
					`${path}/${started.id}`,
					authorization,
				);

				if (response.status === "REQUIRE_CHALLENGE") {
					const jwt = refuse ? CHALLENGE_REFUSED : response.challenge.payload;

					response = (
						await client.sdk(
							`${name}: challenge`,
							"PATCH",
							`${path}/${started.id}`,
							authorization,
							{ jwt },
						)
					).response;
				}

				if (response.status === "AUTH_FLOW_COMPLETED") {
					await createOrder(
						client,
						`${name}: order`,
						charge(client, value, {
							...card(key, number),
							type,
							authentication_method: { type: "THREEDS", id: started.id },
						}),
					);
				}
			}

			await createOrder(
				client,
				"debit without authentication",
				charge(client, 5_000, { ...card(key, APPROVED), type: "DEBIT_CARD" }),
			);
		},
	},
	split: {
		question: "Which splits PagBank refuses, the SPLIT link and GET /splits",
		needsVendors: true,
		ignore: /notification_urls/,
		// Refunds are left out: the sandbox answers every one with an empty 400.
		run: async (client) => {
			const { accountId, vendors } = client.target;
			const key = await publicKey(client);
			const send = (
				step: string,
				value: number,
				amounts: Array<[string, number]>,
				method: object = pix(),
			) =>
				createOrder(
					client,
					step,
					charge(client, value, method, {
						splits: {
							method: "FIXED",
							receivers: amounts.map(([id, amount]) => ({
								account: { id },
								amount: { value: amount },
							})),
						},
					}),
				);
			const paid = await send(
				"card: two vendors",
				24_000,
				[
					[accountId, 2_400],
					[vendors[0], 10_800],
					[vendors[1], 10_800],
				],
				card(key, APPROVED),
			);
			const { href } = chargeOf(paid).links.find(({ rel }: Json) => rel === "SPLIT");

			await client.api("read split", "GET", new URL(href).pathname);
			await send("pix: one vendor", 12_000, [
				[accountId, 1_200],
				[vendors[0], 10_800],
			]);

			for (const [name, method] of [
				["card", card(key, APPROVED)],
				["pix", pix()],
				["boleto", boleto()],
			] as const) {
				await send(
					`${name}: the store does not cover the fees`,
					12_000,
					[
						[accountId, 1],
						[vendors[0], 11_999],
					],
					method,
				);
			}

			await send("store with zero", 12_000, [
				[accountId, 0],
				[vendors[0], 12_000],
			]);
			await send("without the store", 12_000, [
				[vendors[0], 6_000],
				[vendors[1], 6_000],
			]);
			await send("only the store", 12_000, [[accountId, 12_000]]);
			await send("same vendor twice", 12_000, [
				[accountId, 2_000],
				[vendors[0], 5_000],
				[vendors[0], 5_000],
			]);
			await send("unknown vendor", 12_000, [
				[accountId, 1_200],
				[UNKNOWN_ACCOUNT, 10_800],
			]);
			await send("less than the charge", 12_000, [
				[accountId, 1_200],
				[vendors[0], 1_000],
			]);
			await send("more than the charge", 12_000, [
				[accountId, 2_000],
				[vendors[0], 12_000],
			]);
		},
	},
};
