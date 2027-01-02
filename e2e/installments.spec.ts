import { expect, type Page, test } from "@playwright/test";
import { getClosestInstallments } from "../src/ui/shared/installments.ts";
import {
	CARDS,
	Checkout,
	type CheckoutKind,
	CUSTOMER_STATE,
	createOrder,
	forgetSavedCards,
	mock,
	mockOrder,
	php,
	setGatewaySettings,
	waitForOrder,
} from "./helpers.ts";

const CARD = "pagbank_credit_card";
const INSTALLMENTS = 'select[id^="pagbank"][id*="installments"]:visible';

test("selects the chosen installments, or the closest ones", () => {
	const plans = [1, 2, 3, 4];

	expect(getClosestInstallments(plans, 3)).toBe(3);
	expect(getClosestInstallments(plans, 6)).toBe(4);
	expect(getClosestInstallments([1], 6)).toBe(1);
	expect(getClosestInstallments([3, 6], 1)).toBe(3);
	expect(getClosestInstallments([1, 6, 10], 7)).toBe(6);
	expect(getClosestInstallments([10, 1, 6], 8)).toBe(6);
	expect(getClosestInstallments([], 6)).toBe(1);
});

test.use({ storageState: CUSTOMER_STATE });

test.beforeEach(async () => {
	await mock("POST", "reset");
});

const enableInstallments = (hasInterest: boolean) =>
	setGatewaySettings(CARD, {
		installments_enabled: "yes",
		maximum_installments: "12",
		transfer_of_interest_enabled: hasInterest ? "yes" : "no",
		maximum_installments_interest_free: "3",
		threeds_enabled: "yes",
	});

test.afterAll(() => {
	setGatewaySettings(CARD, {
		installments_enabled: "no",
		transfer_of_interest_enabled: "no",
		threeds_enabled: "no",
	});
});

/** The number of plans tells the ones of the new total from the previous ones. */
async function expectPlan(page: Page, plans: number, selected: number) {
	const installments = page.locator(INSTALLMENTS);

	await expect(installments.locator("option")).toHaveCount(plans);
	await expect(installments).toBeEnabled();
	await expect(installments).toHaveValue(String(selected));
	await expect(page.locator(".blockUI.blockOverlay")).toHaveCount(0);
}

/** Pays, and checks that the chosen plan stays on the screen during 3D Secure. */
async function payShowing(page: Page, kind: CheckoutKind, plan: string) {
	const installments = page.locator(INSTALLMENTS);
	let requests = 0;
	let authenticate = () => {};
	const isReady = new Promise<void>((resolve) => {
		authenticate = resolve;
	});

	page.on("request", (request) => {
		requests += Number(request.url().includes("pagbank_credit_card_installments"));
	});
	await page.route(/\/3ds\/authentications/, async (route) => {
		await isReady;
		await route.continue();
	});

	const authentication = page.waitForRequest(/\/3ds\/authentications/);

	await new Checkout(page, kind).submit();
	await authentication;
	await expect(installments.locator("option:checked")).toHaveText(plan);

	if (kind === "blocks") {
		await expect(installments).toBeDisabled();
	}

	expect(requests).toBe(0);
	authenticate();

	return (await mockOrder(await waitForOrder(page))).charges?.[0];
}

