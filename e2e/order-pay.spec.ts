import { expect, type Page, test } from "@playwright/test";
import {
	ADMIN_STATE,
	CARDS,
	Checkout,
	COMPLETE_BILLING,
	CUSTOMER_STATE,
	checkoutFields,
	createOrder,
	expectOrderStatus,
	forgetSavedCards,
	type MockOrder,
	mock,
	mockOrder,
	orderMeta,
	orderNotes,
	orderStatus,
	php,
	setGatewaySettings,
	waitForOrder,
} from "./helpers.ts";

const CARD = "pagbank_credit_card";
const DEBIT = "pagbank_debit_card";
const FIELDS = ".pagbank-order-pay-fields";
const ERROR = ".woocommerce-error, .wc-block-components-notice-banner.is-error";
const CPF = COMPLETE_BILLING.cpf;

const without = (...keys: Array<keyof typeof COMPLETE_BILLING>) =>
	Object.fromEntries(
		Object.entries(COMPLETE_BILLING).filter(
			([key]) => !keys.includes(key as keyof typeof COMPLETE_BILLING),
		),
	);

const orderTotal = (id: number) => php(`echo wc_get_order( ${id} )->get_total();`);

/** The amounts and the installments the last 3DS authentication was for. */
async function authentication() {
	const log = await mock<
		Array<{
			path: string;
			request: {
				amount: { value: number };
				paymentMethod: { installments: number };
				customer: { phones: Array<{ country: string; area: string; number: string }> };
				billingAddress: { number: string };
			};
		}>
	>("GET", "log");

	return log.find(({ path }) => path.endsWith("/3ds/authentications"))?.request;
}

const charges = async () =>
	(await mock<MockOrder[]>("GET", "orders")).flatMap((order) => order.charges ?? []);

const field = (page: Page, name: string) => page.locator(`${FIELDS} #billing_${name}`);

async function fillFields(page: Page, values: Record<string, string>) {
	for (const [name, value] of Object.entries(values)) {
		if (name === "state") {
			// SelectWoo may draw another select over it.
			await field(page, name).selectOption(value, { force: true });
		} else {
			await field(page, name).fill(value);
		}
	}
}

/** The order-pay page has the form of the classic checkout. */
const payment = (page: Page) => new Checkout(page, "classic");

/**
 * The page comes back with the error, and the card form only works once its scripts have run.
 *
 * WooCommerce before 11.3 does not select the method of the order again: choose it before paying.
 */
async function expectError(page: Page) {
	await expect(page.locator(ERROR).first()).toBeVisible();
	await page.waitForLoadState();
}

async function payWithCard(page: Page, number: string, gateway: typeof CARD | typeof DEBIT = CARD) {
	const checkout = payment(page);

	await checkout.choose(gateway);
	await checkout.fillCard(gateway, number);
	await checkout.submit();
}

test.beforeEach(async () => {
	await mock("POST", "reset");
});

