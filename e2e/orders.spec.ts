import { expect, type Page, test } from "@playwright/test";
import {
	ADMIN_STATE,
	applyCoupon,
	CARDS,
	Checkout,
	type CheckoutKind,
	COMPANY_STATE,
	CUSTOMER_STATE,
	createOrder,
	expectOrderStatus,
	forgetInstallments,
	forgetSavedCards,
	type MockOrder,
	mock,
	mockOrder,
	orderMeta,
	orderNotes,
	orderStatus,
	php,
	runFeeQuotes,
	setGatewaySettings,
	waitForOrder,
} from "./helpers.ts";

/** The seeded company. */
const COMPANY = "Empresa de Teste Ltda";

const INSTALLMENTS = 'select[id^="pagbank"][id*="installments"]:visible';
const INSTALLMENTS_URL = /pagbank_credit_card_installments/;
const SAVED_CARD = 'input[id^="radio-control-wc-payment-method-saved-tokens-"]';

/** Asks for 12 installments whatever the form has. Tells whether a request was changed. */
async function tamperInstallments(page: Page, kind: CheckoutKind) {
	let isTampered = false;

	await page.route(
		(url) => /wc\/store\/v1\/checkout|wc-ajax=checkout/.test(decodeURIComponent(url.href)),
		async (route) => {
			const body = route.request().postData() ?? "";
			const postData =
				kind === "blocks"
					? body.replace(
							/("key":"pagbank_credit_card-installments","value":)"1"/,
							'$1"12"',
						)
					: `${body}&pagbank_credit_card-installments=12`;

			if (postData === body) {
				await route.continue();
				return;
			}

			isTampered = true;
			await route.continue({ postData });
		},
	);

	return () => isTampered;
}

test.use({ storageState: CUSTOMER_STATE });

test.beforeEach(async () => {
	await mock("POST", "reset");
});

