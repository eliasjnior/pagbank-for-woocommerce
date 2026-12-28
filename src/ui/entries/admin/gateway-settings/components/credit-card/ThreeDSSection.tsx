/**
 * 3DS section component for credit card settings.
 *
 * @package PagBank_WooCommerce
 */

import { __ } from "@wordpress/i18n";
import { useWatch } from "react-hook-form";
import { useFormContext } from "../../context";
import type { GatewaySettings, YesNo } from "../../schemas/settings";
import { AnimatedField, SettingsCard } from "../common";
import { FormSelect, FormToggle } from "../form";

export const ThreeDSSection = () => {
	const { form } = useFormContext();

	const threedsEnabled = useWatch({
		control: form.control,
		name: "threeds_enabled" as keyof GatewaySettings,
	}) as YesNo;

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

			<AnimatedField visible={threedsEnabled === "yes"}>
				<div className="pagbank-settings-field">
					<FormToggle
						name={"threeds_allow_unauthenticated" as keyof GatewaySettings}
						label={__(
							"Accept payments without 3DS authentication (no liability shift)",
							"pagbank-for-woocommerce",
						)}
						help={__(
							"Accepts cards that are not eligible for 3DS and charges the issuer did not authenticate. These payments have no liability shift: the store bears fraud chargebacks. When off, they are cancelled immediately and the customer is asked to use another card.",
							"pagbank-for-woocommerce",
						)}
					/>
				</div>
				<div className="pagbank-settings-field">
					<FormSelect
						name={"threeds_saved_cards" as keyof GatewaySettings}
						label={__("3DS on saved cards", "pagbank-for-woocommerce")}
						options={[
							{
								label: __("On every purchase", "pagbank-for-woocommerce"),
								value: "every_purchase",
							},
							{
								label: __("Only once per card", "pagbank-for-woocommerce"),
								value: "once",
							},
						]}
						help={__(
							'With "Only once per card", the customer authenticates when adding the card or on the first purchase with it. On the following purchases, the store bears fraud chargebacks.',
							"pagbank-for-woocommerce",
						)}
						fullWidth={false}
					/>
				</div>
			</AnimatedField>
		</SettingsCard>
	);
};
