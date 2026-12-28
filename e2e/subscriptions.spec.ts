import { execFileSync } from "node:child_process";
import { existsSync } from "node:fs";
import { expect, type Page, test } from "@playwright/test";
import {
	CARDS,
	Checkout,
	type CheckoutKind,
	CUSTOMER_STATE,
	expectOrderStatus,
	forgetSavedCards,
	mock,
	mockOrder,
	orderNotes,
	php,
	runRefundRetries,
	setGatewaySettings,
	waitForOrder,
} from "./helpers.ts";

const GATEWAY = "pagbank_credit_card";
const PRICE = 2_990;
const CARD_CHECK = 100;

/** The plugin is paid, so it is only there for who has a copy in private-plugins/. */
const installed = existsSync("wp/wp-content/plugins/woocommerce-subscriptions");

if (!installed && process.env.PAGBANK_REQUIRE_SUBSCRIPTIONS === "1") {
	throw new Error("WooCommerce Subscriptions is not installed: these tests cannot be skipped");
}

test.skip(!installed, "WooCommerce Subscriptions is not in private-plugins/");
test.use({ storageState: CUSTOMER_STATE });

const subscriptions = (state: "on" | "off") =>
	execFileSync("./scripts/subscriptions.sh", [state], { stdio: ["ignore", "pipe", "pipe"] });

test.beforeAll(() => {
	test.setTimeout(120_000);
	subscriptions("on");
});

test.afterAll(() => {
	test.setTimeout(120_000);
	removeSubscriptions();
	forgetSavedCards();
	subscriptions("off");
});

test.beforeEach(async () => {
	removeSubscriptions();
	forgetSavedCards();
	await mock("POST", "reset");
});

/** Another subscription of the customer changes the form that changes the card. */
function removeSubscriptions() {
	php(
		`foreach ( wcs_get_users_subscriptions( get_user_by( 'login', 'customer' )->ID ) as $s ) { $s->delete( true ); }`,
	);
}

interface CardRequest {
	reference_id: string;
	charges: Array<{
		amount: { value: number };
		recurring?: { type: string };
		payment_method: { card: { id?: string; encrypted?: string } };
	}>;
}

/** The charges the plugin asked for, the newest first. */
async function requestedCharges() {
	const log = await mock<Array<{ method: string; path: string; request: CardRequest }>>(
		"GET",
		"log",
	);

	return log
		.filter(({ method, path }) => method === "POST" && path.endsWith("/orders"))
		.map(({ request }) => request.charges[0]);
}

const subscriptionOf = (orderId: number) =>
	Number(php(`echo array_key_first( wcs_get_subscriptions_for_order( ${orderId} ) );`));

const expectSubscriptionStatus = (id: number, status: string) =>
	expect
		.poll(() => php(`echo wcs_get_subscription( ${id} )->get_status();`), { timeout: 20_000 })
		.toBe(status);

/** PagBank's id and last digits of the card that pays the renewals. */
const cardOf = (id: number) => {
	const [card, last4] = php(
		`$t = WC_Payment_Tokens::get( wcs_get_subscription( ${id} )->get_meta( '_pagbank_payment_token_id' ) ); echo $t->get_token(), ' ', $t->get_last4();`,
	).split(" ");

	return { card, last4 };
};

/** Does what the cron does on the day of the renewal, and returns the renewal order. */
const renew = (id: number) =>
	Number(
		php(
			`do_action( 'woocommerce_scheduled_subscription_payment', ${id} ); echo max( wcs_get_subscription( ${id} )->get_related_orders( 'ids', 'renewal' ) );`,
		),
	);

async function subscribe(page: Page, sku = "test-sub", kind: CheckoutKind = "blocks") {
	const checkout = new Checkout(page, kind);

	await checkout.open(sku);
	await checkout.choose(GATEWAY);
	await checkout.fillCard(GATEWAY, CARDS.approved);
	await checkout.submit();

	const order = await waitForOrder(page);

	return { order, subscription: subscriptionOf(order) };
}

/** Buys something else, which leaves the card saved in the account. */
async function saveCard(page: Page, number: string) {
	const checkout = new Checkout(page, "blocks");

	await checkout.open("test-50");
	await checkout.choose(GATEWAY);
	await checkout.fillCard(GATEWAY, number);
	await page.getByRole("checkbox", { name: /save.*card/i }).check();
	await checkout.submit();
	await waitForOrder(page);
}

async function openCardChange(page: Page, id: number) {
	await page.goto(`/my-account/view-subscription/${id}/`);
	await page.locator("a.change_payment_method").click();
	await expect(page.locator("#place_order")).toBeVisible();
	await page.locator(`label[for="payment_method_${GATEWAY}"]`).click();
}

const newCard = (page: Page, number: string) =>
	new Checkout(page, "classic").fillCard(GATEWAY, number);