test.describe("installments with interest", () => {
	test.beforeAll(() => {
		setGatewaySettings("pagbank_credit_card", {
			installments_enabled: "yes",
			maximum_installments: "12",
			transfer_of_interest_enabled: "yes",
			maximum_installments_interest_free: "3",
		});
	});

	test.afterAll(() => {
		setGatewaySettings("pagbank_credit_card", { installments_enabled: "no" });
	});

	for (const kind of ["blocks", "classic"] as CheckoutKind[]) {
		test(`${kind} checkout charges the plan PagBank calculated`, async ({ page }) => {
			const checkout = new Checkout(page, kind);

			await checkout.open("test-1200");
			await checkout.choose("pagbank_credit_card");
			await checkout.fillCard("pagbank_credit_card", CARDS.approved);
			await page.locator(INSTALLMENTS).selectOption("6");
			await checkout.submit();

			const id = await waitForOrder(page);
			const [charge] = (await mockOrder(id)).charges ?? [];

			// The plan of six installments, three without interest, that production answered.
			expect(charge.payment_method.installments).toBe(6);
			expect(charge.amount).toMatchObject({
				value: 128_472,
				fees: { buyer: { interest: { total: 8_472, installments: 3 } } },
			});
			await expectOrderStatus(id, "processing");
			expect(totals(id)).toEqual({ total: 128_472, fees: 1 });
			await expect(page.locator(".woocommerce-table--order-details")).toContainText(
				/1[.,]284[.,]72/,
			);
		});

		test(`${kind} checkout adds nothing to a plan the store pays the interest of`, async ({
			page,
		}) => {
			const checkout = new Checkout(page, kind);

			await checkout.open("test-1200");
			await checkout.choose("pagbank_credit_card");
			await checkout.fillCard("pagbank_credit_card", CARDS.approved);
			await page.locator(INSTALLMENTS).selectOption("3");
			await checkout.submit();

			const id = await waitForOrder(page);
			const [charge] = (await mockOrder(id)).charges ?? [];

			expect(charge.payment_method.installments).toBe(3);
			expect(charge.amount.value).toBe(120_000);
			expect(charge.amount.fees).toBeUndefined();
			expect(totals(id)).toEqual({ total: 120_000, fees: 0 });
		});

		// What the sandbox answers to every calculation.
		test(`${kind} checkout charges nothing when PagBank cannot calculate`, async ({ page }) => {
			const checkout = new Checkout(page, kind);

			forgetInstallments();
			await mock("POST", "faults", {
				method: "GET",
				path: "^/charges/fees/calculate",
				status: 400,
				remaining: 10,
			});
			await checkout.open("test-1200");
			await checkout.choose("pagbank_credit_card");
			await checkout.fillCard("pagbank_credit_card", CARDS.approved);

			// The classic checkout warns as soon as the card number is typed.
			if (kind === "blocks") {
				await checkout.submit();
			}

			await expect(checkout.error.first()).toBeVisible();
			expect(await mock("GET", "orders")).toEqual([]);
		});
	}

	test("order screen shows the interest, the fee and the net", async ({ page, browser }) => {
		const checkout = new Checkout(page, "blocks");

		await checkout.open("test-1200");
		await checkout.choose("pagbank_credit_card");
		await checkout.fillCard("pagbank_credit_card", CARDS.approved);
		await page.locator(INSTALLMENTS).selectOption("6");
		await checkout.submit();

		const id = await waitForOrder(page);

		runFeeQuotes();

		const admin = await browser.newContext({ storageState: ADMIN_STATE });
		const order = await admin.newPage();

		await order.goto(`/wp-admin/admin.php?page=wc-orders&action=edit&id=${id}`);

		const panel = order.locator("#pagbank-order-payment");
		const [charge] = (await mockOrder(id)).charges ?? [];

		await expect(panel).toContainText("2097");
		await expect(panel.locator(".pagbank-order-panel__headline")).toContainText(
			/1[.,]115[.,]48/,
		);

		// Installment, interest, total and fee.
		for (const amount of [/214[.,]12/, /84[.,]72/, /1[.,]284[.,]72/, /84[.,]52/]) {
			await expect(panel).toContainText(amount);
		}

		await panel.locator("summary").click();
		await expect(panel.getByText(charge.id)).toBeVisible();
		await admin.close();
	});

	const totals = (id: number) =>
		JSON.parse(
			php(
				`$o = wc_get_order( ${id} ); echo wp_json_encode( array( 'total' => (int) round( $o->get_total() * 100 ), 'fees' => count( $o->get_fees() ) ) );`,
			),
		);

	test("charges interest from the second installment when the store pays none", async ({
		page,
	}) => {
		const checkout = new Checkout(page, "blocks");

		setGatewaySettings("pagbank_credit_card", { maximum_installments_interest_free: "1" });

		try {
			await checkout.open("test-1200");
			await checkout.choose("pagbank_credit_card");
			await checkout.fillCard("pagbank_credit_card", CARDS.approved);
			await page.locator(INSTALLMENTS).selectOption("2");
			await checkout.submit();

			const id = await waitForOrder(page);

			expect((await mockOrder(id)).charges?.[0].amount).toMatchObject({
				value: 126_312,
				fees: { buyer: { interest: { total: 6_312, installments: 2 } } },
			});
			expect(totals(id)).toEqual({ total: 126_312, fees: 1 });
		} finally {
			setGatewaySettings("pagbank_credit_card", { maximum_installments_interest_free: "3" });
		}
	});

	test("refunds the interest with the rest of the order", async ({ page }) => {
		const checkout = new Checkout(page, "blocks");
		const refund = (amount: number) =>
			php(
				`$r = wc_create_refund( array( 'order_id' => ${id}, 'amount' => ${amount}, 'refund_payment' => true ) ); echo is_wp_error( $r ) ? $r->get_error_message() : 'refunded';`,
			);
		const charge = async () => (await mockOrder(id)).charges?.[0];

		await checkout.open("test-1200");
		await checkout.choose("pagbank_credit_card");
		await checkout.fillCard("pagbank_credit_card", CARDS.approved);
		await page.locator(INSTALLMENTS).selectOption("6");
		await checkout.submit();

		const id = await waitForOrder(page);

		await expectOrderStatus(id, "processing");

		expect(refund(1200)).toBe("refunded");
		expect(await charge()).toMatchObject({
			status: "PAID",
			amount: { summary: { refunded: 120_000 } },
		});
		expect(orderStatus(id)).toBe("processing");

		expect(refund(84.72)).toBe("refunded");
		expect(await charge()).toMatchObject({
			status: "CANCELED",
			amount: { summary: { refunded: 128_472 } },
		});
		await expectOrderStatus(id, "refunded");
		expect(totals(id)).toEqual({ total: 128_472, fees: 1 });
	});

	test("adds the interest of a charge whose answer was lost", async ({ page }) => {
		test.slow();

		const checkout = new Checkout(page, "classic");

		await checkout.open("test-1200");
		await checkout.choose("pagbank_credit_card");
		await checkout.fillCard("pagbank_credit_card", CARDS.approved);
		await page.locator(INSTALLMENTS).selectOption("6");
		// The plugin gives up after 15 seconds, and PagBank creates the order after 20.
		await mock("POST", "faults/timeout");
		await checkout.submit();
		await expect(checkout.error.first()).toBeVisible({ timeout: 30_000 });
		await expect
			.poll(async () => (await mock<unknown[]>("GET", "orders")).length, { timeout: 30_000 })
			.toBe(1);

		const [{ reference_id, charges }] = await mock<MockOrder[]>("GET", "orders");
		const id = Number(reference_id.split(":")[0]);

		await expectOrderStatus(id, "processing");
		expect(orderMeta(id, "_pagbank_charge_id")).toBe(charges?.[0].id);
		expect(totals(id)).toEqual({ total: 128_472, fees: 1 });
	});

	test("Checkout PagBank adds the interest the customer chose on its page", async ({ page }) => {
		const checkout = new Checkout(page, "classic");

		await checkout.open("test-1200");
		await checkout.choose("pagbank_checkout");
		await checkout.submit();
		await page.waitForURL(/\/pagamento\?code=CHEC_/);
		await page.getByLabel("Installments").selectOption("6");
		await page.getByRole("button", { name: "Pay", exact: true }).click();

		const id = await waitForOrder(page);

		await expectOrderStatus(id, "processing");
		expect((await mockOrder(id)).charges?.[0].amount).toMatchObject({
			value: 135_072,
			fees: { buyer: { interest: { total: 15_072, installments: 6 } } },
		});
		expect(totals(id)).toEqual({ total: 135_072, fees: 1 });
	});

	test("blocks checkout waits for the plans of the new total", async ({ page }) => {
		const checkout = new Checkout(page, "blocks");
		const installments = page.locator(INSTALLMENTS);
		let answer = () => {};
		const isAnswered = new Promise<void>((resolve) => {
			answer = resolve;
		});

		await checkout.open("test-1200");
		await checkout.choose("pagbank_credit_card");
		await checkout.fillCard("pagbank_credit_card", CARDS.approved);
		await installments.selectOption("6");
		await page.route(INSTALLMENTS_URL, async (route) => {
			await isAnswered;
			await route.continue();
		});
		await applyCoupon(page, "blocks");
		await expect(installments).toBeDisabled();
		await checkout.submit();
		await expect(checkout.error.first()).toBeVisible();
		expect(await mock("GET", "orders")).toEqual([]);

		answer();
		await expect(installments).toBeEnabled();
		await expect(installments).toHaveValue("6");

		// "6x of R$ 189,00 with interest (R$ 1.134,00)": the total is what is charged.
		const shown = await installments.locator("option:checked").innerText();

		await checkout.submit();

		const [charge] = (await mockOrder(await waitForOrder(page))).charges ?? [];

		expect(charge.payment_method.installments).toBe(6);
		expect(charge.amount.value).toBeGreaterThan(108_000);
		expect(shown.replace(/\D/g, "")).toMatch(new RegExp(`${charge.amount.value}$`));
	});

	/** Chooses six installments and applies a coupon while the plans cannot be calculated. */
	async function failRecalculation(page: Page) {
		const installments = page.locator(INSTALLMENTS);

		await installments.selectOption("6");
		await page.route(INSTALLMENTS_URL, (route) =>
			route.fulfill({ status: 500, json: { success: false, data: { message: "" } } }),
		);

		const failure = page.waitForResponse(INSTALLMENTS_URL);

		await applyCoupon(page, "blocks");
		await failure;
		await expect(installments).toBeEnabled();
		await expect(installments).toHaveValue("6");
	}

	test("blocks checkout keeps the chosen plan when the recalculation fails", async ({ page }) => {
		const checkout = new Checkout(page, "blocks");
		const installments = page.locator(INSTALLMENTS);

		await checkout.open("test-1200");
		await checkout.choose("pagbank_credit_card");
		await checkout.fillCard("pagbank_credit_card", CARDS.approved);
		await failRecalculation(page);

		// Each refused payment asks for the plans again.
		const retry = page.waitForResponse(INSTALLMENTS_URL);

		await checkout.submit();
		await retry;
		await expect(checkout.error.first()).toBeVisible();
		await expect(installments).toBeEnabled();
		await expect(installments).toHaveValue("6");
		expect(await mock("GET", "orders")).toEqual([]);

		await page.unroute(INSTALLMENTS_URL);
		await checkout.submit();
		await expect(installments.locator("option")).toHaveCount(12);
		await expect(installments).toHaveValue("6");
		expect(await mock("GET", "orders")).toEqual([]);

		const shown = await installments.locator("option:checked").innerText();

		await checkout.submit();

		const [charge] = (await mockOrder(await waitForOrder(page))).charges ?? [];

		expect(charge.payment_method.installments).toBe(6);
		expect(shown.replace(/\D/g, "")).toMatch(new RegExp(`${charge.amount.value}$`));
	});

	test("blocks checkout lets a saved card pay at once when the recalculation fails", async ({
		page,
	}) => {
		const checkout = new Checkout(page, "blocks");

		try {
			await checkout.open("test-50");
			await checkout.choose("pagbank_credit_card");
			await checkout.fillCard("pagbank_credit_card", CARDS.approved);
			await page.getByRole("checkbox", { name: /save.*card/i }).check();
			await checkout.submit();
			await waitForOrder(page);

			await checkout.open("test-1200");
			await page.locator(SAVED_CARD).first().check();
			await failRecalculation(page);
			await checkout.submit();
			await expect(checkout.error.first()).toBeVisible();
			await expect(page.locator(INSTALLMENTS)).toBeEnabled();
			// Only the one that saved the card.
			expect(await mock("GET", "orders")).toHaveLength(1);

			await page.locator(INSTALLMENTS).selectOption("1");
			await checkout.submit();

			const [charge] = (await mockOrder(await waitForOrder(page))).charges ?? [];

			expect(charge.payment_method.installments).toBe(1);
			expect(charge.amount.value).toBe(108_000);
		} finally {
			forgetSavedCards();
		}
	});

	for (const place of ["classic checkout", "order-pay page"]) {
		test(`${place} shows the plans of the last card typed`, async ({ page }) => {
			const checkout = new Checkout(page, "classic");
			const option = page.locator(`${INSTALLMENTS} option`);
			const overlay = page.locator("#order_review > .blockUI.blockOverlay");
			const answers = new Map<string, () => Promise<void>>();
			const type = async (number: string) => {
				const bin = number.slice(0, 6);

				answers.delete(bin);
				await page.locator("#pagbank_credit_card-card-number").fill(number);
				await page.keyboard.press("Tab");
				await expect.poll(() => answers.has(bin)).toBe(true);

				return async () => {
					await answers.get(bin)?.();
					// Time for the page to use an answer it should ignore.
					await page.waitForTimeout(500);
				};
			};

			await page.route(INSTALLMENTS_URL, (route) => {
				const bin = new URL(route.request().url()).searchParams.get("card_bin") ?? "";

				answers.set(bin, () =>
					route.fulfill({
						json: {
							success: true,
							data: [{ installments: 1, title: `Plan of ${bin}`, amount: 5_000 }],
						},
					}),
				);
			});

			if (place === "classic checkout") {
				await checkout.open("test-50");
			} else {
				await page.goto(createOrder({ customer: true }).url);
			}

			await checkout.choose("pagbank_credit_card");

			let answerOlder = await type(CARDS.approved);
			let answerLast = await type(CARDS.declined);

			await answerLast();
			await expect(option).toHaveText(["Plan of 492929"]);
			await answerOlder();
			await expect(option).toHaveText(["Plan of 492929"]);

			// The page stays blocked until the last answer arrives.
			answerOlder = await type(CARDS.approved);
			answerLast = await type(CARDS.declined);
			await answerOlder();
			await expect(option).toHaveCount(0);
			await expect(overlay).toHaveCount(1);
			await answerLast();
			await expect(option).toHaveText(["Plan of 492929"]);
			await expect(overlay).toHaveCount(0);
		});
	}

	for (const place of ["blocks checkout", "classic checkout", "order-pay page"] as const) {
		test(`${place} asks for the card number to show the installments`, async ({ page }) => {
			const checkout = new Checkout(page, place === "blocks checkout" ? "blocks" : "classic");
			const installments = page.locator(INSTALLMENTS);
			const hint = page.locator(".pagbank-installments-hint");
			const number = page.locator(
				place === "blocks checkout"
					? '[id^="pagbank-"][id$="-number"]:visible'
					: "#pagbank_credit_card-card-number",
			);
			const formHeight = () =>
				page
					.locator(".pagbank-card-form:visible, .pagbank-credit-card-form:visible")
					.first()
					.evaluate((form) => form.getBoundingClientRect().height);

			forgetSavedCards();

			if (place === "order-pay page") {
				await page.goto(createOrder({ customer: true, sku: "test-1200" }).url);
			} else {
				await checkout.open("test-1200");
			}

			await checkout.choose("pagbank_credit_card");
			await expect(hint).toBeVisible();
			await expect(installments).toBeDisabled();

			const height = await formHeight();

			// The mask of WooCommerce loses digits typed faster than a person does.
			await number.pressSequentially(CARDS.approved.slice(0, 5), { delay: 60 });
			await expect(hint).toBeVisible();

			// The customer is still in the field.
			await number.pressSequentially(CARDS.approved.slice(5), { delay: 60 });
			await expect(installments.locator("option")).toHaveCount(12);
			await expect(installments).toBeEnabled();
			await expect(hint).toBeHidden();
			await expect(number).toBeFocused();
			expect((await number.inputValue()).replace(/\D/g, "")).toBe(CARDS.approved);
			expect(await formHeight()).toBe(height);

			await number.fill("");
			await expect(hint).toBeVisible();
			await expect(installments).toBeDisabled();
		});
	}

	test.describe("classic form when the calculation fails", () => {
		const CARD = "pagbank_credit_card";

		test.beforeAll(() => {
			setGatewaySettings(CARD, { threeds_enabled: "yes" });
		});

		test.afterAll(() => {
			setGatewaySettings(CARD, { threeds_enabled: "no" });
		});

		test.afterEach(() => {
			forgetSavedCards();
		});

		const authentications = async () =>
			(
				await mock<
					Array<{ path: string; request: { paymentMethod: { installments: number } } }>
				>("GET", "log")
			)
				.filter(({ path }) => path.endsWith("/3ds/authentications"))
				.map(({ request }) => request.paymentMethod.installments);

		for (const [place, card, choice] of [
			["classic checkout", "saved", 6],
			["classic checkout", "new", 1],
			["order-pay page", "saved", 1],
			["order-pay page", "new", 6],
		] as const) {
			test(`${place} with a ${card} card charges ${choice}x only once chosen`, async ({
				page,
			}) => {
				test.setTimeout(90_000);

				const checkout = new Checkout(page, "classic");
				const installments = page.locator(INSTALLMENTS);

				forgetSavedCards();

				if (card === "saved") {
					await checkout.open("test-50");
					await checkout.choose(CARD);
					await checkout.fillCard(CARD, CARDS.frictionless);
					await page.locator(`#wc-${CARD}-new-payment-method`).check();
					await checkout.submit();
					await waitForOrder(page);
				}

				const orders = (await mock<unknown[]>("GET", "orders")).length;
				const authenticated = (await authentications()).length;

				await page.route(INSTALLMENTS_URL, (route) =>
					route.fulfill({ status: 500, json: { success: false } }),
				);

				if (place === "classic checkout") {
					await checkout.open("test-1200");
				} else {
					await page.goto(createOrder({ customer: true, sku: "test-1200" }).url);
				}

				await checkout.choose(CARD);

				if (card === "new") {
					await checkout.fillCard(CARD, CARDS.frictionless);
				}

				await expect(checkout.error.first()).toBeVisible();
				await expect(installments).toHaveValue("");
				await expect(installments).toBeEnabled();

				// Each refused payment asks for the plans again.
				const retry = page.waitForResponse(INSTALLMENTS_URL);

				await checkout.submit();
				await retry;
				await expect(installments).toHaveValue("");
				await expect(installments).toBeEnabled();

				if (choice === 1) {
					await installments.selectOption("1");
				} else {
					await page.unroute(INSTALLMENTS_URL);
					await checkout.submit();
					await expect(installments.locator("option")).toHaveCount(12);
					await installments.selectOption(String(choice));
				}

				expect(await mock("GET", "orders")).toHaveLength(orders);
				expect(await authentications()).toHaveLength(authenticated);
				await checkout.submit();

				const [charge] = (await mockOrder(await waitForOrder(page))).charges ?? [];

				expect(charge.payment_method.installments).toBe(choice);
				expect((await authentications())[0]).toBe(choice);
			});
		}
	});

	test("a declined review takes its interest off the order", async ({ page }) => {
		const installments = page.locator(INSTALLMENTS);
		const checkout = new Checkout(page, "blocks");

		await mock("POST", "faults/card-in-review");
		await checkout.open("test-1200");
		await checkout.choose("pagbank_credit_card");
		await checkout.fillCard("pagbank_credit_card", CARDS.approved);
		await installments.selectOption("10");
		await checkout.submit();

		const id = await waitForOrder(page);
		const refused = await mockOrder(id);
		const withInterest = refused.charges?.[0].amount.value;

		await expectOrderStatus(id, "on-hold");
		expect(withInterest).toBeGreaterThan(120_000);
		expect(totals(id)).toEqual({ total: withInterest, fees: 1 });

		await mock("POST", `orders/${refused.id}/declined`);
		await expectOrderStatus(id, "failed");
		expect(totals(id)).toEqual({ total: 120_000, fees: 0 });

		const payment = new Checkout(page, "classic");

		await page.goto(php(`echo wc_get_order( ${id} )->get_checkout_payment_url();`));
		await expect(page.locator(".shop_table tfoot")).toContainText(/1[.,]200[.,]00/);
		await payment.choose("pagbank_credit_card");
		await payment.fillCard("pagbank_credit_card", CARDS.approved);
		await installments.selectOption("10");
		await payment.submit();
		await waitForOrder(page);
		await expectOrderStatus(id, "processing");
		expect((await mockOrder(id)).charges?.[0].amount.value).toBe(withInterest);
		expect(totals(id)).toEqual({ total: withInterest, fees: 1 });
	});

	test("an order moved out of review by hand gets its interest back when paid", async ({
		page,
	}) => {
		const checkout = new Checkout(page, "blocks");

		await mock("POST", "faults/card-in-review");
		await checkout.open("test-1200");
		await checkout.choose("pagbank_credit_card");
		await checkout.fillCard("pagbank_credit_card", CARDS.approved);
		await page.locator(INSTALLMENTS).selectOption("10");
		await checkout.submit();

		const id = await waitForOrder(page);
		const reviewed = await mockOrder(id);
		const withInterest = reviewed.charges?.[0].amount.value;

		await expectOrderStatus(id, "on-hold");
		expect(totals(id)).toEqual({ total: withInterest, fees: 1 });

		php(`wc_get_order( ${id} )->update_status( 'pending' );`);
		expect(totals(id)).toEqual({ total: 120_000, fees: 0 });

		const payment = new Checkout(page, "classic");

		await page.goto(php(`echo wc_get_order( ${id} )->get_checkout_payment_url();`));
		await expect(page.locator(".shop_table tfoot")).toContainText(/1[.,]200[.,]00/);
		await payment.choose("pagbank_credit_card");
		await payment.fillCard("pagbank_credit_card", CARDS.declined);
		await payment.submit();
		await expect(payment.error.first()).toBeVisible();

		await mock("POST", `orders/${reviewed.id}/paid`);
		await expectOrderStatus(id, "processing");
		expect(totals(id)).toEqual({ total: withInterest, fees: 1 });
	});
});

