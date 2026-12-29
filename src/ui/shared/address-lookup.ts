/**
 * Fills in the address from the postal code (CEP), on both checkouts.
 *
 * It is only a help: whatever goes wrong, the customer types the address as
 * usual, without a message and without waiting.
 */

export interface LookupConfig {
	url: string;
	nonce: string;
}

const FIELDS = ["address_1", "neighborhood", "city", "state"] as const;

export type AddressField = (typeof FIELDS)[number];
type Address = Record<AddressField, string>;
type Input = HTMLInputElement | HTMLSelectElement;

interface AddressForm {
	postcode: HTMLInputElement;
	isBrazil: () => boolean;
	field: (name: AddressField | "number") => Input | null;
	setValue: (field: Input, value: string) => void;
}

// A pause in the typing, and time for the browser to fill in the other fields.
const DEBOUNCE_MS = 300;
// The store gives up on both services before this.
const TIMEOUT_MS = 8000;

export const createAddressLookup = (config: LookupConfig) => {
	const answers = new Map<string, Promise<Address | null>>();
	const timers = new Map<string, number>();
	const last = new Map<string, string>();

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
			form.postcode.isConnected &&
			form.postcode.value.replace(/\D/g, "") === cep &&
			form.isBrazil();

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

	/** Call it whenever a postal code changes; `id` tells the addresses of the page apart. */
	return (id: string, form: AddressForm): void => {
		const cep = form.postcode.value.replace(/\D/g, "");

		if (last.get(id) === cep) {
			return;
		}

		last.set(id, cep);
		window.clearTimeout(timers.get(id));

		if (cep.length === 8 && form.isBrazil()) {
			timers.set(
				id,
				window.setTimeout(() => fill(cep, form), DEBOUNCE_MS),
			);
		}
	};
};
