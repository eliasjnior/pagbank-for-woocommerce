import { expect, type Page, test } from "@playwright/test";
import {
	ADMIN_STATE,
	CARDS,
	Checkout,
	CUSTOMER_STATE,
	expectOrderStatus,
	forgetSavedCards,
	mock,
	mockOrder,
	orderNotes,
	orderStatus,
	php,
	SETTINGS_URL,
	setGatewaySettings,
	waitForOrder,
} from "./helpers.ts";

const HOOK = "pagbank_woocommerce_check_pending_order";
const WEBHOOK_TEST = /pagbank(\/|%2F)v1(\/|%2F)webhook-test/;

const setPendingCheck = (value: "yes" | "no") =>
	php(`update_option( 'woocommerce_pagbank_pending_order_check', '${value}' );`);

const setPaidStatus = (value: string) =>
	php(`update_option( 'woocommerce_pagbank_paid_order_status', '${value}' );`);

/** Seconds until the scheduled checks of an order. */
const scheduledChecks = (id: number): number[] =>
	JSON.parse(
		php(
			`echo wp_json_encode( array_map( fn( $a ) => $a->get_schedule()->get_date()->getTimestamp() - time(), array_values( as_get_scheduled_actions( array( 'hook' => '${HOOK}', 'args' => array( ${id} ), 'status' => 'pending' ) ) ) ) );`,
		),
	);

/** Runs the check of an order, without waiting for its time. */
const runCheck = (id: number) =>
	php(
		`foreach ( as_get_scheduled_actions( array( 'hook' => '${HOOK}', 'args' => array( ${id} ), 'status' => 'pending' ), 'ids' ) as $action ) { ActionScheduler::runner()->process_action( $action ); }`,
	);

const lastOrder = () =>
	Number(
		php(
			`echo wc_get_orders( array( 'limit' => 1, 'orderby' => 'id', 'order' => 'DESC', 'return' => 'ids' ) )[0];`,
		),
	);

const buy = async (page: Page, gateway: string) => {
	const checkout = new Checkout(page, "blocks");

	await checkout.open("test-50");
	await checkout.choose(gateway);

	return checkout;
};

test.beforeEach(async () => {
	forgetSavedCards();
	setPendingCheck("yes");
	await mock("POST", "reset");
});

test.afterAll(async () => {
	setPendingCheck("yes");
	setPaidStatus("processing");
	await mock("POST", "reset");
});

