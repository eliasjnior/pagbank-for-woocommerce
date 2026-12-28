/**
 * Boleto gateway settings component.
 *
 * @package PagBank_WooCommerce
 */

import { __ } from "@wordpress/i18n";
import type { GatewaySettings } from "../../schemas/settings";
import { BaseGatewaySettings } from "../base";
import { SettingsCard } from "../common";
import { FormNumberStepper } from "../form";

export const BoletoSettingsForm = () => {
	return (
		<BaseGatewaySettings>
			<SettingsCard title={__("Boleto settings", "pagbank-for-woocommerce")}>
				<div className="pagbank-settings-field">
					<FormNumberStepper
						name={"expiration_days" as keyof GatewaySettings}
						label={__("Days until due", "pagbank-for-woocommerce")}
						help={__(
							"Number of days until the boleto is due, counted from the issue date.",
							"pagbank-for-woocommerce",
						)}
						min={1}
						max={180}
						suffix={__("days", "pagbank-for-woocommerce")}
					/>
				</div>
			</SettingsCard>
		</BaseGatewaySettings>
	);
};
