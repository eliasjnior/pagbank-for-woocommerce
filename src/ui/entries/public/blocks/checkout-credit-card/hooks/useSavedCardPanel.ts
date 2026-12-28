/**
 * Place for the content of a saved card right under its option.
 *
 * WooCommerce renders it after the whole list, detached from the selected card.
 *
 * @package PagBank_WooCommerce
 */

import { useLayoutEffect, useState } from "react";

/** Element under the option of the token, null when WooCommerce's markup is not the expected one. */
export const useSavedCardPanel = (token: string): HTMLElement | null => {
	const [panel, setPanel] = useState<HTMLElement | null>(null);

	useLayoutEffect(() => {
		const option = document
			.getElementById(`radio-control-wc-payment-method-saved-tokens-${token}`)
			?.closest("label");

		if (!option) {
			setPanel(null);
			return;
		}

		const element = document.createElement("div");
		element.className = "pagbank-saved-card-panel";
		option.after(element);
		setPanel(element);

		return () => element.remove();
	}, [token]);

	return panel;
};
