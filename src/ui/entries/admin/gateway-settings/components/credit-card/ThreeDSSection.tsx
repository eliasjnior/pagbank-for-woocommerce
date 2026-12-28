/**
 * 3DS section component for credit card settings.
 *
 * @package PagBank_WooCommerce
 */

import { __ } from "@wordpress/i18n";
import type { GatewaySettings } from "../../schemas/settings";
import { SettingsCard } from "../common";
import { FormToggle } from "../form";

export const ThreeDSSection = () => {
	return (
		<SettingsCard title={__("3DS authentication", "pagbank-for-woocommerce")}>
			<div className="pagbank-settings-field">
				<FormToggle
					name={"threeds_enabled" as keyof GatewaySettings}
					label={__("Enable 3DS authentication", "pagbank-for-woocommerce")}
					help={__(
						"3DS (3D Secure) adds an extra layer of security to credit card transactions.",
						"pagbank-for-woocommerce",
					)}
				/>
			</div>
		</SettingsCard>
	);
};
