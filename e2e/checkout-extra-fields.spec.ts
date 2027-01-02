import { expect, type Page, test } from "@playwright/test";
import {
	ADMIN_STATE,
	billingField,
	Checkout,
	type CheckoutKind,
	COMPANY_STATE,
	CUSTOMER_STATE,
	editAddress,
	mock,
	mockOrder,
	orderMeta,
	php,
	restoreProfiles,
	saveProfiles,
	setCheckoutFields,
	waitForOrder,
} from "./helpers.ts";

const KINDS: CheckoutKind[] = ["blocks", "classic"];
const GROUPS = ["ie", "im", "rg", "birthdate", "gender"];
const ROLES = ["ie-indicator", ...GROUPS];
const allGroups = (required: boolean) =>
	Object.fromEntries(GROUPS.map((group) => [group, { enabled: true, required }]));

// The seeded company is in Rio de Janeiro. One belongs there, the other to São Paulo.
const IE = { valid: "99.999.99-3", saved: "99999993", otherState: "110.042.490.114" };
const BIRTHDATE = { blocks: "29/02/2000", classic: "2000-02-29", saved: "2000-02-29" };

/** Each role is on the page once, or not at all. */
async function expectFields(page: Page, visible: string[]) {
	for (const role of ROLES) {
		await expect(billingField(page, role), role).toHaveCount(visible.includes(role) ? 1 : 0);
	}
}

const customerMeta = (login: string, key: string) =>
	php(`echo get_user_meta( get_user_by( 'login', '${login}' )->ID, '${key}', true );`);

let profiles = "";

test.beforeAll(() => {
	profiles = saveProfiles();
});

test.beforeEach(async () => {
	await mock("POST", "reset");
});

test.afterEach(() => {
	setCheckoutFields();
	restoreProfiles(profiles);
});

test.describe("company", () => {
	test.use({ storageState: COMPANY_STATE });

	for (const kind of KINDS) {
		test(`${kind} checkout asks a company for its registrations`, async ({ page }) => {
			setCheckoutFields({ groups: allGroups(true), number_shortcut: true });

			const checkout = new Checkout(page, kind);
			const number = billingField(page, "number");

			await checkout.open("test-50");
			await editAddress(page, kind);
			await expectFields(page, ["ie-indicator", "im", "birthdate", "gender"]);

			// Only a taxpayer has a number, and an individual has none of it.
			await billingField(page, "ie-indicator").selectOption("1");
			await expectFields(page, ["ie-indicator", "ie", "im", "birthdate", "gender"]);
			await billingField(page, "persontype").selectOption("1");
			await expectFields(page, ["rg", "birthdate", "gender"]);
			await billingField(page, "persontype").selectOption("2");
			// Blocks forgets the values of the fields it hid.
			await billingField(page, "cnpj").fill("11.222.333/0001-81");
			await billingField(page, "company").fill("Empresa de Teste Ltda");
			await billingField(page, "ie-indicator").selectOption("1");

			await billingField(page, "ie").fill(IE.otherState);
			await billingField(page, "im").fill("12.345-a");
			await billingField(page, "birthdate").fill(BIRTHDATE[kind]);
			await billingField(page, "gender").selectOption("Prefiro não dizer");

			await page.getByLabel("No number").check();
			await expect(number).toHaveValue("S/N");
			await expect(number).not.toBeEditable();
			await checkout.choose("pagbank_boleto");
			await checkout.submit();
			await expect(checkout.error.first()).toContainText("Invalid state registration");

			await billingField(page, "ie").fill(IE.valid);
			await billingField(page, "ie").blur();
			await checkout.submit();

			const id = await waitForOrder(page);
			const [charge] = (await mockOrder(id)).charges ?? [];

			expect(charge.payment_method).toMatchObject({
				boleto: { holder: { address: { number: "S/N" } } },
			});
			expect(orderMeta(id, "_billing_number")).toBe("S/N");
			expect(orderMeta(id, "_billing_ie_indicator")).toBe("1");
			expect(orderMeta(id, "_billing_ie")).toBe(IE.saved);
			expect(orderMeta(id, "_billing_im")).toBe("12.345-A");
			expect(orderMeta(id, "_billing_rg")).toBe("");
			expect(orderMeta(id, "_billing_birthdate")).toBe(BIRTHDATE.saved);
			expect(orderMeta(id, "_billing_gender")).toBe("Prefiro não dizer");

			// The customer checks what goes to the invoice; personal data stays out.
			await expect(page.locator(".pagbank-order-document-summary").first()).toContainText(
				IE.saved,
			);
			await expect(page.locator("body")).not.toContainText("Prefiro não dizer");
		});
	}

	test("my account edits the fields and the Blocks checkout offers them", async ({ page }) => {
		setCheckoutFields({ groups: allGroups(true) });
		await page.goto("/my-account/edit-address/billing/");
		await expectFields(page, ["ie-indicator", "im", "birthdate", "gender"]);

		await billingField(page, "ie-indicator").selectOption("1");
		await billingField(page, "ie").fill(IE.otherState);
		await billingField(page, "im").fill("777");
		await billingField(page, "birthdate").fill(BIRTHDATE.classic);
		await billingField(page, "gender").selectOption("Outro");
		await page.getByRole("button", { name: "Save address" }).click();
		await expect(page.locator("body")).toContainText("Invalid state registration");

		await billingField(page, "ie-indicator").selectOption("2");
		await page.getByRole("button", { name: "Save address" }).click();
		await expect(page.locator("body")).toContainText("Address changed successfully");
		expect(customerMeta("company", "billing_ie")).toBe("ISENTO");
		expect(customerMeta("company", "billing_im")).toBe("777");

		// ISENTO is what the other plugins read, not a number to show in the field.
		await page.goto("/my-account/edit-address/billing/");
		await expect(billingField(page, "ie-indicator")).toHaveValue("2");
		await billingField(page, "ie-indicator").selectOption("1");
		await expect(billingField(page, "ie")).toHaveValue("");

		await new Checkout(page, "blocks").open("test-50");
		await editAddress(page, "blocks");
		await expect(billingField(page, "ie-indicator")).toHaveValue("2");
		await expect(billingField(page, "birthdate")).toHaveValue(BIRTHDATE.blocks);
		await expect(billingField(page, "gender")).toHaveValue("Outro");
	});
});