test.describe("installments without interest", () => {
	test.beforeAll(() => {
		setGatewaySettings("pagbank_credit_card", {
			installments_enabled: "yes",
			maximum_installments: "12",
			transfer_of_interest_enabled: "no",
			threeds_enabled: "yes",
		});
	});

	test.afterAll(() => {
		setGatewaySettings("pagbank_credit_card", {
			installments_enabled: "no",
			threeds_enabled: "no",
		});
	});

	for (const kind of ["blocks", "classic"] as CheckoutKind[]) {
		test(`${kind} checkout charges the plan it shows after a coupon`, async ({ page }) => {
			const checkout = new Checkout(page, kind);
			const installments = page.locator(INSTALLMENTS);

			await checkout.open("test-50");
			await checkout.choose("pagbank_credit_card");
			await installments.selectOption("10");
			await applyCoupon(page, kind);

			// R$ 45 in installments of at least R$ 5.
			await expect(installments.locator("option")).toHaveCount(9);
			await expect(installments).toHaveValue("9");
			await checkout.fillCard("pagbank_credit_card", CARDS.frictionless);
			await checkout.submit();

			const [charge] = (await mockOrder(await waitForOrder(page))).charges ?? [];
			const log = await mock<Array<{ path: string; request: unknown }>>("GET", "log");

			expect(charge.payment_method.installments).toBe(9);
			expect(charge.amount.value).toBe(4500);
			expect(
				log.find(({ path }) => path.endsWith("/3ds/authentications"))?.request,
			).toMatchObject({ amount: { value: 4500 }, paymentMethod: { installments: 9 } });
		});

		test(`${kind} checkout refuses a plan it does not show`, async ({ page }) => {
			const checkout = new Checkout(page, kind);
			const isTampered = await tamperInstallments(page, kind);

			await checkout.open("test-50");
			await checkout.choose("pagbank_credit_card");
			await checkout.fillCard("pagbank_credit_card", CARDS.frictionless);
			await checkout.submit();
			await expect(checkout.error.first()).toBeVisible({ timeout: 20_000 });
			expect(isTampered()).toBe(true);
			expect(await mock("GET", "orders")).toEqual([]);
		});
	}
});

