import { execFileSync } from "node:child_process";
import { type Browser, expect, type Locator, type Page, test } from "@playwright/test";
import {
	ADMIN_STATE,
	CARDS,
	Checkout,
	CUSTOMER_STATE,
	editAddress,
	forgetInstallments,
	forgetSavedCards,
	mock,
	restoreProfiles,
	SETTINGS_URL,
	saveProfiles,
	setCheckoutFields,
	setGatewaySettings,
	waitForOrder,
} from "./helpers.ts";

/** The orders of the mock carry a placeholder: this code opens the plugin's page instead. */
const QR_CODE = "e2e/wordpress-org.qrcode.svg";
const PRODUCTS = ["shot-hoodie", "shot-sunglasses"];

let profiles = "";

const wp = (...args: string[]) =>
	execFileSync(
		"docker",
		["compose", "exec", "-T", "-u", "www-data", "wordpress", "wp", ...args],
		{
			encoding: "utf8",
			stdio: ["ignore", "pipe", "pipe"],
		},
	);

const site = (step: "prepare" | "restore") =>
	wp("eval-file", "/repo/e2e/wordpress-org.screenshots.php", step);

const marketplace = (name: string) =>
	execFileSync("./scripts/marketplace.sh", [name], { stdio: ["ignore", "pipe", "pipe"] });

/** Saves the area around the elements, without what belongs to the development site. */
async function shoot(page: Page, number: number, targets: Locator[], hide: string[] = []) {
	const admin = page.url().includes("/wp-admin/");
	// Less than the gap between two cards of the settings.
	const padding = admin ? 14 : 24;

	await page.addStyleTag({
		// The admin uses the font of the system, which on Linux is a different one per component.
		content: `
			${admin ? '@import url("https://fonts.googleapis.com/css2?family=Roboto:wght@400;500;600;700&display=block"); #wpbody :not(.dashicons) { font-family: Roboto, Arial, sans-serif !important; }' : ""}
			${["#wpfooter", ...hide].join()} { display: none !important; }
			html { margin-top: 0 !important; padding-top: 0 !important; }
			* { caret-color: transparent !important; }`,
	});
	await expect(page.locator('[class*="skeleton"]:visible')).toHaveCount(0);
	await page.evaluate(async () => {
		await document.fonts.ready;
		(document.activeElement as HTMLElement | null)?.blur();
		window.scrollTo(0, 0);

		// The admin bar, with the badge of the mock, and other bars that would cover the page.
		for (const element of document.querySelectorAll<HTMLElement>("body *")) {
			if (getComputedStyle(element).position === "fixed") {
				element.style.setProperty("display", "none", "important");
			}
		}
	});
	await page.mouse.move(0, 0);

	const boxes = [];

	for (const target of targets) {
		await expect(target).toBeVisible();
		boxes.push(await target.boundingBox());
	}

	const edges = boxes.filter((box) => box !== null);
	const x = Math.max(0, Math.min(...edges.map((box) => box.x)) - padding);
	const y = Math.max(0, Math.min(...edges.map((box) => box.y)) - padding);

	await page.screenshot({
		path: `wordpress_org_assets/screenshot-${number}.png`,
		fullPage: true,
		animations: "disabled",
		clip: {
			x,
			y,
			width: Math.max(...edges.map((box) => box.x + box.width)) + padding - x,
			height: Math.max(...edges.map((box) => box.y + box.height)) + padding - y,
		},
	});
}

const summary = (page: Page) => page.locator(".wc-block-components-sidebar");
const END_OF_CHECKOUT = [
	"#order-notes",
	".wc-block-checkout__terms",
	".wc-block-checkout__actions",
	".wc-block-checkout__order-notes",
];

/** The payment step next to the summary of the order. */
const shootPayment = (page: Page, number: number) =>
	shoot(
		page,
		number,
		[page.locator("#payment-method"), summary(page)],
		["#contact-fields", "#shipping-fields", "#billing-fields", "#shipping-option"].concat(
			END_OF_CHECKOUT,
		),
	);

const installments = (page: Page) => page.locator('select[id^="pagbank-installments"]:visible');

