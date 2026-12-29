import { expect, type Page, test } from "@playwright/test";
import {
	CARDS,
	Checkout,
	CUSTOMER_STATE,
	forgetSavedCards,
	type MockOrder,
	mock,
	mockOrder,
	php,
	setGatewaySettings,
	waitForOrder,
} from "./helpers.ts";

const RETRY_HOOK = "pagbank_woocommerce_retry_card_check_refund";

const savedCards = () =>
	Number(
		php(
			`echo count( WC_Payment_Tokens::get_customer_tokens( get_user_by( 'login', 'customer' )->ID, 'pagbank_credit_card' ) );`,
		),
	);

const pendingRefunds = () =>
	Number(
		php(
			`echo count( as_get_scheduled_actions( array( 'hook' => '${RETRY_HOOK}', 'status' => 'pending' ), 'ids' ) );`,
		),
	);

const authentications = async () =>
	(await mock<Array<{ path: string }>>("GET", "log")).filter(({ path }) =>
		path.endsWith("/3ds/authentications"),
	).length;

/** My Account prints the same form as the classic checkout. */
async function addCard(page: Page, number: string) {
	const form = new Checkout(page, "classic");

	// WooCommerce takes one card every 20 seconds.
	php(
		`WC_Rate_Limiter::set_rate_limit( 'add_payment_method_' . get_user_by( 'login', 'customer' )->ID, -1 );`,
	);
	await page.goto("/my-account/add-payment-method/");
	await form.choose("pagbank_credit_card");
	await form.fillCard("pagbank_credit_card", number);
	await form.submit();
}

const cardCheck = async () => (await mock<MockOrder[]>("GET", "orders"))[0]?.charges?.[0];

test.use({ storageState: CUSTOMER_STATE });

test.beforeEach(async () => {
	forgetSavedCards();
	php(`as_unschedule_all_actions( '${RETRY_HOOK}' );`);
	await mock("POST", "reset");
});

test.afterAll(() => {
	forgetSavedCards();
	setGatewaySettings("pagbank_credit_card", {
		threeds_enabled: "no",
		threeds_saved_cards: "every_purchase",
	});
});

test.describe("adding a card in My Account", () => {
	test("charges R$ 1, gives it back and saves the card once", async ({ page }) => {
		for (let attempt = 0; attempt < 2; attempt++) {
			await addCard(page, CARDS.approved);
			await page.waitForURL(/payment-methods/);

			const charge = await cardCheck();

			expect(charge?.amount).toMatchObject({ value: 100, summary: { refunded: 100 } });
			expect(savedCards()).toBe(1);
		}

		expect(pendingRefunds()).toBe(0);
	});

	test("shows the row of the method only when there is another one", async ({ page }) => {
		const radio = page.locator("#payment_method_pagbank_credit_card");
		const row = page.locator('label[for="payment_method_pagbank_credit_card"]');
		const number = page.locator("#pagbank_credit_card-card-number");

		await page.goto("/my-account/add-payment-method/");
		await expect(number).toBeVisible();
		await expect(radio).toBeChecked();
		await expect(radio).toBeHidden();
		await expect(row).toBeHidden();

		await page.locator("#add_payment_method .payment_methods").evaluate((list) =>
			list.insertAdjacentHTML(
				"beforeend",
				`<li class="woocommerce-PaymentMethod payment_method_other">
					<input type="radio" class="input-radio" name="payment_method" id="payment_method_other" value="other">
					<label for="payment_method_other">Other</label>
				</li>`,
			),
		);
		await expect(radio).toBeVisible();
		await expect(row).toBeVisible();
		await expect(number).toBeVisible();

		// The icon is as tall as on the checkout.
		expect((await row.locator("img").boundingBox())?.height).toBeLessThanOrEqual(24);

		await page
			.locator("#add_payment_method .payment_method_pagbank_credit_card")
			.first()
			.evaluate((item) => item.remove());
		await expect(page.locator('label[for="payment_method_other"]')).toBeVisible();
	});

	test("does not save a declined card", async ({ page }) => {
		await addCard(page, CARDS.declined);
		await expect(new Checkout(page, "classic").error.first()).toBeVisible();
		expect((await cardCheck())?.status).toBe("DECLINED");
		expect(savedCards()).toBe(0);
	});

	test("gives the R$ 1 back later when PagBank refuses at first", async ({ page }) => {
		await mock("POST", "faults/refund-too-early");
		await addCard(page, CARDS.approved);
		await page.waitForURL(/payment-methods/);
		expect((await cardCheck())?.amount.summary.refunded).toBe(0);
		expect(pendingRefunds()).toBe(1);

		php(
			`foreach ( as_get_scheduled_actions( array( 'hook' => '${RETRY_HOOK}', 'status' => 'pending' ), 'ids' ) as $id ) { ActionScheduler::runner()->process_action( $id ); }`,
		);
		expect((await cardCheck())?.amount.summary.refunded).toBe(100);
		expect(pendingRefunds()).toBe(0);
	});
});

for (const [mode, expected] of [
	["every_purchase", 2],
	["once", 1],
] as const) {
	test(`3DS on saved cards, ${mode}: ${expected} authentications to add a card and buy with it`, async ({
		page,
	}) => {
		const checkout = new Checkout(page, "blocks");

		setGatewaySettings("pagbank_credit_card", {
			threeds_enabled: "yes",
			threeds_saved_cards: mode,
		});
		await addCard(page, CARDS.frictionless);
		await page.waitForURL(/payment-methods/);
		expect(await authentications()).toBe(1);

		await checkout.open("test-50");
		await page
			.locator('input[id^="radio-control-wc-payment-method-saved-tokens-"]')
			.first()
			.check();
		await checkout.submit();
		expect((await mockOrder(await waitForOrder(page))).charges?.[0].status).toBe("PAID");
		expect(await authentications()).toBe(expected);
	});
}
