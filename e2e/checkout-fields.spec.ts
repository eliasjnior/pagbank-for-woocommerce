import { execFileSync } from "node:child_process";
import { expect, type Page, test } from "@playwright/test";
import {
	ADMIN_STATE,
	Checkout,
	type CheckoutKind,
	COMPANY_STATE,
	CUSTOMER_STATE,
	mock,
	mockOrder,
	php,
	waitForOrder,
} from "./helpers.ts";

// None of these is in the seeded profiles, so finding them at PagBank proves they were read from
// the fields on the page and not from what the customer had saved.
const TYPED = { number: "2077", neighborhood: "Vila Teste" };
const CPF = { typed: "111.444.777-35", sent: "11144477735" };
const CNPJ = { typed: "11.444.777/0001-61", sent: "11444777000161" };

const checkoutFields = (name: string) =>
	execFileSync("./scripts/checkout-fields.sh", [name], { stdio: ["ignore", "pipe", "pipe"] });

/** The orders below also save what was typed in the profiles the other specs use. */
const PROFILE_KEYS = "/^(_wc_)?(billing|shipping)/";
let profiles = "";

const saveProfiles = () =>
	php(
		`$all = array(); foreach ( array( 'customer', 'company' ) as $login ) { $id = get_user_by( 'login', $login )->ID; foreach ( get_user_meta( $id ) as $key => $values ) { if ( preg_match( '${PROFILE_KEYS}', $key ) ) { $all[ $id ][ $key ] = maybe_unserialize( $values[0] ); } } } echo base64_encode( wp_json_encode( $all ) );`,
	);

const restoreProfiles = () =>
	php(
		`foreach ( json_decode( base64_decode( '${profiles}' ), true ) as $id => $saved ) { foreach ( array_keys( get_user_meta( $id ) ) as $key ) { if ( preg_match( '${PROFILE_KEYS}', $key ) && ! isset( $saved[ $key ] ) ) { delete_user_meta( $id, $key ); } } foreach ( $saved as $key => $value ) { update_user_meta( $id, $key, wp_slash( $value ) ); } }`,
	);

/** Every visible billing field with this role, whichever plugin added it. */
const billingField = (page: Page, role: string) =>
	page.locator(
		`:is(input, select)[id^="billing"]:is([id$="${role}"], [id$="${role.replace("-", "_")}"]):visible`,
	);

/** Blocks shows a complete address as a summary: the fields are behind its edit button. */
async function editAddress(page: Page, kind: CheckoutKind) {
	if (kind === "classic") {
		return;
	}

	const edit = page.locator("#billing-fields .wc-block-components-address-card__edit");
	const form = page.locator("#billing-first_name");

	await expect(edit).toBeAttached();

	if ((await edit.getAttribute("aria-expanded")) === "false") {
		await edit.click();
	}

	await expect(form).toBeVisible();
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

	const order = await mockOrder(await waitForOrder(page));
	const { boleto } = (order.charges ?? [])[0].payment_method as {
		boleto: { holder: { tax_id: string; address: { number: string; locality: string } } };
	};

	return { customer: order.customer, holder: boleto.holder };
}

test.beforeAll(() => {
	profiles = saveProfiles();
});

test.beforeEach(async () => {
	await mock("POST", "reset");
});

test.afterEach(() => {
	restoreProfiles();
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
