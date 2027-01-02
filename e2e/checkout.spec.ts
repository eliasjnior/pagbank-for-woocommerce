import { expect, test } from "@playwright/test";
import {
	CARDS,
	Checkout,
	type CheckoutKind,
	CUSTOMER_STATE,
	expectOrderStatus,
	type MockOrder,
	mock,
	mockOrder,
	orderMeta,
	php,
	runRefundRetries,
	setGatewaySettings,
	waitForOrder,
} from "./helpers.ts";

test.use({ storageState: CUSTOMER_STATE });

test.beforeEach(async () => {
	await mock("POST", "reset");
});

for (const kind of ["blocks", "classic"] as CheckoutKind[]) {
	test.describe(`${kind} checkout`, () => {
		test("credit card approved", async ({ page }) => {
			const checkout = new Checkout(page, kind);

			await checkout.open("test-1999");
			await checkout.choose("pagbank_credit_card");
			await checkout.fillCard("pagbank_credit_card", CARDS.approved);
			await checkout.submit();

			const id = await waitForOrder(page);
			const { charges } = await mockOrder(id);

			await expectOrderStatus(id, "processing");
			expect(charges?.[0].amount.value).toBe(1999);
		});

		test("credit card declined, then paid with another card", async ({ page }) => {
			const checkout = new Checkout(page, kind);

			await checkout.open("test-50");
			await checkout.choose("pagbank_credit_card");
			await checkout.fillCard("pagbank_credit_card", CARDS.declined);
			await checkout.submit();
			await expect(checkout.error.first()).toBeVisible();

			await checkout.open("test-50");
			await checkout.choose("pagbank_credit_card");
			await checkout.fillCard("pagbank_credit_card", CARDS.approved);
			await checkout.submit();
			await expectOrderStatus(await waitForOrder(page), "processing");
		});

		for (const [answer, status] of [
			["paid", "processing"],
			["declined", "failed"],
		]) {
			test(`credit card under review, then ${answer}`, async ({ page }) => {
				const checkout = new Checkout(page, kind);

				await mock("POST", "faults/card-in-review");
				await checkout.open("test-50");
				await checkout.choose("pagbank_credit_card");
				await checkout.fillCard("pagbank_credit_card", CARDS.approved);
				await checkout.submit();

				const id = await waitForOrder(page);

				await expectOrderStatus(id, "on-hold");
				expect(
					php(`echo wc_get_order( ${id} )->get_date_paid() ? "paid" : "unpaid";`),
				).toBe("unpaid");
				await mock("POST", `orders/${(await mockOrder(id)).id}/${answer}`);
				await expectOrderStatus(id, status);
			});
		}

		test("Pix paid through the webhook", async ({ page }) => {
			const checkout = new Checkout(page, kind);

			await checkout.open("test-50");
			await checkout.choose("pagbank_pix");
			await checkout.submit();

			const id = await waitForOrder(page);

			await expectOrderStatus(id, "on-hold");
			await mock("POST", `orders/${(await mockOrder(id)).id}/paid`);
			await expectOrderStatus(id, "processing");
		});

		test("Pix refused because the account has no key", async ({ page }) => {
			const checkout = new Checkout(page, kind);

			await mock("POST", "faults/pix-key");
			await checkout.open("test-50");
			await checkout.choose("pagbank_pix");
			await checkout.submit();
			await expect(checkout.error.first()).toBeVisible();
		});

		test("boleto cancelled through the webhook", async ({ page }) => {
			const checkout = new Checkout(page, kind);

			await checkout.open("test-50");
			await checkout.choose("pagbank_boleto");
			await checkout.submit();

			const id = await waitForOrder(page);

			await expectOrderStatus(id, "on-hold");
			await mock("POST", `orders/${(await mockOrder(id)).id}/canceled`);
			await expectOrderStatus(id, "cancelled");
		});

		test("Pay with PagBank", async ({ page }) => {
			const checkout = new Checkout(page, kind);

			await checkout.open("test-50");
			await checkout.choose("pagbank_pay_with_pagbank");
			await checkout.submit();

			const id = await waitForOrder(page);

			await expectOrderStatus(id, "on-hold");
			await mock("POST", `orders/${(await mockOrder(id)).id}/paid`);
			await expectOrderStatus(id, "processing");
		});

		test("Checkout PagBank pays on the hosted page and comes back", async ({ page }) => {
			const checkout = new Checkout(page, kind);

			await checkout.open("test-1999");
			await checkout.choose("pagbank_checkout");
			await checkout.submit();
			await page.waitForURL(/\/pagamento\?code=CHEC_/);
			await expect(page.getByText(/19,99/)).toBeVisible();
			await page.getByRole("button", { name: "Pay", exact: true }).click();
			await expectOrderStatus(await waitForOrder(page), "processing");
		});

		test.describe("3D Secure", () => {
			test.beforeAll(() => {
				setGatewaySettings("pagbank_credit_card", {
					threeds_enabled: "yes",
					threeds_allow_unauthenticated: "no",
				});
			});

			test.afterAll(() => {
				setGatewaySettings("pagbank_credit_card", { threeds_enabled: "no" });
			});

			test("challenge accepted", async ({ page }) => {
				const checkout = new Checkout(page, kind);

				// PagBank's SDK asks with confirm() in the sandbox.
				page.on("dialog", (dialog) => dialog.accept());
				await checkout.open("test-50");
				await checkout.choose("pagbank_credit_card");
				await checkout.fillCard("pagbank_credit_card", CARDS.challenge);
				await checkout.submit();

				const id = await waitForOrder(page);
				const { charges } = await mockOrder(id);

				await expectOrderStatus(id, "processing");
				expect(charges?.[0].payment_method.authentication_method).toMatchObject({
					status: "AUTHENTICATED",
				});
			});

			test("payment without authentication is cancelled", async ({ page }) => {
				const checkout = new Checkout(page, kind);

				page.on("dialog", (dialog) => dialog.accept());
				await checkout.open("test-50");
				await checkout.choose("pagbank_credit_card");
				await checkout.fillCard("pagbank_credit_card", CARDS.notAuthenticated);
				await checkout.submit();
				await expect(checkout.error.first()).toBeVisible();

				const [order] = await mock<Array<{ charges: Array<{ status: string }> }>>(
					"GET",
					"orders",
				);

				expect(order.charges[0].status).toBe("CANCELED");
			});

			test("card declined, then paid by Pix", async ({ page }) => {
				const checkout = new Checkout(page, kind);

				await mock("POST", "faults/card-no-funds");
				await checkout.open("test-50");
				await checkout.choose("pagbank_credit_card");
				await checkout.fillCard("pagbank_credit_card", CARDS.frictionless);
				await checkout.submit();
				await expect(checkout.error.first()).toBeVisible({ timeout: 20_000 });

				const [{ reference_id }] = await mock<Array<{ reference_id: string }>>(
					"GET",
					"orders",
				);

				await checkout.choose("pagbank_pix");
				await checkout.submit();

				const id = await waitForOrder(page);

				// The same order, still carrying the requirement of the card.
				expect(id).toBe(Number.parseInt(reference_id, 10));
				expect(orderMeta(id, "_pagbank_threeds_required")).toBe("yes");
				await expectOrderStatus(id, "on-hold");
				await mock("POST", `orders/${(await mockOrder(id)).id}/paid`);
				await expectOrderStatus(id, "processing");
			});

			for (const gateway of ["pagbank_pay_with_pagbank", "pagbank_checkout"]) {
				test(`payment without authentication, then paid with ${gateway}`, async ({
					page,
				}) => {
					const checkout = new Checkout(page, kind);

					page.on("dialog", (dialog) => dialog.accept());
					await checkout.open("test-50");
					await checkout.choose("pagbank_credit_card");
					await checkout.fillCard("pagbank_credit_card", CARDS.notAuthenticated);
					await checkout.submit();
					await expect(checkout.error.first()).toBeVisible({ timeout: 20_000 });

					const [refused] = await mock<MockOrder[]>("GET", "orders");
					const id = Number.parseInt(refused.reference_id, 10);

					await expectOrderStatus(id, "failed");
					await checkout.choose(gateway);
					await checkout.submit();

					if (gateway === "pagbank_checkout") {
						await page.waitForURL(/\/pagamento\?code=CHEC_/);
						await expectOrderStatus(id, "pending");
						await mock("POST", `orders/${refused.id}/webhook`);
						await expectOrderStatus(id, "pending");
						await page.getByRole("button", { name: "Pay", exact: true }).click();
						expect(await waitForOrder(page)).toBe(id);
					} else {
						expect(await waitForOrder(page)).toBe(id);
						await expectOrderStatus(id, "on-hold");
						await mock("POST", `orders/${refused.id}/webhook`);
						await expectOrderStatus(id, "on-hold");
						await mock("POST", `orders/${(await mockOrder(id)).id}/paid`);
					}

					await expectOrderStatus(id, "processing");
					expect(orderMeta(id, "_pagbank_charge_id")).toBe(
						(await mockOrder(id)).charges?.[0].id,
					);
				});
			}

			// Production refuses to refund a charge in its first minute.
			test("payment without authentication is cancelled later when PagBank refuses at first", async ({
				page,
			}) => {
				const checkout = new Checkout(page, kind);
				const charge = async () =>
					(
						await mock<Array<{ reference_id: string; charges: [{ status: string }] }>>(
							"GET",
							"orders",
						)
					)[0];

				page.on("dialog", (dialog) => dialog.accept());
				await mock("POST", "faults/refund-too-early");
				await checkout.open("test-50");
				await checkout.choose("pagbank_credit_card");
				await checkout.fillCard("pagbank_credit_card", CARDS.notAuthenticated);
				await checkout.submit();
				await expect(checkout.error.first()).toBeVisible();

				const { reference_id, charges } = await charge();
				const id = Number.parseInt(reference_id, 10);

				expect(charges[0].status).toBe("PAID");
				await expectOrderStatus(id, "failed");

				runRefundRetries();
				expect((await charge()).charges[0].status).toBe("CANCELED");
				await expectOrderStatus(id, "failed");
			});

			test("debit card", async ({ page }) => {
				const checkout = new Checkout(page, kind);

				await checkout.open("test-50");
				await checkout.choose("pagbank_debit_card");
				await checkout.fillCard("pagbank_debit_card", CARDS.frictionless);
				await checkout.submit();
				await expectOrderStatus(await waitForOrder(page), "processing");
			});

			test("debit card declined when the customer refuses the challenge", async ({
				page,
			}) => {
				const checkout = new Checkout(page, kind);

				page.on("dialog", (dialog) => dialog.dismiss());
				await checkout.open("test-50");
				await checkout.choose("pagbank_debit_card");
				await checkout.fillCard("pagbank_debit_card", CARDS.challenge);
				await checkout.submit();
				await expect(checkout.error.first()).toBeVisible();

				const [order] = await mock<Array<{ charges: Array<{ status: string }> }>>(
					"GET",
					"orders",
				);

				expect(order.charges[0].status).toBe("DECLINED");
			});

			test("debit card without 3DS never reaches PagBank", async ({ page }) => {
				const checkout = new Checkout(page, kind);

				await checkout.open("test-50");
				await checkout.choose("pagbank_debit_card");
				await checkout.fillCard("pagbank_debit_card", CARDS.approved);
				await checkout.submit();
				await expect(checkout.error.first()).toBeVisible();
				expect(await mock("GET", "orders")).toEqual([]);
			});
		});
	});
}
