import { expect, type Page, test } from "@playwright/test";
import {
	ADMIN_STATE,
	billingField,
	CARDS,
	Checkout,
	type CheckoutKind,
	COMPANY_STATE,
	CUSTOMER_STATE,
	checkoutFields,
	editAddress,
	expectProviders,
	mock,
	mockOrder,
	orderMeta,
	php,
	restoreProfiles,
	saveProfiles,
	setCheckoutFields,
	setGatewaySettings,
	waitForOrder,
} from "./helpers.ts";

// None of these is in the seeded profiles, so finding them at PagBank proves they were read from
// the fields on the page and not from what the customer had saved.
const TYPED = { number: "2077", neighborhood: "Vila Teste" };
const CPF = { typed: "111.444.777-35", sent: "11144477735" };
const CNPJ = { typed: "11.444.777/0001-61", sent: "11444777000161" };

const EXTRA_GROUPS = ["ie", "im", "rg", "birthdate", "gender"];
const EXTRAS: Record<string, string> = { ie: "99999993", im: "12345", rg: "123456789" };

/** Each optional field is on the page once, whoever shows it, or not at all. */
async function expectExtras(page: Page, visible: string[]) {
	for (const role of ["ie-indicator", ...EXTRA_GROUPS]) {
		await expect(billingField(page, role), role).toHaveCount(visible.includes(role) ? 1 : 0);
	}
}

/** Fills in the optional fields of another plugin, some of which it requires. */
async function fillExtras(page: Page, roles: string[]) {
	for (const role of roles) {
		const field = billingField(page, role);

		if (role === "gender") {
			await field.selectOption({ index: 1 });
		} else if (role === "birthdate") {
			const isDate = (await field.getAttribute("type")) === "date";

			await field.fill(isDate ? "2000-02-29" : "29/02/2000");
		} else {
			await field.fill(EXTRAS[role]);
		}
	}
}

/** LinkNacional waits for a pause in the typing before it hands its fields to WooCommerce. */
async function linkNacionalSync(page: Page, values: string[]) {
	await expect
		.poll(() =>
			page.evaluate(() =>
				JSON.stringify(
					// biome-ignore lint/suspicious/noExplicitAny: WordPress's global has no types here.
					(window as any).wp.data.select("wc/store/checkout").getExtensionData(),
				),
			),
		)
		.toMatch(new RegExp(values.map((value) => `(?=.*"${value}")`).join("")));
	await expect(page.locator(".wc-block-components-checkout-place-order-button")).toBeEnabled();
}

async function payBoleto(page: Page, checkout: Checkout) {
	await checkout.choose("pagbank_boleto");
	await checkout.submit();

	const id = await waitForOrder(page);
	const order = await mockOrder(id);
	const { boleto } = (order.charges ?? [])[0].payment_method as {
		boleto: { holder: { tax_id: string; address: { number: string; locality: string } } };
	};

	return { id, customer: order.customer, holder: boleto.holder };
}

interface Authentication {
	customer?: { phones?: Array<{ country: string; area: string; number: string }> };
	billingAddress?: { number?: string };
}

/** Pays with 3DS and returns what the browser authenticated. */
async function authentication(
	page: Page,
	checkout: Checkout,
	gateway: "pagbank_credit_card" | "pagbank_debit_card",
) {
	await checkout.choose(gateway);
	await checkout.fillCard(gateway, CARDS.frictionless);
	await checkout.submit();
	await waitForOrder(page);

	const log = await mock<Array<{ path: string; request: Authentication }>>("GET", "log");

	return log.find(({ path }) => path.endsWith("/3ds/authentications"))?.request;
}

async function authenticatedNumber(...payment: Parameters<typeof authentication>) {
	return (await authentication(...payment))?.billingAddress?.number;
}

async function authenticatedPhone(...payment: Parameters<typeof authentication>) {
	const { country, area, number } =
		(await authentication(...payment))?.customer?.phones?.[0] ?? {};

	return `+${country} ${area} ${number}`;
}

let profiles = "";

test.beforeAll(() => {
	profiles = saveProfiles();
});

