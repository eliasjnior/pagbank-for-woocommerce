import { expect, type Page, test } from "@playwright/test";
import {
	CARDS,
	Checkout,
	CUSTOMER_STATE,
	expectOrderStatus,
	forgetSavedCards,
	mock,
	mockOrder,
	php,
	setGatewaySettings,
	waitForOrder,
} from "./helpers.ts";

const FAKE_GATEWAY = "fake_async";
const CARD = "pagbank_credit_card";

test.use({ storageState: CUSTOMER_STATE });

test.beforeEach(async () => {
	forgetSavedCards();
	await mock("POST", "reset");
});

test.afterAll(() => {
	forgetSavedCards();
});

function createOrder() {
	const [id, url] = php(`
		$c = new WC_Customer( get_user_by( 'login', 'customer' )->ID );
		$o = wc_create_order( array( 'customer_id' => $c->get_id() ) );
		$o->add_product( wc_get_product( wc_get_product_id_by_sku( 'test-50' ) ) );
		$o->set_address( $c->get_billing(), 'billing' );
		foreach ( array( 'number' => '100', 'neighborhood' => 'Centro', 'cpf' => '52998224725', 'persontype' => '1', 'cellphone' => '(11) 91234-5678' ) as $k => $v ) {
			$o->update_meta_data( "_billing_$k", $v );
		}
		$o->calculate_totals();
		$o->save();
		echo $o->get_id(), ' ', $o->get_checkout_payment_url();
	`).split(" ");

	return { id: Number(id), url };
}

const PAGES = [
	{
		name: "order-pay page",
		form: "form#order_review",
		open: async (page: Page) => {
			const { id, url } = createOrder();

			await page.goto(url);

			return id;
		},
		expectPaid: async (page: Page, id: number) => {
			expect(await waitForOrder(page)).toBe(id);
			expect((await mockOrder(id)).charges?.[0].status).toBe("PAID");
			await expectOrderStatus(id, "processing");
		},
	},
	{
		name: "add payment method page",
		form: "form#add_payment_method",
		open: async (page: Page) => {
			// WooCommerce takes one card every 20 seconds.
			php(
				`WC_Rate_Limiter::set_rate_limit( 'add_payment_method_' . get_user_by( 'login', 'customer' )->ID, -1 );`,
			);
			await page.goto("/my-account/add-payment-method/");

			return 0;
		},
		expectPaid: async (page: Page) => {
			await page.waitForURL(/payment-methods/);
			await expect(page.locator(".woocommerce-error, .is-error")).toHaveCount(0);
			expect(
				php(
					`echo count( WC_Payment_Tokens::get_customer_tokens( get_user_by( 'login', 'customer' )->ID, '${CARD}' ) );`,
				),
			).toBe("1");
		},
	},
];

/**
 * Holds the form while it waits for something, as gateways and captchas do, and then submits it
 * again. With a method, it only acts when that one is chosen, adding it to the page. Its handler
 * runs after ours unless it `runsFirst`.
 */
const holdForm = (
	page: Page,
	selector: string,
	{ method = "", runsFirst = false }: { method?: string; runsFirst?: boolean } = {},
) =>
	page.evaluate(
		({ selector, method, runsFirst }) => {
			const $ = (window as unknown as { jQuery: JQueryStatic }).jQuery;
			const $form = $(selector);
			const $token = $('<input type="hidden" name="fake_token">').appendTo($form);

			$("#place_order").attr({ name: "fake_button", value: "clicked" });

			if (method) {
				$form
					.find("ul.payment_methods, ul.woocommerce-PaymentMethods")
					.first()
					.append(
						`<li><input type="radio" name="payment_method" id="payment_method_${method}" value="${method}"><label for="payment_method_${method}">Fake</label></li>`,
					);
			}

			let isWaiting = false;

			const hold = () => {
				if ($token.val() || (method && !$(`#payment_method_${method}`).is(":checked"))) {
					return true;
				}

				if (isWaiting) {
					return false;
				}

				isWaiting = true;
				setTimeout(() => {
					$token.val("fake-token");
					$("#place_order").trigger("click");
				}, 300);

				return false;
			};

			if (runsFirst) {
				$form[0].addEventListener(
					"submit",
					(event) => {
						if (!hold()) {
							event.preventDefault();
						}
					},
					true,
				);
			} else {
				$form.on("submit", hold);
			}
		},
		{ selector, method, runsFirst },
	);

/** The first request the form makes. */
const nextPost = async (page: Page) =>
	new URLSearchParams(
		(
			await page.waitForRequest(
				(request) => request.method() === "POST" && request.isNavigationRequest(),
			)
		).postData() ?? "",
	);

