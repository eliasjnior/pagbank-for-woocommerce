import { expect, type Page, test } from "@playwright/test";
import { TEST_CARDS } from "../dev/pagbank-mock/src/cards.ts";
import {
	Checkout,
	type CheckoutKind,
	CUSTOMER_STATE,
	expectOrderStatus,
	type MockOrder,
	mock,
	mockOrder,
	php,
	setGatewaySettings,
	waitForOrder,
} from "./helpers.ts";

type CardGateway = "pagbank_credit_card" | "pagbank_debit_card";

const setThreeDS = (enabled: boolean, allowUnauthenticated = false) =>
	setGatewaySettings("pagbank_credit_card", {
		threeds_enabled: enabled ? "yes" : "no",
		threeds_allow_unauthenticated: allowUnauthenticated ? "yes" : "no",
	});

const setPrice = (price: string) =>
	php(
		`$p = wc_get_product( wc_get_product_id_by_sku( 'test-50' ) ); $p->set_regular_price( '${price}' ); $p->save();`,
	);

const popupButton = (page: Page) => page.locator(".pagbank-sandbox-cards__button:visible");
const popup = (page: Page) => page.locator(".pagbank-sandbox-cards__panel:popover-open");

async function pick(page: Page, scenario: string) {
	// The classic checkout slides from one form to the other.
	await expect(popupButton(page)).toHaveCount(1);
	await popupButton(page).click();
	await popup(page)
		.locator(".pagbank-sandbox-cards__scenario", {
			has: page.getByText(scenario, { exact: true }),
		})
		.locator(".pagbank-sandbox-cards__card")
		.first()
		.click();
	await expect(popup(page)).toHaveCount(0);
}

test.use({ storageState: CUSTOMER_STATE });

test.beforeEach(async () => {
	await mock("POST", "reset");
});

test.afterAll(() => {
	setThreeDS(false);
	setPrice("50");
});

/** What each group of cards must do: the status of the charge, or null when none is made. */
const CASES: Array<{
	kind: CheckoutKind;
	gateway: CardGateway;
	threeds?: "required" | "optional";
	outcomes: Array<[scenario: string, isPaid: boolean, charge: string | null, price?: string]>;
}> = [
	...(["blocks", "classic"] as const).map((kind) => ({
		kind,
		gateway: "pagbank_credit_card" as const,
		outcomes: [
			["Payment approved", true, "PAID"],
			["Declined by the bank", false, "DECLINED"],
		] as Array<[string, boolean, string]>,
	})),
	{
		kind: "blocks",
		gateway: "pagbank_credit_card",
		threeds: "required",
		outcomes: [
			["Approved without confirmation", true, "PAID"],
			["Approved with confirmation", true, "PAID"],
			["Not authenticated", false, "CANCELED"],
			["Card without 3DS", false, null],
			["Declined by the bank", false, "DECLINED", "40.01"],
		],
	},
	{
		kind: "classic",
		gateway: "pagbank_credit_card",
		threeds: "optional",
		outcomes: [
			["Not authenticated", true, "PAID"],
			["Card without 3DS", true, "PAID"],
			["Declined by the bank", false, "DECLINED"],
		],
	},
	{
		kind: "classic",
		gateway: "pagbank_debit_card",
		outcomes: [
			["Approved without confirmation", true, "PAID"],
			["Approved with confirmation", true, "PAID"],
			["Not authenticated", false, "DECLINED"],
			["Card without 3DS", false, null],
			["Declined by the bank", false, "DECLINED", "40.01"],
		],
	},
];

for (const { kind, gateway, threeds, outcomes } of CASES) {
	const name = gateway === "pagbank_debit_card" ? "debit" : `credit, 3DS ${threeds ?? "off"}`;

	for (const [scenario, isPaid, charge, price] of outcomes) {
		test(`${kind} checkout, ${name}: ${scenario}`, async ({ page }) => {
			setThreeDS(threeds !== undefined, threeds === "optional");
			setPrice(price ?? "50");
			page.on("dialog", (dialog) => dialog.accept());

			const checkout = new Checkout(page, kind);

			await checkout.open("test-50");
			await checkout.choose(gateway);
			await pick(page, scenario);
			await checkout.submit();

			if (isPaid) {
				const id = await waitForOrder(page);

				await expectOrderStatus(id, "processing");
				expect((await mockOrder(id)).charges?.[0].status).toBe(charge);
				return;
			}

			await expect(checkout.error.first()).toBeVisible();
			expect(
				(await mock<MockOrder[]>("GET", "orders")).map(
					({ charges }) => charges?.[0].status,
				),
			).toEqual(charge === null ? [] : [charge]);
		});
	}
}

test("every card of the popup is in the lists of PagBank, and fills in the form", async ({
	page,
}) => {
	setThreeDS(false);
	setPrice("50");

	const checkout = new Checkout(page, "blocks");

	await checkout.open("test-50");

	for (const gateway of ["pagbank_credit_card", "pagbank_debit_card"]) {
		await checkout.choose(gateway);
		await popupButton(page).click();

		const count = await popup(page).locator(".pagbank-sandbox-cards__card").count();

		await page.keyboard.press("Escape");

		for (let index = 0; index < count; index++) {
			await popupButton(page).click();

			const card = popup(page).locator(".pagbank-sandbox-cards__card").nth(index);
			const number = (await card.getAttribute("aria-label"))?.match(/\d+$/)?.[0] ?? "";

			await card.click();

			const field = (id: string) => page.locator(`[id^="pagbank-"][id$="-${id}"]:visible`);

			expect(
				TEST_CARDS.map((testCard) => testCard.number),
				number,
			).toContain(number);
			expect((await field("number").inputValue()).replaceAll(" ", "")).toBe(number);
			await expect(field("holder")).toHaveValue("Jose da Silva");
			await expect(field("expiry")).toHaveValue("12/30");
			await expect(field("cvc")).toHaveValue(number.length === 15 ? "1234" : "123");
		}
	}
});

test("fills in the form of My Account", async ({ page }) => {
	setThreeDS(false);
	await page.goto("/my-account/add-payment-method/");
	await pick(page, "Payment approved");
	await expect(page.locator("#pagbank_credit_card-card-number")).toHaveValue(
		"4539 6206 5992 2097",
	);
});
