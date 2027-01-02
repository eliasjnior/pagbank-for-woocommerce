/**
 * Live behavior of the card form on the classic checkout and My Account: brand detection, the
 * illustrated card and the saved card whose row opens.
 */

import jQuery from "jquery";
import { detectCardBrand, formatPreviewNumber } from "@/shared/card";

const FORM = ".pagbank-card-form";

const setText = (form: Element, selector: string, value: string): void => {
	const element = form.querySelector<HTMLElement>(selector);

	if (element) {
		element.textContent = value.trim() || (element.dataset.placeholder ?? "");
	}
};

const updatePreview = (form: Element): void => {
	const readField = (field: string): string =>
		form.querySelector<HTMLInputElement>(`.wc-credit-card-form-card-${field}`)?.value ?? "";

	const number = readField("number");
	const brand = detectCardBrand(number);

	form.querySelectorAll<HTMLElement>(
		".pagbank-card-preview, .pagbank-card-cell--number .pagbank-card-brand",
	).forEach((element) => {
		element.dataset.brand = brand;
	});

	setText(form, ".pagbank-card-preview__number", formatPreviewNumber(number));
	setText(form, ".pagbank-card-preview__holder", readField("holder"));
	setText(form, ".pagbank-card-preview__expiry", readField("expiry").replace(/\s/g, ""));
	setText(form, ".pagbank-card-preview__cvc", readField("cvc"));
};

/** Open the form inside the row of the selected card. */
const openSelectedCard = (list: Element): void => {
	const form = list.parentElement?.querySelector(FORM);
	const selected = list.querySelector("input:checked")?.closest("li");

	// Without saved cards WooCommerce removes the row, and the form would go with it.
	if (!form || !selected || list.getAttribute("data-count") === "0") {
		return;
	}

	list.querySelectorAll("li").forEach((row) => {
		row.classList.toggle("is-selected", row === selected);
	});

	if (form.parentElement !== selected) {
		selected.append(form);
	}
};

const refresh = (): void => {
	document
		.querySelectorAll(".pagbank-saved-cards .wc-saved-payment-methods")
		.forEach(openSelectedCard);
	document.querySelectorAll(FORM).forEach(updatePreview);
};

export const initCardForm = (): void => {
	// WooCommerce's mask writes the value on its own, which only fires `keyup` and `change`.
	jQuery(document.body)
		.on("input keyup change", `${FORM} input`, (event) => {
			const form = (event.currentTarget as Element).closest(FORM);

			if (form) {
				updatePreview(form);
			}
		})
		.on("focusin focusout", `${FORM} .wc-credit-card-form-card-cvc`, (event) => {
			(event.currentTarget as Element)
				.closest(FORM)
				?.querySelector(".pagbank-card-preview")
				?.classList.toggle("is-flipped", event.type === "focusin");
		})
		.on(
			"change",
			".pagbank-saved-cards .woocommerce-SavedPaymentMethods-tokenInput",
			(event) => {
				const list = (event.currentTarget as Element).closest(".wc-saved-payment-methods");

				if (list) {
					openSelectedCard(list);
				}
			},
		)
		.on("updated_checkout wc-credit-card-form-init", refresh);

	refresh();
};
