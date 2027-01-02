import { expect, type Page, test } from "@playwright/test";
import {
	ADMIN_STATE,
	Checkout,
	type CheckoutKind,
	CUSTOMER_STATE,
	expectOrderStatus,
	mock,
	php,
	setGatewaySettings,
	waitForOrder,
} from "./helpers.ts";

const METHODS = {
	blocks: "#radio-control-wc-payment-method-options-pagbank_",
	classic: "#payment_method_pagbank_",
};

/** Calls the REST API the settings screen uses, as an administrator. */
const accessLinks = <T>(method: string, path = "", body: Record<string, unknown> = {}): T =>
	JSON.parse(
		php(
			`wp_set_current_user( get_user_by( 'login', 'wordpress' )->ID ); $r = new WP_REST_Request( '${method}', '/pagbank/v1/access-links${path}' ); $r->set_body_params( json_decode( '${JSON.stringify(body)}', true ) ); echo wp_json_encode( rest_do_request( $r )->get_data() );`,
		),
	);

/** Boleto stays open to everyone, so it tells a hidden Pix from a checkout still loading. */
async function expectPix(page: Page, kind: CheckoutKind, offered: boolean) {
	await expect(page.locator(`${METHODS[kind]}boleto`)).toBeAttached();
	await expect(page.locator(`${METHODS[kind]}pix`)).toHaveCount(offered ? 1 : 0);
}

test.use({ storageState: CUSTOMER_STATE });

test.beforeEach(async () => {
	await mock("POST", "reset");
});

test.afterAll(() => {
	setGatewaySettings("pagbank_pix", { access: "everyone" });
	php("delete_option( 'woocommerce_pagbank_access_links' );");
});

for (const kind of ["blocks", "classic"] as CheckoutKind[]) {
	test.describe(`${kind} checkout`, () => {
		test("offers a method for administrators only to them", async ({ browser, page }) => {
			setGatewaySettings("pagbank_pix", { access: "admins" });
			await new Checkout(page, kind).open("test-50");
			await expectPix(page, kind, false);

			const context = await browser.newContext({ storageState: ADMIN_STATE });
			const admin = await context.newPage();

			await new Checkout(admin, kind).open("test-50");
			await expectPix(admin, kind, true);
			await context.close();
		});

		test("offers a method to who opened its link, until it is deleted", async ({ page }) => {
			setGatewaySettings("pagbank_pix", { access: "link" });

			const link = accessLinks<{ id: string; url: string }>("POST", "", {
				title: "Beta",
				gateways: ["pagbank_pix"],
				expires_in_days: 7,
			});
			const checkout = new Checkout(page, kind);

			await checkout.open("test-50");
			await expectPix(page, kind, false);

			await page.goto(link.url);
			expect(page.url()).not.toContain("pagbank_access");

			await checkout.open("test-50");
			await checkout.choose("pagbank_pix");
			await checkout.submit();
			await expectOrderStatus(await waitForOrder(page), "on-hold");

			accessLinks("DELETE", `/${link.id}`);
			await checkout.open("test-50");
			await expectPix(page, kind, false);
			expect((await page.goto(link.url))?.status()).toBe(410);
		});
	});
}
