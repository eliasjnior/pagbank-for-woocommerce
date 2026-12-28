/**
 * Checkout PagBank gateway settings component.
 *
 * @package PagBank_WooCommerce
 */

import { __ } from "@wordpress/i18n";
import type { GatewaySettings } from "../../schemas/settings";
import { BaseGatewaySettings } from "../base";
import { SettingsCard } from "../common";
import { FormNumberStepper } from "../form";

export const CheckoutSettingsForm = () => {
	return (
		<BaseGatewaySettings>
			<SettingsCard title={__("Checkout settings", "pagbank-for-woocommerce")}>
				<div className="pagbank-settings-field">
					<FormNumberStepper
						name={"expiration_minutes" as keyof GatewaySettings}
						label={__("Expiration time", "pagbank-for-woocommerce")}
						help={__(
							"Time for the checkout to expire. Default: 120 minutes (2 hours). Maximum: 10080 minutes (7 days).",
							"pagbank-for-woocommerce",
						)}
						min={1}
						max={10080}
						suffix={__("minutes", "pagbank-for-woocommerce")}
					/>
				</div>
			</SettingsCard>
		</BaseGatewaySettings>
	);
};
