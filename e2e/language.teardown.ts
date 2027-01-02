import { test as teardown } from "@playwright/test";
import { restoreLanguage } from "./helpers.ts";

teardown("the site is back in its language", () => {
	restoreLanguage();
});
