/**
 * Country selector of a phone field, on both checkouts and in My Account.
 *
 * The field of the form stays on the page, hidden, and keeps the whole number:
 * as before for Brazil, and with the "+" and the country code for the others.
 * The customer types in a field of ours, which only has the national number.
 */

import { applyFieldMask, formatPhone } from "./masks";

export interface PhoneCountryConfig {
	/** The fields that have the selector. */
	fields: Array<"cellphone" | "phone">;
	/** Country code, name and calling code, in the order of the list. */
	countries: Array<[string, string, string]>;
	/** URL of the folder with the flags. */
	flags: string;
	labels: { country: string; search: string; empty: string };
}

interface PhoneField {
	/** Country of the address, the first choice for a number without a code. */
	addressCountry: () => string;
	/** Whether a Brazilian number is formatted while the customer types. */
	isFormatted: boolean;
	setValue: (input: HTMLInputElement, value: string) => void;
}

const BRAZIL = "BR";
/** Which country a code shared by several stands for. */
const MAIN_COUNTRIES = ["US", "GB", "IT", "RU", "NO", "MA", "AU", "FI", "GP"];

const digitsOf = (value: string): string => value.replace(/\D/g, "");
const searchable = (value: string): string =>
	value.normalize("NFD").replace(/\p{M}/gu, "").toLowerCase();

const plainSetValue = (input: HTMLInputElement, value: string): void => {
	input.value = value;
};

const syncs = new WeakMap<HTMLInputElement, () => void>();
let lastId = 0;

/** Split "+351 912 345 678" into its country and the rest; null without a known code. */
export const parsePhone = (
	value: string,
	countries: PhoneCountryConfig["countries"],
	current: string,
): { country: string; national: string } | null => {
	if (!value.trim().startsWith("+")) {
		return null;
	}

	const digits = digitsOf(value);
	const longest = Math.max(
		0,
		...countries.map(([, , code]) => (digits.startsWith(code) ? code.length : 0)),
	);
	const matches = countries
		.filter(([, , code]) => code.length === longest && digits.startsWith(code))
		.map(([country]) => country);

	if (!longest) {
		return null;
	}

	const country =
		[current, ...MAIN_COUNTRIES].find((candidate) => matches.includes(candidate)) ?? matches[0];
	// Keep the punctuation of the national part.
	let seen = 0;
	let start = 0;

	while (seen < longest) {
		if (/\d/.test(value[start])) {
			seen++;
		}
		start++;
	}

	return { country, national: value.slice(start).replace(/^[\s-]+/, "") };
};

