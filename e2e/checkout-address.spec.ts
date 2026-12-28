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
	php,
	restoreProfiles,
	SETTINGS_URL,
	saveProfiles,
	setCheckoutFields,
	setCountry,
	waitForOrder,
} from "./helpers.ts";

const KINDS: CheckoutKind[] = ["blocks", "classic"];

// The mock of both services knows these two. The seeded customer lives at the first one and the
// seeded company at the second, so a test must look up the other one to prove anything.
const PAULISTA = {
	cep: "01310100",
	address_1: "Avenida Paulista",
	neighborhood: "Bela Vista",
	city: "São Paulo",
	state: "SP",
};
const RIO_BRANCO = {
	cep: "20040002",
	address_1: "Avenida Rio Branco",
	neighborhood: "Centro",
	city: "Rio de Janeiro",
	state: "RJ",
};
/** A whole city, unknown to ViaCEP. */
const PEDREIRA = { cep: "13920000", city: "Pedreira" };

/** The core phone: "phone" alone would also match the cellphone. */
const input = (page: Page, kind: CheckoutKind, name: string) =>
	name === "phone"
		? page.locator(kind === "blocks" ? "#billing-phone" : "#billing_phone")
		: billingField(page, name);

const typePostcode = async (page: Page, cep: string) => {
	const postcode = billingField(page, "postcode");

	await postcode.fill("");
	await postcode.pressSequentially(cep);
};

const expectAddress = async (page: Page, address: Record<string, string>) => {
	for (const [name, value] of Object.entries(address)) {
		if (name !== "cep") {
			await expect(billingField(page, name), name).toHaveValue(value);
		}
	}
};

/** The services the store asked, in order. */
const asked = async () =>
	(await mock<Array<{ path: string }>>("GET", "log"))
		.map(({ path }) => path.match(/^\/(viacep|brasilapi)\/.*?(\d{8})/))
		.filter((match) => match !== null)
		.map(([, service, cep]) => `${service} ${cep}`)
		.sort();

const failService = (service: string, fault: { status?: number; delay_ms?: number }) =>
	mock("POST", "faults", { method: "GET", path: `^/${service}/`, remaining: 1, ...fault });

let profiles = "";

test.beforeAll(() => {
	profiles = saveProfiles();
});

test.beforeEach(async () => {
	await mock("POST", "reset");
	php(
		`global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%transient%pagbank_cep_%'" ); wp_cache_flush();`,
	);
});

test.afterEach(() => {
	setCheckoutFields();
	restoreProfiles(profiles);
});

