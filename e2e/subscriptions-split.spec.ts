import { expect, type Page, test } from "@playwright/test";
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
import {
	dokanBalance,
	marketplace,
	receivedBy,
	STORE,
	VENDOR_1,
	VENDOR_2,
	wcfmCommissions,
	wcfmPayouts,
} from "./marketplace.ts";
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

/** Has WCFM deduct R$ 0.34 from the vendor of every order paid with the credit card. */
const setTransactionCharge = (isOn: boolean) =>
	php(
		isOn
			? `update_option( 'pagbank_e2e_wcfm_withdrawal', get_option( 'wcfm_withdrawal_options', array() ) ); update_option( 'wcfm_withdrawal_options', array_merge( get_option( 'wcfm_withdrawal_options', array() ), array( 'transaction_charge_type' => 'fixed', 'transaction_charge' => array( '${GATEWAY}' => array( array( 'fixed' => '0.34' ) ) ) ) ) );`
			: `$options = get_option( 'pagbank_e2e_wcfm_withdrawal' ); if ( is_array( $options ) ) { update_option( 'wcfm_withdrawal_options', $options ); delete_option( 'pagbank_e2e_wcfm_withdrawal' ); }`,
	);

/** Leaves the renewal as version 2.0.3 did: paid three days before the update and unknown to WCFM. */
const makeOld = (id: number) =>
	php(`
		global $wpdb;
		$commissions = $wpdb->get_col( "SELECT ID FROM {$wpdb->prefix}wcfm_marketplace_orders WHERE order_id = ${id}" );
		$withdrawals = $wpdb->get_col( "SELECT ID FROM {$wpdb->prefix}wcfm_marketplace_withdraw_request WHERE order_ids = '${id}'" );
		foreach ( array( 'order' => $commissions, 'withdraw' => $withdrawals ) as $reference => $ids ) {
			foreach ( $ids as $row ) {
				$wpdb->delete( "{$wpdb->prefix}wcfm_marketplace_vendor_ledger", array( 'reference' => $reference, 'reference_id' => $row ) );
			}
		}
		$wpdb->delete( "{$wpdb->prefix}wcfm_marketplace_orders", array( 'order_id' => ${id} ) );
		$wpdb->delete( "{$wpdb->prefix}wcfm_marketplace_withdraw_request", array( 'order_ids' => '${id}' ) );
		$order = wc_get_order( ${id} );
		foreach ( array( '_pagbank_split', '_pagbank_split_id', '_pagbank_split_payouts_recorded', '_pagbank_split_payouts_noted', '_pagbank_wcfm_withdrawals', '_wcfmmp_order_email_triggered' ) as $key ) {
			$order->delete_meta_data( $key );
		}
		$order->update_meta_data( '_wcfmmp_order_processed', 'yes' );
		$date = (int) get_option( 'pagbank_wcfm_split_meta_since' ) - 3 * DAY_IN_SECONDS;
		$order->set_date_created( $date );
		$order->set_date_paid( $date + 60 );
		$order->save();
	`);

const REPAIR = "pagbank_woocommerce_repair_wcfm_renewals";

/** Runs the repair as after the update: scheduled by the admin, in as many batches as it takes. */
async function repair(page: Page) {
	php(
		`delete_option( 'pagbank_wcfm_renewal_repair' ); as_unschedule_all_actions( '${REPAIR}' );`,
	);
	await page.request.get("/wp-admin/admin-ajax.php");

	// Action Scheduler may already be running it because of that request.
	await expect
		.poll(
			() =>
				php(
					`ActionScheduler_QueueRunner::instance()->run(); echo (int) ( get_option( 'pagbank_wcfm_renewal_repair' )['done'] ?? 0 );`,
				),
			{ timeout: 30_000 },
		)
		.toBe("1");
}

/** Everything the repair could change, and what it must not send. */
const wcfmState = async (id: number) => {
	const mailpit = `http://localhost:${process.env.MAILPIT_PORT ?? 8025}/api/v1/messages?limit=1`;

	return {
		emails: (await (await fetch(mailpit)).json()).total as number,
		messages: php(
			`global $wpdb; echo $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wcfm_messages" );`,
		),
		status: php(`echo wc_get_order( ${id} )->get_status();`),
		commissions: wcfmCommissions(id),
		payouts: wcfmPayouts(id),
		ledger: LEDGERS.wcfm("vendor1"),
		notes: orderNotes(id),
	};
};

test.describe("wcfm, renewals", () => {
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

		expect(wcfmCommissions(renewal)).toEqual([`${EARNING} completed`]);
		expect(LEDGERS.wcfm("vendor1")).toEqual({
			owed: before.owed,
			payouts: before.payouts + 1,
		});
	});

	test("automatic renewal deducts the transaction charge as the first payment does", async ({
		page,
	}) => {
		setTransactionCharge(true);

		try {
			const { order, subscription } = await subscribe(page, "mkt-v1-assinatura");
			const renewal = renew(subscription);
			const earning = EARNING - 34;

			for (const id of [order, renewal]) {
				await expectOrderStatus(id, "processing");
				expect(await receivedBy(id)).toEqual({
					[VENDOR_1]: earning,
					[STORE]: PRICE - earning,
				});
				expect(wcfmCommissions(id)).toEqual([`${earning} completed`]);
				expect(wcfmPayouts(id)).toEqual([`${earning} completed`]);
			}
		} finally {
			setTransactionCharge(false);
		}
	});

	test("renewal charged by an earlier version is recorded once, without telling anyone", async ({
		page,
	}) => {
		const { subscription } = await subscribe(page, "mkt-v1-assinatura");
		const renewal = renew(subscription);

		await expectOrderStatus(renewal, "processing");
		makeOld(renewal);

		const before = await wcfmState(renewal);

		expect(before.commissions).toEqual([]);
		expect(before.payouts).toEqual([]);

		await repair(page);

		const after = await wcfmState(renewal);

		expect(after).toEqual({
			...before,
			commissions: [`${EARNING} completed`],
			payouts: [`${EARNING} completed`],
			ledger: { owed: before.ledger.owed, payouts: before.ledger.payouts + 1 },
			notes: after.notes,
		});
		expect(after.notes).toContain("WCFM had no commission of this renewal");
		expect(
			php(
				`global $wpdb; $day = wc_get_order( ${renewal} )->get_date_created()->date( 'Y-m-d' ); foreach ( array( "marketplace_orders WHERE order_id = ${renewal}", "marketplace_withdraw_request WHERE order_ids = '${renewal}'", "marketplace_vendor_ledger WHERE reference = 'order' AND reference_id IN ( SELECT ID FROM {$wpdb->prefix}wcfm_marketplace_orders WHERE order_id = ${renewal} )" ) as $from ) { echo (int) ( $day === $wpdb->get_var( "SELECT DATE( created ) FROM {$wpdb->prefix}wcfm_{$from}" ) ); }`,
			),
			"the sale belongs to the day of the renewal",
		).toBe("111");

		await repair(page);
		expect(await wcfmState(renewal)).toEqual(after);
	});
});
