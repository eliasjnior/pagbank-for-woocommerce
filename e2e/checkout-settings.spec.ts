import { expect, test } from "@playwright/test";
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
	orderMeta,
	php,
	restoreProfiles,
	SETTINGS_URL,
	saveProfiles,
	setCheckoutFields,
	setCountry,
	waitForOrder,
} from "./helpers.ts";

const KINDS: CheckoutKind[] = ["blocks", "classic"];

let profiles = "";

test.beforeAll(() => {
	profiles = saveProfiles();
});

test.beforeEach(async () => {
	setCheckoutFields();
	await mock("POST", "reset");
});

test.afterEach(() => {
	restoreProfiles(profiles);
});

test.afterAll(() => {
	setCheckoutFields();
});

test.describe("settings screen", () => {
	test.use({ storageState: ADMIN_STATE });

	test("saves what changed and keeps the required fields on", async ({ page }) => {
		const group = (name: string) => page.locator(`.pagbank-field-group--${name}`);
		const save = page.getByRole("button", { name: "Save changes" });

		await page.goto("/wp-admin/admin.php?page=wc-settings&tab=checkout&section=pagbank_pix");
		await page.getByRole("link", { name: "General settings" }).click();
		await expect(save).toBeDisabled();

		// The integration does not work without them.
		for (const name of ["document", "number", "neighborhood", "cellphone"]) {
			await expect(group(name).getByLabel("Show at checkout")).toBeChecked();
			await expect(group(name).getByLabel("Show at checkout")).toBeDisabled();
		}

		// The tooltip waits for a pointer that moves, not for one that appears over it.
		for (const x of [5, 15, 25]) {
			await group("cellphone")
				.getByText("Show at checkout")
				.hover({ position: { x, y: 5 } });
		}

		await expect(page.getByRole("tooltip")).toContainText("PagBank needs this field");

		await group("document").getByLabel("Who the store sells to").selectOption("company");
		await expect(group("document").getByRole("textbox")).toHaveCount(2);
		await group("document").getByLabel("Who fills in the legal name").selectOption("optional");
		await group("number").getByLabel("No number").check();
		await group("ie").getByLabel("Show at checkout").check();
		// No customer of a store for companies would see it.
		await expect(group("rg")).toHaveCount(0);
		await group("number").getByRole("textbox").fill("Número da casa");
		await group("im").getByLabel("Show at checkout").check();
		await group("im").getByLabel("Required").check();
		await save.click();
		await expect(page.getByText("Settings saved.").first()).toBeVisible();

		await page.goto(SETTINGS_URL);
		await expect(group("document").getByLabel("Who the store sells to")).toHaveValue("company");
		await expect(group("document").getByLabel("Who fills in")).toHaveValue("optional");
		await expect(group("number").getByLabel("No number")).toBeChecked();
		await expect(group("ie").getByLabel("Show at checkout")).toBeChecked();
		await expect(group("number").getByRole("textbox")).toHaveValue("Número da casa");
		await expect(group("im").getByLabel("Required")).toBeChecked();
		await expectProviders(page, "gender", {
			blocks: "turned off",
			classic: "turned off",
		});
	});
});