test.describe("another shipping method", () => {
	const SHIPPING = { regular: "Frete fixo", free: "Frete e2e" };
	const SKU = "e2e-shipped";
	let methodId = "";

	test.beforeAll(() => {
		methodId = php(`
			$zone = WC_Shipping_Zones::get_zone_matching_package( array( 'destination' => array( 'country' => 'BR', 'state' => 'SP', 'postcode' => '01310-100' ) ) );
			$id = $zone->add_shipping_method( 'flat_rate' );
			update_option( "woocommerce_flat_rate_{$id}_settings", array( 'title' => '${SHIPPING.free}', 'tax_status' => 'none', 'cost' => '0' ) );
			$product = new WC_Product_Simple();
			$product->set_props( array( 'name' => 'E2E com frete', 'sku' => '${SKU}', 'regular_price' => '25' ) );
			$product->save();
			echo $id;
		`);
	});

	test.afterAll(() => {
		php(
			`WC_Shipping_Zones::get_zone_by( 'instance_id', ${methodId} )->delete_shipping_method( ${methodId} ); wc_get_product( wc_get_product_id_by_sku( '${SKU}' ) )->delete( true );`,
		);
	});

	for (const kind of ["blocks", "classic"] as CheckoutKind[]) {
		for (const hasInterest of [true, false]) {
			const interest = hasInterest ? "with" : "without";

			test(`${kind} checkout keeps the installments ${interest} interest`, async ({
				page,
			}) => {
				test.setTimeout(90_000);
				enableInstallments(hasInterest);

				const checkout = new Checkout(page, kind);
				const installments = page.locator(INSTALLMENTS);
				const ship = (method: string) =>
					kind === "blocks"
						? page.getByRole("radio", { name: method }).check()
						: page.locator("#shipping_method label", { hasText: method }).click();
				// R$ 25, plus R$ 15 with the regular shipping, in installments of at least R$ 5.
				const [regular, free] = [hasInterest ? 9 : 8, 5];

				await checkout.open(SKU);
				await checkout.choose(CARD);
				await checkout.fillCard(CARD, CARDS.frictionless);
				await expectPlan(page, regular, 1);

				await installments.selectOption("4");
				await ship(SHIPPING.free);
				await expectPlan(page, free, 4);

				await ship(SHIPPING.regular);
				await expectPlan(page, regular, 4);

				// The closest one takes its place, until the total allows it again.
				await installments.selectOption("8");
				await ship(SHIPPING.free);
				await expectPlan(page, free, 5);
				await ship(SHIPPING.regular);
				await expectPlan(page, regular, 8);
				await ship(SHIPPING.free);
				await expectPlan(page, free, 5);

				const shown = await installments.locator("option:checked").innerText();

				const charge = await payShowing(page, kind, shown);
				const log = await mock<Array<{ path: string; request: unknown }>>("GET", "log");
				const value = charge?.amount.value ?? 0;

				expect(charge?.payment_method.installments).toBe(5);

				if (hasInterest) {
					// "5x of R$ 5,26 with interest (R$ 26,31)": the total is what is charged.
					expect(shown.replace(/\D/g, "")).toMatch(new RegExp(`${value}$`));
					expect(value).toBeGreaterThan(2_500);
					expect(value).toBeLessThan(3_000);
				} else {
					expect(value).toBe(2_500);
				}

				expect(
					log.find(({ path }) => path.endsWith("/3ds/authentications"))?.request,
				).toMatchObject({ amount: { value }, paymentMethod: { installments: 5 } });
			});
		}
	}
});

test.describe("another card", () => {
	test.beforeAll(() => {
		enableInstallments(true);
	});

	test.afterEach(() => {
		forgetSavedCards();
	});

	for (const place of ["blocks checkout", "classic checkout", "order-pay page"]) {
		test(`${place} keeps the installments`, async ({ page }) => {
			test.setTimeout(90_000);
			forgetSavedCards();

			const kind = place === "blocks checkout" ? "blocks" : "classic";
			const checkout = new Checkout(page, kind);
			const installments = page.locator(INSTALLMENTS);

			await checkout.open("test-50");
			await checkout.choose(CARD);
			await checkout.fillCard(CARD, CARDS.frictionless);
			await page
				.locator(kind === "blocks" ? ".pagbank-credit-card-form" : `.payment_box`)
				.getByRole("checkbox", { name: /save.*card/i })
				.check();
			await checkout.submit();
			await waitForOrder(page);

			if (place === "order-pay page") {
				await page.goto(createOrder({ customer: true, sku: "test-1200" }).url);
			} else {
				await checkout.open("test-1200");
			}

			if (kind === "classic") {
				await checkout.choose(CARD);
			}

			const pickSavedCard = () =>
				kind === "blocks"
					? page
							.locator('input[id^="radio-control-wc-payment-method-saved-tokens-"]')
							.first()
							.check()
					: page
							.locator(`input[name="wc-${CARD}-payment-token"]:not([value="new"])`)
							.check();

			await pickSavedCard();
			await expectPlan(page, 12, 1);
			await installments.selectOption("6");

			if (kind === "blocks") {
				await checkout.choose(CARD);
			} else {
				await page.locator(`#wc-${CARD}-payment-token-new`).check();
			}

			await checkout.fillCard(CARD, CARDS.approved);
			await expectPlan(page, 12, 6);
			await checkout.fillCard(CARD, CARDS.declined);
			await expectPlan(page, 12, 6);
			await installments.selectOption("3");
			await pickSavedCard();
			await expectPlan(page, 12, 3);

			const shown = await installments.locator("option:checked").innerText();
			const charge = await payShowing(page, kind, shown);

			expect(charge?.payment_method.installments).toBe(3);
		});
	}
});

