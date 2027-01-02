/**
 * Notice listing what the store still lacks to show the wallets at checkout.
 *
 * @package PagBank_WooCommerce
 */

import { Notice } from "@wordpress/components";
import { __ } from "@wordpress/i18n";

export const WalletRequirementsNotice = () => {
	const requirements = window.pagbankSettings?.walletUnmetRequirements ?? [];

	if (requirements.length === 0) {
		return null;
	}

	return (
		<Notice status="error" isDismissible={false}>
			<strong>
				{__(
					"This payment method stays hidden at checkout until you fix the following:",
					"pagbank-for-woocommerce",
				)}
			</strong>
			<ul className="pagbank-settings-list">
				{requirements.map((requirement) => (
					<li key={requirement}>{requirement}</li>
				))}
			</ul>
		</Notice>
	);
};
