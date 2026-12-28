/**
 * PagBank seal shown under the card form.
 *
 * @package PagBank_WooCommerce
 */

import { __ } from "@wordpress/i18n";

export const SecuritySeal = ({ logoUrl }: { logoUrl?: string }): JSX.Element | null => {
	if (!logoUrl) {
		return null;
	}

	return (
		<p className="pagbank-card-seal">
			<svg
				viewBox="0 0 13 15"
				fill="none"
				stroke="currentColor"
				strokeWidth="1.5"
				strokeLinecap="round"
				aria-hidden="true"
			>
				<rect x="1" y="6" width="11" height="8" rx="1.8" />
				<path d="M3.5 6V4a3 3 0 0 1 6 0v2" />
			</svg>
			<span>{__("Secure payment with", "pagbank-for-woocommerce")}</span>
			<img src={logoUrl} alt="PagBank" width="55" height="17" />
		</p>
	);
};