test.describe("customer", () => {
	test.use({ storageState: CUSTOMER_STATE });

	for (const kind of KINDS) {
		test(`${kind} checkout follows the names and keeps the fields PagBank needs`, async ({
			page,
		}) => {
			setCheckoutFields({
				groups: { neighborhood: { enabled: false }, cellphone: { enabled: false } },
				labels: { number: "Número da casa" },
			});

			const checkout = new Checkout(page, kind);

			await checkout.open("test-50");
			await editAddress(page, kind);
			await expect(page.getByLabel("Número da casa").first()).toBeVisible();
			await expect(billingField(page, "cellphone")).toHaveCount(1);

			await billingField(page, "number").fill("2077");
			await billingField(page, "neighborhood").fill("Vila Teste");
			await billingField(page, "neighborhood").blur();
			await checkout.choose("pagbank_boleto");
			await checkout.submit();

			const id = await waitForOrder(page);
			const { boleto } = ((await mockOrder(id)).charges ?? [])[0].payment_method as {
				boleto: { holder: { address: { number: string; locality: string } } };
			};

			expect(boleto.holder.address).toMatchObject({ number: "2077", locality: "Vila Teste" });
			expect(orderMeta(id, "_billing_number")).toBe("2077");
		});

		test(`${kind} checkout asks nothing Brazilian from a foreign customer`, async ({
			page,
		}) => {
			const checkout = new Checkout(page, kind);
			const roles = ["persontype", "cpf", "number", "neighborhood", "cellphone"];

			// PagBank only takes customers with a CPF or CNPJ, so another method pays.
			php(`update_option( 'woocommerce_cod_settings', array( 'enabled' => 'yes' ) );`);

			try {
				await checkout.open("test-50");
				await editAddress(page, kind);

				for (const role of roles) {
					await expect(billingField(page, role), role).toHaveCount(1);
				}

				await setCountry(page, kind, "PT");

				for (const role of roles) {
					await expect(billingField(page, role), role).toHaveCount(0);
				}

				await billingField(page, "postcode").fill("1000-001");
				await billingField(page, "postcode").blur();
				await checkout.choose("cod");
				await checkout.submit();

				const id = await waitForOrder(page);

				expect(orderMeta(id, "_billing_persontype")).toBe("");
				expect(orderMeta(id, "_billing_cpf")).toBe("");
			} finally {
				php(`delete_option( 'woocommerce_cod_settings' );`);
			}
		});
	}
});

/** A store that sells to one person type has no selector, and its orders still say which one it is. */
for (const [person_types, state, own, other, persontype, taxId] of [
	["individual", CUSTOMER_STATE, "cpf", "cnpj", "1", /^\d{11}$/],
	["company", COMPANY_STATE, "cnpj", "cpf", "2", /^\d{14}$/],
] as const) {
	test.describe(`store that only sells to ${person_types}`, () => {
		test.use({ storageState: state });

		for (const kind of KINDS) {
			test(`${kind} checkout asks only the ${own} and marks the order`, async ({ page }) => {
				setCheckoutFields({ person_types });
				// What the customer chose before the store stopped selling to the other type.
				php(
					`$id = get_user_by( 'login', '${person_types === "company" ? "company" : "customer"}' )->ID; foreach ( array( 'billing_persontype', '_wc_billing/pagbank/persontype' ) as $key ) { update_user_meta( $id, $key, '${persontype === "1" ? "2" : "1"}' ); }`,
				);

				const checkout = new Checkout(page, kind);

				await checkout.open("test-50");
				await editAddress(page, kind);
				await expect(billingField(page, own)).toHaveCount(1);
				await expect(billingField(page, other)).toHaveCount(0);
				await expect(billingField(page, "persontype")).toHaveCount(0);
				await expect(billingField(page, "company")).toHaveCount(own === "cnpj" ? 1 : 0);
				await checkout.choose("pagbank_boleto");
				await checkout.submit();

				const id = await waitForOrder(page);

				expect((await mockOrder(id)).customer.tax_id).toMatch(taxId);
				expect(orderMeta(id, "_billing_persontype")).toBe(persontype);
				expect(orderMeta(id, `_billing_${other}`)).toBe("");
			});
		}
	});
}

test.describe("company", () => {
	test.use({ storageState: COMPANY_STATE });

	test("blocks checkout offers the company name saved in the account", async ({ page }) => {
		// Saved by the classic checkout or in the account, before any order on Blocks.
		php(
			`$id = get_user_by( 'login', 'company' )->ID; delete_user_meta( $id, '_wc_billing/pagbank/company' ); update_user_meta( $id, 'billing_company', 'Empresa Salva Ltda' );`,
		);

		const checkout = new Checkout(page, "blocks");

		await checkout.open("test-50");
		await editAddress(page, "blocks");
		await expect(billingField(page, "company")).toHaveValue("Empresa Salva Ltda");
	});
});