test.describe("first payment", () => {
	for (const kind of ["blocks", "classic"] as CheckoutKind[]) {
		test(`${kind} checkout pays and keeps the card for the renewals`, async ({ page }) => {
			const { order, subscription } = await subscribe(page, "test-sub", kind);

			await expectOrderStatus(order, "processing");
			await expectSubscriptionStatus(subscription, "active");
			expect(cardOf(subscription).last4).toBe(CARDS.approved.slice(-4));

			const [charge] = await requestedCharges();

			expect(charge.amount.value).toBe(PRICE);
			expect(charge.recurring?.type).toBe("INITIAL");
		});

		test(`${kind} checkout charges R$ 1 and gives it back on a free trial`, async ({
			page,
		}) => {
			const { order, subscription } = await subscribe(page, "test-sub-trial", kind);
			const [charge] = (await mockOrder(order)).charges ?? [];

			await expectOrderStatus(order, "processing");
			await expectSubscriptionStatus(subscription, "active");
			expect(charge.amount.value).toBe(CARD_CHECK);
			expect(charge.amount.summary.refunded).toBe(CARD_CHECK);
		});
	}

	test("blocks checkout pays with a saved card and its security code", async ({ page }) => {
		const checkout = new Checkout(page, "blocks");

		await saveCard(page, CARDS.approved);
		await checkout.open("test-sub");
		await page
			.locator('input[id^="radio-control-wc-payment-method-saved-tokens-"]')
			.first()
			.check();
		await checkout.submit();
		await expect(checkout.error.first()).toBeVisible();
		await page.locator('[id^="pagbank-saved-card-"][id$="-cvc"]').fill("123");
		await checkout.submit();

		const subscription = subscriptionOf(await waitForOrder(page));

		await expectSubscriptionStatus(subscription, "active");
		expect(cardOf(subscription).last4).toBe(CARDS.approved.slice(-4));
	});

	test("free trial gives the R$ 1 back later when PagBank refuses at first", async ({ page }) => {
		await mock("POST", "faults/refund-too-early");

		const { order, subscription } = await subscribe(page, "test-sub-trial");
		const refunded = async () =>
			(await mockOrder(order)).charges?.[0].amount.summary.refunded ?? 0;

		await expectSubscriptionStatus(subscription, "active");
		expect(await refunded()).toBe(0);
		runRefundRetries();
		expect(await refunded()).toBe(CARD_CHECK);
	});

	for (const kind of ["blocks", "classic"] as CheckoutKind[]) {
		test(`${kind} checkout starts a free trial when the store passes the interest on`, async ({
			page,
		}) => {
			setGatewaySettings(GATEWAY, {
				installments_enabled: "yes",
				maximum_installments: "12",
				transfer_of_interest_enabled: "yes",
				maximum_installments_interest_free: "3",
			});

			try {
				const { subscription } = await subscribe(page, "test-sub-trial", kind);

				await expectSubscriptionStatus(subscription, "active");
			} finally {
				setGatewaySettings(GATEWAY, {
					installments_enabled: "no",
					transfer_of_interest_enabled: "no",
				});
			}
		});
	}
});

test.describe("renewal", () => {
	test("paid with the card of the first payment", async ({ page }) => {
		const { subscription } = await subscribe(page);
		const renewal = renew(subscription);

		await expectOrderStatus(renewal, "processing");
		await expectSubscriptionStatus(subscription, "active");

		const [charge] = await requestedCharges();

		expect(charge.amount.value).toBe(PRICE);
		expect(charge.recurring?.type).toBe("SUBSEQUENT");
		expect(charge.payment_method.card.id).toBe(cardOf(subscription).card);
	});

	test("declined holds the subscription and tells the merchant", async ({ page }) => {
		const { subscription } = await subscribe(page);

		await mock("POST", "faults/card-no-funds");

		const renewal = renew(subscription);

		await expectOrderStatus(renewal, "failed");
		await expectSubscriptionStatus(subscription, "on-hold");
		expect(orderNotes(renewal)).toMatch(/PagBank renewal failed/);
	});

	test("declined, then paid when WooCommerce Subscriptions tries again", async ({ page }) => {
		const { subscription } = await subscribe(page);

		php("update_option( 'woocommerce_subscriptions_enable_retry', 'yes' );");

		try {
			await mock("POST", "faults/card-no-funds");

			const renewal = renew(subscription);

			// The first retry rule puts the order back to pending.
			await expectOrderStatus(renewal, "pending");
			php(`do_action( 'woocommerce_scheduled_subscription_payment_retry', ${renewal} );`);
			await expectOrderStatus(renewal, "processing");
			await expectSubscriptionStatus(subscription, "active");
		} finally {
			php("update_option( 'woocommerce_subscriptions_enable_retry', 'no' );");
		}
	});

	for (const [answer, order, status] of [
		["paid", "processing", "active"],
		["declined", "failed", "on-hold"],
	]) {
		test(`under review, then ${answer}`, async ({ page }) => {
			const { subscription } = await subscribe(page);

			await mock("POST", "faults/card-in-review");

			const renewal = renew(subscription);

			await expectOrderStatus(renewal, "on-hold");
			await expectSubscriptionStatus(subscription, "on-hold");
			await mock("POST", `orders/${(await mockOrder(renewal)).id}/${answer}`);
			await expectOrderStatus(renewal, order);
			await expectSubscriptionStatus(subscription, status);
		});
	}
});