test.beforeEach(async () => {
	await mock("POST", "reset");
	// Ours are on too: only the resolution keeps them from showing up twice.
	setCheckoutFields({
		groups: Object.fromEntries(
			EXTRA_GROUPS.map((group) => [group, { enabled: true, required: false }]),
		),
	});
});

test.afterEach(() => {
	setCheckoutFields();
	restoreProfiles(profiles);
});

test.afterAll(() => {
	test.setTimeout(120_000);
	checkoutFields("off");
});

test.describe("LinkNacional", () => {
	test.beforeAll(() => {
		test.setTimeout(120_000);
		checkoutFields("linknacional");
	});

	test.afterAll(() => {
		test.setTimeout(120_000);
		checkoutFields("off");
		// It can lose the state to restore when a request arrives while its phone mode changes.
		php(`update_option( 'woocommerce_checkout_phone_field', 'optional' );`);
	});

	for (const [person, state, document, registrations] of [
		["individual", CUSTOMER_STATE, CPF, ["rg"]],
		["company", COMPANY_STATE, CNPJ, ["ie", "im"]],
	] as const) {
		test.describe(person, () => {
			test.use({ storageState: state });

			for (const kind of ["blocks", "classic"] as CheckoutKind[]) {
				test(`${kind} checkout uses its fields and sends them to PagBank`, async ({
					page,
				}) => {
					const checkout = new Checkout(page, kind);

					await checkout.open("test-50");
					await editAddress(page, kind);

					// One field for both documents; ours would be a CPF and a CNPJ next to it.
					await expect(page.locator("#billing_document")).toBeVisible();
					await expect(billingField(page, "number")).toHaveCount(1);
					await expect(billingField(page, "neighborhood")).toHaveCount(1);

					for (const role of ["persontype", "cpf", "cnpj", "cellphone"]) {
						await expect(billingField(page, role)).toHaveCount(0);
					}

					await page.locator("#billing_document").fill(document.typed);
					await expectExtras(page, [...registrations, "birthdate", "gender"]);
					await fillExtras(page, [...registrations, "birthdate", "gender"]);
					await billingField(page, "number").fill(TYPED.number);
					await billingField(page, "neighborhood").fill(TYPED.neighborhood);
					await billingField(page, "neighborhood").blur();

					if (kind === "blocks") {
						await linkNacionalSync(page, [
							document.typed,
							TYPED.number,
							TYPED.neighborhood,
						]);
					}

					const { id, customer, holder } = await payBoleto(page, checkout);

					expect(customer.tax_id).toBe(document.sent);
					expect(holder.tax_id).toBe(document.sent);
					expect(holder.address.number).toBe(TYPED.number);
					expect(holder.address.locality).toBe(TYPED.neighborhood);

					for (const role of registrations) {
						expect(orderMeta(id, `_billing_${role}`)).toBe(EXTRAS[role]);
					}
				});
			}
		});
	}

	test.describe("3D Secure on the Blocks checkout", () => {
		test.use({ storageState: CUSTOMER_STATE });

		test.beforeAll(() => {
			setGatewaySettings("pagbank_credit_card", { threeds_enabled: "yes" });
		});

		test.afterAll(() => {
			setGatewaySettings("pagbank_credit_card", { threeds_enabled: "no" });
		});

		// 3DS needs a cellphone, and the one of the seeded profile is in a field of ours.
		test.beforeEach(() => {
			php(
				`foreach ( array( 'billing_phone', 'shipping_phone' ) as $key ) { update_user_meta( get_user_by( 'login', 'customer' )->ID, $key, '(11) 99876-5432' ); }`,
			);
		});

		async function fillBuyer(page: Page) {
			await page.locator("#billing_document").fill(CPF.typed);
			await fillExtras(page, ["rg", "birthdate", "gender"]);
		}

		for (const gateway of ["pagbank_credit_card", "pagbank_debit_card"] as const) {
			test(`${gateway} authenticates the number typed in its field`, async ({ page }) => {
				const checkout = new Checkout(page, "blocks");

				await checkout.open("test-50");
				await editAddress(page, "blocks");
				await fillBuyer(page);
				await page.locator("#billing-number").fill(TYPED.number);
				await linkNacionalSync(page, [CPF.typed, TYPED.number]);

				expect(await authenticatedNumber(page, checkout, gateway)).toBe(TYPED.number);
			});
		}

		test("authenticates S/N when its checkbox is on", async ({ page }) => {
			const checkout = new Checkout(page, "blocks");

			await checkout.open("test-50");
			await editAddress(page, "blocks");
			await fillBuyer(page);
			await page.locator("#wc-billing-better-checkbox").check();
			await linkNacionalSync(page, [CPF.typed, "S/N"]);

			expect(await authenticatedNumber(page, checkout, "pagbank_debit_card")).toBe("S/N");
		});

		test("authenticates the shipping number when it is also the billing one", async ({
			page,
		}) => {
			const checkout = new Checkout(page, "blocks");

			await checkout.open("woo-beanie");
			await page.locator(".wc-block-checkout__use-address-for-billing input").check();
			// Without the billing form, LinkNacional moves its fields to the shipping one.
			await expect(page.locator("#shipping #billing_document")).toBeVisible();
			await expect(page.locator("#billing-number")).toHaveCount(0);
			await fillBuyer(page);
			await page.locator("#shipping-number").fill(TYPED.number);
			await linkNacionalSync(page, [CPF.typed, TYPED.number]);

			expect(await authenticatedNumber(page, checkout, "pagbank_debit_card")).toBe(
				TYPED.number,
			);
		});

		test("authenticates the billing number when the shipping one is another", async ({
			page,
		}) => {
			const checkout = new Checkout(page, "blocks");

			await checkout.open("woo-beanie");
			await page.locator(".wc-block-checkout__use-address-for-billing input").uncheck();
			await expect(page.locator("#billing-number")).toBeVisible();
			await fillBuyer(page);
			await page.locator("#shipping-number").fill("3099");
			await page.locator("#billing-number").fill(TYPED.number);
			await linkNacionalSync(page, [CPF.typed, "3099", TYPED.number]);

			expect(await authenticatedNumber(page, checkout, "pagbank_debit_card")).toBe(
				TYPED.number,
			);
		});

		test.describe("phone", () => {
			// The ones scripts/checkout-fields.sh sets, so the other specs find them again.
			const PHONE_DEFAULTS = {
				phone_mode: "phone_and_cellphone",
				enable_cellphone_field: "no",
				contact_field_position: "no",
				show_phone_country_code: "no",
				apply_phone_mask: "no",
				enable_cellphone_shim: "no",
			};
			const setPhoneFields = (options: Partial<typeof PHONE_DEFAULTS> = {}) =>
				php(
					`foreach ( json_decode( '${JSON.stringify({ ...PHONE_DEFAULTS, ...options })}', true ) as $key => $value ) { update_option( "woo_better_calc_$key", $value ); }`,
				);

			// A landline: the payment only goes through with the cellphone typed on the page.
			test.beforeEach(() => {
				php(
					`foreach ( array( 'billing_phone', 'shipping_phone' ) as $key ) { update_user_meta( get_user_by( 'login', 'customer' )->ID, $key, '(11) 3333-4444' ); }`,
				);
			});

			test.afterEach(() => {
				setPhoneFields();
			});

			async function pickPortugal(page: Page, id: string) {
				const field = page.locator(".iti").filter({ has: page.locator(`#${id}`) });

				await field.locator(".iti__selected-country").click();
				await field.locator('.iti__country[data-country-code="pt"]').first().click();
			}

			async function openCheckout(page: Page, sameAddress: boolean) {
				const checkout = new Checkout(page, "blocks");

				await checkout.open("woo-beanie");
				await page
					.locator(".wc-block-checkout__use-address-for-billing input")
					.setChecked(sameAddress);

				const form = sameAddress ? "shipping" : "billing";

				// Its document may stay in the shipping form after the billing one shows up.
				await expect(
					page.locator(sameAddress ? "#shipping #billing_document" : "#billing-number"),
				).toBeVisible();
				await fillBuyer(page);
				await page.locator(`#${form}-number`).fill(TYPED.number);
				await linkNacionalSync(page, [CPF.typed, TYPED.number]);

				return checkout;
			}

			for (const gateway of ["pagbank_credit_card", "pagbank_debit_card"] as const) {
				test(`${gateway} authenticates the shipping phone when it is also the billing one`, async ({
					page,
				}) => {
					setPhoneFields({ apply_phone_mask: "yes" });

					const checkout = await openCheckout(page, true);

					await page.locator("#shipping_phone").fill("21976543210");

					expect(await authenticatedPhone(page, checkout, gateway)).toBe(
						"+55 21 976543210",
					);
				});
			}

			test("authenticates the billing phone when the shipping one is another", async ({
				page,
			}) => {
				setPhoneFields();

				const checkout = await openCheckout(page, false);

				await page.locator("#shipping_phone").fill("31965432109");
				await page.locator("#billing_phone").fill("21976543210");

				expect(await authenticatedPhone(page, checkout, "pagbank_debit_card")).toBe(
					"+55 21 976543210",
				);
			});

			for (const [name, options, field, sameAddress] of [
				[
					"cellphone next to a landline",
					{ enable_cellphone_field: "yes" },
					"billing",
					false,
				],
				["only cellphone", { phone_mode: "cellphone_only" }, "shipping", true],
				[
					"cellphone below the e-mail",
					{ enable_cellphone_field: "yes", contact_field_position: "yes" },
					"billing_shipping",
					true,
				],
				[
					"cellphone next to WooCommerce's phone",
					{ phone_mode: "disabled", enable_cellphone_field: "yes" },
					"shipping",
					true,
				],
			] as const) {
				test(`authenticates its ${name}`, async ({ page }) => {
					setPhoneFields(options);

					const checkout = await openCheckout(page, sameAddress);

					await page.locator(`#${field}_cellphone`).fill("21976543210");

					expect(await authenticatedPhone(page, checkout, "pagbank_debit_card")).toBe(
						"+55 21 976543210",
					);
				});
			}

			// With and without the code next to the flag.
			for (const shown of ["yes", "no"]) {
				test(`authenticates the country chosen outside the input, code shown: ${shown}`, async ({
					page,
				}) => {
					setPhoneFields({ apply_phone_mask: "yes", show_phone_country_code: shown });

					const checkout = await openCheckout(page, true);

					await pickPortugal(page, "shipping_phone");
					await page.locator("#shipping_phone").fill("912345678");

					expect(await authenticatedPhone(page, checkout, "pagbank_debit_card")).toBe(
						"+351 91 2345678",
					);
				});
			}

			for (const [name, options, field] of [
				["phone", {}, "phone"],
				[
					"phone, mirrored in a hidden cellphone",
					{ enable_cellphone_shim: "yes" },
					"phone",
				],
				["only cellphone", { phone_mode: "cellphone_only" }, "cellphone"],
			] as const) {
				test(`classic checkout authenticates the country of its ${name}`, async ({
					page,
				}) => {
					setPhoneFields({ apply_phone_mask: "yes", ...options });

					const checkout = new Checkout(page, "classic");

					await checkout.open("test-50");
					await page.locator("#billing_document").fill(CPF.typed);
					await fillExtras(page, ["rg", "birthdate", "gender"]);
					await pickPortugal(page, `billing_${field}`);
					await page.locator(`#billing_${field}`).fill("912345678");

					expect(await authenticatedPhone(page, checkout, "pagbank_debit_card")).toBe(
						"+351 91 2345678",
					);
				});
			}
		});
	});

	test.describe("admin", () => {
		test.use({ storageState: ADMIN_STATE });

		test("the settings show it as the provider on both checkouts", async ({ page }) => {
			for (const group of [
				"document",
				"number",
				"neighborhood",
				"cellphone",
				...EXTRA_GROUPS,
			]) {
				await expectProviders(page, group, {
					blocks: "LinkNacional",
					classic: "LinkNacional",
				});
			}

			php(`update_option( 'woo_better_calc_enable_auto_address_fill', 'yes' );`);

			try {
				await page.reload();
				await expect(page.locator(".pagbank-field-group--postcode-lookup")).toContainText(
					"LinkNacional) already looks up the address",
				);
				await expect(
					page.locator(".pagbank-field-group--masks").getByLabel("CPF", { exact: true }),
				).toBeDisabled();
			} finally {
				php(`delete_option( 'woo_better_calc_enable_auto_address_fill' );`);
			}
		});
	});
});