test.describe("order created by the store", () => {
	test("authenticates the country LinkNacional keeps out of the phone", async ({ page }) => {
		const { id, url } = createOrder({
			billing: { ...COMPLETE_BILLING, phone: "912345678" },
			setup: "$o->update_meta_data( '_billing_phone_country_code', '+351' );",
		});

		await page.goto(url);
		await payWithCard(page, CARDS.frictionless, DEBIT);
		expect(await waitForOrder(page)).toBe(id);
		expect((await authentication())?.customer.phones[0]).toMatchObject({
			country: "351",
			area: "91",
			number: "2345678",
		});
	});

	test("goes from the order screen to the e-mail, and a guest pays it", async ({
		browser,
		page,
	}) => {
		test.setTimeout(90_000);

		const admin = await browser.newContext({ storageState: ADMIN_STATE });
		const screen = await admin.newPage();
		const email = `guest-${Date.now()}@example.com`;

		// The merchant charges an amount that is no product, and only knows the e-mail.
		screen.on("dialog", (dialog) => dialog.accept("80"));
		await screen.goto("/wp-admin/admin.php?page=wc-orders&action=new");
		await screen.locator(".order_data_column a.edit_address").first().click();
		await screen.locator("#_billing_email").fill(email);
		await screen.locator("button.add-line-item").click();
		await screen.locator("button.add-order-fee").click();
		await expect(screen.locator("#order_fee_line_items tr.fee")).toHaveCount(1);
		await expect(screen.locator(".blockUI.blockOverlay")).toHaveCount(0);
		await screen.locator("#order_status").selectOption("wc-pending", { force: true });
		await screen.locator("button.save_order").first().click();
		await screen.waitForURL(/action=edit/);
		await screen.locator("select[name=wc_order_action]").selectOption("send_order_details");

		// WordPress takes the message of the saved order off the URL, so there is no URL to wait for.
		const saved = screen.waitForEvent("load");

		await screen.locator("button.save_order").first().click();
		await saved;

		const link = await screen
			.locator(".wc-order-status a[href*='order-pay']")
			.getAttribute("href");
		const mailpit = `http://localhost:${process.env.MAILPIT_PORT ?? 8025}/api/v1`;
		const { messages } = await (
			await fetch(`${mailpit}/search?query=${encodeURIComponent(`to:${email}`)}`)
		).json();
		const { HTML } = await (await fetch(`${mailpit}/message/${messages[0].ID}`)).json();

		expect(HTML.replaceAll("&#038;", "&").replaceAll("&amp;", "&")).toContain(link);
		await admin.close();

		await page.goto(link as string);
		await payment(page).choose("pagbank_pix");
		await fillFields(page, {
			first_name: "Ana",
			last_name: "Souza",
			document: CPF,
			postcode: "01310100",
			address_1: "Rua Augusta",
			number: "10",
			neighborhood: "Sé",
			city: "São Paulo",
			state: "SP",
		});
		await payment(page).submit();

		const id = await waitForOrder(page);
		const order = await mockOrder(id);

		expect(order.charges?.[0].amount.value).toBe(8_000);
		expect(order.customer).toMatchObject({ name: "Ana Souza", email, tax_id: CPF });
		await expectOrderStatus(id, "on-hold");
		await mock("POST", `orders/${order.id}/paid`);
		// WooCommerce completes an order with nothing to prepare.
		await expectOrderStatus(id, "completed");
	});

	for (const gateway of [
		CARD,
		DEBIT,
		"pagbank_pix",
		"pagbank_boleto",
		"pagbank_pay_with_pagbank",
		"pagbank_checkout",
	]) {
		test(`${gateway} asks for the data the order does not have`, async ({ page }) => {
			const { id, url } = createOrder({ billing: {} });

			await page.goto(url);
			await payment(page).choose(gateway);

			const values: Record<string, string> = {
				first_name: "Ana",
				last_name: "Souza",
				email: "ana@example.com",
				document: CPF,
			};

			// Nothing to ship, so the hosted page takes no address.
			if (gateway !== "pagbank_checkout") {
				Object.assign(values, {
					postcode: "01310-100",
					address_1: "Rua Augusta",
					number: "10",
					neighborhood: "Sé",
					city: "São Paulo",
					state: "SP",
				});
			}

			if (gateway === DEBIT) {
				values.cellphone = "11987654321";
			}

			await expect(page.locator(`${FIELDS} .form-row:visible`)).toHaveCount(
				Object.keys(values).length,
			);
			await fillFields(page, values);

			if (gateway === CARD || gateway === DEBIT) {
				await payment(page).fillCard(gateway, CARDS.frictionless);
			}

			await payment(page).submit();

			if (gateway === "pagbank_checkout") {
				await page.waitForURL(/\/pagamento\?code=CHEC_/);
			} else {
				expect(await waitForOrder(page)).toBe(id);
				expect((await mockOrder(id)).customer).toMatchObject({
					name: "Ana Souza",
					email: "ana@example.com",
					tax_id: CPF,
				});
			}

			if (gateway === DEBIT) {
				expect(await authentication()).toMatchObject({
					amount: { value: 5_000 },
					customer: { phones: [{ number: "987654321" }] },
					billingAddress: { number: "10" },
				});
			}

			expect(orderMeta(id, "_billing_cpf")).toBe("529.982.247-25");
			expect(orderMeta(id, "_billing_persontype")).toBe("1");
		});
	}

	test("asks for nothing when the order is complete, and only for what is missing", async ({
		page,
	}) => {
		const complete = createOrder();

		await page.goto(complete.url);
		await expect(page.locator("#place_order")).toBeVisible();
		await expect(page.locator(FIELDS)).toHaveCount(0);

		// A landline cannot be authenticated, but only the methods with 3DS care.
		const { id, url } = createOrder({
			billing: { ...without("number", "neighborhood"), phone: "1133334444" },
		});

		await page.goto(url);
		await payment(page).choose("pagbank_pix");
		await expect(page.locator(`${FIELDS} .form-row:visible`)).toHaveCount(2);
		await payment(page).choose(DEBIT);
		await expect(field(page, "cellphone")).toBeVisible();
		await payment(page).choose("pagbank_pix");
		await expect(field(page, "cellphone")).toBeHidden();

		// The browser stops an empty field before the form is blocked.
		await payment(page).submit();
		await expect(field(page, "number")).toBeFocused();
		expect(await charges()).toEqual([]);

		await fillFields(page, { number: "S/N", neighborhood: "Sé" });
		await payment(page).submit();
		expect(await waitForOrder(page)).toBe(id);
		expect(orderMeta(id, "_billing_number")).toBe("S/N");
	});

	test("explains a wrong CPF and takes a CNPJ instead", async ({ page }) => {
		const { id, url } = createOrder({ billing: without("cpf") });

		await page.goto(url);
		await payment(page).choose("pagbank_boleto");
		await field(page, "document").fill("11111111111");
		await payment(page).submit();
		await expect(page.locator(ERROR)).toContainText(/CPF/);
		expect(await mock("GET", "orders")).toEqual([]);
		await expect(field(page, "document")).toHaveValue("11111111111");

		await payment(page).choose("pagbank_boleto");
		await field(page, "document").fill("11.222.333/0001-81");
		await payment(page).submit();
		await waitForOrder(page);
		expect((await mockOrder(id)).customer.tax_id).toBe("11222333000181");
	});

	test("asks again for the e-mail PagBank refused", async ({ page }) => {
		const { id, url } = createOrder();

		await mock("POST", "faults", {
			status: 400,
			body: {
				error_messages: [
					{
						code: "40002",
						description: "must be a valid email",
						parameter_name: "customer.email",
					},
				],
			},
		});
		await page.goto(url);
		await payment(page).choose("pagbank_pix");
		await payment(page).submit();
		await expectError(page);
		await expect(field(page, "email")).toHaveValue("ana@example.com");

		await payment(page).choose("pagbank_pix");
		await field(page, "email").fill("souza@example.com");
		await payment(page).submit();
		await waitForOrder(page);
		expect((await mockOrder(id)).customer.email).toBe("souza@example.com");
	});

	for (const [address, setup] of [
		["delivery", "$o->set_shipping_address_1( 'Rua Outra' );"],
		["foreign", "$o->set_billing_country( 'US' );"],
	]) {
		test(`sends the customer to the store when PagBank refuses a ${address} address`, async ({
			page,
		}) => {
			const { url } = createOrder({ setup });

			await mock("POST", "faults", {
				status: 400,
				body: {
					error_messages: [
						{
							code: "40002",
							description: "is invalid",
							parameter_name: "shipping.address.postal_code",
						},
					],
				},
			});
			await page.goto(url);
			await payment(page).choose("pagbank_pix");
			await payment(page).submit();
			await expectError(page);
			await expect(page.locator(ERROR)).toContainText(/Contact the store|com a loja/);
			await payment(page).choose("pagbank_boleto");
			await expect(page.locator(FIELDS)).toHaveCount(0);
		});
	}

	test("sends the customer to the store when the delivery postcode is invalid", async ({
		page,
	}) => {
		const { id, url } = createOrder({
			setup: "$o->set_shipping_address_1( 'Rua Outra' ); $o->set_shipping_postcode( '0131' );",
		});

		await page.goto(url);
		await payment(page).choose("pagbank_pix");
		await expect(page.locator(FIELDS)).toHaveCount(0);
		await payment(page).submit();
		await expectError(page);
		await expect(page.locator(ERROR)).toContainText(/Contact the store|com a loja/);
		await expect(page.locator(FIELDS)).toHaveCount(0);
		expect(php(`echo wc_get_order( ${id} )->get_billing_postcode();`)).toBe("01310-100");
	});

	test("asks for the company when PagBank refuses its name", async ({ page }) => {
		const { id, url } = createOrder({
			billing: { ...without("cpf"), cnpj: "11.222.333/0001-81" },
			setup: "$o->set_billing_company( 'Acme' );",
		});

		await mock("POST", "faults", {
			status: 400,
			body: {
				error_messages: [
					{ code: "40002", description: "is invalid", parameter_name: "customer.name" },
				],
			},
		});
		await page.goto(url);
		await payment(page).choose("pagbank_pix");
		await payment(page).submit();
		await expectError(page);
		await expect(page.locator(`${FIELDS} .form-row:visible`)).toHaveCount(1);
		await expect(field(page, "company")).toHaveValue("Acme");

		// WooCommerce 9.9 goes back to the first method.
		await payment(page).choose("pagbank_pix");
		await field(page, "company").fill("Acme Ltda");
		await payment(page).submit();
		await waitForOrder(page);
		expect((await mockOrder(id)).customer.name).toBe("Acme Ltda");
	});

	test("leaves the answer to PagBank when the theme does not show the fields", async ({
		page,
	}) => {
		const { url } = createOrder({ billing: without("cpf") });

		await page.route(/order-pay-fields/, (route) => route.abort());
		await page.goto(url);
		await payment(page).choose("pagbank_pix");
		await page.locator(FIELDS).evaluate((element) => element.remove());
		await payment(page).submit();
		await expectError(page);
		await expect(page.locator(ERROR)).toContainText(
			/PagBank did not accept the CPF|PagBank não aceitou o CPF/,
		);
	});

	test("takes the fields of a guest who confirmed the e-mail", async ({ page }) => {
		const { id, url } = createOrder({
			billing: without("cpf"),
			setup: "$o->set_date_created( time() - DAY_IN_SECONDS );",
		});

		await page.goto(url);
		await expect(page.locator(FIELDS)).toHaveCount(0);
		await page.locator(".woocommerce-verify-email #email").fill(COMPLETE_BILLING.email);
		await page.locator(".woocommerce-verify-email button[type=submit]").click();
		await payment(page).choose("pagbank_pix");
		await field(page, "document").fill(CPF);
		await payment(page).submit();
		await page.waitForURL(/order-received/);
		expect((await mockOrder(id)).customer.tax_id).toBe(CPF);
	});

	test("does not ask a guest to confirm the e-mail typed on the page", async ({ page }) => {
		// WooCommerce only asks after ten minutes.
		const { id, url } = createOrder({
			billing: without("email"),
			setup: "$o->set_date_created( time() - DAY_IN_SECONDS );",
		});

		await page.goto(url);
		await payment(page).choose(CARD);
		await field(page, "email").fill("ana@example.com");
		await payment(page).fillCard(CARD, CARDS.declined);
		await payment(page).submit();
		await expectError(page);
		await payWithCard(page, CARDS.approved);
		expect(await waitForOrder(page)).toBe(id);
		await expect(
			page
				.locator(".woocommerce-order-overview, .wc-block-order-confirmation-summary")
				.first(),
		).toBeVisible();
	});

	test("charges fees, discounts, shipping and items without a product", async ({ page }) => {
		const { id, url } = createOrder({
			setup: `
				$i = new WC_Order_Item_Product(); $i->set_name( 'Sob medida' ); $i->set_quantity( 2 ); $i->set_subtotal( 30 ); $i->set_total( 20 ); $o->add_item( $i );
				foreach ( array( 'Embalagem' => 7.77, 'Desconto' => -5 ) as $n => $v ) { $f = new WC_Order_Item_Fee(); $f->set_name( $n ); $f->set_tax_status( 'none' ); $f->set_total( $v ); $o->add_item( $f ); }
				$s = new WC_Order_Item_Shipping(); $s->set_total( 15.5 ); $o->add_item( $s );
			`,
		});

		await page.goto(url);
		await payWithCard(page, CARDS.approved);
		await waitForOrder(page);
		expect((await mockOrder(id)).charges?.[0].amount.value).toBe(8_827);
		await expectOrderStatus(id, "processing");
	});

	test.describe("card declined in another tab, with 3DS required", () => {
		test.beforeAll(() => {
			setGatewaySettings(CARD, {
				threeds_enabled: "yes",
				threeds_allow_unauthenticated: "no",
			});
		});

		test.afterAll(() => {
			setGatewaySettings(CARD, { threeds_enabled: "no" });
		});

		for (const method of ["PIX", "CREDIT_CARD"]) {
			test(`then paid with ${method} on the hosted page`, async ({ page }) => {
				const { id, url } = createOrder();

				await page.goto(url);
				await payment(page).choose("pagbank_checkout");
				await payment(page).submit();
				await page.waitForURL(/\/pagamento\?code=CHEC_/);

				const tab = await page.context().newPage();

				await mock("POST", "faults/card-no-funds");
				await tab.goto(url);
				await payWithCard(tab, CARDS.frictionless);
				await expectError(tab);
				expect(orderMeta(id, "_pagbank_threeds_required")).toBe("yes");

				await page.locator("select[name=method]").selectOption(method);
				await page.getByRole("button", { name: "Pay", exact: true }).click();

				if (method === "PIX") {
					await expectOrderStatus(id, "processing");
					return;
				}

				await expect
					.poll(() => orderNotes(id), { timeout: 20_000 })
					.toMatch(/without 3DS authentication|sem autenticação 3DS/);
				expect(
					php(`echo wc_get_order( ${id} )->get_date_paid() ? "paid" : "unpaid";`),
				).toBe("unpaid");
			});
		}
	});

	test("follows who can use each method", async ({ browser, page }) => {
		const { url } = createOrder();
		const pix = "#payment_method_pagbank_pix";

		setGatewaySettings("pagbank_pix", { access: "admins" });

		try {
			await page.goto(url);
			await expect(page.locator(`#payment_method_${CARD}`)).toBeAttached();
			await expect(page.locator(pix)).toHaveCount(0);

			const admin = await browser.newContext({ storageState: ADMIN_STATE });
			const adminPage = await admin.newPage();

			await adminPage.goto(url);
			await expect(adminPage.locator(pix)).toBeAttached();
			await admin.close();
		} finally {
			setGatewaySettings("pagbank_pix", { access: "everyone" });
		}
	});
});

