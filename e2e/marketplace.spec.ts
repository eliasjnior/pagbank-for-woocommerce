import { execFileSync } from "node:child_process";
import { expect, test } from "@playwright/test";
import { CARDS, Checkout, CUSTOMER_STATE, mock, waitForOrder } from "./helpers.ts";

const VENDOR_1 = "ACCO_00000000-0000-0000-0000-000000000001";
const VENDOR_2 = "ACCO_00000000-0000-0000-0000-000000000002";
const STORE = "ACCO_00000000-0000-0000-0000-000000000100";

const marketplace = (name: string) =>
	execFileSync("./scripts/marketplace.sh", [name], { stdio: ["ignore", "pipe", "pipe"] });

test.use({ storageState: CUSTOMER_STATE });

test.beforeAll(() => {
	test.setTimeout(120_000);
	marketplace("wcfm");
});

test.afterAll(() => {
	test.setTimeout(120_000);
	marketplace("off");
});

test.beforeEach(async () => {
	await mock("POST", "reset");
});

for (const gateway of ["pagbank_credit_card", "pagbank_pix"] as const) {
	test(`WCFM splits ${gateway} between two vendors and the store`, async ({ page }) => {
		const checkout = new Checkout(page, "blocks");

		await checkout.open("mkt-v1-curso", "mkt-v2-curso");
		await checkout.choose(gateway);

		if (gateway === "pagbank_credit_card") {
			await checkout.fillCard(gateway, CARDS.approved);
		}

		await checkout.submit();
		await waitForOrder(page);

		const [split] = await mock<
			Array<{ receivers: Array<{ account: { id: string }; amount: { value: number } }> }>
		>("GET", "splits");

		expect(
			Object.fromEntries(
				split.receivers.map(({ account, amount }) => [account.id, amount.value]),
			),
		).toEqual({ [VENDOR_1]: 10_800, [VENDOR_2]: 10_800, [STORE]: 2_400 });
	});
}
