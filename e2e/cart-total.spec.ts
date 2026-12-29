import { expect, type Page, test } from "@playwright/test";
import {
	applyCoupon,
	CARDS,
	Checkout,
	CUSTOMER_STATE,
	mock,
	mockOrder,
	php,
	setGatewaySettings,
	waitForOrder,
} from "./helpers.ts";

test.use({ storageState: CUSTOMER_STATE });

test.beforeEach(async () => {
	await mock("POST", "reset");
});

/** Nothing else changes on the page afterwards, so only the coupon can refresh the total. */
async function applyCouponLast(page: Page) {
	await applyCoupon(page, "blocks");
	await expect(page.locator(".wc-block-components-totals-footer-item").first()).toContainText(
		/45[.,]00/,
	);
}

test.describe("3D Secure", () => {
	test.beforeAll(() => {
		setGatewaySettings("pagbank_credit_card", { threeds_enabled: "yes" });
	});

	test.afterAll(() => {
		setGatewaySettings("pagbank_credit_card", { threeds_enabled: "no" });
	});

	for (const gateway of ["pagbank_credit_card", "pagbank_debit_card"] as const) {
		test(`${gateway} authenticates the total with the coupon`, async ({ page }) => {
			const checkout = new Checkout(page, "blocks");

			await checkout.open("test-50");
			await checkout.choose(gateway);
			await checkout.fillCard(gateway, CARDS.frictionless);
			await page.waitForTimeout(3000);
			await applyCouponLast(page);
			await checkout.submit();

			const { charges } = await mockOrder(await waitForOrder(page));
			const log = await mock<Array<{ path: string; request: { amount?: object } }>>(
				"GET",
				"log",
			);

			expect(charges?.[0].amount.value).toBe(4500);
			expect(
				log.find(({ path }) => path.endsWith("/3ds/authentications"))?.request.amount,
			).toMatchObject({ value: 4500 });
		});
	}
});

test.describe("wallets", () => {
	const PLUGIN = "WPMU_PLUGIN_DIR . '/pagbank-e2e-wallets.php'";

	test.beforeAll(() => {
		php(
			`file_put_contents( ${PLUGIN}, "<?php define( 'PAGBANK_FEATURE_FLAG_GOOGLE_PAY_ENABLED', true ); define( 'PAGBANK_FEATURE_FLAG_APPLE_PAY_ENABLED', true );" );`,
		);
		// Certificates that only have to look valid: the session never leaves the browser.
		php(
			`$c = array( 'account_id' => get_option( 'woocommerce_pagbank_connect_data_sandbox' )['account_id'] ?? '', 'merchant_id' => 'merchant.test', 'expires_at' => time() + YEAR_IN_SECONDS ); update_option( 'woocommerce_pagbank_apple_pay_setup_sandbox', array( 'processing' => $c, 'identity' => $c ) );`,
		);

		for (const gateway of ["pagbank_google_pay", "pagbank_apple_pay"]) {
			setGatewaySettings(gateway, { enabled: "yes", environment: "sandbox" });
		}
	});

	test.afterAll(() => {
		for (const gateway of ["pagbank_google_pay", "pagbank_apple_pay"]) {
			setGatewaySettings(gateway, { enabled: "no" });
		}

		php(`delete_option( 'woocommerce_pagbank_apple_pay_setup_sandbox' ); unlink( ${PLUGIN} );`);
	});

	test.beforeEach(async ({ baseURL, page }) => {
		const { hostname } = new URL(baseURL ?? "");

		// The wallets need HTTPS. WordPress believes the header, so no certificate is involved.
		await page.route(
			(url) => url.protocol === "https:" && url.hostname === hostname,
			async (route) => {
				const request = route.request();

				await route.fulfill({
					response: await page.request.fetch(request.url().replace("https:", "http:"), {
						method: request.method(),
						headers: { ...request.headers(), "x-forwarded-proto": "https" },
						data: request.postDataBuffer() ?? undefined,
						maxRedirects: 0,
					}),
				});
			},
		);
		await page.route(/pay\.google\.com|applepay\.cdn-apple\.com/, (route) =>
			route.fulfill({ contentType: "text/javascript", body: "" }),
		);
		await page.addInitScript(() => {
			const amounts: string[] = [];

			Object.assign(window, {
				walletAmounts: amounts,
				google: {
					payments: {
						api: {
							PaymentsClient: class {
								async isReadyToPay() {
									return { result: true };
								}

								createButton({ onClick }: { onClick: () => void }) {
									const button = document.createElement("button");
									button.type = "button";
									button.addEventListener("click", onClick);

									return button;
								}

								async loadPaymentData(request: {
									transactionInfo: { totalPrice: string };
								}) {
									amounts.push(request.transactionInfo.totalPrice);

									throw { statusCode: "CANCELED" };
								}
							},
						},
					},
				},
				ApplePaySession: class {
					static supportsVersion = () => true;
					static canMakePayments = () => true;
					private readonly amount: string;
					oncancel?: () => void;

					constructor(_version: number, request: { total: { amount: string } }) {
						this.amount = request.total.amount;
					}

					begin() {
						amounts.push(this.amount);
						setTimeout(() => this.oncancel?.());
					}

					abort() {}
				},
			});
		});
	});

	async function openWallet(page: Page, gateway: string) {
		const checkout = new Checkout(page, "blocks");

		await checkout.open("test-50");
		await page.goto(page.url().replace("http:", "https:"));
		await checkout.choose(gateway);
	}

	/**
	 * Clicks the button as soon as the total with the coupon is on the screen, and again once the page
	 * is quiet. Returns the amounts already asked for when each click ends.
	 */
	async function payTwice(page: Page, selector: string) {
		// Choosing the method also saves the order, which would refresh the total by itself.
		await page.waitForTimeout(3000);
		await page.waitForLoadState("networkidle");

		const first = page.evaluate(
			(wrapper) =>
				new Promise<void>((resolve) => {
					const click = () => {
						const total = document.querySelector(
							".wc-block-components-totals-footer-item",
						)?.textContent;
						const button = document.querySelector<HTMLElement>(
							`${wrapper}[aria-busy="false"] > *`,
						);

						if (!button || !/45[.,]00/.test(total ?? "")) {
							requestAnimationFrame(click);
							return;
						}

						button.click();
						resolve();
					};

					click();
				}),
			selector,
		);

		await applyCouponLast(page);
		await first;
		await page.waitForTimeout(3000);

		return page
			.locator(`${selector}[aria-busy="false"] > *`)
			.evaluate((button: HTMLElement) => {
				button.click();

				return [...(window as unknown as { walletAmounts: string[] }).walletAmounts];
			});
	}

	test("Google Pay asks for the total with the coupon", async ({ page }) => {
		await openWallet(page, "pagbank_google_pay");
		await expect(page.locator(".pagbank-google-pay-button button")).toBeAttached();
		await payTwice(page, ".pagbank-google-pay-button");

		// The checkout is validated before the sheet opens.
		await expect
			.poll(() =>
				page.evaluate(
					() => (window as unknown as { walletAmounts: string[] }).walletAmounts,
				),
			)
			.toEqual(["45.00", "45.00"]);
	});

	test("Apple Pay asks for the total with the coupon", async ({ page }) => {
		await openWallet(page, "pagbank_apple_pay");
		await expect(page.locator("apple-pay-button")).toBeAttached();

		// Read in the same task as the click: Safari only opens the sheet directly in it.
		expect(await payTwice(page, ".pagbank-apple-pay-button")).toEqual(["45.00", "45.00"]);
	});
});