test.describe("order of a customer", () => {
	test.use({ storageState: CUSTOMER_STATE });

	test.afterAll(() => {
		forgetSavedCards();
	});

	test("suggests the data saved in the account", async ({ page }) => {
		const { id, url } = createOrder({ billing: {}, customer: true });
		const [cpf, number] = php(
			"$c = new WC_Customer( get_user_by( 'login', 'customer' )->ID ); echo $c->get_meta( 'billing_cpf' ), ' ', $c->get_meta( 'billing_number' );",
		).split(" ");

		await page.goto(url);
		await payment(page).choose("pagbank_boleto");
		await expect(field(page, "document")).toHaveValue(cpf);
		await expect(field(page, "number")).toHaveValue(number);
		await payment(page).submit();
		expect(await waitForOrder(page)).toBe(id);
		expect((await mockOrder(id)).customer.tax_id).toBe(cpf.replace(/\D/g, ""));

		// The number of the account belongs to another street.
		const other = createOrder({ billing: without("number"), customer: true });

		await page.goto(other.url);
		await payment(page).choose("pagbank_boleto");
		await expect(field(page, "number")).toHaveValue("");
	});

	test("installments and 3DS follow the order, not the cart, for new and saved cards", async ({
		page,
	}) => {
		test.setTimeout(90_000);
		setGatewaySettings(CARD, {
			installments_enabled: "yes",
			maximum_installments: "12",
			transfer_of_interest_enabled: "yes",
			maximum_installments_interest_free: "3",
			threeds_enabled: "yes",
		});

		const installments = page.locator(`#${CARD}-installments`);
		// Each installment plan is authenticated and charged with its interest.
		const expectCharge = async (id: number, times: number) => {
			const [charge] = (await mockOrder(id)).charges ?? [];
			const total = Math.round(Number(orderTotal(id)) * 100);

			expect(charge.payment_method.installments).toBe(times);
			expect(charge.amount.value).toBe(total);
			expect(total).toBeGreaterThan(5_000);
			expect(total).toBeLessThan(7_000);
			expect(await authentication()).toMatchObject({
				amount: { value: total },
				paymentMethod: { installments: times },
			});
			await expectOrderStatus(id, "processing");
		};

		try {
			await new Checkout(page, "classic").open("test-1200");

			const first = createOrder({ customer: true });

			await page.goto(first.url);
			await payment(page).choose(CARD);
			await payment(page).fillCard(CARD, CARDS.frictionless);
			await installments.selectOption("5");
			await page.locator(`#wc-${CARD}-new-payment-method`).check();
			await payment(page).submit();
			expect(await waitForOrder(page)).toBe(first.id);
			await expectCharge(first.id, 5);

			const second = createOrder({ customer: true });

			await page.goto(second.url);
			await payment(page).choose(CARD);
			await expect(
				page.locator(`input[name="wc-${CARD}-payment-token"]:not([value="new"])`),
			).toBeChecked();
			await installments.selectOption("6");
			await payment(page).submit();
			expect(await waitForOrder(page)).toBe(second.id);
			await expectCharge(second.id, 6);

			// Paying an order leaves the cart alone.
			await page.goto("/cart/");
			await expect(page.getByText(/1[.,]200[.,]00/).first()).toBeVisible();
		} finally {
			setGatewaySettings(CARD, {
				installments_enabled: "no",
				transfer_of_interest_enabled: "no",
				threeds_enabled: "no",
			});
		}
	});
});

