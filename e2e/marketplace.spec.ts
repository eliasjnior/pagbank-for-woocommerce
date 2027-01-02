import { expect, type Page, test } from "@playwright/test";
import {
	CARDS,
	Checkout,
	CUSTOMER_STATE,
	createOrder,
	expectOrderStatus,
	type MockOrder,
	mock,
	mockOrder,
	orderNotes,
	orderStatus,
	php,
	setGatewaySettings,
	waitForOrder,
} from "./helpers.ts";
import {
	dokanBalance as balance,
	debitedFrom,
	marketplace,
	receivedBy,
	STORE,
	setStoreCommission,
	VENDOR_1,
	VENDOR_2,
	wcfmCommissions,
	wcfmPayouts,
} from "./marketplace.ts";

const CARD = "pagbank_credit_card";
const WITH_INTEREST = {
	installments_enabled: "yes",
	maximum_installments: "12",
	transfer_of_interest_enabled: "yes",
	maximum_installments_interest_free: "3",
};
const WITHOUT_INSTALLMENTS = { installments_enabled: "no", transfer_of_interest_enabled: "no" };

const refund = (code: string, amount = 60) =>
	php(
		`$o = ${code}; $r = wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => ${amount}, 'refund_payment' => true ) ); echo is_wp_error( $r ) ? $r->get_error_message() : 'refunded';`,
	);

const completeVendorOrders = (id: number) =>
	php(
		`foreach ( dokan()->order->get_child_orders( ${id} ) as $o ) { $o->update_status( 'completed' ); }`,
	);

/** Buys one course of each vendor and returns the order. */
async function buyFromTwoVendors(
	page: Page,
	gateway: "pagbank_credit_card" | "pagbank_pix",
	installments?: string,
) {
	const checkout = new Checkout(page, "blocks");

	await checkout.open("mkt-v1-curso", "mkt-v2-curso");
	await checkout.choose(gateway);

	if (gateway === "pagbank_credit_card") {
		await checkout.fillCard(gateway, CARDS.approved);
	}

	if (installments) {
		await page
			.locator('select[id^="pagbank"][id*="installments"]:visible')
			.selectOption(installments);
	}

	await checkout.submit();

	return waitForOrder(page);
}

test.use({ storageState: CUSTOMER_STATE });

test.beforeEach(async () => {
	await mock("POST", "reset");
});

test.afterAll(() => {
	test.setTimeout(120_000);
	marketplace("off");
});