for (const { name, form, open, expectPaid } of PAGES) {
	test(`${name}: another gateway sends the token it waited for`, async ({ page }) => {
		await open(page);
		await holdForm(page, form, { method: FAKE_GATEWAY });
		await page.locator(`#payment_method_${FAKE_GATEWAY}`).check();

		const post = nextPost(page);

		await page.locator("#place_order").click();

		expect(Object.fromEntries(await post)).toMatchObject({
			payment_method: FAKE_GATEWAY,
			fake_token: "fake-token",
			fake_button: "clicked",
		});
	});

	for (const order of ["before", "after"]) {
		test(`${name}: our card waits for a script that holds the form ${order} us`, async ({
			page,
		}) => {
			const checkout = new Checkout(page, "classic");
			const id = await open(page);

			await holdForm(page, form, { runsFirst: order === "before" });
			await checkout.choose(CARD);
			await checkout.fillCard(CARD, CARDS.approved);

			const post = nextPost(page);

			await page.locator("#place_order").click();

			expect(Object.fromEntries(await post)).toMatchObject({
				payment_method: CARD,
				fake_token: "fake-token",
				fake_button: "clicked",
			});
			await expectPaid(page, id);
		});
	}

	test(`${name}: our card pays after an error of its own`, async ({ page }) => {
		const checkout = new Checkout(page, "classic");
		const id = await open(page);

		await checkout.choose(CARD);
		await checkout.fillCard(CARD, "4111");
		await checkout.submit();
		await expect(checkout.error.first()).toBeVisible();
		await expect(page.locator(".blockUI.blockOverlay")).toHaveCount(0);

		await checkout.fillCard(CARD, CARDS.approved);
		await checkout.submit();
		await expectPaid(page, id);
	});
}

test("order-pay page: 3DS runs once for the same data while a script holds the form", async ({
	page,
}) => {
	setGatewaySettings(CARD, {
		threeds_enabled: "yes",
		installments_enabled: "yes",
		maximum_installments: "12",
	});

	try {
		const checkout = new Checkout(page, "classic");
		const { id, url } = createOrder();
		const place = page.locator("#place_order");
		const holder = page.locator(`#${CARD}-card-holder`);
		const authenticated = page.locator(`#${CARD}-threeds-id`);
		const authentications = async () =>
			(await mock<Array<{ path: string }>>("GET", "log")).filter(({ path }) =>
				path.endsWith("/3ds/authentications"),
			).length;
		const heldSubmits = () =>
			page.evaluate(() => (window as unknown as { heldSubmits: number }).heldSubmits);

		await page.goto(url);
		// Runs after our handler, like a captcha the customer has not solved yet.
		await page.evaluate(() => {
			const state = window as unknown as { heldSubmits: number; release: boolean };

			state.heldSubmits = 0;
			document.querySelector("form#order_review")?.addEventListener("submit", (event) => {
				if (!event.defaultPrevented && !state.release) {
					event.preventDefault();
					state.heldSubmits++;
				}
			});
		});
		await checkout.choose(CARD);
		await checkout.fillCard(CARD, CARDS.frictionless);

		const submitHeld = async () => {
			const before = await heldSubmits();

			// WooCommerce's overlay covers the button of a held form.
			await place.dispatchEvent("click");
			await expect.poll(heldSubmits, { timeout: 20_000 }).toBe(before + 1);
		};

		await submitHeld();
		expect(await authentications()).toBe(1);

		const first = await authenticated.inputValue();

		await submitHeld();
		await expect(authenticated).toHaveValue(first);
		expect(await authentications()).toBe(1);

		await holder.evaluate((input: HTMLInputElement) => {
			input.value = "Outra Pessoa";
		});
		await submitHeld();
		await expect(authenticated).not.toHaveValue(first);
		expect(await authentications()).toBe(2);

		await page.locator(`#${CARD}-installments`).evaluate((select: HTMLSelectElement) => {
			select.value = "3";
		});
		await submitHeld();
		expect(await authentications()).toBe(3);

		await page.evaluate(() => {
			(window as unknown as { release: boolean }).release = true;
		});

		// The server answers without a new page, which keeps the form of a payment that was sent.
		const isPayment = (target: URL) => target.pathname.includes("/order-pay/");

		await page.route(isPayment, (route) => route.fulfill({ status: 204 }));

		const sent = page.waitForRequest((request) => request.isNavigationRequest());

		await place.dispatchEvent("click");
		await sent;
		expect(await authentications()).toBe(3);
		await page.unroute(isPayment);

		await place.dispatchEvent("click");
		expect(await waitForOrder(page)).toBe(id);
		expect(await authentications()).toBe(4);
		expect((await mockOrder(id)).charges?.[0].payment_method.installments).toBe(3);
		await expectOrderStatus(id, "processing");
	} finally {
		setGatewaySettings(CARD, { threeds_enabled: "no", installments_enabled: "no" });
	}
});
