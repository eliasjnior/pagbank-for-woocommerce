import { execFileSync } from "node:child_process";
import { existsSync } from "node:fs";
import { expect, type Page, test } from "@playwright/test";
import {
	CARDS,
	Checkout,
	type CheckoutKind,
	CUSTOMER_STATE,
	createOrder,
	editAddress,
	expectOrderStatus,
	forgetSavedCards,
	mock,
	mockOrder,
	orderMeta,
	orderNotes,
	php,
	restoreProfiles,
	runRefundRetries,
	saveProfiles,
	setGatewaySettings,
	waitForOrder,
} from "./helpers.ts";

const GATEWAY = "pagbank_credit_card";
const PRICE = 2_990;
const CARD_CHECK = 100;
const CORRECTED_CPF = "111.444.777-35";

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
	customer: { tax_id: string };
	charges: Array<{
		amount: { value: number };
		recurring?: { type: string };
		payment_method: { installments?: number; card: { id?: string; encrypted?: string } };
	}>;
}

/** The orders the plugin asked for, the newest first. */
async function requestedOrders() {
	const log = await mock<Array<{ method: string; path: string; request: CardRequest }>>(
		"GET",
		"log",
	);

	return log
		.filter(({ method, path }) => method === "POST" && path.endsWith("/orders"))
		.map(({ request }) => request);
}

/** The charges the plugin asked for, the newest first. */
const requestedCharges = async () => (await requestedOrders()).map(({ charges }) => charges[0]);