for (const name of ["wcfm", "dokan"] as const) {
	test.describe(name, () => {
		test.beforeAll(() => {
			test.setTimeout(120_000);
			marketplace(name);
		});

		for (const gateway of ["pagbank_credit_card", "pagbank_pix"] as const) {
			test(`splits ${gateway} between two vendors and the store`, async ({ page }) => {
				const id = await buyFromTwoVendors(page, gateway);

				expect(await receivedBy(id)).toEqual({
					[VENDOR_1]: 10_800,
					[VENDOR_2]: 10_800,
					[STORE]: 2_400,
				});
			});
		}

		test("splits the interest of the installments to the store", async ({ page }) => {
			setGatewaySettings(CARD, WITH_INTEREST);

			try {
				const id = await buyFromTwoVendors(page, CARD, "6");

				// R$ 240.00 plus the R$ 16.94 of interest, which only changes the share of the store.
				expect((await mockOrder(id)).charges?.[0].amount.value).toBe(25_694);
				expect(await receivedBy(id)).toEqual({
					[VENDOR_1]: 10_800,
					[VENDOR_2]: 10_800,
					[STORE]: 4_094,
				});
			} finally {
				setGatewaySettings(CARD, WITHOUT_INSTALLMENTS);
			}
		});

		test("offers only the methods PagBank can split", async ({ page }) => {
			const methods = (kind: "blocks" | "classic") =>
				page
					.locator(
						kind === "blocks"
							? 'input[id^="radio-control-wc-payment-method-options-pagbank_"]'
							: 'input[name="payment_method"][value^="pagbank_"]',
					)
					.evaluateAll((inputs) =>
						inputs.map((input) => (input as HTMLInputElement).value).sort(),
					);

			for (const kind of ["blocks", "classic"] as const) {
				await new Checkout(page, kind).open("mkt-v1-curso");
				await expect
					.poll(() => methods(kind))
					.toEqual(["pagbank_boleto", "pagbank_credit_card", "pagbank_pix"]);
			}
		});

		test("the payment link follows the items of the order, not the cart", async ({ page }) => {
			const methods = () =>
				page
					.locator('input[name="payment_method"][value^="pagbank_"]')
					.evaluateAll((inputs) => inputs.length);
			const payment = new Checkout(page, "classic");

			await payment.open("mkt-v1-curso");
			await page.goto(createOrder({ customer: true }).url);
			expect(await methods()).toBe(6);

			await payment.open("test-50");

			const { id, url } = createOrder({ customer: true, sku: "mkt-v1-curso" });

			await page.goto(url);
			expect(await methods()).toBe(3);
			await payment.choose("pagbank_pix");
			await payment.submit();
			expect(await waitForOrder(page)).toBe(id);

			const received = await receivedBy(id);

			expect(Object.keys(received).sort()).toEqual([VENDOR_1, STORE]);
			expect(Object.values(received).reduce((total, amount) => total + amount, 0)).toBe(
				(await mockOrder(id)).charges?.[0].amount.value,
			);
		});

		test("offers only what the commission of the store can pay the fee of", async ({
			page,
		}) => {
			test.setTimeout(120_000);
			setGatewaySettings(CARD, WITH_INTEREST);

			const offers = (gateway: string) =>
				page.locator(`#radio-control-wc-payment-method-options-${gateway}`);

			try {
				const checkout = new Checkout(page, "blocks");

				// The store keeps R$ 12.00 of R$ 120.00, and three interest-free installments cost R$ 12.51.
				await checkout.open("mkt-v1-curso");
				await expect(offers("pagbank_boleto")).toBeVisible();
				await checkout.choose(CARD);
				await checkout.fillCard(CARD, CARDS.approved);
				await expect
					.poll(() =>
						page
							.locator('select[id^="pagbank"][id*="installments"]:visible option')
							.evaluateAll((options) =>
								options.map((option) => (option as HTMLOptionElement).value),
							),
					)
					.toEqual(["1", "2", "4", "5", "6", "7", "8", "9", "10", "11", "12"]);

				// R$ 2.40 pays the fee of a Pix, R$ 1.19, but not of a boleto, R$ 2.99.
				setStoreCommission(name, 2);
				await checkout.open("mkt-v1-curso");
				await expect(offers("pagbank_pix")).toBeVisible();
				await expect(offers("pagbank_boleto")).toHaveCount(0);

				await page.goto(createOrder({ customer: true, sku: "mkt-v1-curso" }).url);
				await expect(page.locator("#payment_method_pagbank_pix")).toHaveCount(1);
				await expect(page.locator("#payment_method_pagbank_boleto")).toHaveCount(0);

				// Nothing is left for the store, so PagBank refuses the card too.
				setStoreCommission(name, 0);
				await checkout.open("mkt-v1-curso");
				await expect(offers("pagbank_pix")).toHaveCount(0);
				await checkout.choose(CARD);
				await checkout.fillCard(CARD, CARDS.approved);
				await checkout.submit();
				await expect(checkout.error.first()).toContainText("Choose fewer installments", {
					timeout: 20_000,
				});
			} finally {
				setStoreCommission(name, 10);
				setGatewaySettings(CARD, WITHOUT_INSTALLMENTS);
			}
		});

		test("does not sell the products of a vendor without an account", async ({ page }) => {
			await page.goto(`/?p=${php(`echo wc_get_product_id_by_sku( 'mkt-v3-curso' );`)}`);
			await expect(page.locator(".product .price").first()).toBeVisible();
			await expect(page.locator("form.cart button[type=submit]")).toHaveCount(0);
		});
	});
}