test.describe("address lookup", () => {
	test.use({ storageState: CUSTOMER_STATE });

	for (const kind of KINDS) {
		test(`${kind} checkout fills in the address, from the second service if needed`, async ({
			page,
		}) => {
			setCheckoutFields({ postcode_lookup: true, masks: { postcode: true } });

			const checkout = new Checkout(page, kind);

			await checkout.open("test-50");
			await editAddress(page, kind);
			// A saved address is not looked up again.
			expect(await asked()).toEqual([]);

			await typePostcode(page, RIO_BRANCO.cep);
			await expectAddress(page, RIO_BRANCO);
			await expect(billingField(page, "postcode")).toHaveValue("20040-002");
			await expect(billingField(page, "number")).toBeFocused();
			expect(await asked()).toEqual(["viacep 20040002"]);

			await failService("viacep", { status: 500 });
			await typePostcode(page, PAULISTA.cep);
			await expectAddress(page, PAULISTA);

			// Without a street in the answer, the one on the page stays.
			await typePostcode(page, PEDREIRA.cep);
			await expectAddress(page, { ...PEDREIRA, address_1: PAULISTA.address_1 });

			// The same postal code again costs no request.
			await typePostcode(page, RIO_BRANCO.cep);
			await expectAddress(page, RIO_BRANCO);
			expect(await asked()).toEqual([
				"brasilapi 01310100",
				"brasilapi 13920000",
				"viacep 01310100",
				"viacep 13920000",
				"viacep 20040002",
			]);
		});

		test(`${kind} checkout keeps what the customer types and sells without the services`, async ({
			page,
		}) => {
			setCheckoutFields({ postcode_lookup: true });

			const checkout = new Checkout(page, kind);

			await checkout.open("test-50");
			await editAddress(page, kind);

			await failService("viacep", { delay_ms: 2000 });

			const lookup = page.waitForRequest(new RegExp(`cep.*${RIO_BRANCO.cep}`));

			await typePostcode(page, RIO_BRANCO.cep);
			await lookup;
			await billingField(page, "address_1").fill("Rua que digitei");
			// The other fields tell that the answer arrived.
			await expectAddress(page, { ...RIO_BRANCO, address_1: "Rua que digitei" });
			await expect(billingField(page, "address_1")).toHaveValue("Rua que digitei");
			await expect(billingField(page, "address_1")).toBeFocused();

			await failService("viacep", { status: 500 });
			await failService("brasilapi", { status: 500 });
			await typePostcode(page, PAULISTA.cep);
			await expect.poll(asked).toContain("brasilapi 01310100");
			await expect(checkout.error).toHaveCount(0);

			await billingField(page, "address_1").fill("Rua do Teste");
			await billingField(page, "number").fill("2077");
			await billingField(page, "city").fill("Campinas");
			await billingField(page, "state").selectOption("SP");
			await billingField(page, "city").blur();
			await checkout.choose("pagbank_boleto");
			await checkout.submit();

			const [charge] = (await mockOrder(await waitForOrder(page))).charges ?? [];

			expect(charge.payment_method).toMatchObject({
				boleto: {
					holder: {
						address: {
							street: "Rua do Teste",
							number: "2077",
							city: "Campinas",
							region_code: "SP",
							postal_code: PAULISTA.cep,
						},
					},
				},
			});
		});
	}

	test("blocks checkout fills in the shipping address on its own", async ({ page }) => {
		setCheckoutFields({ postcode_lookup: true });
		await new Checkout(page, "blocks").open("woo-beanie");

		const edit = page.locator("#shipping-fields .wc-block-components-address-card__edit");

		await edit.click();
		await page.locator("#shipping-postcode").fill(RIO_BRANCO.cep);
		await expect(page.locator("#shipping-address_1")).toHaveValue(RIO_BRANCO.address_1);
		await expect(page.locator("#shipping-pagbank-neighborhood")).toHaveValue(
			RIO_BRANCO.neighborhood,
		);
		await expect(page.locator("#shipping-pagbank-address-number")).toBeFocused();
	});

	test("my account fills in and formats both addresses", async ({ page }) => {
		setCheckoutFields({
			postcode_lookup: true,
			phone_country: false,
			masks: { postcode: true, phone: true },
		});

		await page.goto("/my-account/edit-address/shipping/");
		await page.locator("#shipping_postcode").fill(RIO_BRANCO.cep);
		await expect(page.locator("#shipping_postcode")).toHaveValue("20040-002");
		await expect(page.locator("#shipping_address_1")).toHaveValue(RIO_BRANCO.address_1);
		await expect(page.locator("#shipping_number")).toBeFocused();

		await page.goto("/my-account/edit-address/billing/");
		await typePostcode(page, RIO_BRANCO.cep);
		await expectAddress(page, RIO_BRANCO);
		await page.locator("#billing_phone").fill("1133334444");
		await expect(page.locator("#billing_phone")).toHaveValue("(11) 3333-4444");
		await page.getByRole("button", { name: "Save address" }).click();
		await expect(page.locator("body")).toContainText("Address changed successfully");

		const meta = (key: string) =>
			php(`echo get_user_meta( get_user_by( 'login', 'customer' )->ID, '${key}', true );`);

		expect(meta("billing_address_1")).toBe(RIO_BRANCO.address_1);
		expect(meta("billing_state")).toBe(RIO_BRANCO.state);
	});
});

/** Typed digit by digit, with the caret kept after a change in the middle. */
const FORMATS = {
	cpf: { raw: "11144477735", formatted: "111.444.777-35", edited: "119.444.777-35" },
	cnpj: { raw: "12abc34501de35", formatted: "12.ABC.345/01DE-35", edited: "12.9BC.345/01DE-35" },
	cellphone: { raw: "21987654321", formatted: "(21) 98765-4321", edited: "(29) 98765-4321" },
	postcode: { raw: "20040002", formatted: "20040-002", edited: "20940-002" },
	phone: { raw: "2133334444", formatted: "(21) 3333-4444", edited: "(29) 3333-4444" },
};
const ALL_MASKS = (on: boolean) =>
	Object.fromEntries(Object.keys(FORMATS).map((mask) => [mask, on]));