async function fillCard(page: Page, checkout: Checkout, number: string) {
	await checkout.choose("pagbank_credit_card");
	await checkout.fillCard("pagbank_credit_card", number);
	await page.locator('[id^="pagbank-"][id$="-holder"]:visible').fill("Maria Silva");
}

test.beforeAll(() => {
	test.setTimeout(180_000);
	profiles = saveProfiles();

	if (
		!wp("language", "core", "list", "--language=pt_BR", "--field=status").match(/^(a|ina)ctive/)
	) {
		wp("language", "core", "install", "pt_BR");
		wp("language", "plugin", "install", "woocommerce", "pt_BR");
		wp("language", "theme", "install", "storefront", "pt_BR");
	}

	site("prepare");
	forgetSavedCards();
	forgetInstallments();
});

test.beforeEach(async () => {
	await mock("POST", "reset");
});

test.afterAll(() => {
	forgetSavedCards();
	restoreProfiles(profiles);
	site("restore");
});

test.describe("customer", () => {
	test.use({ storageState: CUSTOMER_STATE });

	test("1: new credit card", async ({ page }) => {
		const checkout = new Checkout(page, "blocks");

		await checkout.open(...PRODUCTS);
		await fillCard(page, checkout, CARDS.approved);
		await installments(page).selectOption("3");
		await shootPayment(page, 1);
	});

	test("2 and 6: saved credit cards", async ({ page }) => {
		const checkout = new Checkout(page, "blocks");

		for (const card of [CARDS.approved, CARDS.challenge]) {
			await checkout.open("test-50");
			await fillCard(page, checkout, card);
			await page.getByRole("checkbox", { name: /salvar cartão/i }).check();
			await checkout.submit();
			await waitForOrder(page);
		}

		await checkout.open(...PRODUCTS);
		await page
			.locator('input[id^="radio-control-wc-payment-method-saved-tokens-"]')
			.first()
			.check();
		await installments(page).selectOption("3");
		await shootPayment(page, 2);

		await page.goto("/my-account/payment-methods/");
		await shoot(page, 6, [page.locator(".hentry")]);
	});

	test("3: Brazilian checkout fields", async ({ page }) => {
		setCheckoutFields({ number_shortcut: true });

		const checkout = new Checkout(page, "blocks");

		await checkout.open(...PRODUCTS);
		// Ticked once an order used the same address for both, which hides the billing form.
		await page.getByRole("checkbox", { name: /mesmo endereço/i }).uncheck();
		await editAddress(page, "blocks");
		await shoot(
			page,
			3,
			[page.locator("#billing-fields"), summary(page)],
			["#contact-fields", "#shipping-fields", "#shipping-option", "#payment-method"].concat(
				END_OF_CHECKOUT,
			),
		);
		setCheckoutFields();
	});

	for (const [number, method] of [
		[4, "pix"],
		[5, "boleto"],
	] as const) {
		test(`${number}: ${method} instructions`, async ({ page }) => {
			const checkout = new Checkout(page, "blocks");

			await page.route(/\/images\/qrcode\//, (route) => route.fulfill({ path: QR_CODE }));
			await checkout.open(...PRODUCTS);
			await checkout.choose(`pagbank_${method}`);
			await checkout.submit();
			await waitForOrder(page);
			await shoot(page, number, [page.locator(`#pagbank-${method}-instructions`)]);
		});
	}
});

test.describe("admin", () => {
	test.use({ storageState: ADMIN_STATE });

	const header = (page: Page) => page.locator(".pagbank-gateway-settings__header");
	const card = (page: Page, title: string) =>
		page.locator(".pagbank-gateway-settings__content > *", {
			has: page.getByRole("heading", { name: title, exact: true }),
		});

	test("7 and 8: credit card settings", async ({ page }) => {
		setGatewaySettings("pagbank_credit_card", { threeds_enabled: "yes" });
		await page.goto(
			"/wp-admin/admin.php?page=wc-settings&tab=checkout&section=pagbank_credit_card",
		);
		await expect(page.locator(".pagbank-connect__status")).toBeVisible();
		await shoot(page, 7, [header(page), card(page, "Configurações gerais")]);
		await shoot(page, 8, [card(page, "Parcelamento"), card(page, "Autenticação 3DS")]);
		setGatewaySettings("pagbank_credit_card", { threeds_enabled: "no" });
	});

	test("9, 10 and 15: general settings", async ({ page }) => {
		const group = (name: string) => page.locator(`.pagbank-field-group--${name}`);

		setCheckoutFields({ number_shortcut: true, postcode_lookup: true });
		await page.goto(SETTINGS_URL);
		await shoot(page, 9, [group("document"), group("number")]);
		await shoot(page, 10, [group("postcode-lookup"), group("phone-country"), group("masks")]);
		await shoot(page, 15, [
			header(page),
			card(page, "Teste do webhook"),
			card(page, "Verificação periódica dos pedidos"),
		]);
		setCheckoutFields();
	});
});

test.describe("marketplace", () => {
	const logInAsVendor = async (page: Page) => {
		await page.goto("/wp-login.php");
		await expect(page.locator("#user_login")).toBeFocused();
		await page.locator("#user_login").fill("vendor1");
		await page.locator("#user_pass").fill("vendor1");
		await page.locator("#wp-submit").click();
		await page.waitForURL((url) => !url.pathname.includes("wp-login"));
	};

	test.afterAll(() => {
		test.setTimeout(180_000);
		marketplace("off");
	});

	/** Buys from vendor 1, so there is a payout to show. */
	const buyFromVendor = async (browser: Browser, baseURL: string | undefined) => {
		const customer = await browser.newContext({ storageState: CUSTOMER_STATE, baseURL });
		const shop = await customer.newPage();
		const checkout = new Checkout(shop, "blocks");

		await checkout.open("mkt-v1-curso", "mkt-v1-caneca");
		await fillCard(shop, checkout, CARDS.approved);
		await checkout.submit();
		await waitForOrder(shop);
		await customer.close();
	};

	test("11 and 12: account and payouts of a Dokan vendor", async ({ page, browser, baseURL }) => {
		test.setTimeout(180_000);
		marketplace("dokan");
		await buyFromVendor(browser, baseURL);
		// Dokan only counts the sale, and the payout, of a completed order.
		wp(
			"eval",
			"foreach ( wc_get_orders( array( 'limit' => 1, 'status' => 'processing' ) ) as $order ) { $order->update_status( 'completed' ); }",
		);
		await logInAsVendor(page);

		const dashboard = page.locator(".dokan-dashboard-wrap");
		await page.goto("/dashboard/settings/payment-manage-pagbank/");
		await shoot(page, 11, [dashboard]);
		await page.goto("/dashboard/withdraw/");
		await page.locator('a[href*="withdraw-requests"]').first().click();
		await page.locator('a[href*="type=approved"]').first().click();
		await expect(dashboard.locator("table")).toBeVisible();
		await shoot(page, 12, [dashboard]);
	});

	test("13 and 14: account and payouts of a WCFM vendor", async ({ page, browser, baseURL }) => {
		test.setTimeout(180_000);
		marketplace("wcfm");
		await buyFromVendor(browser, baseURL);
		await logInAsVendor(page);

		await page.goto("/store-manager/settings/");
		// WCFM opens the first tab by itself, and slides one tab over the other.
		await expect(page.locator("#store_email")).toBeVisible();
		await page.evaluate(() => {
			(window as unknown as { jQuery: { fx: { off: boolean } } }).jQuery.fx.off = true;
		});
		await page.locator("#wcfm_settings_form_payment_head").click();
		await expect(page.locator("#store_email")).toBeHidden();
		// Down to the last item of the menu: the panel keeps the height of the longest tab.
		await shoot(page, 13, [
			page.locator("#wcfm-main-contentainer .wcfm-page-headig").first(),
			page.locator("#wcfm_menu .wcfm_menu_item").last(),
			page.locator(".pagbank-vendor-connect").first(),
		]);
		await page.goto("/store-manager/payments/");
		await shoot(page, 14, [page.locator("#wcfm-main-contentainer")]);
	});
});