for (const kind of ["classic", "blocks"] as const) {
	test(`wcfm: a decline that arrives while the customer pays again keeps the commissions, ${kind} checkout`, async ({
		page,
	}) => {
		test.setTimeout(120_000);
		marketplace("wcfm");

		const checkout = new Checkout(page, kind);

		// The test sends the webhook itself, at the worst moment.
		await mock("PUT", "settings", { webhooks: false });
		await checkout.open("mkt-v1-curso");
		await checkout.choose(CARD);
		await checkout.fillCard(CARD, CARDS.declined);
		await checkout.submit();
		await expect(checkout.error.first()).toBeVisible({ timeout: 20_000 });

		const [declined] = await mock<MockOrder[]>("GET", "orders");
		const id = Number(declined.reference_id.split(":")[0]);

		await mock("POST", "faults", { delay_ms: 10_000 });
		await checkout.fillCard(CARD, CARDS.approved);
		await checkout.submit();
		// The fault is only taken once WCFM wrote the commissions and the order was sent to PagBank.
		await expect.poll(async () => (await mock<unknown[]>("GET", "faults")).length).toBe(0);
		await mock("POST", `orders/${declined.id}/webhook`);
		expect(orderStatus(id)).toBe("failed");

		expect(await waitForOrder(page)).toBe(id);
		await expectOrderStatus(id, "processing");
		expect(wcfmCommissions(id)).toEqual(["10800 completed"]);
		expect(wcfmPayouts(id)).toEqual(["10800 completed"]);

		// The webhook of the payment finds everything recorded.
		await mock("POST", `orders/${(await mockOrder(id)).id}/webhook`);
		expect(wcfmCommissions(id)).toEqual(["10800 completed"]);
		expect(wcfmPayouts(id)).toEqual(["10800 completed"]);
		expect(await receivedBy(id)).toEqual({ [VENDOR_1]: 10_800, [STORE]: 1_200 });

		// The end of a webhook that failed the order just before the payment, and reaches WCFM just after it.
		php(
			`do_action( 'woocommerce_order_status_changed', ${id}, 'pending', 'failed', wc_get_order( ${id} ) );`,
		);
		expect(wcfmCommissions(id)).toEqual(["10800 completed"]);
		expect(wcfmPayouts(id)).toEqual(["10800 completed"]);
	});
}

test("dokan: a refund goes through the order of the vendor and settles the balance", async ({
	page,
}) => {
	test.setTimeout(120_000);
	marketplace("dokan");

	const before = [balance("vendor1"), balance("vendor2")];
	const id = await buyFromTwoVendors(page, "pagbank_credit_card");
	const refunded = async () => (await mockOrder(id)).charges?.[0].amount.summary.refunded;

	await expectOrderStatus(id, "processing");
	completeVendorOrders(id);
	expect(balance("vendor1")).toBeCloseTo(before[0], 2);
	expect(balance("vendor2")).toBeCloseTo(before[1], 2);

	expect(refund(`wc_get_order( ${id} )`)).toContain("split between vendors");
	expect(await refunded()).toBe(0);

	const orderOf = (vendor: string) =>
		`current( array_filter( dokan()->order->get_child_orders( ${id} ), fn( $o ) => (int) $o->get_meta( '_dokan_vendor_id' ) === get_user_by( 'login', '${vendor}' )->ID ) )`;

	expect(refund(orderOf("vendor1"))).toBe("refunded");
	expect(await refunded()).toBe(6_000);

	// PagBank took the R$ 54.00 only from vendor1, so nobody owes anything.
	expect(await debitedFrom(id)).toEqual({ [VENDOR_1]: 5_400, [VENDOR_2]: 0, [STORE]: 600 });
	expect(balance("vendor1")).toBeCloseTo(before[0], 2);
	expect(balance("vendor2")).toBeCloseTo(before[1], 2);

	// With the whole charge returned, PagBank reports it as cancelled.
	expect(refund(orderOf("vendor1"))).toBe("refunded");
	expect(refund(orderOf("vendor2"), 120)).toBe("refunded");
	expect(await refunded()).toBe(24_000);
	expect(await debitedFrom(id)).toEqual({
		[VENDOR_1]: 10_800,
		[VENDOR_2]: 10_800,
		[STORE]: 2_400,
	});
	expect(balance("vendor1")).toBeCloseTo(before[0], 2);
	expect(balance("vendor2")).toBeCloseTo(before[1], 2);
	await expect
		.poll(() => orderNotes(id), { timeout: 20_000 })
		.toContain("reported the charge as cancelled after the order was refunded");
	await expectOrderStatus(id, "completed");
});