test.describe("without webhooks", () => {
	test.use({ storageState: CUSTOMER_STATE });

	test.beforeEach(async () => {
		await mock("PUT", "settings", { webhooks: false });
	});

	test("a paid Pix is found by the check", async ({ page }) => {
		await (await buy(page, "pagbank_pix")).submit();

		const id = await waitForOrder(page);
		const [delay] = scheduledChecks(id);

		expect(delay).toBeLessThanOrEqual(1200);

		runCheck(id);
		expect(orderStatus(id)).toBe("on-hold");
		expect(orderNotes(id)).not.toContain("Payment checked in PagBank");
		expect(scheduledChecks(id)).toHaveLength(1);

		await mock("POST", `orders/${(await mockOrder(id)).id}/paid`);
		runCheck(id);
		await expectOrderStatus(id, "processing");
		expect(orderNotes(id)).toContain("Payment checked in PagBank");
		expect(scheduledChecks(id)).toHaveLength(0);
	});

	test("a boleto is checked once a day", async ({ page }) => {
		await (await buy(page, "pagbank_boleto")).submit();

		const id = await waitForOrder(page);
		const [delay] = scheduledChecks(id);

		expect(delay).toBeGreaterThan(86_000);

		await mock("POST", `orders/${(await mockOrder(id)).id}/paid`);
		runCheck(id);
		await expectOrderStatus(id, "processing");
	});

	test("a card under review is checked every hour", async ({ page }) => {
		await mock("POST", "faults/card-in-review");

		const checkout = await buy(page, "pagbank_credit_card");

		await checkout.fillCard("pagbank_credit_card", CARDS.approved);
		await checkout.submit();

		const id = await waitForOrder(page);

		await expectOrderStatus(id, "on-hold");
		expect(scheduledChecks(id)[0]).toBeGreaterThan(3500);

		await mock("POST", `orders/${(await mockOrder(id)).id}/declined`);
		runCheck(id);
		await expectOrderStatus(id, "failed");
		expect(scheduledChecks(id)).toHaveLength(0);
	});

	test("a payment on the page of Checkout PagBank saves the order from being cancelled", async ({
		page,
	}) => {
		await (await buy(page, "pagbank_checkout")).submit();
		await page.waitForURL(/\/pagamento\?code=CHEC_/);

		const id = lastOrder();
		const cancel = () =>
			php(
				`echo apply_filters( 'woocommerce_cancel_unpaid_order', true, wc_get_order( ${id} ) ) ? 'cancel' : 'keep';`,
			);

		expect(cancel()).toBe("cancel");
		await page.getByRole("button", { name: "Pay", exact: true }).click();
		await waitForOrder(page);
		expect(orderStatus(id)).toBe("pending");
		expect(cancel()).toBe("keep");
		expect(orderStatus(id)).toBe("processing");
	});

	test("nothing is checked while it is turned off", async ({ page }) => {
		setPendingCheck("no");
		await (await buy(page, "pagbank_pix")).submit();

		const id = await waitForOrder(page);

		expect(scheduledChecks(id)).toHaveLength(0);

		// What saving the setting does: the orders of before are checked too.
		php(
			`PagBank_WooCommerce\\Presentation\\PendingOrderCheck::set_enabled( true ); PagBank_WooCommerce\\Presentation\\PendingOrderCheck::get_instance()->sweep();`,
		);
		expect(scheduledChecks(id)).toHaveLength(1);

		// Turned off and on again, with the checks under way.
		php(
			`$c = 'PagBank_WooCommerce\\\\Presentation\\\\PendingOrderCheck'; $c::set_enabled( false ); $c::set_enabled( true );`,
		);
		expect(scheduledChecks(id)).toHaveLength(0);
		php(`PagBank_WooCommerce\\Presentation\\PendingOrderCheck::get_instance()->sweep();`);
		expect(scheduledChecks(id)).toHaveLength(1);
	});

	test("a boleto chosen on the page is followed after the page expires", async ({ page }) => {
		await (await buy(page, "pagbank_checkout")).submit();
		await page.waitForURL(/\/pagamento\?code=CHEC_/);

		const id = lastOrder();

		await page.locator('[name="method"]').selectOption("BOLETO");
		await page.getByRole("button", { name: "Leave awaiting payment" }).click();
		await waitForOrder(page);
		runCheck(id);
		await expectOrderStatus(id, "on-hold");
		expect(scheduledChecks(id)[0]).toBeGreaterThan(80_000);

		// PagBank does not answer, and the page has expired.
		php(
			`$o = wc_get_order( ${id} ); $o->update_meta_data( '_pagbank_checkout_expiration_date', gmdate( DATE_ATOM, time() - 90000 ) ); $o->save();`,
		);
		await mock("POST", "faults", { method: "GET", path: "^/checkouts/", status: 503 });
		runCheck(id);
		expect(scheduledChecks(id)[0]).toBeGreaterThan(80_000);

		await mock("POST", `orders/${(await mockOrder(id)).id}/paid`);
		runCheck(id);
		await expectOrderStatus(id, "processing");
	});
});

test.describe("status of paid orders", () => {
	test.use({ storageState: CUSTOMER_STATE });

	test.beforeEach(() => setPaidStatus("completed"));
	test.afterEach(() => setPaidStatus("processing"));

	test("a paid card moves the order to the chosen status", async ({ page }) => {
		const checkout = await buy(page, "pagbank_credit_card");

		await checkout.fillCard("pagbank_credit_card", CARDS.approved);
		await checkout.submit();
		await expectOrderStatus(await waitForOrder(page), "completed");
	});

	test("a Pix paid later moves the order to the chosen status", async ({ page }) => {
		await (await buy(page, "pagbank_pix")).submit();

		const id = await waitForOrder(page);

		await expectOrderStatus(id, "on-hold");
		await mock("POST", `orders/${(await mockOrder(id)).id}/paid`);
		await expectOrderStatus(id, "completed");
	});
});