test.describe("formatting", () => {
	test.use({ storageState: COMPANY_STATE });

	for (const kind of KINDS) {
		test(`${kind} checkout formats what is typed, pasted and edited, only for Brazil`, async ({
			page,
		}) => {
			setCheckoutFields({ phone_country: false, masks: ALL_MASKS(true) });
			await new Checkout(page, kind).open("test-50");
			await editAddress(page, kind);

			for (const [name, { raw, formatted, edited }] of Object.entries(FORMATS)) {
				if (name === "cpf") {
					await billingField(page, "persontype").selectOption("1");
				} else if (name === "cnpj") {
					await billingField(page, "persontype").selectOption("2");
				}

				const field = input(page, kind, name);

				await field.fill("");
				await field.pressSequentially(raw);
				await expect(field, `${name} typed`).toHaveValue(formatted);

				// Paste and autofill write the whole value at once.
				await field.fill("");
				await field.fill(raw);
				await expect(field, `${name} pasted`).toHaveValue(formatted);

				// Replace one character in the middle: the caret must stay next to it.
				const position = [...edited].findIndex((char, index) => char !== formatted[index]);

				await field.evaluate(
					(element: HTMLInputElement, caret) => element.setSelectionRange(caret, caret),
					position + 1,
				);
				await field.press("Backspace");
				await field.press("9");
				await expect(field, `${name} edited`).toHaveValue(edited);
				expect(
					await field.evaluate((element: HTMLInputElement) => element.selectionStart),
					`${name} caret`,
				).toBe(position + 1);
			}

			// Another country has its own formats.
			await setCountry(page, kind, "PT");

			for (const name of ["postcode", "phone"]) {
				await input(page, kind, name).fill("");
				await input(page, kind, name).pressSequentially("12345678");
				await expect(input(page, kind, name)).toHaveValue("12345678");
			}
		});

		test(`${kind} checkout leaves everything alone when it is turned off`, async ({ page }) => {
			setCheckoutFields({ phone_country: false, masks: ALL_MASKS(false) });
			await new Checkout(page, kind).open("test-50");
			await editAddress(page, kind);

			for (const [name, { raw }] of Object.entries(FORMATS)) {
				if (name === "cpf" || name === "cnpj") {
					await billingField(page, "persontype").selectOption(name === "cpf" ? "1" : "2");
				}

				await input(page, kind, name).fill("");
				await input(page, kind, name).pressSequentially(raw);
				await expect(input(page, kind, name), name).toHaveValue(raw);
			}

			await typePostcode(page, PAULISTA.cep);
			// Longer than the pause the lookup waits for.
			await page.waitForTimeout(1000);
			expect(await asked()).toEqual([]);
			await expect(billingField(page, "address_1")).not.toHaveValue(PAULISTA.address_1);
		});
	}
});

test.describe("settings screen", () => {
	test.use({ storageState: ADMIN_STATE });

	test("turns the lookup and each format on, and names the services", async ({ page }) => {
		const lookup = page.locator(".pagbank-field-group--postcode-lookup");
		const masks = page.locator(".pagbank-field-group--masks");

		await page.goto(SETTINGS_URL);
		await expect(lookup.getByRole("checkbox")).not.toBeChecked();
		await expect(lookup).not.toContainText("ViaCEP");

		// What was already formatted before the setting existed stays on.
		for (const [name, on] of [
			["CPF", true],
			["CNPJ", true],
			["Cellphone", true],
			["CEP", false],
			["Phone of WooCommerce", false],
		] as const) {
			await expect(masks.getByLabel(name, { exact: true }), name).toBeChecked({
				checked: on,
			});
		}

		await lookup.getByRole("checkbox").check();
		await expect(lookup).toContainText("ViaCEP");
		await expect(lookup).toContainText("BrasilAPI");
		await masks.getByLabel("CEP", { exact: true }).check();
		await masks.getByLabel("CPF", { exact: true }).uncheck();
		await page.getByRole("button", { name: "Save changes" }).click();
		await expect(page.getByText("Settings saved.").first()).toBeVisible();

		await page.reload();
		await expect(lookup.getByRole("checkbox")).toBeChecked();
		await expect(masks.getByLabel("CEP", { exact: true })).toBeChecked();
		await expect(masks.getByLabel("CPF", { exact: true })).not.toBeChecked();
	});
});
