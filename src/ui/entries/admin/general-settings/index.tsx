/**
 * General settings entry point.
 *
 * @package PagBank_WooCommerce
 */

import { createRoot } from "react-dom/client";
import { QueryProvider } from "../gateway-settings/providers";
import { GeneralSettingsApp } from "./GeneralSettingsApp";

const init = () => {
	const container = document.getElementById("pagbank-general-settings-root");

	if (!container) {
		return;
	}

	createRoot(container).render(
		<QueryProvider>
			<GeneralSettingsApp />
		</QueryProvider>,
	);
};

if (document.readyState === "loading") {
	document.addEventListener("DOMContentLoaded", init);
} else {
	init();
}