test.describe("another try after a failure", () => {
	test.use({ storageState: CUSTOMER_STATE });

	test.beforeAll(() => {
		forgetSavedCards();
	});

	test("declined at the checkout, then declined and paid from My Account", async ({ page }) => {
		setGatewaySettings(CARD, { installments_enabled: "yes", maximum_installments: "12" });

		try {
			const checkout = new Checkout(page, "classic");

			await checkout.open("test-150");
			await checkout.choose(CARD);
			await checkout.fillCard(CARD, CARDS.declined);
			await checkout.submit();
			await expect(checkout.error.first()).toBeVisible();

			await page.goto("/my-account/orders/");
			await page.locator("a.pay").first().click();
			await expect(page.locator(FIELDS)).toHaveCount(0);
			await payment(page).choose(CARD);
			await payment(page).fillCard(CARD, CARDS.declined);
			await page.locator(`#${CARD}-installments`).selectOption("4");
			await payment(page).submit();
			await expectError(page);
			await expect(page.locator(`#payment_method_${CARD}`)).toBeChecked();
			await expect(page.locator(`#${CARD}-encrypted-card`)).toHaveValue("");

			await payment(page).fillCard(CARD, CARDS.approved);
			await page.locator(`#${CARD}-installments`).selectOption("2");
			await payment(page).submit();

			const id = await waitForOrder(page);

			await expectOrderStatus(id, "processing");
			expect(
				(await charges()).map(({ status, payment_method }) => [
					status,
					payment_method.installments,
				]),
			).toEqual([
				["PAID", 2],
				["DECLINED", 4],
				["DECLINED", 1],
			]);
			expect(orderMeta(id, "_pagbank_charge_id")).toBe((await mockOrder(id)).charges?.[0].id);
		} finally {
			setGatewaySettings(CARD, { installments_enabled: "no" });
		}
	});

	test("3DS refused by the bank and by the card, then accepted", async ({ page }) => {
		setGatewaySettings(CARD, { threeds_enabled: "yes", threeds_allow_unauthenticated: "no" });

		try {
			const { id, url } = createOrder({ customer: true });

			page.on("dialog", (dialog) => dialog.accept());
			await page.goto(url);
			await payWithCard(page, CARDS.notAuthenticated);
			await expectError(page);
			await expectOrderStatus(id, "failed");
			await expect(page.locator(`#${CARD}-threeds-id`)).toHaveValue("");

			// Stopped in the browser, so the same form goes on.
			await payWithCard(page, CARDS.approved);
			await expect(page.locator(ERROR)).toContainText(
				/cannot be authenticated|não pode ser autenticado/,
			);
			await payWithCard(page, CARDS.challenge);
			expect(await waitForOrder(page)).toBe(id);
			await expectOrderStatus(id, "processing");
			expect((await charges()).map(({ status }) => status)).toEqual(["PAID", "CANCELED"]);
		} finally {
			setGatewaySettings(CARD, { threeds_enabled: "no" });
		}
	});

	for (const gateway of ["pagbank_pay_with_pagbank", "pagbank_checkout"]) {
		test(`3DS refused, then paid with ${gateway}`, async ({ page }) => {
			setGatewaySettings(CARD, {
				threeds_enabled: "yes",
				threeds_allow_unauthenticated: "no",
			});

			try {
				const { id, url } = createOrder({ customer: true });

				await page.goto(url);
				await payWithCard(page, CARDS.notAuthenticated);
				await expectError(page);
				await expectOrderStatus(id, "failed");

				await payment(page).choose(gateway);
				await payment(page).submit();

				if (gateway === "pagbank_checkout") {
					await page.waitForURL(/\/pagamento\?code=CHEC_/);
					await page.getByRole("button", { name: "Pay", exact: true }).click();
					expect(await waitForOrder(page)).toBe(id);
				} else {
					expect(await waitForOrder(page)).toBe(id);
					await mock("POST", `orders/${(await mockOrder(id)).id}/paid`);
				}

				await expectOrderStatus(id, "processing");
				expect(php(`echo wc_get_order( ${id} )->get_payment_method();`)).toBe(gateway);
				expect((await charges()).map(({ status }) => status).sort()).toEqual([
					"CANCELED",
					"PAID",
				]);
			} finally {
				setGatewaySettings(CARD, { threeds_enabled: "no" });
			}
		});
	}

	test("submitted before the scripts of the page load", async ({ page }) => {
		const { id, url } = createOrder({ customer: true });
		const script = /\/legacy\/checkout-credit-card/;

		// Never answered, as on a very slow connection.
		await page.route(script, () => {});
		await page.goto(url, { waitUntil: "commit" });
		await page.locator(`#payment_method_${CARD}`).check();
		await page.locator(`#${CARD}-card-holder`).fill("Ana Souza", { force: true });
		await page.locator("#place_order").click({ noWaitAfter: true });
		await expect(page.locator(ERROR)).toContainText(/finish loading|terminar de carregar/);
		expect(await charges()).toEqual([]);

		await page.unroute(script);
		await page.goto(url);
		await payWithCard(page, CARDS.approved);
		expect(await waitForOrder(page)).toBe(id);
	});

	test("PagBank is down, then Pix pays after the card", async ({ page }) => {
		const { id, url } = createOrder({ customer: true });

		await mock("POST", "faults/server-error");
		await page.goto(url);
		await payWithCard(page, CARDS.approved);
		await expectError(page);
		await expect(page.locator(ERROR)).not.toContainText(/50000|Internal server error/);
		expect(orderStatus(id)).toBe("pending");

		await payment(page).choose("pagbank_pix");
		await payment(page).submit();
		await waitForOrder(page);
		await mock("POST", `orders/${(await mockOrder(id)).id}/paid`);
		await expectOrderStatus(id, "processing");
	});

	test("review declined later, then paid from My Account, moving the stock once", async ({
		page,
	}) => {
		const stock = () =>
			Number(
				php(
					"echo wc_get_product( wc_get_product_id_by_sku( 'test-50' ) )->get_stock_quantity();",
				),
			);
		const manageStock = (on: boolean) =>
			php(
				`$p = wc_get_product( wc_get_product_id_by_sku( 'test-50' ) ); $p->set_manage_stock( ${on} ); $p->set_stock_quantity( ${on ? 5 : "null"} ); $p->save();`,
			);

		manageStock(true);

		try {
			const { id, url } = createOrder({ customer: true });

			await mock("POST", "faults/card-in-review");
			await page.goto(url);
			await payWithCard(page, CARDS.approved);
			await waitForOrder(page);
			await expectOrderStatus(id, "on-hold");

			const { id: refused } = await mockOrder(id);

			await mock("POST", `orders/${refused}/declined`);
			await expectOrderStatus(id, "failed");

			await page.goto("/my-account/orders/");
			await page.locator(`a.pay[href*="/order-pay/${id}/"]`).click();
			await payWithCard(page, CARDS.approved);
			expect(await waitForOrder(page)).toBe(id);
			await expectOrderStatus(id, "processing");
			expect(stock()).toBe(4);

			// The refused charge has nothing more to say about a paid order.
			await mock("POST", `orders/${refused}/webhook`);
			expect(orderStatus(id)).toBe("processing");
		} finally {
			manageStock(false);
		}
	});
});

