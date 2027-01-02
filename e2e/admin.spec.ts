import { type Browser, expect, type Page, test } from "@playwright/test";
import {
	ADMIN_STATE,
	CARDS,
	Checkout,
	CUSTOMER_STATE,
	expectOrderStatus,
	mock,
	mockOrder,
	orderNotes,
	php,
	waitForOrder,
} from "./helpers.ts";

test.use({ storageState: ADMIN_STATE });

test.beforeEach(async () => {
	await mock("POST", "reset");
});

async function payWithCard(browser: Browser, baseURL: string | undefined) {
	const context = await browser.newContext({ storageState: CUSTOMER_STATE, baseURL });
	const page = await context.newPage();
	const checkout = new Checkout(page, "blocks");

	await checkout.open("test-50");
	await checkout.choose("pagbank_credit_card");
	await checkout.fillCard("pagbank_credit_card", CARDS.approved);
	await checkout.submit();

	const id = await waitForOrder(page);

	await context.close();

	return id;
}

async function requestRefund(page: Page, id: number, amount: string) {
	await page.goto(`/wp-admin/admin.php?page=wc-orders&action=edit&id=${id}`);
	await page.locator("button.refund-items").click();
	await page.locator("#refund_amount").evaluate((input: HTMLInputElement) => {
		input.readOnly = false;
	});
	await page.locator("#refund_amount").fill(amount);
	await page.locator("#refund_amount").dispatchEvent("change");
	await page.evaluate(() => {
		document.body.dataset.stale = "yes";
	});
	await page.locator("button.do-api-refund").click();
}

/** Refunds through the order screen, which WooCommerce reloads once the refund is stored. */
async function refund(page: Page, id: number, amount: string) {
	await requestRefund(page, id, amount);
	await expect(page.locator("body:not([data-stale])")).toBeAttached({ timeout: 15_000 });
	await page.waitForLoadState();
}

const expectRefunded = (id: number, cents: number) =>
	expect.poll(async () => (await mockOrder(id)).charges?.[0].amount.summary.refunded).toBe(cents);

test("refunds two equal parts of an order, then the rest", async ({ page, browser, baseURL }) => {
	const id = await payWithCard(browser, baseURL);

	page.on("dialog", (dialog) => dialog.accept());

	for (const [amount, refunded] of [
		["20", 2000],
		["20", 4000],
		["10", 5000],
	] as const) {
		await refund(page, id, amount);
		await expectRefunded(id, refunded);
	}

	expect((await mockOrder(id)).charges?.[0].status).toBe("CANCELED");
	await expectOrderStatus(id, "refunded");
});

test("tells the admin why PagBank refused a refund, then refunds the same amount", async ({
	page,
	browser,
	baseURL,
}) => {
	const id = await payWithCard(browser, baseURL);
	const messages: string[] = [];

	page.on("dialog", (dialog) => {
		messages.push(dialog.message());
		return dialog.accept();
	});
	await mock("POST", "faults/refund-balance");
	await requestRefund(page, id, "10");
	await expect.poll(() => messages.at(-1)).toContain("available balance");
	await expectOrderStatus(id, "processing");
	expect(orderNotes(id)).toContain("available balance");

	await mock("POST", "faults/refund-too-early");
	await requestRefund(page, id, "10");
	await expect.poll(() => messages.at(-1)).toContain("right after");

	await refund(page, id, "10");
	await expectRefunded(id, 1000);
});

test("connects the store through the authorization page", async ({ page }) => {
	const token = () =>
		php(`echo get_option( 'woocommerce_pagbank_connect_data_sandbox' )['access_token'];`);
	const before = token();

	await page.goto("/wp-admin/admin.php?page=wc-settings&tab=checkout&section=pagbank_pix");
	await page.locator(".pagbank-connect__button").click();

	const popupPromise = page.waitForEvent("popup");

	await page.locator(".pagbank-connect-modal__sandbox button").click();

	const popup = await popupPromise;

	await popup.getByRole("button", { name: "Authorize" }).click();
	await expect.poll(token).not.toBe(before);
	await expect(page.locator(".pagbank-connect")).toContainText(
		"ACCO_00000000-0000-0000-0000-000000000100",
	);
});

test("opens the logs from the settings of a payment method", async ({ page }) => {
	php(`foreach ( array( 'pagbank_pix', 'pagbank_boleto' ) as $source ) {
		wc_get_logger()->info( 'An entry', array( 'source' => $source ) );
	}`);

	await page.goto("/wp-admin/admin.php?page=wc-settings&tab=checkout&section=pagbank_pix");

	const popupPromise = page.waitForEvent("popup");

	await page.locator(".pagbank-logs-links a").first().click();

	const logs = (await popupPromise).locator("#logs-list-table-form, .wp-list-table").last();

	await expect(logs).toContainText("pagbank_pix");
	await expect(logs).not.toContainText("pagbank_boleto");
});