test.describe("page cache", () => {
	test.use({ storageState: CUSTOMER_STATE });

	test("the page of a Pix is not served from a cache", async ({ page }) => {
		const asked: string[] = [];

		page.on("response", (response) => {
			if (/\/order\/\d+\/status/.test(decodeURIComponent(response.url()))) {
				expect(response.headers()["cache-control"]).toContain("no-store");
				asked.push(response.url());
			}
		});
		await (await buy(page, "pagbank_pix")).submit();
		await waitForOrder(page);
		await expect.poll(() => new Set(asked).size, { timeout: 20_000 }).toBeGreaterThan(1);
	});

	for (const kind of ["blocks", "classic"] as const) {
		test(`${kind} checkout does not take the installments nor the 3DS session from a cache`, async ({
			page,
		}) => {
			const asked: string[] = [];
			const countOf = (endpoint: string) =>
				asked.filter((url) => url.includes(endpoint)).length;

			setGatewaySettings("pagbank_credit_card", {
				installments_enabled: "yes",
				maximum_installments: "12",
				transfer_of_interest_enabled: "yes",
				threeds_enabled: "yes",
			});

			try {
				page.on("dialog", (dialog) => dialog.accept());
				page.on("response", (response) => {
					if (/pagbank_credit_card_(installments|3ds_session)/.test(response.url())) {
						expect(response.headers()["cache-control"]).toContain("no-store");
						asked.push(response.url());
					}
				});

				const checkout = new Checkout(page, kind);

				await checkout.open("test-1200");
				await checkout.choose("pagbank_credit_card");

				// Ends with a card already asked about, for the same total.
				for (const [index, card] of [
					CARDS.challenge,
					CARDS.approved,
					CARDS.challenge,
				].entries()) {
					await checkout.fillCard("pagbank_credit_card", card);
					await expect.poll(() => countOf("_installments")).toBe(index + 1);
				}

				await checkout.submit();
				await expectOrderStatus(await waitForOrder(page), "processing");
				expect(countOf("_3ds_session")).toBe(1);
				expect(new Set(asked).size).toBe(asked.length);
				expect(asked.every((url) => /[?&]_=\d+/.test(url))).toBe(true);
			} finally {
				setGatewaySettings("pagbank_credit_card", {
					installments_enabled: "no",
					transfer_of_interest_enabled: "no",
					threeds_enabled: "no",
				});
			}
		});
	}
});

test.describe("settings screen", () => {
	test.use({ storageState: ADMIN_STATE });

	test("the webhook test reaches the store", async ({ page }) => {
		await page.goto(SETTINGS_URL);
		await page.getByRole("button", { name: "Test webhook" }).click();
		await expect(page.locator(".pagbank-webhook-test")).toContainText(
			"The webhook reached the store.",
			{ timeout: 25_000 },
		);
		await expect(page.getByRole("button", { name: "Copy message" })).toHaveCount(0);
	});

	test("a blocked webhook gives a message for the hosting", async ({ page }) => {
		await page.route(WEBHOOK_TEST, (route) =>
			route.fulfill({
				json: {
					result: "blocked",
					http_status: 403,
					url: "https://store.example/wc-api/pagbank_woocommerce_handler/",
					tested_at: "2026-08-03 12:00:00 UTC",
					user_agent: "Go-http-client/2.0",
					server: "Apache",
					detail: "Forbidden",
				},
			}),
		);
		await page.goto(SETTINGS_URL);
		await page.getByRole("button", { name: "Test webhook" }).click();
		await expect(page.locator(".pagbank-webhook-test")).toContainText(
			"Your hosting is blocking the webhooks. (code 403)",
		);
		await expect(page.getByLabel("Message for the hosting")).toHaveValue(
			/POST https:\/\/store\.example[\s\S]*Go-http-client[\s\S]*HTTP 403 \(Apache\)/,
		);
	});

	test("the periodic check can be turned off", async ({ page }) => {
		const toggle = page.getByLabel("Check the unpaid orders periodically");

		await page.goto(SETTINGS_URL);
		await expect(toggle).toBeChecked();
		await toggle.uncheck();
		await page.getByRole("button", { name: "Save changes" }).click();
		await expect(page.getByText("Settings saved.").first()).toBeVisible();
		await page.reload();
		await expect(toggle).not.toBeChecked();
	});

	test("the status of paid orders can be chosen", async ({ page }) => {
		const select = page.getByLabel("After the payment is confirmed, move the order to");

		setPaidStatus("processing");
		await page.goto(SETTINGS_URL);
		await expect(select).toHaveValue("processing");
		await expect(select.locator("option")).toHaveText([
			"Processing (WooCommerce default)",
			"Completed",
		]);
		await select.selectOption("completed");
		await page.getByRole("button", { name: "Save changes" }).click();
		await expect(page.getByText("Settings saved.").first()).toBeVisible();
		await page.reload();
		await expect(select).toHaveValue("completed");
	});
});