test.describe("change of card", () => {
	const expectChanged = (page: Page) =>
		expect(
			page.getByText(/Payment method updated/i).first(),
			"the subscription confirms the change",
		).toBeVisible({ timeout: 20_000 });

	/** Checks the R$ 1 charge, and that the renewal uses the card. */
	async function expectRenewalWith(id: number, last4: string) {
		const [check] = await requestedCharges();

		expect(check.amount.value).toBe(CARD_CHECK);
		expect(check.recurring?.type).toBe("INITIAL");

		const [{ charges }] = await mock<
			Array<{ charges: Array<{ amount: { summary: { refunded: number } } }> }>
		>("GET", "orders");

		expect(charges[0].amount.summary.refunded).toBe(CARD_CHECK);
		await expectSubscriptionStatus(id, "active");
		expect(cardOf(id).last4).toBe(last4);

		const renewal = renew(id);

		await expectOrderStatus(renewal, "processing");
		expect((await requestedCharges())[0].payment_method.card.id).toBe(cardOf(id).card);
	}

	test("to a new card", async ({ page }) => {
		const { subscription } = await subscribe(page);

		await openCardChange(page, subscription);
		await newCard(page, CARDS.frictionless);
		await page.locator("#place_order").click();
		await expectChanged(page);
		await expectRenewalWith(subscription, CARDS.frictionless.slice(-4));
	});

	test("to a new card when the store passes the interest on", async ({ page }) => {
		const { subscription } = await subscribe(page);

		setGatewaySettings(GATEWAY, {
			installments_enabled: "yes",
			maximum_installments: "12",
			transfer_of_interest_enabled: "yes",
			maximum_installments_interest_free: "3",
		});

		try {
			await openCardChange(page, subscription);
			await expect(page.locator(".woocommerce-error, .is-error")).toHaveCount(0);
			await newCard(page, CARDS.frictionless);
			await page.locator("#place_order").click();
			await expectChanged(page);
			await expectRenewalWith(subscription, CARDS.frictionless.slice(-4));
		} finally {
			setGatewaySettings(GATEWAY, {
				installments_enabled: "no",
				transfer_of_interest_enabled: "no",
			});
		}
	});

	test("to a saved card", async ({ page }) => {
		const { subscription } = await subscribe(page);

		await saveCard(page, CARDS.frictionless);
		await openCardChange(page, subscription);
		await page
			.locator(`input[name="wc-${GATEWAY}-payment-token"]:not([value="new"])`)
			.first()
			.check();
		await page.locator(`#${GATEWAY}-card-cvc`).fill("123");
		await page.locator("#place_order").click();
		await expectChanged(page);
		await expectRenewalWith(subscription, CARDS.frictionless.slice(-4));
	});

	test("declined keeps the previous card", async ({ page }) => {
		const { subscription } = await subscribe(page);
		const previous = cardOf(subscription);

		await openCardChange(page, subscription);
		await newCard(page, CARDS.declined);
		await page.locator("#place_order").click();
		await expect(page.locator(".woocommerce-error, .is-error").first()).toBeVisible({
			timeout: 20_000,
		});
		expect(cardOf(subscription)).toEqual(previous);
		await expectOrderStatus(renew(subscription), "processing");
	});

	test("reaches every subscription of the customer", async ({ page }) => {
		const { subscription: first } = await subscribe(page);
		const { subscription: second } = await subscribe(page);

		await openCardChange(page, second);
		await newCard(page, CARDS.frictionless);
		await page.locator("#update_all_subscriptions_payment_method").check();
		await page.locator("#place_order").click();
		await expectChanged(page);

		for (const id of [first, second]) {
			expect(cardOf(id).last4).toBe(CARDS.frictionless.slice(-4));
		}
	});

	test("authenticates the R$ 1 with 3DS", async ({ page }) => {
		const { subscription } = await subscribe(page);

		setGatewaySettings(GATEWAY, { threeds_enabled: "yes" });

		try {
			await openCardChange(page, subscription);
			await newCard(page, CARDS.frictionless);
			await page.locator("#place_order").click();
			await expectChanged(page);

			const log = await mock<
				Array<{ path: string; request: { amount?: { value: number } } }>
			>("GET", "log");

			expect(
				log.find(({ path }) => path.endsWith("/3ds/authentications"))?.request.amount
					?.value,
			).toBe(CARD_CHECK);
		} finally {
			setGatewaySettings(GATEWAY, { threeds_enabled: "no" });
		}
	});
});
