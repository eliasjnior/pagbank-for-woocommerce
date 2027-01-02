/**
 * Test cards of the sandbox: a button on the card form that opens a popup and fills in the fields.
 *
 * Plain DOM because the classic checkout, without React, and the Blocks checkout share it. The
 * server only sends the cards while the gateway is in sandbox, see `SandboxCards`.
 */

import { formatPreviewNumber } from "./card";

export interface SandboxCard {
	brand: string;
	number: string;
	holder: string;
	expiry: string;
	cvc: string;
	/** Last digits, or the order total the card needs. */
	note: string;
}

export interface SandboxCards {
	labels: Record<"button" | "title" | "intro" | "close", string>;
	scenarios: Array<{
		is_paid: boolean;
		title: string;
		description: string;
		cards: SandboxCard[];
	}>;
}

const MARGIN = 12;
const GAP = 8;

const create = <Tag extends keyof HTMLElementTagNameMap>(
	tag: Tag,
	className: string,
	text = "",
): HTMLElementTagNameMap[Tag] => {
	const element = document.createElement(tag);

	element.className = className;
	element.textContent = text;

	return element;
};

const createButton = (className: string, text = ""): HTMLButtonElement => {
	const button = create("button", className, text);

	button.type = "button";

	return button;
};

/** Below the button, or above it when there is more room there. */
const place = (panel: HTMLElement, button: HTMLElement): void => {
	const anchor = button.getBoundingClientRect();
	const width = document.documentElement.clientWidth;
	const below = window.innerHeight - anchor.bottom - GAP - MARGIN;
	const above = anchor.top - GAP - MARGIN;
	const isBelow = below >= panel.scrollHeight || below >= above;

	panel.style.maxHeight = `${Math.max(isBelow ? below : above, 160)}px`;
	panel.style.left = `${Math.max(MARGIN, Math.min(anchor.left, width - panel.offsetWidth - MARGIN))}px`;
	panel.style.top = `${isBelow ? anchor.bottom + GAP : anchor.top - GAP - panel.offsetHeight}px`;
};

/** Fills the container with the button and its popup. Returns how to undo it. */
export const mountSandboxCards = (
	container: HTMLElement,
	{ labels, scenarios }: SandboxCards,
	onPick: (card: SandboxCard) => void,
): (() => void) => {
	// Without the Popover API the popup would be cut by the payment box.
	if (!("popover" in HTMLElement.prototype)) {
		return () => {};
	}

	const panel = create("div", "pagbank-sandbox-cards__panel");
	const button = createButton("pagbank-sandbox-cards__button");
	const close = createButton("pagbank-sandbox-cards__close", "×");
	const header = create("div", "pagbank-sandbox-cards__header");
	const title = create("strong", "pagbank-sandbox-cards__title", labels.title);

	button.append(
		create("span", "pagbank-sandbox-cards__badge", "Sandbox"),
		create("span", "pagbank-sandbox-cards__label", labels.button),
	);
	button.popoverTargetElement = panel;
	button.setAttribute("aria-haspopup", "dialog");

	panel.popover = "auto";
	panel.setAttribute("role", "dialog");
	panel.setAttribute("aria-label", labels.title);

	close.setAttribute("aria-label", labels.close);
	close.addEventListener("click", () => panel.hidePopover());
	header.append(title, close);
	panel.append(header, create("p", "pagbank-sandbox-cards__intro", labels.intro));

	for (const scenario of scenarios) {
		const section = create(
			"div",
			`pagbank-sandbox-cards__scenario ${scenario.is_paid ? "is-paid" : "is-refused"}`,
		);
		const cards = create("div", "pagbank-sandbox-cards__list");

		for (const card of scenario.cards) {
			const option = createButton("pagbank-sandbox-cards__card");
			const logo = create("span", "pagbank-card-brand");

			logo.dataset.brand = card.brand;
			option.title = formatPreviewNumber(card.number);
			option.setAttribute("aria-label", `${scenario.title}: ${card.brand} ${card.number}`);
			option.append(logo, create("span", "pagbank-sandbox-cards__note", card.note));
			option.addEventListener("click", () => {
				onPick(card);
				panel.hidePopover();
			});
			cards.append(option);
		}

		section.append(
			create("strong", "pagbank-sandbox-cards__name", scenario.title),
			create("span", "pagbank-sandbox-cards__description", scenario.description),
			cards,
		);
		panel.append(section);
	}

	const reposition = () => place(panel, button);

	panel.addEventListener("toggle", (event) => {
		const isOpen = (event as ToggleEvent).newState === "open";
		const change = isOpen ? window.addEventListener : window.removeEventListener;

		change("resize", reposition);
		change("scroll", reposition, true);

		if (isOpen) {
			reposition();
		}
	});

	container.replaceChildren(button, panel);

	return () => {
		window.removeEventListener("resize", reposition);
		window.removeEventListener("scroll", reposition, true);
		container.replaceChildren();
	};
};
