import { expect, type Page, type Route, test } from "@playwright/test";
import {
	CARDS,
	Checkout,
	type CheckoutKind,
	CUSTOMER_STATE,
	createOrder,
	forgetSavedCards,
	type MockOrder,
	mock,
	php,
	setGatewaySettings,
	waitForOrder,
} from "./helpers.ts";

const CARD = "pagbank_credit_card";
const DEBIT = "pagbank_debit_card";
const SDK = /\/pagseguro\.min\.js/;
const SESSION = /_3ds_session/;

const CARD_UNAVAILABLE =
	"Unable to process the card. Please reload the page and try again, or use a different payment method.";
const THREEDS_UNAVAILABLE =
	"Unable to validate the card right now. Please try again or use a different payment method.";

test.use({ storageState: CUSTOMER_STATE });

test.beforeAll(() => {
	setGatewaySettings(CARD, { threeds_enabled: "yes", threeds_saved_cards: "every_purchase" });
});

test.beforeEach(async () => {
	forgetSavedCards();
	await mock("POST", "reset");
});

test.afterAll(() => {
	forgetSavedCards();
	setGatewaySettings(CARD, { threeds_enabled: "no" });
});

const charges = async () =>
	(await mock<MockOrder[]>("GET", "orders")).flatMap((order) => order.charges ?? []);

async function openAddCard(page: Page) {
	// WooCommerce takes one card every 20 seconds.
	php(
		`WC_Rate_Limiter::set_rate_limit( 'add_payment_method_' . get_user_by( 'login', 'customer' )->ID, -1 );`,
	);
	await page.goto("/my-account/add-payment-method/");
}

const newCard = async (checkout: Checkout, gateway: typeof CARD | typeof DEBIT = CARD) => {
	await checkout.choose(gateway);
	await checkout.fillCard(gateway, CARDS.frictionless);
};

interface Place {
	name: string;
	kind: CheckoutKind;
	/** Leaves the form ready to be sent. */
	prepare: (page: Page, checkout: Checkout) => Promise<void>;
	isAddCard?: boolean;
	/** Only 3DS uses the SDK, so a failure to load it is seen there. */
	usesSavedCard?: boolean;
}

const PLACES: Place[] = [
	...(["blocks", "classic"] as CheckoutKind[]).flatMap((kind) =>
		([CARD, DEBIT] as const).map((gateway) => ({
			name: `${kind} checkout, ${gateway === CARD ? "credit" : "debit"} card`,
			kind,
			prepare: async (_page: Page, checkout: Checkout) => {
				await checkout.open("test-50");
				await newCard(checkout, gateway);
			},
		})),
	),
	{
		name: "blocks checkout, saved card",
		kind: "blocks",
		usesSavedCard: true,
		prepare: async (page, checkout) => {
			await checkout.open("test-50");
			await page
				.locator('input[id^="radio-control-wc-payment-method-saved-tokens-"]')
				.first()
				.check();
		},
	},
	{
		name: "order-pay page",
		kind: "classic",
		prepare: async (page, checkout) => {
			await page.goto(createOrder({ customer: true }).url);
			await newCard(checkout);
		},
	},
	{
		name: "add payment method page",
		kind: "classic",
		isAddCard: true,
		prepare: async (page, checkout) => {
			await openAddCard(page);
			await newCard(checkout);
		},
	},
];

/** Saved through My Account, so that the mock knows the card. */
async function saveCard(page: Page) {
	const form = new Checkout(page, "classic");

	await openAddCard(page);
	await newCard(form);
	await form.submit();
	await page.waitForURL(/payment-methods/);
}

for (const { name, kind, prepare, isAddCard, usesSavedCard } of PLACES) {
	test.describe(name, () => {
		let before = 0;

		test.beforeEach(async ({ page }) => {
			if (usesSavedCard) {
				await saveCard(page);
			}

			before = (await charges()).length;
		});

		test("explains that the 3DS session failed, then takes the same card", async ({ page }) => {
			const checkout = new Checkout(page, kind);

			await page.route(SESSION, (route) => route.abort());
			await prepare(page, checkout);
			await checkout.submit();
			await expect(checkout.error.first()).toHaveText(THREEDS_UNAVAILABLE);
			expect(await charges()).toHaveLength(before);

			await page.unroute(SESSION);
			await checkout.submit();
			await (isAddCard ? page.waitForURL(/payment-methods/) : waitForOrder(page));
			expect(await charges()).toHaveLength(before + 1);
		});

		test("explains that the PagBank SDK did not load", async ({ page }) => {
			const checkout = new Checkout(page, kind);

			await page.route(SDK, (route) => route.abort());
			await prepare(page, checkout);
			await checkout.submit();
			await expect(checkout.error.first()).toHaveText(CARD_UNAVAILABLE);
			await expect(page.locator(".blockUI.blockOverlay")).toHaveCount(0);
			expect(await charges()).toHaveLength(before);
		});
	});
}