/** The amount the last 3DS authentication was for. */
async function authenticatedAmount() {
	const log = await mock<Array<{ path: string; request: { amount?: { value: number } } }>>(
		"GET",
		"log",
	);

	return log.find(({ path }) => path.endsWith("/3ds/authentications"))?.request.amount?.value;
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

		test(`${kind} checkout offers no installments and authenticates the whole charge`, async ({
			page,
		}) => {
			setGatewaySettings(GATEWAY, {
				installments_enabled: "yes",
				maximum_installments: "12",
				transfer_of_interest_enabled: "yes",
				maximum_installments_interest_free: "3",
				threeds_enabled: "yes",
			});

			try {
				const checkout = new Checkout(page, kind);

				await checkout.open("test-sub");
				await checkout.choose(GATEWAY);
				await checkout.fillCard(GATEWAY, CARDS.frictionless);
				await expect(page.locator('[id*="installments"]:visible')).toHaveCount(0);
				await checkout.submit();

				const subscription = subscriptionOf(await waitForOrder(page));

				await expectSubscriptionStatus(subscription, "active");

				const [charge] = await requestedCharges();

				expect(charge.amount.value).toBe(PRICE);
				expect(charge.payment_method.installments).toBe(1);
				expect(await authenticatedAmount()).toBe(PRICE);
			} finally {
				setGatewaySettings(GATEWAY, {
					installments_enabled: "no",
					transfer_of_interest_enabled: "no",
					threeds_enabled: "no",
				});
			}
		});
	}

	test("refused document leaves nothing on the subscription", async ({ page }) => {
		const checkout = new Checkout(page, "classic");

		await mock("POST", "faults/invalid-tax-id");
		await checkout.open("test-sub");
		await checkout.choose(GATEWAY);
		await checkout.fillCard(GATEWAY, CARDS.approved);
		await checkout.submit();
		await expect(checkout.error.first()).toBeVisible({ timeout: 20_000 });
		await checkout.submit();

		const subscription = subscriptionOf(await waitForOrder(page));

		expect(orderMeta(subscription, "_pagbank_refused_fields")).toBe("");
	});

	// Rendered without the browser: WooCommerce Subscriptions sends the customer from this page to the checkout.
	test("order-pay page offers installments only without a subscription", async ({ page }) => {
		const { order } = await subscribe(page);
		const offersInstallments = (id: string) =>
			php(
				`add_filter( 'woocommerce_is_checkout', '__return_true' ); wc_load_cart(); $id = ${id}; set_query_var( 'order-pay', $id ); ob_start(); WC()->payment_gateways()->payment_gateways()['${GATEWAY}']->payment_fields(); $html = ob_get_clean(); echo str_contains( $html, '${GATEWAY}-card-number' ) ? 'form' : 'no form', ', ', str_contains( $html, '${GATEWAY}-installments' ) ? 'installments' : 'no installments';`,
			);

		setGatewaySettings(GATEWAY, { installments_enabled: "yes", maximum_installments: "12" });

		try {
			expect(offersInstallments(String(order))).toBe("form, no installments");
			expect(
				offersInstallments(
					"( function () { $o = wc_create_order(); $o->set_total( 29.9 ); return $o->save(); } )()",
				),
			).toBe("form, installments");
		} finally {
			setGatewaySettings(GATEWAY, { installments_enabled: "no" });
		}
	});

	// Rendered without the browser, as above, with nothing in the cart.
	test("order-pay page requires the security code of a saved card for a subscription", async ({
		page,
	}) => {
		const { order } = await subscribe(page);
		const requiresCode = (id: string) =>
			php(
				`add_filter( 'woocommerce_is_checkout', '__return_true' ); $user = get_user_by( 'login', 'customer' )->ID; wp_set_current_user( $user ); wc_load_cart(); WC()->cart->empty_cart(); set_query_var( 'order-pay', ${id} ); $t = new PagBank_WooCommerce\\Presentation\\PaymentToken(); $t->set_props( array( 'user_id' => $user, 'gateway_id' => '${GATEWAY}', 'token' => 'CARD_X', 'holder' => 'A B', 'bin' => '453962', 'card_type' => 'visa', 'last4' => '2097', 'expiry_month' => '12', 'expiry_year' => '2030', 'type' => 'PagBank_CC', 'connect_account_id' => 'X' ) ); $_POST['wc-${GATEWAY}-payment-token'] = $t->save(); echo WC()->payment_gateways()->payment_gateways()['${GATEWAY}']->validate_fields() ? 'no' : wp_strip_all_tags( wc_get_notices( 'error' )[0]['notice'] ); $t->delete();`,
			);

		expect(requiresCode(String(order))).toMatch(/security code|código de segurança/);
		expect(requiresCode(String(createOrder({ customer: true }).id))).toBe("no");
	});

	test("a subscription in the cart does not change how another order is paid", async ({
		page,
	}) => {
		await saveCard(page, CARDS.approved);
		await new Checkout(page, "classic").open("test-sub");

		const { id, url } = createOrder({ customer: true });
		const payment = new Checkout(page, "classic");

		await page.goto(url);
		await payment.choose(GATEWAY);
		await expect(
			page.locator(`input[name="wc-${GATEWAY}-payment-token"]:not([value="new"])`),
		).toBeChecked();
		await expect(page.locator(`#${GATEWAY}-card-cvc`)).toBeHidden();
		await payment.submit();
		expect(await waitForOrder(page)).toBe(id);
		await expectOrderStatus(id, "processing");
	});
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

			// The webhook of the declined charge arrives now, or during the retry, which would stop it.
			await mock("POST", `orders/${(await mockOrder(renewal)).id}/webhook`);
			await expectOrderStatus(renewal, "pending");
			expect(orderNotes(renewal)).not.toMatch(/Retry rule reapplied/);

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

