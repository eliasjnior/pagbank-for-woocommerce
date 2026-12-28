/**
 * Payment confirmed component.
 *
 * @package PagBank_WooCommerce
 */

import { __ } from "@wordpress/i18n";

export const PaidConfirmation = (): JSX.Element => {
	return (
		<div className="pagbank-paid-confirmation">
			<h3>{__("Payment confirmed!", "pagbank-for-woocommerce")}</h3>
			<p>{__("Your order payment has been confirmed.", "pagbank-for-woocommerce")}</p>
		</div>
	);
};