test.describe("charge the order does not have", () => {
	/** Leaves an order with a card under review and opens the page where it is paid again. */
	async function reviewThenPayAgain(page: Page, answer?: "declined") {
		const checkout = new Checkout(page, "classic");

		await mock("POST", "faults/card-in-review");
		await checkout.open("test-50");
		await checkout.choose("pagbank_credit_card");
		await checkout.fillCard("pagbank_credit_card", CARDS.approved);
		await checkout.submit();

		const id = await waitForOrder(page);
		const review = await mockOrder(id);

		// Its own webhook would put the order on hold again.
		await expect.poll(() => orderNotes(id), { timeout: 20_000 }).toContain("IN_ANALYSIS");
		await expectOrderStatus(id, "on-hold");

		if (answer) {
			await mock("POST", `orders/${review.id}/${answer}`);
			await expectOrderStatus(id, "failed");
		} else {
			php(`wc_get_order( ${id} )->update_status( 'pending' );`);
		}

		await page.goto(php(`echo wc_get_order( ${id} )->get_checkout_payment_url();`));
		await page.locator('label[for="payment_method_pagbank_pix"]').click();

		return { id, review };
	}

	test("tells the merchant once that an order was paid twice", async ({ page }) => {
		const { id, review } = await reviewThenPayAgain(page);

		await page.locator("#place_order").click();
		await waitForOrder(page);

		const pix = await mockOrder(id);

		await mock("POST", `orders/${pix.id}/paid`);
		await expectOrderStatus(id, "processing");
		await mock("POST", `orders/${review.id}/paid`);
		await expect
			.poll(() => orderNotes(id), { timeout: 20_000 })
			.toContain("paid this order twice");
		await mock("POST", `orders/${review.id}/webhook`);

		expect(orderNotes(id).split("paid this order twice")).toHaveLength(2);
		expect(orderNotes(id)).toContain(review.charges?.[0].id);
		expect(orderStatus(id)).toBe("processing");
		expect(orderMeta(id, "_pagbank_charge_id")).toBe(pix.charges?.[0].id);
	});

	test("tells the merchant about a Pix paid after another method", async ({ page }) => {
		const checkout = new Checkout(page, "classic");

		await checkout.open("test-50");
		await checkout.choose("pagbank_pix");
		await checkout.submit();

		const id = await waitForOrder(page);
		const pix = await mockOrder(id);

		php(
			`$o = wc_get_order( ${id} ); $o->set_payment_method( 'bacs' ); $o->save(); $o->payment_complete();`,
		);
		await mock("POST", `orders/${pix.id}/paid`);
		await expect
			.poll(() => orderNotes(id), { timeout: 20_000 })
			.toContain("now has another payment method");
		await mock("POST", `orders/${pix.id}/webhook`);

		expect(orderNotes(id).split("now has another payment method")).toHaveLength(2);
		expect(orderNotes(id)).toContain(pix.charges?.[0].id);
		expect(orderStatus(id)).toBe("processing");
	});

	test("does not complete with the amount of an old Checkout PagBank link", async ({ page }) => {
		const checkout = new Checkout(page, "classic");

		await checkout.open("test-50");
		await checkout.choose("pagbank_checkout");
		await checkout.submit();
		await page.waitForURL(/\/pagamento\?code=CHEC_/);

		const id = Number(
			php(`
				$o = wc_get_orders( array( 'limit' => 1, 'orderby' => 'id', 'order' => 'DESC' ) )[0];
				$o->set_total( 80 );
				$o->save();
				echo $o->get_id();
			`),
		);

		await page.getByRole("button", { name: "Pay", exact: true }).click();
		expect(await waitForOrder(page)).toBe(id);
		await expect
			.poll(() => orderNotes(id), { timeout: 20_000 })
			.toContain("the expected amount was");
		expect(orderStatus(id)).toBe("pending");
	});

	test("completes with a payment whose answer was lost", async ({ page }) => {
		test.slow();

		const { id, review } = await reviewThenPayAgain(page, "declined");

		// The plugin gives up after 15 seconds, and PagBank creates the order after 20.
		await mock("POST", "faults/timeout");
		await page.locator("#place_order").click();
		await expect
			.poll(async () => (await mockOrder(id)).id, { timeout: 40_000 })
			.not.toBe(review.id);

		const pix = await mockOrder(id);

		expect(orderMeta(id, "_pagbank_charge_id")).toBe(review.charges?.[0].id);
		await mock("POST", `orders/${pix.id}/paid`);
		await expectOrderStatus(id, "processing");
		expect(orderMeta(id, "_pagbank_charge_id")).toBe(pix.charges?.[0].id);
	});
});

