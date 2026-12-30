import { expect, test } from "@playwright/test";
import {
	CARDS,
	Checkout,
	CUSTOMER_STATE,
	expectOrderStatus,
	forgetSavedCards,
	mock,
	mockOrder,
	orderNotes,
	php,
	waitForOrder,
} from "./helpers.ts";
import { dokanBalance, marketplace, receivedBy, STORE, VENDOR_1, VENDOR_2 } from "./marketplace.ts";
import {
	cardOf,
	expectSubscriptionStatus,
	GATEWAY,
	installed,
	removeSubscriptions,
	renew,
	requestedCharges,
	subscribe,
} from "./subscriptions.ts";

// 90% of the R$ 29.90 of each subscription goes to its vendor.
const PRICE = 2_990;
const EARNING = 2_691;

test.skip(!installed, "WooCommerce Subscriptions is not in private-plugins/");
test.use({ storageState: CUSTOMER_STATE });
// A checkout, a renewal and the ledgers around them run many WP-CLI commands.
test.describe.configure({ timeout: 120_000 });

const setAccount = (vendor: string, account: string) =>
	php(
		`update_user_meta( get_user_by( 'login', '${vendor}' )->ID, 'pagbank_account_id', '${account}' );`,
	);

const complete = (id: number) => php(`wc_get_order( ${id} )->update_status( 'completed' );`);

/** What the marketplace still owes the vendor, and how many payouts it recorded. */
const LEDGERS = {
	dokan: (vendor: string) => ({
		owed: dokanBalance(vendor),
		payouts: Number(
			php(
				`global $wpdb; echo $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}dokan_vendor_balance WHERE trn_type = 'dokan_withdraw' AND vendor_id = %d", get_user_by( 'login', '${vendor}' )->ID ) );`,
			),
		),
	}),
	wcfm: (vendor: string) => {
		const [owed, payouts] = php(
			`global $wpdb; $id = get_user_by( 'login', '${vendor}' )->ID; echo (float) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(total_commission) FROM {$wpdb->prefix}wcfm_marketplace_orders WHERE withdraw_status = 'pending' AND is_trashed = 0 AND vendor_id = %d", $id ) ), ' ', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wcfm_marketplace_withdraw_request WHERE withdraw_status = 'completed' AND vendor_id = %d", $id ) );`,
		).split(" ");

		return { owed: Number(owed), payouts: Number(payouts) };
	},
};

test.afterAll(() => {
	test.setTimeout(120_000);
	marketplace("off");
});

for (const name of ["dokan", "wcfm"] as const) {
	test.describe(name, () => {
		const ledger = LEDGERS[name];

		test.beforeAll(() => {
			test.setTimeout(120_000);
			marketplace(name);
		});

		test.beforeEach(async () => {
			removeSubscriptions();
			forgetSavedCards();
			await mock("POST", "reset");
		});

		test.afterAll(() => {
			removeSubscriptions();
			forgetSavedCards();
		});

		test("renewal is split again, and its payout recorded once", async ({ page }) => {
			const before = ledger("vendor1");
			const { order, subscription } = await subscribe(page, "mkt-v1-assinatura");
			const shares = { [VENDOR_1]: EARNING, [STORE]: PRICE - EARNING };

			expect(await receivedBy(order)).toEqual(shares);
			complete(order);

			const renewal = renew(subscription);
			const [charge] = await requestedCharges();

			await expectOrderStatus(renewal, "processing");
			await expectSubscriptionStatus(subscription, "active");
			expect(charge.amount.value).toBe(PRICE);
			expect(charge.recurring?.type).toBe("SUBSEQUENT");
			expect(charge.payment_method.card.id).toBe(cardOf(subscription).card);
			expect(await receivedBy(renewal)).toEqual(shares);

			complete(renewal);
			// PagBank may confirm the same payment again.
			await mock("POST", `orders/${(await mockOrder(renewal)).id}/webhook`);

			const { owed, payouts } = ledger("vendor1");

			expect(owed).toBeCloseTo(before.owed, 2);
			expect(payouts).toBe(before.payouts + 2);
		});

		test("renewal leaves out only the vendor whose account was removed", async ({ page }) => {
			const { subscription } = await subscribe(page, [
				"mkt-v1-assinatura",
				"mkt-v2-assinatura",
			]);
			const before = { vendor1: ledger("vendor1"), vendor2: ledger("vendor2") };

			setAccount("vendor1", "");

			try {
				const renewal = renew(subscription);

				await expectOrderStatus(renewal, "processing");
				await expectSubscriptionStatus(subscription, "active");
				expect((await mockOrder(renewal)).charges?.[0].amount.value).toBe(2 * PRICE);
				expect(await receivedBy(renewal)).toEqual({
					[VENDOR_2]: EARNING,
					[STORE]: 2 * PRICE - EARNING,
				});
				expect(orderNotes(renewal)).toContain("were left out of the split");

				complete(renewal);

				const vendor1 = ledger("vendor1");
				const vendor2 = ledger("vendor2");

				expect(vendor1.owed).toBeCloseTo(before.vendor1.owed + EARNING / 100, 2);
				expect(vendor1.payouts).toBe(before.vendor1.payouts);
				expect(vendor2.owed).toBeCloseTo(before.vendor2.owed, 2);
				expect(vendor2.payouts).toBe(before.vendor2.payouts + 1);
			} finally {
				setAccount("vendor1", VENDOR_1);
			}
		});
	});
}

/** The commissions WCFM wrote for an order, in cents. */
const wcfmCommissions = (id: number) =>
	php(
		`global $wpdb; echo implode( ',', $wpdb->get_col( $wpdb->prepare( "SELECT ROUND(total_commission * 100) FROM {$wpdb->prefix}wcfm_marketplace_orders WHERE order_id = %d", ${id} ) ) );`,
	);

test.describe("wcfm, early renewal", () => {
	test.beforeAll(() => {
		test.setTimeout(120_000);
		marketplace("wcfm");
	});

	test.beforeEach(async () => {
		removeSubscriptions();
		forgetSavedCards();
		await mock("POST", "reset");
	});

	test.afterAll(() => {
		removeSubscriptions();
		forgetSavedCards();
	});

	// Only the classic checkout copies the metadata of the subscription to this order.
	test("classic checkout records its commission and payout once", async ({ page }) => {
		const { subscription } = await subscribe(page, "mkt-v1-assinatura");
		const before = LEDGERS.wcfm("vendor1");

		await page.goto(`/my-account/view-subscription/${subscription}/`);
		await page.locator("a.subscription_renewal_early").click();
		await page.waitForURL(/\/checkout\/?$/);
		await page.goto("/legacy-checkout/");

		const checkout = new Checkout(page, "classic");

		await checkout.choose(GATEWAY);
		await checkout.fillCard(GATEWAY, CARDS.approved);
		await checkout.submit();

		const renewal = await waitForOrder(page);

		await expectOrderStatus(renewal, "processing");
		expect(await receivedBy(renewal)).toEqual({
			[VENDOR_1]: EARNING,
			[STORE]: PRICE - EARNING,
		});

		complete(renewal);
		await mock("POST", `orders/${(await mockOrder(renewal)).id}/webhook`);

		expect(wcfmCommissions(renewal)).toBe(String(EARNING));
		expect(LEDGERS.wcfm("vendor1")).toEqual({
			owed: before.owed,
			payouts: before.payouts + 1,
		});
	});
});