test.describe("individual", () => {
	test.use({ storageState: CUSTOMER_STATE });

	for (const kind of KINDS) {
		test(`${kind} checkout asks an individual for the RG`, async ({ page }) => {
			setCheckoutFields({ groups: allGroups(true), company_field: "required" });

			const checkout = new Checkout(page, kind);

			await checkout.open("test-50");
			await editAddress(page, kind);
			await expectFields(page, ["rg", "birthdate", "gender"]);
			await billingField(page, "birthdate").fill(BIRTHDATE[kind]);
			await billingField(page, "gender").selectOption("Feminino");
			await billingField(page, "company").fill("Ateliê Teste");
			await checkout.choose("pagbank_boleto");
			await checkout.submit();

			// Blocks says it next to the field, the classic checkout on top.
			await expect(
				kind === "blocks"
					? page.locator(".wc-block-components-address-form__pagbank-rg.has-error")
					: checkout.error.filter({ hasText: "RG" }),
			).toBeVisible();

			await billingField(page, "rg").fill("12.345.678-x");
			await billingField(page, "rg").blur();
			await checkout.submit();

			const id = await waitForOrder(page);

			expect(orderMeta(id, "_billing_rg")).toBe("12.345.678-X");
			expect(orderMeta(id, "_billing_birthdate")).toBe(BIRTHDATE.saved);
			expect(orderMeta(id, "_billing_gender")).toBe("Feminino");
			expect(orderMeta(id, "_billing_ie")).toBe("");
			expect(php(`echo wc_get_order( ${id} )->get_billing_company();`)).toBe("Ateliê Teste");
		});

		test(`${kind} checkout accepts the optional fields empty, and has none by default`, async ({
			page,
		}) => {
			const checkout = new Checkout(page, kind);

			await checkout.open("test-50");
			await editAddress(page, kind);
			await expectFields(page, []);
			await expect(page.getByLabel("No number")).toHaveCount(0);

			setCheckoutFields({ groups: allGroups(false) });
			await page.reload();
			await editAddress(page, kind);
			await expectFields(page, ["rg", "birthdate", "gender"]);
			await checkout.choose("pagbank_boleto");
			await checkout.submit();

			const id = await waitForOrder(page);

			expect(orderMeta(id, "_billing_rg")).toBe("");
		});
	}
});

test.describe("admin", () => {
	test.use({ storageState: ADMIN_STATE });

	for (const kind of KINDS) {
		test(`order screen edits the fields of a ${kind} order`, async ({ page }) => {
			setCheckoutFields({ groups: allGroups(true) });

			const id = Number(
				php(
					`$o = wc_create_order( array( 'created_via' => '${kind === "blocks" ? "store-api" : "checkout"}' ) ); $o->set_billing_country( 'BR' ); $o->set_billing_state( 'RJ' ); $o->update_meta_data( '_billing_persontype', '2' ); $o->update_meta_data( '_wc_billing/pagbank/persontype', '2' ); $o->save(); echo $o->get_id();`,
				),
			);
			const field = (role: string) =>
				page.locator(
					`:is([id="_billing_${role.replace("-", "_")}"], [id="_wc_billing/pagbank/${role}"])`,
				);

			try {
				await page.goto(`/wp-admin/admin.php?page=wc-orders&action=edit&id=${id}`);
				await page.locator(".order_data_column a.edit_address").first().click();
				await field("ie-indicator").selectOption("2");
				await field("im").fill("4321");
				await field("birthdate").fill(BIRTHDATE[kind]);
				await field("gender").selectOption("Outro");
				await page.locator("button.save_order").first().click();
				await page.waitForLoadState();

				await expect(page.locator(".order_data_column .address").first()).toContainText(
					"29/02/2000",
				);
				expect(orderMeta(id, "_billing_ie")).toBe("ISENTO");
				expect(orderMeta(id, "_billing_im")).toBe("4321");
				expect(orderMeta(id, "_billing_birthdate")).toBe(BIRTHDATE.saved);
				expect(orderMeta(id, "_billing_gender")).toBe("Outro");
			} finally {
				php(`wc_get_order( ${id} )->delete( true );`);
			}
		});
	}
});