test("classic checkout with a saved card explains that the PagBank SDK did not load", async ({
	page,
}) => {
	const checkout = new Checkout(page, "classic");

	await saveCard(page);
	await page.route(SDK, (route) => route.abort());
	await checkout.open("test-50");
	await checkout.choose(CARD);
	await page.locator(`input[name="wc-${CARD}-payment-token"]:not([value="new"])`).check();
	await checkout.submit();
	await expect(checkout.error.first()).toHaveText(CARD_UNAVAILABLE);
});

/** The requests of 3DS, none of which waits for the customer. */
const STEPS = [
	{ step: "the 3DS session", url: SESSION, method: "GET" },
	{ step: "the start of 3DS", url: /\/3ds\/authentications$/, method: "POST" },
	{ step: "the decision about the challenge", url: /\/3ds\/authentications\/./, method: "POST" },
	{ step: "the result of the challenge", url: /\/3ds\/authentications\/./, method: "PATCH" },
];

for (const kind of ["blocks", "classic", "order-pay"] as const) {
	const open = async (page: Page, checkout: Checkout) => {
		if (kind === "order-pay") {
			await page.goto(createOrder({ customer: true }).url);
		} else {
			await checkout.open("test-50");
		}

		await checkout.choose(CARD);
		await checkout.fillCard(CARD, CARDS.challenge);
	};
	const form = kind === "blocks" ? "blocks" : "classic";

	for (const { step, url, method } of STEPS) {
		test(`${kind}: ${step} never comes, and its late answer charges nothing`, async ({
			page,
		}) => {
			const checkout = new Checkout(page, form);
			const held: Route[] = [];
			let challenges = 0;

			page.on("dialog", (dialog) => {
				challenges++;
				return dialog.accept();
			});
			await page.clock.install();
			await page.route(url, (route) =>
				route.request().method() === method && held.length === 0
					? void held.push(route)
					: route.continue(),
			);
			await open(page, checkout);
			await checkout.submit();
			await expect.poll(() => held.length).toBe(1);
			await page.clock.fastForward(20_000);
			await expect(checkout.error).toHaveCount(0);
			await page.clock.fastForward(11_000);
			await expect(checkout.error.first()).toHaveText(THREEDS_UNAVAILABLE);

			const answered = challenges;

			// The browser may have cancelled the request already.
			await held[0].continue().catch(() => {});
			await page.waitForTimeout(1500);
			expect(challenges).toBe(answered);
			expect(await charges()).toEqual([]);
			await expect(checkout.error.first()).toBeVisible();

			await checkout.submit();
			await waitForOrder(page);
			expect(challenges).toBe(answered + 1);
			expect(await charges()).toHaveLength(1);
		});
	}

	test(`${kind}: waits for a customer who takes minutes in the challenge`, async ({ page }) => {
		const checkout = new Checkout(page, form);

		page.on("dialog", (dialog) => dialog.accept());
		await page.clock.install();
		await open(page, checkout);
		// The confirm() of the sandbox would stop the clock, so it only opens when the customer answers.
		await page.evaluate(() => {
			const target = window as unknown as {
				answer?: () => void;
				PagSeguro: { authenticate3DS: (request: never) => Promise<unknown> };
			};
			const { authenticate3DS } = target.PagSeguro;

			target.PagSeguro.authenticate3DS = (request: {
				beforeChallenge: (challenge: { open: () => void }) => void;
			}) =>
				authenticate3DS({
					...request,
					beforeChallenge: (challenge: { open: () => void }) =>
						request.beforeChallenge({
							...challenge,
							open: () => {
								target.answer = challenge.open;
							},
						}),
				} as never);
		});
		await checkout.submit();
		await page.waitForFunction(() => "answer" in window);
		await page.clock.fastForward(15 * 60_000);
		await expect(checkout.error).toHaveCount(0);
		await page.evaluate(() => (window as unknown as { answer: () => void }).answer());
		await waitForOrder(page);
		expect(await charges()).toHaveLength(1);
	});
}