test.describe("installments turned off", () => {
	for (const kind of ["blocks", "classic"] as CheckoutKind[]) {
		test(`${kind} checkout ignores installments the store does not offer`, async ({ page }) => {
			const checkout = new Checkout(page, kind);
			const isTampered = await tamperInstallments(page, kind);

			await checkout.open("test-1200");
			await checkout.choose("pagbank_credit_card");
			await checkout.fillCard("pagbank_credit_card", CARDS.approved);
			await checkout.submit();

			const [charge] = (await mockOrder(await waitForOrder(page))).charges ?? [];

			expect(isTampered()).toBe(true);
			expect(charge.payment_method.installments).toBe(1);
			expect(charge.amount.value).toBe(120_000);
		});
	}
});

test.describe("saved card", () => {
	test.afterAll(() => {
		forgetSavedCards();
	});

	test("pays again with a saved card", async ({ page }) => {
		const checkout = new Checkout(page, "blocks");

		await checkout.open("test-50");
		await checkout.choose("pagbank_credit_card");
		await checkout.fillCard("pagbank_credit_card", CARDS.approved);
		await page.getByRole("checkbox", { name: /save.*card/i }).check();
		await checkout.submit();
		await waitForOrder(page);

		await checkout.open("test-150");
		await page.locator(SAVED_CARD).first().check();
		await checkout.submit();

		const id = await waitForOrder(page);

		await expectOrderStatus(id, "processing");
		expect((await mockOrder(id)).charges?.[0].amount.value).toBe(15_000);
	});
});