/** Add the selector to a field, or bring it up to date with what else changed the field. */
export const syncPhoneCountry = (
	input: HTMLInputElement,
	config: PhoneCountryConfig,
	{ addressCountry, isFormatted, setValue }: PhoneField,
): void => {
	const known = syncs.get(input);

	if (known) {
		known();
		return;
	}

	const { countries, labels } = config;
	const findCountry = (code: string) => countries.find(([country]) => country === code);
	const listId = `pagbank-phone-countries-${++lastId}`;

	const wrapper = document.createElement("div");
	const button = document.createElement("button");
	const flag = document.createElement("img");
	const visible = document.createElement("input");
	const popup = document.createElement("div");
	const search = document.createElement("input");
	const list = document.createElement("ul");

	let country = "";
	let written: string | null = null;
	let active = 0;
	let isChosen = false;
	let address = addressCountry();
	let shown = countries;

	wrapper.className = "pagbank-phone";
	button.type = "button";
	button.className = "pagbank-phone__country";
	button.setAttribute("aria-haspopup", "listbox");
	button.setAttribute("aria-expanded", "false");
	flag.alt = "";
	button.append(flag);

	visible.type = "tel";
	visible.className = `${input.className} pagbank-phone__number`;
	visible.setAttribute("autocomplete", "tel-national");
	visible.required = input.required;
	visible.setAttribute(
		"aria-label",
		input.labels?.[0]?.textContent?.trim() || input.getAttribute("aria-label") || "",
	);

	popup.className = "pagbank-phone__popup";
	popup.hidden = true;
	search.type = "text";
	search.className = "pagbank-phone__search";
	search.placeholder = labels.search;
	search.autocomplete = "off";
	search.setAttribute("role", "combobox");
	search.setAttribute("aria-expanded", "true");
	search.setAttribute("aria-controls", listId);
	search.setAttribute("aria-label", labels.search);
	list.id = listId;
	list.className = "pagbank-phone__list";
	list.setAttribute("role", "listbox");
	list.setAttribute("aria-label", labels.country);
	popup.append(search, list);
	wrapper.append(button, visible, popup);

	const flagUrl = (code: string) => `${config.flags}${code}.svg`;

	const setCountry = (code: string) => {
		const found = findCountry(code) ?? findCountry(BRAZIL) ?? countries[0];

		if (country !== found[0]) {
			[country] = found;
			flag.src = flagUrl(country);
			button.setAttribute("aria-label", `${labels.country}: ${found[1]}`);
		}
	};

	const formatVisible = () => {
		if (country === BRAZIL && isFormatted) {
			applyFieldMask(visible, "cellphone", false, plainSetValue);
		}
	};

	const write = () => {
		const national = visible.value.trim();
		// Without a code, every reader takes the number as one of the address.
		const isPlain = country === BRAZIL && addressCountry() === BRAZIL;

		written =
			!digitsOf(national) || isPlain ? national : `+${findCountry(country)?.[2]} ${national}`;

		if (input.value !== written) {
			setValue(input, written);
			// A mask of the page may have formatted it.
			written = input.value;
		}
	};

	const read = () => {
		if (input.value === written) {
			if (!isChosen && !visible.value) {
				setCountry(addressCountry());
			}
			return;
		}

		const parsed = parsePhone(input.value, countries, country);

		written = input.value;
		setCountry(parsed?.country ?? addressCountry());
		visible.value = parsed?.national ?? input.value;

		if (country === BRAZIL && isFormatted) {
			visible.value = formatPhone(visible.value);
		}
	};

	const highlight = (index: number) => {
		active = Math.max(0, Math.min(index, shown.length - 1));

		for (const [position, option] of [...list.children].entries()) {
			option.classList.toggle("is-active", position === active && shown.length > 0);
		}

		const option = list.children[active];

		search.setAttribute("aria-activedescendant", option?.id ?? "");
		option?.scrollIntoView({ block: "nearest" });
	};

	const render = () => {
		const text = searchable(search.value.trim());
		const number = digitsOf(text);

		shown = countries.filter(
			([, name, code]) =>
				searchable(name).includes(text) || (number !== "" && code.startsWith(number)),
		);
		list.replaceChildren(
			...shown.map(([code, name, calling]) => {
				const option = document.createElement("li");
				const image = document.createElement("img");
				const label = document.createElement("span");
				const dial = document.createElement("span");

				option.id = `${listId}-${code}`;
				option.dataset.country = code;
				option.setAttribute("role", "option");
				option.setAttribute("aria-selected", String(code === country));
				image.alt = "";
				image.loading = "lazy";
				image.src = flagUrl(code);
				label.textContent = name;
				dial.className = "pagbank-phone__code";
				dial.textContent = `+${calling}`;
				option.append(image, label, dial);

				return option;
			}),
		);

		if (!shown.length) {
			const empty = document.createElement("li");

			empty.textContent = labels.empty;
			list.append(empty);
		}

		highlight(
			text
				? 0
				: Math.max(
						0,
						shown.findIndex(([code]) => code === country),
					),
		);
	};

	const toggle = (isOpen: boolean) => {
		popup.hidden = !isOpen;
		button.setAttribute("aria-expanded", String(isOpen));

		if (isOpen) {
			search.value = "";
			render();
			search.focus();
		}
	};

	const choose = (code: string | undefined) => {
		if (!code) {
			return;
		}

		isChosen = true;
		setCountry(code);
		formatVisible();
		write();
		toggle(false);
		visible.focus();
	};

	button.addEventListener("click", () => toggle(Boolean(popup.hidden)));
	search.addEventListener("input", render);
	search.addEventListener("keydown", (event) => {
		const moves: Record<string, () => void> = {
			ArrowDown: () => highlight(active + 1),
			ArrowUp: () => highlight(active - 1),
			// It would place the order.
			Enter: () => choose(shown[active]?.[0]),
			Escape: () => {
				toggle(false);
				button.focus();
			},
		};

		if (moves[event.key]) {
			event.preventDefault();
			moves[event.key]();
		}
	});
	// The search keeps the focus while the mouse chooses.
	list.addEventListener("mousedown", (event) => event.preventDefault());
	list.addEventListener("click", (event) =>
		choose((event.target as Element).closest<HTMLElement>("[data-country]")?.dataset.country),
	);
	wrapper.addEventListener("focusout", (event) => {
		if (!wrapper.contains(event.relatedTarget as Node | null)) {
			toggle(false);
			// Both checkouts validate a field when the customer leaves it.
			input.dispatchEvent(new Event("blur"));
			input.dispatchEvent(new Event("focusout", { bubbles: true }));
			input.dispatchEvent(new Event("change", { bubbles: true }));
		}
	});
	visible.addEventListener("input", () => {
		const parsed = parsePhone(visible.value, countries, country);

		// A whole international number, pasted or filled in by the browser.
		if (parsed?.national) {
			setCountry(parsed.country);
			visible.value = parsed.national;
		}

		formatVisible();
		write();
	});

	// Its events are not those of a field of the form, such as the ones the masks wait for.
	for (const type of ["input", "change"]) {
		wrapper.addEventListener(type, (event) => event.stopPropagation());
	}

	input.classList.add("pagbank-phone-original");
	input.tabIndex = -1;
	input.setAttribute("aria-hidden", "true");
	input.setAttribute("autocomplete", "off");
	// The label and the checkout, after an error, focus the field of the form.
	input.addEventListener("focus", () => visible.focus());
	input.addEventListener("input", read);
	input.after(wrapper);

	syncs.set(input, () => {
		// React may have replaced what is around the field.
		if (!wrapper.isConnected) {
			input.after(wrapper);
		}
		read();

		// A Brazilian number only needs its code in a foreign address.
		if (address !== addressCountry()) {
			address = addressCountry();
			write();
		}
	});
	read();
};
