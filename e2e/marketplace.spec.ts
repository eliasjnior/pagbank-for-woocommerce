import { execFileSync } from "node:child_process";
import { expect, type Page, test } from "@playwright/test";
import {
	CARDS,
	Checkout,
	CUSTOMER_STATE,
	createOrder,
	expectOrderStatus,
	mock,
	mockOrder,
	orderNotes,
	php,
	setGatewaySettings,
	waitForOrder,
} from "./helpers.ts";

const VENDOR_1 = "ACCO_00000000-0000-0000-0000-000000000001";
const VENDOR_2 = "ACCO_00000000-0000-0000-0000-000000000002";
const STORE = "ACCO_00000000-0000-0000-0000-000000000100";

const marketplace = (name: string) =>
	execFileSync("./scripts/marketplace.sh", [name], { stdio: ["ignore", "pipe", "pipe"] });

const CARD = "pagbank_credit_card";
const WITH_INTEREST = {
	installments_enabled: "yes",
	maximum_installments: "12",
	transfer_of_interest_enabled: "yes",
	maximum_installments_interest_free: "3",
};
const WITHOUT_INSTALLMENTS = { installments_enabled: "no", transfer_of_interest_enabled: "no" };

/** What each account received of the only split. */
async function receivedBy() {
	const [split] = await mock<
		Array<{ receivers: Array<{ account: { id: string }; amount: { value: number } }> }>
	>("GET", "splits");

	return Object.fromEntries(
		split.receivers.map(({ account, amount }) => [account.id, amount.value]),
	);
}

/** What the vendor can withdraw. PagBank already paid the vendor, so a sale must not change it. */
const balance = (vendor: string) =>
	Number(
		php(
			`echo dokan()->vendor->get( get_user_by( 'login', '${vendor}' )->ID )->get_balance( false );`,
		),
	);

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
				await buyFromTwoVendors(page, gateway);

				expect(await receivedBy()).toEqual({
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
				expect(await receivedBy()).toEqual({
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

			const [split] = await mock<
				Array<{ receivers: Array<{ account: { id: string }; amount: { value: number } }> }>
			>("GET", "splits");

			expect(split.receivers.map(({ account }) => account.id).sort()).toEqual([
				VENDOR_1,
				STORE,
			]);
			expect(split.receivers.reduce((total, { amount }) => total + amount.value, 0)).toBe(
				(await mockOrder(id)).charges?.[0].amount.value,
			);
		});

		test("does not sell the products of a vendor without an account", async ({ page }) => {
			await page.goto(`/?p=${php(`echo wc_get_product_id_by_sku( 'mkt-v3-curso' );`)}`);
			await expect(page.locator(".product .price").first()).toBeVisible();
			await expect(page.locator("form.cart button[type=submit]")).toHaveCount(0);
		});
	});
}

test("dokan: a refund goes through the order of the vendor and settles the balance", async ({
	page,
}) => {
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

	// PagBank took R$ 27.00 from each vendor, but only vendor1 gave the money back: the store
	// owes vendor2 that part, and vendor1 owes the rest of the R$ 54.00 of its own refund.
	expect(balance("vendor1")).toBeCloseTo(before[0] - 27, 2);
	expect(balance("vendor2")).toBeCloseTo(before[1] + 27, 2);

	// With the whole charge returned, PagBank reports it as cancelled.
	expect(refund(orderOf("vendor1"))).toBe("refunded");
	expect(refund(orderOf("vendor2"), 120)).toBe("refunded");
	expect(await refunded()).toBe(24_000);
	await expect
		.poll(() => orderNotes(id), { timeout: 20_000 })
		.toContain("reported the charge as cancelled after the order was refunded");
	await expectOrderStatus(id, "completed");
});

test("dokan: the order the customer paid refunds its interest, and nothing else", async ({
	page,
}) => {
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

		// PagBank takes R$ 7.12 of it from each vendor, for the store to give back.
		expect(balance("vendor1")).toBeCloseTo(before[0] + 7.12, 2);
		expect(balance("vendor2")).toBeCloseTo(before[1] + 7.12, 2);
		expect(refund(`wc_get_order( ${id} )`, 0.01)).toContain("split between vendors");
	} finally {
		setGatewaySettings(CARD, WITHOUT_INSTALLMENTS);
	}
});