test.describe("company", () => {
	test.use({ storageState: COMPANY_STATE });

	for (const kind of ["blocks", "classic"] as CheckoutKind[]) {
		test(`${kind} checkout sends the CNPJ and the name of the company`, async ({
			browser,
			page,
		}) => {
			const checkout = new Checkout(page, kind);

			await checkout.open("test-50");

			if (kind === "blocks") {
				await expect(
					page.locator(".wc-block-components-address-card").first(),
				).toContainText("Rio de Janeiro - RJ");
			}

			await checkout.choose("pagbank_boleto");
			await checkout.submit();

			const id = await waitForOrder(page);
			const { customer, charges } = await mockOrder(id);

			await expect(page.locator("address").first()).toContainText("Rio de Janeiro - RJ");
			expect(customer).toMatchObject({ name: COMPANY, tax_id: "11222333000181" });
			expect(charges?.[0].payment_method).toMatchObject({
				boleto: { holder: { name: COMPANY, tax_id: "11222333000181" } },
			});

			const admin = await browser.newContext({ storageState: ADMIN_STATE });
			const order = await admin.newPage();

			await order.goto(`/wp-admin/admin.php?page=wc-orders&action=edit&id=${id}`);

			const address = order.locator(".order_data_column .address").first();

			await expect(address).toContainText("Rio de Janeiro - RJ");
			await expect(address.getByText(COMPANY)).toHaveCount(1);
			await admin.close();

			// The browser, not the order, tells the 3DS who buys.
			await checkout.open("test-50");
			await checkout.choose("pagbank_debit_card");

			// WooCommerce prints an empty list of saved cards, which left a gap above the form.
			await expect(
				page.locator('.wc-saved-payment-methods[data-count="0"]:visible'),
			).toHaveCount(0);
			await checkout.fillCard("pagbank_debit_card", CARDS.frictionless);
			await checkout.submit();
			await waitForOrder(page);

			const log = await mock<
				Array<{ path: string; request: { customer?: { name: string } } }>
			>("GET", "log");

			expect(
				log.find(({ path }) => path.endsWith("/3ds/authentications"))?.request.customer
					?.name,
			).toBe(COMPANY);
		});
	}
});
