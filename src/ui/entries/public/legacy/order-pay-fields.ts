/**
 * "Pay for order" page: show only the missing fields the chosen payment method needs.
 */

const container = document.querySelector<HTMLElement>(".pagbank-order-pay-fields");
const form = container?.closest("form");

if (container && form) {
	const inputs = [
		...container.querySelectorAll<HTMLInputElement | HTMLSelectElement>(
			"[data-pagbank-methods]",
		),
	];

	const sync = (): void => {
		const method = new FormData(form).get("payment_method");
		let visible = false;

		for (const input of inputs) {
			const needed = (input.dataset.pagbankMethods ?? "").split(" ").includes(String(method));

			input.disabled = !needed;

			// Themes give .form-row a display, which wins over the hidden attribute.
			const row = input.closest<HTMLElement>(".form-row");

			if (row) {
				row.style.display = needed ? "" : "none";
			}

			visible ||= needed;
		}

		container.hidden = !visible;
	};

	form.addEventListener("change", sync);
	sync();

	// Capturing on the document runs before WooCommerce blocks the form and before the 3DS challenge,
	// which would be wasted on an order the server refuses.
	document.addEventListener(
		"submit",
		(event) => {
			const invalid = inputs.find((input) => !input.disabled && !input.checkValidity());

			if (event.target === form && invalid) {
				event.preventDefault();
				event.stopImmediatePropagation();
				invalid.reportValidity();
			}
		},
		true,
	);
}