test.describe("order-pay page after a failed payment", () => {
	test.afterEach(() => {
		forgetSavedCards();
	});

	for (const hasInterest of [true, false]) {
		const interest = hasInterest ? "with" : "without";

		test(`keeps the installments ${interest} interest, only for that order`, async ({
			page,
		}) => {
			test.setTimeout(120_000);
			forgetSavedCards();
			enableInstallments(hasInterest);

			const checkout = new Checkout(page, "classic");
			const installments = page.locator(INSTALLMENTS);
			const savedCard = page.locator(
				`input[name="wc-${CARD}-payment-token"]:not([value="new"])`,
			);
			const newCard = page.locator(`#wc-${CARD}-payment-token-new`);
			const open = async () => {
				const order = createOrder({ customer: true, sku: "test-1200" });

				await page.goto(order.url);
				await checkout.choose(CARD);

				return order.id;
			};
			/** Returns the saved cards whose plans the page asks for after the refusal. */
			const submitRefused = async () => {
				const cards: Array<string | null> = [];
				const listen = (request: { url: () => string }) => {
					if (request.url().includes("pagbank_credit_card_installments")) {
						cards.push(new URL(request.url()).searchParams.get("payment_token"));
					}
				};

				await expect(checkout.error).toHaveCount(0);
				page.on("request", listen);

				const answer = page.waitForResponse(
					(response) =>
						response.request().method() === "POST" &&
						response.request().isNavigationRequest(),
				);

				await checkout.submit();
				await answer;
				await expect(checkout.error.first()).toBeVisible({ timeout: 20_000 });
				await page.waitForLoadState("networkidle");
				page.off("request", listen);

				return cards;
			};

			// A new card, refused and then replaced.
			const first = await open();

			await checkout.fillCard(CARD, CARDS.frictionless);
			await expectPlan(page, 12, 1);
			await installments.selectOption("6");
			await mock("POST", "faults/card-no-funds");
			await submitRefused();
			await page.locator(`#wc-${CARD}-new-payment-method`).check();
			await checkout.fillCard(CARD, CARDS.frictionless);
			await expectPlan(page, 12, 6);

			const paid = await payShowing(
				page,
				"classic",
				await installments.locator("option:checked").innerText(),
			);

			expect(await waitForOrder(page)).toBe(first);
			expect(paid?.payment_method.installments).toBe(6);

			// Another order starts over, now with the card saved by the first one.
			await open();
			await expect(savedCard).toBeChecked();
			await expectPlan(page, 12, 1);
			await installments.selectOption("5");
			await mock("POST", "faults/card-no-funds");
			await submitRefused();
			await expect(savedCard).toBeChecked();
			await expectPlan(page, 12, 5);

			// A new card is refused, and the saved one is selected again: the plans are its own.
			await page.goto(page.url());
			await checkout.choose(CARD);
			await newCard.check();
			await checkout.fillCard(CARD, CARDS.frictionless);
			await expectPlan(page, 12, 1);
			await installments.selectOption("10");
			await mock("POST", "faults/card-no-funds");

			const cards = await submitRefused();

			await expect(savedCard).toBeChecked();
			await expectPlan(page, 12, 10);
			expect(cards).toEqual(hasInterest ? [await savedCard.inputValue()] : []);

			// The store lowers the limit meanwhile, so the number chosen is refused.
			await page.goto(page.url());
			await checkout.choose(CARD);
			await expectPlan(page, 12, 1);
			await installments.selectOption("10");
			setGatewaySettings(CARD, { maximum_installments: "4" });
			await submitRefused();
			await expectPlan(page, 4, 4);

			// The checkout does not inherit it.
			setGatewaySettings(CARD, { maximum_installments: "12" });
			await checkout.open("test-1200");
			await checkout.choose(CARD);
			await expectPlan(page, 12, 1);
		});
	}
});
