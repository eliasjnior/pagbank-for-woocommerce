/**
 * Pix gateway settings component.
 *
 * @package PagBank_WooCommerce
 */

import { __ } from "@wordpress/i18n";
import type { GatewaySettings } from "../../schemas/settings";
import { BaseGatewaySettings } from "../base";
import { SettingsCard } from "../common";
import { FormNumberStepper } from "../form";

export const PixSettingsForm = () => {
	return (
		<BaseGatewaySettings>
			<SettingsCard title={__("Pix Settings", "pagbank-for-woocommerce")}>
				<div className="pagbank-settings-field">
					<FormNumberStepper
						name={"expiration_minutes" as keyof GatewaySettings}
						label={__("Expiration time", "pagbank-for-woocommerce")}
						help={__(
							"Time for the Pix QR code to expire. Minimum: 1 minute.",
							"pagbank-for-woocommerce",
						)}
						min={1}
						max={1440}
						suffix={__("minutes", "pagbank-for-woocommerce")}
					/>
				</div>
			</SettingsCard>
		</BaseGatewaySettings>
	);
};
