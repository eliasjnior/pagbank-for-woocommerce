/**
 * Checkbox that fills in the address number of an address without one.
 *
 * The field keeps the value, so nothing else has to know about the checkbox:
 * it is checked whenever the number reads "S/N", which is what PagBank, the
 * NF-e and the other plugins receive.
 */

const NO_NUMBER = "S/N";
const CLASS_NAME = "pagbank-no-number";

export const syncNoNumber = (
	input: HTMLInputElement,
	wrapper: Element,
	label: string,
	setValue: (value: string) => void,
): void => {
	const isNoNumber = input.value.trim().toUpperCase() === NO_NUMBER;
	let checkbox = wrapper.querySelector<HTMLInputElement>(`.${CLASS_NAME} input`);

	if (!checkbox) {
		const element = document.createElement("label");

		checkbox = document.createElement("input");
		checkbox.type = "checkbox";
		element.className = CLASS_NAME;
		element.append(checkbox, ` ${label}`);
		wrapper.append(element);

		checkbox.addEventListener("change", (event) => {
			const { checked } = event.target as HTMLInputElement;

			setValue(checked ? NO_NUMBER : "");

			if (!checked) {
				input.focus();
			}
		});
	}

	// Guarded because a MutationObserver may be what calls this.
	if (checkbox.checked !== isNoNumber) {
		checkbox.checked = isNoNumber;
	}

	if (input.readOnly !== isNoNumber) {
		input.readOnly = isNoNumber;
	}
};