test.describe("failed renewal paid by the customer", () => {
	const OLD = CARDS.approved.slice(-4);
	const NEW = CARDS.frictionless.slice(-4);

	/** Subscribes, declines the renewal and starts paying it from My Account. */
	async function payFailedRenewal(page: Page, kind: CheckoutKind = "blocks") {
		const { subscription } = await subscribe(page);

		await mock("POST", "faults/card-no-funds");

		const renewal = renew(subscription);

		await expectOrderStatus(renewal, "failed");

		return { subscription, renewal, checkout: await openPayment(page, renewal, kind) };
	}

	/** WooCommerce Subscriptions puts the order in the cart and sends the customer to the checkout. */
	async function openPayment(page: Page, renewal: number, kind: CheckoutKind = "blocks") {
		await page.goto("/my-account/orders/");
		await page.locator(`a.pay[href*="/order-pay/${renewal}/"]`).click();
		await page.waitForURL(/\/checkout\/?$/);

		if (kind === "classic") {
			await page.goto("/legacy-checkout/");
		}

		return new Checkout(page, kind);
	}

	async function payWithNewCard(checkout: Checkout, number: string) {
		await checkout.choose(GATEWAY);
		await checkout.fillCard(GATEWAY, number);
		await checkout.submit();
	}

	/** Checks the charge of the customer, and that the next renewal uses the same card. */
	async function expectNextRenewalWith(id: number, last4: string) {
		const [charge] = await requestedCharges();

		await expectSubscriptionStatus(id, "active");
		expect(cardOf(id).last4).toBe(last4);
		expect(charge.amount.value).toBe(PRICE);
		expect(charge.recurring?.type).toBe("INITIAL");

		await expectOrderStatus(renew(id), "processing");
		expect((await requestedCharges())[0].payment_method.card.id).toBe(cardOf(id).card);
	}

	for (const kind of ["blocks", "classic"] as CheckoutKind[]) {
		test(`${kind} checkout with a new card moves the subscription to it`, async ({ page }) => {
			const { subscription, renewal, checkout } = await payFailedRenewal(page, kind);

			await payWithNewCard(checkout, CARDS.frictionless);
			expect(await waitForOrder(page)).toBe(renewal);
			await expectOrderStatus(renewal, "processing");
			await expectNextRenewalWith(subscription, NEW);
		});

		test(`${kind} checkout with a saved card asks for its security code`, async ({ page }) => {
			await saveCard(page, CARDS.frictionless);

			const { subscription, checkout } = await payFailedRenewal(page, kind);

			await checkout.choose(GATEWAY);

			if (kind === "blocks") {
				await page
					.locator('input[id^="radio-control-wc-payment-method-saved-tokens-"]')
					.first()
					.check();
			} else {
				await page
					.locator(`input[name="wc-${GATEWAY}-payment-token"]:not([value="new"])`)
					.first()
					.check();
			}

			await checkout.submit();
			await expect(checkout.error.first()).toBeVisible();
			await page
				.locator(
					kind === "blocks"
						? '[id^="pagbank-saved-card-"][id$="-cvc"]'
						: `#${GATEWAY}-card-cvc`,
				)
				.fill("123");
			await checkout.submit();
			await waitForOrder(page);
			await expectNextRenewalWith(subscription, NEW);
		});

		test(`${kind} checkout offers no installments`, async ({ page }) => {
			setGatewaySettings(GATEWAY, {
				installments_enabled: "yes",
				maximum_installments: "12",
			});

			try {
				const { subscription, checkout } = await payFailedRenewal(page, kind);

				await checkout.choose(GATEWAY);
				await expect(page.locator('[id*="installments"]:visible')).toHaveCount(0);
				await payWithNewCard(checkout, CARDS.frictionless);
				await waitForOrder(page);
				await expectNextRenewalWith(subscription, NEW);
			} finally {
				setGatewaySettings(GATEWAY, { installments_enabled: "no" });
			}
		});
	}

	for (const kind of ["blocks", "classic"] as CheckoutKind[]) {
		test(`${kind} checkout takes the number and the neighborhood with the new street`, async ({
			page,
		}) => {
			test.slow();

			const profiles = saveProfiles();
			const id = (field: string) =>
				kind === "blocks" ? `#billing-${field}` : `#billing_${field}`;

			try {
				const { subscription, renewal, checkout } = await payFailedRenewal(page, kind);
				const ours = kind === "blocks" ? "pagbank-address-number" : "number";

				await editAddress(page, kind);
				await page.locator(id("address_1")).fill("Rua da Assembleia");
				await page.locator(id(ours)).fill("77");
				await page
					.locator(id(kind === "blocks" ? "pagbank-neighborhood" : "neighborhood"))
					.fill("Centro");
				await payWithNewCard(checkout, CARDS.frictionless);
				await waitForOrder(page);
				await expectOrderStatus(renewal, "processing");
				expect(
					php(
						`$s = wcs_get_subscription( ${subscription} ); echo implode( '|', array( $s->get_billing_address_1(), $s->get_meta( '_billing_number' ), $s->get_meta( '_wc_billing/pagbank/address-number' ), $s->get_meta( '_billing_neighborhood' ) ) );`,
					),
				).toBe("Rua da Assembleia|77|77|Centro");
			} finally {
				restoreProfiles(profiles);
			}
		});
	}

	test("declined keeps the previous card, until another one pays", async ({ page }) => {
		const { subscription, checkout } = await payFailedRenewal(page);
		const previous = cardOf(subscription);

		await payWithNewCard(checkout, CARDS.declined);
		await expect(checkout.error.first()).toBeVisible({ timeout: 20_000 });
		expect(cardOf(subscription)).toEqual(previous);
		await expectSubscriptionStatus(subscription, "on-hold");

		await checkout.fillCard(GATEWAY, CARDS.frictionless);
		await checkout.submit();
		await waitForOrder(page);
		await expectNextRenewalWith(subscription, NEW);
	});

	test("under review moves the subscription only when it is paid", async ({ page }) => {
		const { subscription, renewal, checkout } = await payFailedRenewal(page);

		await mock("POST", "faults/card-in-review");
		await payWithNewCard(checkout, CARDS.frictionless);
		await waitForOrder(page);
		await expectOrderStatus(renewal, "on-hold");
		expect(cardOf(subscription).last4).toBe(OLD);

		await mock("POST", `orders/${(await mockOrder(renewal)).id}/paid`);
		await expectOrderStatus(renewal, "processing");
		await expectNextRenewalWith(subscription, NEW);
	});

	for (const kind of ["blocks", "classic"] as CheckoutKind[]) {
		test(`${kind} checkout takes the document PagBank refused to the subscription, once paid`, async ({
			page,
		}) => {
			test.slow();

			const profiles = saveProfiles();
			const id = (field: string) =>
				kind === "blocks" ? `#billing-pagbank-${field}` : `#billing_${field}`;

			try {
				const { subscription } = await subscribe(page);
				const cpfs = () => [
					orderMeta(subscription, "_billing_cpf"),
					orderMeta(subscription, "_wc_billing/pagbank/cpf"),
				];
				const refused = cpfs();
				const cellphone = orderMeta(subscription, "_billing_cellphone");

				await mock("POST", "faults/invalid-tax-id");

				const renewal = renew(subscription);

				await expectOrderStatus(renewal, "failed");

				const checkout = await openPayment(page, renewal, kind);

				await editAddress(page, kind);
				await page.locator(id("cpf")).fill(CORRECTED_CPF);
				await page.locator(id("cellphone")).fill("(11) 91234-5678");
				await mock("POST", "faults/card-in-review");
				await payWithNewCard(checkout, CARDS.frictionless);
				await waitForOrder(page);
				await expectOrderStatus(renewal, "on-hold");
				expect((await requestedOrders())[0].customer.tax_id).toBe("11144477735");
				expect(cpfs()).toEqual(refused);

				await mock("POST", `orders/${(await mockOrder(renewal)).id}/paid`);
				await expectOrderStatus(renewal, "processing");
				await expectSubscriptionStatus(subscription, "active");
				expect(cpfs()).toEqual([CORRECTED_CPF, CORRECTED_CPF]);
				expect(orderMeta(subscription, "_billing_cellphone")).toBe(cellphone);

				await expectOrderStatus(renew(subscription), "processing");
				expect((await requestedOrders())[0].customer.tax_id).toBe("11144477735");
			} finally {
				restoreProfiles(profiles);
			}
		});
	}

	test("under review, then declined, keeps the previous card", async ({ page }) => {
		const { subscription, renewal, checkout } = await payFailedRenewal(page);
		const previous = cardOf(subscription);

		await mock("POST", "faults/card-in-review");
		await payWithNewCard(checkout, CARDS.frictionless);
		await waitForOrder(page);
		await mock("POST", `orders/${(await mockOrder(renewal)).id}/declined`);
		await expectOrderStatus(renewal, "failed");
		expect(cardOf(subscription)).toEqual(previous);

		// The retry charges the card of the subscription, which must not be replaced by the refused one.
		php(
			`WC()->payment_gateways(); do_action( 'woocommerce_scheduled_subscription_payment_${GATEWAY}', '29.90', wc_get_order( ${renewal} ) );`,
		);
		await expectOrderStatus(renewal, "processing");
		expect((await requestedCharges())[0].payment_method.card.id).toBe(previous.card);
		expect(cardOf(subscription)).toEqual(previous);
	});

	test("declined with 3DS, then retried automatically under review", async ({ page }) => {
		// The card of the first payment has no 3DS, so only the attempt of the customer requires it.
		const { subscription, renewal, checkout } = await payFailedRenewal(page);

		setGatewaySettings(GATEWAY, {
			threeds_enabled: "yes",
			threeds_allow_unauthenticated: "no",
		});

		try {
			await page.reload();
			await mock("POST", "faults/card-no-funds");
			await payWithNewCard(checkout, CARDS.frictionless);
			await expect(checkout.error.first()).toBeVisible({ timeout: 20_000 });
			expect(orderMeta(renewal, "_pagbank_threeds_required")).toBe("yes");

			await mock("POST", "faults/card-in-review");
			php(
				`WC()->payment_gateways(); do_action( 'woocommerce_scheduled_subscription_payment_${GATEWAY}', '29.90', wc_get_order( ${renewal} ) );`,
			);
			await expectOrderStatus(renewal, "on-hold");
			await mock("POST", `orders/${(await mockOrder(renewal)).id}/paid`);
			await expectOrderStatus(renewal, "processing");
			await expectSubscriptionStatus(subscription, "active");
		} finally {
			setGatewaySettings(GATEWAY, { threeds_enabled: "no" });
		}
	});

	test("offers only the methods that can pay the renewals", async ({ page }) => {
		await payFailedRenewal(page);
		await expect(
			page.locator(`#radio-control-wc-payment-method-options-${GATEWAY}`),
		).toBeVisible();
		await expect(
			page.locator("#radio-control-wc-payment-method-options-pagbank_pix"),
		).toHaveCount(0);
	});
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

			expect(await authenticatedAmount()).toBe(CARD_CHECK);
		} finally {
			setGatewaySettings(GATEWAY, { threeds_enabled: "no" });
		}
	});

	test("asks for the cellphone 3DS needs and the subscription does not have", async ({
		page,
	}) => {
		const { subscription } = await subscribe(page);
		const cellphone = page.locator("#billing_cellphone");

		php(
			`$s = wcs_get_subscription( ${subscription} ); $s->set_billing_phone( '' ); foreach ( array( '_billing_cellphone', '_wc_billing/pagbank/cellphone', '_billing_number', '_wc_billing/pagbank/address-number' ) as $k ) { $s->delete_meta_data( $k ); } $s->save();`,
		);

		// Without 3DS the R$ 1 needs no phone and no address.
		await openCardChange(page, subscription);
		await expect(page.locator(".pagbank-order-pay-fields")).toHaveCount(0);

		setGatewaySettings(GATEWAY, { threeds_enabled: "yes" });

		try {
			await page.reload();
			await page.locator(`label[for="payment_method_${GATEWAY}"]`).click();
			await newCard(page, CARDS.frictionless);
			await cellphone.fill("(11) 3333-4444");
			await page.locator("#billing_number").fill("10");
			await page.locator("#place_order").click();
			await expect(page.locator(".woocommerce-error, .is-error").first()).toBeVisible();
			await expect(page.locator(".blockUI.blockOverlay")).toHaveCount(0);

			await cellphone.fill("(11) 91234-5678");
			await page.locator("#place_order").click();
			await expectChanged(page);
			expect(orderMeta(subscription, "_billing_cellphone")).toBe("(11) 91234-5678");
			expect(orderMeta(subscription, "_billing_number")).toBe("10");
			expect(await authenticatedAmount()).toBe(CARD_CHECK);
			expect(cardOf(subscription).last4).toBe(CARDS.frictionless.slice(-4));
		} finally {
			setGatewaySettings(GATEWAY, { threeds_enabled: "no" });
		}
	});

	test("asks again for the document PagBank refused", async ({ page }) => {
		test.slow();

		const { subscription } = await subscribe(page);
		const document = page.locator("#billing_document");

		await openCardChange(page, subscription);
		await expect(document).toHaveCount(0);
		await mock("POST", "faults/invalid-tax-id");
		await newCard(page, CARDS.frictionless);
		await page.locator("#place_order").click();
		await expect(page.locator(".woocommerce-error, .is-error").first()).toBeVisible();
		await expect(document).toBeVisible();
		expect(orderMeta(subscription, "_pagbank_refused_fields")).toBe("");

		await page.locator(`label[for="payment_method_${GATEWAY}"]`).click();
		await newCard(page, CARDS.frictionless);
		await document.fill(CORRECTED_CPF);
		await page.locator("#place_order").click();
		await expectChanged(page);
		expect(orderMeta(subscription, "_billing_cpf")).toBe(CORRECTED_CPF);
		await expectRenewalWith(subscription, CARDS.frictionless.slice(-4));
		expect((await requestedOrders())[0].customer.tax_id).toBe("11144477735");

		await openCardChange(page, subscription);
		await expect(document).toHaveCount(0);
	});
});