test.describe("Brazilian Market", () => {
	test.beforeAll(() => {
		test.setTimeout(120_000);
		checkoutFields("brazilian-market");
	});

	for (const [person, state, document, role, registration] of [
		["individual", CUSTOMER_STATE, CPF, "cpf", "rg"],
		["company", COMPANY_STATE, CNPJ, "cnpj", "ie"],
	] as const) {
		test.describe(person, () => {
			test.use({ storageState: state });

			for (const kind of ["blocks", "classic"] as CheckoutKind[]) {
				// Brazilian Market has no Blocks fields: there, ours must stay.
				test(`${kind} checkout has each field once and sends them to PagBank`, async ({
					page,
				}) => {
					const checkout = new Checkout(page, kind);

					await checkout.open("test-50");
					await editAddress(page, kind);

					for (const name of [
						"persontype",
						role,
						"number",
						"neighborhood",
						"cellphone",
					]) {
						await expect(billingField(page, name), name).toHaveCount(1);
					}

					const isCompany = person === "company";

					if (kind === "classic") {
						// It has no municipal registration, so that one is ours.
						await expectExtras(page, [
							registration,
							"birthdate",
							"gender",
							...(isCompany ? ["im"] : []),
						]);
						await fillExtras(page, [registration, "birthdate", "gender"]);
					} else {
						await expectExtras(page, [
							...(isCompany ? ["ie-indicator", "im"] : ["rg"]),
							"birthdate",
							"gender",
						]);
					}

					await billingField(page, role).fill(document.typed);
					await billingField(page, "number").fill(TYPED.number);
					await billingField(page, "neighborhood").fill(TYPED.neighborhood);
					await billingField(page, "neighborhood").blur();

					const { id, customer, holder } = await payBoleto(page, checkout);

					expect(customer.tax_id).toBe(document.sent);
					expect(holder.tax_id).toBe(document.sent);
					expect(holder.address.number).toBe(TYPED.number);
					expect(holder.address.locality).toBe(TYPED.neighborhood);

					if (kind === "classic") {
						expect(orderMeta(id, `_billing_${registration}`)).toBe(
							EXTRAS[registration],
						);
					}
				});
			}
		});
	}

	test.describe("admin", () => {
		test.use({ storageState: ADMIN_STATE });

		test("the settings show it as the provider on the classic checkout only", async ({
			page,
		}) => {
			for (const group of [
				"document",
				"number",
				"neighborhood",
				"cellphone",
				"ie",
				"rg",
				"birthdate",
				"gender",
			]) {
				await expectProviders(page, group, {
					blocks: "shown by PagBank",
					classic: "Brazilian Market",
				});
			}

			await expectProviders(page, "im", {
				blocks: "shown by PagBank",
				classic: "shown by PagBank",
			});
			// Its masks are on, but only on the checkout where it has fields.
			await expect(page.locator(".pagbank-field-group--masks")).toContainText(
				"On the classic checkout, Brazilian Market on WooCommerce takes care of this field.",
			);
		});

		test("recommends deactivating it, and stays quiet once dismissed", async ({ page }) => {
			const notice = page.locator(".pagbank-brazilian-market-notice");
			const forget = () =>
				php(
					`delete_user_meta( get_user_by( 'login', 'wordpress' )->ID, 'pagbank_brazilian_market_notice_dismissed' );`,
				);

			forget();
			await page.goto("/wp-admin/plugins.php");
			await expect(notice).toBeVisible();

			const saved = page.waitForResponse(/admin-ajax\.php/);

			await notice.locator(".notice-dismiss").click();
			expect((await saved).ok()).toBe(true);
			await page.reload();
			await expect(notice).toHaveCount(0);
			forget();
		});
	});
});