test("dokan: the order the customer paid refunds its interest, and nothing else", async ({
	page,
}) => {
	test.setTimeout(120_000);
	marketplace("dokan");
	setGatewaySettings(CARD, WITH_INTEREST);

	try {
		const before = [balance("vendor1"), balance("vendor2")];
		const id = await buyFromTwoVendors(page, CARD, "6");

		await expectOrderStatus(id, "processing");
		completeVendorOrders(id);

		expect(refund(`wc_get_order( ${id} )`, 16.95)).toContain(
			"Only the installment interest can be refunded",
		);
		expect((await mockOrder(id)).charges?.[0].amount.summary.refunded).toBe(0);
		expect(refund(`wc_get_order( ${id} )`, 16.94)).toBe("refunded");
		expect((await mockOrder(id)).charges?.[0].amount.summary.refunded).toBe(1_694);

		// The interest was only the store's, so the vendors give nothing back.
		expect(await debitedFrom(id)).toEqual({ [VENDOR_1]: 0, [VENDOR_2]: 0, [STORE]: 1_694 });
		expect(balance("vendor1")).toBeCloseTo(before[0], 2);
		expect(balance("vendor2")).toBeCloseTo(before[1], 2);
		expect(refund(`wc_get_order( ${id} )`, 0.01)).toContain("split between vendors");
	} finally {
		setGatewaySettings(CARD, WITHOUT_INSTALLMENTS);
	}
});

test("wcfm: a refund debits the vendor of the refunded items", async ({ page }) => {
	test.setTimeout(120_000);
	marketplace("wcfm");

	const id = await buyFromTwoVendors(page, CARD);
	const refundItem = (sku: string, amount: number) =>
		php(
			`$o = wc_get_order( ${id} ); $lines = array(); foreach ( $o->get_items() as $item_id => $item ) { if ( $item->get_product()->get_sku() === '${sku}' ) { $lines[ $item_id ] = array( 'qty' => 1, 'refund_total' => ${amount}, 'refund_tax' => array() ); } } $r = wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => ${amount}, 'line_items' => $lines, 'refund_payment' => true ) ); echo is_wp_error( $r ) ? $r->get_error_message() : 'refunded';`,
		);

	await expectOrderStatus(id, "processing");

	expect(refundItem("mkt-v1-curso", 120)).toBe("refunded");
	expect(await debitedFrom(id)).toEqual({ [VENDOR_1]: 10_800, [VENDOR_2]: 0, [STORE]: 1_200 });
	expect(orderNotes(id)).toContain("who the refund was debited from");
	expect(orderNotes(id)).not.toContain("debited from every split receiver");

	expect(refundItem("mkt-v2-curso", 60)).toBe("refunded");
	expect(await debitedFrom(id)).toEqual({
		[VENDOR_1]: 10_800,
		[VENDOR_2]: 5_400,
		[STORE]: 1_800,
	});

	// Refunding all that is left needs no items.
	expect(refund(`wc_get_order( ${id} )`, 60)).toBe("refunded");
	expect(await debitedFrom(id)).toEqual(await receivedBy(id));
});

test("wcfm: a refund without items is refused, unless it is of the whole order", async ({
	page,
}) => {
	test.setTimeout(120_000);
	marketplace("wcfm");

	const id = await buyFromTwoVendors(page, CARD);

	await expectOrderStatus(id, "processing");
	expect(refund(`wc_get_order( ${id} )`, 24)).toContain("each refunded item");
	expect((await mockOrder(id)).charges?.[0].amount.summary.refunded).toBe(0);

	expect(refund(`wc_get_order( ${id} )`, 240)).toBe("refunded");
	expect(await debitedFrom(id)).toEqual(await receivedBy(id));
	expect(orderNotes(id)).toContain("debited from every split receiver");
});
