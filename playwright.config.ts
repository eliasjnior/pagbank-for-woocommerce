import { existsSync } from "node:fs";
import { defineConfig, devices } from "@playwright/test";

if (existsSync(".env")) {
	process.loadEnvFile(".env");
}

export default defineConfig({
	testDir: "e2e",
	outputDir: "logs/e2e",
	// One site, one mock and one cart: tests that run together would see each other's orders.
	workers: 1,
	timeout: 40_000,
	expect: { timeout: 10_000 },
	forbidOnly: Boolean(process.env.CI),
	retries: process.env.CI ? 1 : 0,
	reporter: process.env.CI
		? [["github"], ["list"], ["json", { outputFile: "logs/e2e-report.json" }]]
		: "list",
	use: {
		baseURL: process.env.WP_URL ?? "http://wordpress.localhost",
		trace: "retain-on-failure",
		screenshot: "only-on-failure",
	},
	projects: [
		{ name: "setup", testMatch: /.*\.setup\.ts/, teardown: "language" },
		{ name: "language", testMatch: /.*\.teardown\.ts/ },
		{
			name: "chromium",
			use: { ...devices["Desktop Chrome"], viewport: { width: 1280, height: 1000 } },
			dependencies: ["setup"],
		},
	],
});
