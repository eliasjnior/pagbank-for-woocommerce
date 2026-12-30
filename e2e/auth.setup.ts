import { execFileSync } from "node:child_process";
import { expect, test as setup } from "@playwright/test";
import {
	ADMIN_STATE,
	COMPANY_STATE,
	CUSTOMER_STATE,
	forgetSavedCards,
	setGatewaySettings,
	useEnglish,
} from "./helpers.ts";

setup("the site uses the mock", () => {
	const mode = execFileSync("./scripts/pagbank-mode.sh", ["status"], { encoding: "utf8" }).trim();

	expect(mode, "Run `pnpm pagbank mock` first: these tests never call the real API").toBe("mock");

	useEnglish();
	setGatewaySettings("pagbank_credit_card", {
		threeds_enabled: "no",
		installments_enabled: "no",
	});
	forgetSavedCards();
});

for (const [login, password, file] of [
	["customer", "customer", CUSTOMER_STATE],
	["company", "company", COMPANY_STATE],
	["wordpress", "wordpress", ADMIN_STATE],
]) {
	setup(`log in as ${login}`, async ({ page }) => {
		await page.goto("/wp-login.php");
		// WordPress moves the focus here shortly after the load, stealing what is being typed.
		await expect(page.locator("#user_login")).toBeFocused();
		await page.locator("#user_login").fill(login);
		await page.locator("#user_pass").fill(password);
		await page.locator("#wp-submit").click();
		await page.waitForURL((url) => !url.pathname.includes("wp-login"));
		await page.context().storageState({ path: file });
	});
}
