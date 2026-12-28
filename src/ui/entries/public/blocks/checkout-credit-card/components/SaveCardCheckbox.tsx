/**
 * Checkbox that saves the card for the next purchases.
 *
 * WooCommerce would print its own after the whole form, below the PagBank seal.
 *
 * @package PagBank_WooCommerce
 */

import { useSelect } from "@wordpress/data";
import { __ } from "@wordpress/i18n";
import { settings } from "../settings";

interface CheckoutStore {
	getCustomerId?: () => number;
	getShouldCreateAccount?: () => boolean;
}

/** Whether the purchase will belong to an account, the only place a card can be saved. */
export const useCanSaveCard = (): boolean =>
	useSelect((select) => {
		const store = select("wc/store/checkout") as CheckoutStore | undefined;

		return (
			(store?.getCustomerId?.() ?? 0) > 0 ||
			Boolean(store?.getShouldCreateAccount?.()) ||
			settings.can_guest_checkout === false
		);
	}, []);

interface SaveCardCheckboxProps {
	checked: boolean;
	onChange: (checked: boolean) => void;
}

export const SaveCardCheckbox = ({ checked, onChange }: SaveCardCheckboxProps): JSX.Element => (
	<div className="pagbank-card-save">
		<input
			type="checkbox"
			id="pagbank-card-save"
			checked={checked}
			onChange={(e) => onChange(e.target.checked)}
		/>
		<label htmlFor="pagbank-card-save">
			{__("Save card for future purchases", "pagbank-for-woocommerce")}
		</label>
	</div>
);
