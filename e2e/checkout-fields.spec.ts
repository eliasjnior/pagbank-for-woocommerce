import { execFileSync } from "node:child_process";
import { expect, type Page, test } from "@playwright/test";
import {
	ADMIN_STATE,
	billingField,
	Checkout,
	type CheckoutKind,
	COMPANY_STATE,
	CUSTOMER_STATE,
	editAddress,
	expectProviders,
	mock,
	mockOrder,
	php,
	restoreProfiles,
	saveProfiles,
	waitForOrder,
} from "./helpers.ts";

// None of these is in the seeded profiles, so finding them at PagBank proves they were read from
// the fields on the page and not from what the customer had saved.
const TYPED = { number: "2077", neighborhood: "Vila Teste" };
const CPF = { typed: "111.444.777-35", sent: "11144477735" };
const CNPJ = { typed: "11.444.777/0001-61", sent: "11444777000161" };

const checkoutFields = (name: string) =>
	execFileSync("./scripts/checkout-fields.sh", [name], { stdio: ["ignore", "pipe", "pipe"] });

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

	const order = await mockOrder(await waitForOrder(page));
	const { boleto } = (order.charges ?? [])[0].payment_method as {
		boleto: { holder: { tax_id: string; address: { number: string; locality: string } } };
	};

	return { customer: order.customer, holder: boleto.holder };
}

let profiles = "";

test.beforeAll(() => {
	profiles = saveProfiles();
});

test.beforeEach(async () => {
	await mock("POST", "reset");
});

test.afterEach(() => {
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

	for (const [person, state, document] of [
		["individual", CUSTOMER_STATE, CPF],
		["company", COMPANY_STATE, CNPJ],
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

					const { customer, holder } = await payBoleto(page, checkout);

					expect(customer.tax_id).toBe(document.sent);
					expect(holder.tax_id).toBe(document.sent);
					expect(holder.address.number).toBe(TYPED.number);
					expect(holder.address.locality).toBe(TYPED.neighborhood);
				});
			}
		});
	}

	test.describe("admin", () => {
		test.use({ storageState: ADMIN_STATE });

		test("the settings show it as the provider on both checkouts", async ({ page }) => {
			for (const group of ["document", "number", "neighborhood", "cellphone"]) {
				await expectProviders(page, group, {
					blocks: "LinkNacional",
					classic: "LinkNacional",
				});
			}
		});
	});
});

test.describe("Brazilian Market", () => {
	test.beforeAll(() => {
		test.setTimeout(120_000);
		checkoutFields("brazilian-market");
	});

	for (const [person, state, document, role] of [
		["individual", CUSTOMER_STATE, CPF, "cpf"],
		["company", COMPANY_STATE, CNPJ, "cnpj"],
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

					await billingField(page, role).fill(document.typed);
					await billingField(page, "number").fill(TYPED.number);
					await billingField(page, "neighborhood").fill(TYPED.neighborhood);
					await billingField(page, "neighborhood").blur();

					const { customer, holder } = await payBoleto(page, checkout);

					expect(customer.tax_id).toBe(document.sent);
					expect(holder.tax_id).toBe(document.sent);
					expect(holder.address.number).toBe(TYPED.number);
					expect(holder.address.locality).toBe(TYPED.neighborhood);
				});
			}
		});
	}

	test.describe("admin", () => {
		test.use({ storageState: ADMIN_STATE });

		test("the settings show it as the provider on the classic checkout only", async ({
			page,
		}) => {
			for (const group of ["document", "number", "neighborhood", "cellphone"]) {
				await expectProviders(page, group, {
					blocks: "shown by PagBank",
					classic: "Brazilian Market",
				});
			}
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
