/**
 * Fills in the address from the postal code (CEP), on both checkouts.
 *
 * It is only a help: whatever goes wrong, the customer types the address as
 * usual, without an error message. Meanwhile the fields show that they are
 * loading, and the store may hide them until there is a postal code.
 */

export interface LookupConfig {
	url: string;
	nonce: string;
	/** Whether the address only shows up after the postal code. */
	hide_address: boolean;
	/** Texts below the postal code, before it is complete and during the lookup. */
	hint: string;
	loading: string;
}

const FIELDS = ["address_1", "neighborhood", "city", "state"] as const;
const ROWS = [...FIELDS, "number", "address_2"] as const;

export type AddressField = (typeof FIELDS)[number];
export type AddressRow = (typeof ROWS)[number];
type Address = Record<AddressField, string>;
type Input = HTMLInputElement | HTMLSelectElement;

interface AddressForm {
	postcode: HTMLInputElement;
	isBrazil: () => boolean;
	field: (name: AddressField | "number") => Input | null;
	/** What shows a field, with its label. */
	rows: (name: AddressRow | "postcode") => HTMLElement[];
	setValue: (field: Input, value: string) => void;
}

// A pause in the typing, and time for the browser to fill in the other fields.
const DEBOUNCE_MS = 300;
// The store gives up on both services before this.
const TIMEOUT_MS = 8000;

// An attribute, because React rewrites the class of the rows of the Blocks checkout.
const STATE = "data-pagbank-address";
const HINT_CLASS = "pagbank-address-hint";

const digits = ({ value }: HTMLInputElement): string => value.replace(/\D/g, "");

const setHint = (row: HTMLElement | undefined, text: string): void => {
	let hint = row?.querySelector<HTMLElement>(`.${HINT_CLASS}`);

	if (row && !hint && text) {
		hint = document.createElement("span");
		hint.className = HINT_CLASS;
		hint.setAttribute("role", "status");
		row.append(hint);
	}

	// Guarded because a MutationObserver may be what calls this.
	if (hint && hint.textContent !== text) {
		hint.textContent = text;
	}
};

export const createAddressLookup = (config: LookupConfig) => {
	const answers = new Map<string, Promise<Address | null>>();
	const timers = new Map<string, number>();
	const last = new Map<string, string>();
	const loading = new Map<string, string>();
	const shown = new Set<string>();

	const request = (cep: string): Promise<Address | null> => {
		const known = answers.get(cep);

		if (known) {
			return known;
		}

		const controller = new AbortController();
		const timer = window.setTimeout(() => controller.abort(), TIMEOUT_MS);
		const answer = fetch(config.url + cep, {
			headers: { "X-WP-Nonce": config.nonce },
			signal: controller.signal,
		})
			.then((response) => {
				if (response.status !== 404 && !response.ok) {
					throw new Error(String(response.status));
				}

				return response.ok ? (response.json() as Promise<Address>) : null;
			})
			.catch(() => {
				// Not an answer: ask again if the customer types it again.
				answers.delete(cep);

				return null;
			})
			.finally(() => window.clearTimeout(timer));

		answers.set(cep, answer);

		return answer;
	};

	const fill = async (cep: string, form: AddressForm) => {
		const before = new Map(FIELDS.map((name) => [name, form.field(name)?.value]));
		const address = await request(cep);

		const isCurrent = () =>
			form.postcode.isConnected && digits(form.postcode) === cep && form.isBrazil();

		if (!address) {
			return;
		}

		for (const name of FIELDS) {
			const field = form.field(name);

			// What the customer changed while waiting is right, and an answer
			// without a street says nothing about the one that is there.
			if (
				isCurrent() &&
				field &&
				address[name] &&
				field.value === before.get(name) &&
				field.value !== address[name]
			) {
				form.setValue(field, address[name]);
				// Blocks builds each change on the values of the last render.
				await new Promise((resolve) => window.setTimeout(resolve));
			}
		}

		if (isCurrent() && document.activeElement === form.postcode) {
			// A postal code of a whole city leaves the street to the customer.
			const street = form.field("address_1");

			(street && !street.value ? street : form.field("number"))?.focus();
		}
	};

	/** Shows, hides or marks as loading the address. Call it whenever the page may have changed it. */
	const sync = (id: string, form: AddressForm): void => {
		const isBrazil = form.isBrazil();
		const isLoading = isBrazil && loading.has(id);
		const [postcodeRow] = form.rows("postcode");
		const isWaiting =
			isBrazil &&
			!shown.has(id) &&
			digits(form.postcode).length !== 8 &&
			!form.field("address_1")?.value &&
			!form.field("city")?.value &&
			// Without the postal code nothing would show the address.
			postcodeRow !== undefined &&
			getComputedStyle(postcodeRow).display !== "none";

		// Once there, the address stays: hiding it while the customer corrects it would lose their place.
		if (isBrazil && !isWaiting) {
			shown.add(id);
		}

		for (const name of ROWS) {
			const isLookedUp = name !== "number" && name !== "address_2";
			const state =
				isWaiting && config.hide_address
					? "hidden"
					: isLoading && isLookedUp
						? "loading"
						: null;

			for (const row of form.rows(name)) {
				if (state) {
					row.setAttribute(STATE, state);
				} else {
					row.removeAttribute(STATE);
				}
			}
		}

		setHint(postcodeRow, isLoading ? config.loading : isWaiting ? config.hint : "");
	};

	/** Shows the address without the postal code, such as when the checkout complains about it. */
	const show = (id: string, form: AddressForm): void => {
		shown.add(id);
		sync(id, form);
	};

	/** Call it whenever a postal code changes; `id` tells the addresses of the page apart. */
	const lookUp = (id: string, form: AddressForm): void => {
		const cep = digits(form.postcode);

		if (last.get(id) === cep) {
			return;
		}

		last.set(id, cep);
		loading.delete(id);
		window.clearTimeout(timers.get(id));

		if (cep.length === 8 && form.isBrazil()) {
			loading.set(id, cep);
			timers.set(
				id,
				window.setTimeout(async () => {
					await fill(cep, form);

					if (loading.get(id) === cep) {
						loading.delete(id);
						sync(id, form);
					}
				}, DEBOUNCE_MS),
			);
		}

		sync(id, form);
	};

	return { lookUp, sync, show };
};