for (const [name, plugin, mask] of [
	["linknacional", "linknacional", "no"],
	["linknacional and its phone mask", "linknacional", "yes"],
	["brazilian-market", "brazilian-market", "no"],
]) {
	test.describe(`with ${name} active`, () => {
		test.beforeAll(() => {
			test.setTimeout(120_000);
			checkoutFields(plugin);
			// The mask refuses a dash or a slash in every `tel` input of the page.
			php(`update_option( 'woo_better_calc_apply_phone_mask', '${mask}' );`);
		});

		test.afterAll(() => {
			test.setTimeout(120_000);
			checkoutFields("off");
		});

		test("asks for each field once, keeps them, and goes on after a refused challenge", async ({
			page,
		}) => {
			test.setTimeout(90_000);

			const { id, url } = createOrder({ billing: {} });
			const values: Record<string, string> = {
				first_name: "Ana",
				last_name: "Souza",
				email: "ana@example.com",
				document: CPF,
				cellphone: "11987654321",
				postcode: "01310-100",
				address_1: "Rua Augusta",
				number: "10",
				neighborhood: "Sé",
				city: "São Paulo",
				state: "SP",
			};
			let accept = false;

			page.on("dialog", (dialog) => (accept ? dialog.accept() : dialog.dismiss()));
			await page.goto(url);
			await payment(page).choose(DEBIT);
			await expect(
				page.locator(
					'form#order_review :is(input, select):is([name^="billing"], [name^="woo_better"]):visible',
				),
			).toHaveCount(Object.keys(values).length);
			await fillFields(page, values);
			await payment(page).fillCard(DEBIT, CARDS.challenge);
			await payment(page).submit();
			await expect(page.locator(ERROR).first()).toBeVisible();
			await page.waitForLoadState();
			expect((await charges()).filter(({ status }) => status === "PAID")).toEqual([]);

			accept = true;
			await payWithCard(page, CARDS.challenge, DEBIT);
			expect(await waitForOrder(page)).toBe(id);
			await expectOrderStatus(id, "processing");
			expect((await mockOrder(id)).customer.tax_id).toBe(CPF);
			expect(orderMeta(id, "_billing_cpf")).toBe("529.982.247-25");
			expect(orderMeta(id, "_billing_number")).toBe("10");
			expect(orderMeta(id, "_billing_neighborhood")).toBe("Sé");
			expect(orderMeta(id, "_billing_cellphone").replace(/\D/g, "")).toContain("11987654321");
		});
	});
}