test.describe("address changed in My Account", () => {
	let profiles = "";

	test.beforeAll(() => {
		profiles = saveProfiles();
	});

	// Each test buys two subscriptions.
	test.beforeEach(() => test.slow());

	test.afterEach(() => {
		restoreProfiles(profiles);
	});

	/** The fields of each subscription, in the interop meta and in the copy of the Blocks checkout. */
	const fieldsOf = (ids: number[]) =>
		php(
			`foreach ( array( ${ids.join(", ")} ) as $id ) { $s = wcs_get_subscription( $id ); $n[] = $s->get_meta( '_billing_number' ) . ' ' . $s->get_meta( '_billing_neighborhood' ) . ' ' . $s->get_meta( '_billing_cellphone' ) . ' ' . ( $s->get_meta( '_wc_billing/pagbank/address-number' ) ?: '-' ) . ' ' . ( $s->get_meta( '_shipping_number' ) ?: '-' ); } echo implode( '|', $n );`,
		).split("|");

	async function changeAddress(page: Page, path: string, values: Record<string, string>) {
		await page.goto(`/my-account/edit-address/${path}`);

		for (const [key, value] of Object.entries(values)) {
			// The cellphone of the form is hidden behind the field with the flag.
			await page
				.locator(
					key === "cellphone"
						? "#billing_cellphone_field .pagbank-phone__number"
						: `#${path.split("/")[0]}_${key}`,
				)
				.fill(value);
		}

		await page.locator('button[name="save_address"]').click();
		await page.waitForURL(
			(url) => !url.pathname.includes(`/edit-address/${path.split("/")[0]}`),
		);
	}

	/** The address the last renewal sent to PagBank. */
	async function renewedAddress(id: number) {
		await expectOrderStatus(renew(id), "processing");

		const log = await mock<
			Array<{
				method: string;
				path: string;
				request: { shipping: { address: Record<string, string> } };
			}>
		>("GET", "log");
		const order = log.find(({ method, path }) => method === "POST" && path.endsWith("/orders"));

		return order?.request.shipping.address;
	}

	const billing = {
		postcode: "20040-002",
		address_1: "Rua da Assembleia",
		number: "77",
		neighborhood: "Centro",
		cellphone: "(21) 98888-7777",
	};

	const shipping = {
		postcode: "30130-010",
		address_1: "Avenida Afonso Pena",
		number: "88",
		neighborhood: "Funcionários",
	};

	test("of the account, which the subscriptions do not follow", async ({ page }) => {
		const { subscription } = await subscribe(page);
		const [previous] = fieldsOf([subscription]);

		for (const type of ["billing", "shipping"]) {
			await page.goto(`/my-account/edit-address/${type}/`);
			await expect(
				page.getByText("Your subscriptions keep their own address."),
			).toBeVisible();
			await expect(page.locator("#update_all_subscriptions_addresses")).toHaveCount(0);
		}

		await changeAddress(page, "billing/", billing);
		await changeAddress(page, "shipping/", shipping);

		expect(fieldsOf([subscription])).toEqual([previous]);

		const renewed = await renewedAddress(subscription);

		expect(renewed?.street).toBeTruthy();
		expect(renewed?.street).not.toBe(shipping.address_1);
		expect(renewed?.number).not.toBe(shipping.number);
	});

	for (const kind of ["blocks", "classic"] as CheckoutKind[]) {
		test(`of a subscription bought on the ${kind} checkout, which the renewal uses`, async ({
			page,
		}) => {
			const { subscription } = await subscribe(page, "test-sub", kind);
			const [previous] = fieldsOf([subscription]);

			await page.goto(`/my-account/view-subscription/${subscription}/`);
			await page.getByRole("link", { name: "Change billing address" }).click();
			await expect(
				page.getByText(
					"This changes the billing address of the subscription and of your account.",
				),
			).toBeVisible();

			await changeAddress(page, `billing/?subscription=${subscription}`, billing);

			const changed = `77 Centro (21) 98888-7777 ${kind === "blocks" ? "77" : "-"}`;

			expect(fieldsOf([subscription])).toEqual([`${changed} ${previous.split(" ").at(-1)}`]);

			// The classic checkout leaves this virtual subscription without a shipping address.
			if (kind === "blocks") {
				await changeAddress(page, `shipping/?subscription=${subscription}`, shipping);

				expect(fieldsOf([subscription])).toEqual([`${changed} 88`]);
			}

			const { address_1, number, neighborhood } = kind === "blocks" ? shipping : billing;

			expect(await renewedAddress(subscription)).toMatchObject({
				street: address_1,
				number,
				locality: neighborhood,
			});
		});
	}

	test("of a single subscription, whose form shows its own values", async ({ page }) => {
		const { subscription: other } = await subscribe(page);
		const { subscription } = await subscribe(page);
		const [previous] = fieldsOf([other]);

		php(
			`$s = wcs_get_subscription( ${subscription} ); $s->update_meta_data( '_billing_number', '55' ); $s->update_meta_data( '_wc_billing/pagbank/address-number', '55' ); $s->save();`,
		);

		await page.goto(`/my-account/edit-address/billing/?subscription=${subscription}`);
		await expect(page.locator("#billing_number")).toHaveValue("55");

		await changeAddress(page, `billing/?subscription=${subscription}`, billing);

		const [changed, unchanged] = fieldsOf([subscription, other]);

		expect(changed.startsWith("77 Centro (21) 98888-7777 77 ")).toBe(true);
		expect(unchanged).toBe(previous);
		expect(
			php(
				`echo get_user_meta( get_user_by( 'login', 'customer' )->ID, '_wc_billing/pagbank/address-number', true );`,
			),
		).toBe(billing.number);
	});
});
