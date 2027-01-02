import { expect, type Locator, type Page, test } from "@playwright/test";
import {
	ADMIN_STATE,
	Checkout,
	type CheckoutKind,
	CUSTOMER_STATE,
	editAddress,
	mock,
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

/** The field the customer sees, next to the one the form sends. */
const phoneField = (page: Page, id: string) => {
	const field = page.locator(`#${id} + .pagbank-phone`);

	return {
		sent: page.locator(`#${id}`),
		country: field.locator("button"),
		number: field.locator(".pagbank-phone__number"),
		search: field.getByRole("combobox"),
		options: field.getByRole("option"),
	};
};

const ids = (kind: CheckoutKind) =>
	kind === "blocks"
		? { cellphone: "billing-pagbank-cellphone", phone: "billing-phone" }
		: { cellphone: "billing_cellphone", phone: "billing_phone" };

const expectCountry = async (button: Locator, name: string, code: string) => {
	await expect(button).toHaveAccessibleName(`Country of the phone: ${name}`);
	await expect(button.locator("img")).toHaveAttribute("src", new RegExp(`/${code}\\.svg$`));
};

/** Clicks the dropdown drawn by SelectWoo, whose events only jQuery listeners get. */
const pickCountry = async (page: Page, type: "billing" | "shipping", name: string) => {
	await page.locator(`#${type}_country_field .select2-selection`).click();
	await page.locator(".select2-container--open .select2-search__field").fill(name);
	await page.locator(".select2-results__option").filter({ hasText: name }).first().click();
	await expect(page.locator(`#${type}_country option:checked`)).toContainText(name);
};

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

test.describe("customer", () => {
	test.use({ storageState: CUSTOMER_STATE });

	for (const kind of KINDS) {
		test(`${kind} checkout takes a phone of another country`, async ({ page }) => {
			const checkout = new Checkout(page, kind);

			await checkout.open("test-50");
			await editAddress(page, kind);

			const cellphone = phoneField(page, ids(kind).cellphone);
			const phone = phoneField(page, ids(kind).phone);

			// Brazil first, and the number as it always was.
			await expectCountry(cellphone.country, "Brazil", "BR");
			await expect(cellphone.number).toHaveValue("(11) 99876-5432");
			expect(
				await cellphone.country
					.locator("img")
					.evaluate((image: HTMLImageElement) =>
						image.decode().then(() => image.naturalWidth),
					),
			).toBeGreaterThan(0);

			await cellphone.number.fill("");
			await cellphone.number.pressSequentially("21987654321");
			await expect(cellphone.number).toHaveValue("(21) 98765-4321");
			await expect(cellphone.sent).toHaveValue("(21) 98765-4321");

			// By name, with the keyboard.
			await cellphone.country.click();
			await expect(cellphone.options.first()).toContainText("Brazil");
			await cellphone.search.fill("portu");
			await expect(cellphone.options).toHaveCount(1);
			await cellphone.search.press("Enter");
			await expectCountry(cellphone.country, "Portugal", "PT");
			await expect(cellphone.number).toBeFocused();
			await cellphone.number.fill("");
			await cellphone.number.pressSequentially("912345678");
			await expect(cellphone.number).toHaveValue("912345678");
			await expect(cellphone.sent).toHaveValue("+351 912345678");

			// By code, with the mouse.
			await phone.country.click();
			await phone.search.fill("+598");
			await phone.options.filter({ hasText: "Uruguay" }).click();
			await phone.number.fill("29001234");
			await phone.number.blur();
			await expect(phone.sent).toHaveValue("+598 29001234");

			await checkout.choose("pagbank_boleto");
			await checkout.submit();

			const id = await waitForOrder(page);

			expect(orderMeta(id, "_billing_cellphone")).toBe("+351 912 345 678");
			expect(php(`echo wc_get_order( ${id} )->get_billing_phone();`).replace(/\s/g, "")).toBe(
				"+59829001234",
			);

			// The next purchase starts from what was saved.
			await checkout.open("test-50");
			await editAddress(page, kind);
			await expectCountry(cellphone.country, "Portugal", "PT");
			await expect(cellphone.number).toHaveValue("912 345 678");

			// A whole number, pasted or filled in by the browser, chooses its country.
			await cellphone.number.fill("+5511987654321");
			await expectCountry(cellphone.country, "Brazil", "BR");
			await expect(cellphone.sent).toHaveValue("(11) 98765-4321");

			// An empty phone follows the country of the address.
			await phone.number.fill("");
			await page.reload();
			await editAddress(page, kind);
			await setCountry(page, kind, "PT");
			await phone.number.fill("");
			await phone.number.fill("212345678");
			await expect(phone.sent).toHaveValue(/^\+\d+ 212345678$/);
		});
	}

	test("classic checkout follows the country picked in the dropdown", async ({ page }) => {
		const checkout = new Checkout(page, "classic");
		const phone = phoneField(page, "billing_phone");
		const recalculated = () =>
			page.waitForResponse((response) => response.url().includes("update_order_review"));

		await checkout.open("test-50");
		await phone.number.fill("");
		await pickCountry(page, "billing", "United States");
		await expectCountry(phone.country, "United States (US)", "US");
		await phone.number.pressSequentially("2125550123");
		await expect(phone.sent).toHaveValue("+1 2125550123");

		// A country chosen by hand stays, whatever happens to the address.
		await phone.number.fill("");
		await phone.country.click();
		await phone.search.fill("portugal");
		await phone.search.press("Enter");
		const update = recalculated();
		await pickCountry(page, "billing", "Uruguay");
		await update;
		await expect(page.locator(".blockUI.blockOverlay")).toHaveCount(0);
		await expectCountry(phone.country, "Portugal", "PT");

		// A theme may draw the other selects with SelectWoo too.
		await pickCountry(page, "billing", "Brazil");
		await page.evaluate(() => {
			const { jQuery } = window as unknown as {
				jQuery: (selector: string) => {
					val: (value: string) => { trigger: (event: string) => void };
				};
			};

			jQuery("#billing_persontype").val("2").trigger("change");
		});
		await expect(page.locator("#billing_cnpj")).toBeVisible();
		await expect(page.locator("#billing_cpf")).toBeHidden();
	});

	for (const type of ["billing", "shipping"] as const) {
		test(`my account ${type} address follows the country picked in the dropdown`, async ({
			page,
		}) => {
			await page.goto(`/my-account/edit-address/${type}/`);

			const phone = phoneField(page, `${type}_phone`);

			await phone.number.fill("");
			await pickCountry(page, type, "United States");
			await expectCountry(phone.country, "United States (US)", "US");
			await phone.number.pressSequentially("2125550123");
			await expect(phone.sent).toHaveValue("+1 2125550123");

			// A number already typed keeps its country, and gets a code outside Brazil.
			await pickCountry(page, type, "Brazil");
			await phone.number.fill("+5521987654321");
			await expect(phone.sent).toHaveValue("(21) 98765-4321");
			await pickCountry(page, type, "United States");
			await expect(phone.sent).toHaveValue("+55 (21) 98765-4321");
		});
	}

	test("my account edits a phone of another country", async ({ page }) => {
		await page.goto("/my-account/edit-address/billing/");

		const { country, search, options, number } = phoneField(page, "billing_cellphone");

		await country.click();
		await search.fill("zzz");
		await expect(options).toHaveCount(0);
		await search.press("Escape");
		await expect(country).toBeFocused();
		await country.click();
		await search.fill("portugal");
		await search.press("Enter");
		await number.fill("12");
		await page.getByRole("button", { name: "Save address" }).click();
		await expect(page.locator("body")).toContainText("Invalid cellphone number");
		await number.fill("912345678");
		await page.getByRole("button", { name: "Save address" }).click();
		await expect(page.locator("body")).toContainText("Address changed successfully");
		expect(
			php(
				`echo get_user_meta( get_user_by( 'login', 'customer' )->ID, 'billing_cellphone', true );`,
			),
		).toBe("+351 912 345 678");
	});
});

test.describe("settings screen", () => {
	test.use({ storageState: ADMIN_STATE });

	test("turns the selector off", async ({ page }) => {
		const toggle = page.locator(".pagbank-field-group--phone-country").getByRole("checkbox");

		await page.goto(SETTINGS_URL);
		await expect(toggle).toBeChecked();
		await toggle.uncheck();
		await page.getByRole("button", { name: "Save changes" }).click();
		await expect(page.getByText("Settings saved.").first()).toBeVisible();
		await page.reload();
		await expect(toggle).not.toBeChecked();

		await page.goto("/my-account/edit-address/billing/");
		// The admin has no address yet, and the field is only for Brazil.
		await page.locator("#billing_country").selectOption("BR", { force: true });
		await expect(page.locator("#billing_cellphone")).toBeVisible();
		await expect(page.locator(".pagbank-phone")).toHaveCount(0);
	});
});
