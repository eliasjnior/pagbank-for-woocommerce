import { defineConfig } from "@playwright/test";
import base from "./playwright.config.ts";

/** Takes the screenshots of the WordPress.org page: `pnpm screenshots`. */
export default defineConfig({
	...base,
	timeout: 60_000,
	retries: 0,
	projects: [
		{ name: "setup", testMatch: /.*\.setup\.ts/, teardown: "language" },
		{ name: "language", testMatch: /.*\.teardown\.ts/ },
		{
			name: "screenshots",
			testMatch: /wordpress-org\.screenshots\.ts/,
			use: {
				viewport: { width: 1280, height: 1000 },
				deviceScaleFactor: 2,
				actionTimeout: 10_000,
				// Hinting spreads the letters unevenly at this scale.
				launchOptions: { args: ["--font-render-hinting=none"] },
				locale: "pt-BR",
				timezoneId: "America/Sao_Paulo",
			},
			dependencies: ["setup"],
		},
	],
});
