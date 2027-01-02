/**
 * Base gateway settings component with common fields.
 *
 * @package PagBank_WooCommerce
 */

import { __ } from "@wordpress/i18n";
import { useWatch } from "react-hook-form";
import { useFormContext } from "../../context";
import type { Environment } from "../../schemas/settings";
import { AccessSection } from "../access";
import { SettingsCard } from "../common";
import { PagBankConnect } from "../connect";
import { FormInput, FormSelect, FormTextarea, FormToggle } from "../form";
import { LogsLinks } from "./LogsLinks";

interface BaseGatewaySettingsProps {
	children?: React.ReactNode;
}

const ENVIRONMENT_OPTIONS = [
	{ label: __("Sandbox (testing)", "pagbank-for-woocommerce"), value: "sandbox" },
	{ label: __("Production", "pagbank-for-woocommerce"), value: "production" },
];

export const BaseGatewaySettings = ({ children }: BaseGatewaySettingsProps) => {
	const { form } = useFormContext();
	const environment = useWatch({ control: form.control, name: "environment" }) as Environment;

	return (
		<>
			<SettingsCard title={__("General settings", "pagbank-for-woocommerce")}>
				<div className="pagbank-settings-field">
					<FormToggle
						name="enabled"
						label={__("Enable payment method", "pagbank-for-woocommerce")}
						helpChecked={__(
							"This payment method is enabled.",
							"pagbank-for-woocommerce",
						)}
						helpUnchecked={__(
							"This payment method is disabled.",
							"pagbank-for-woocommerce",
						)}
					/>
				</div>

				<AccessSection />

				<div className="pagbank-settings-field">
					<FormSelect
						name="environment"
						label={__("Environment", "pagbank-for-woocommerce")}
						options={ENVIRONMENT_OPTIONS}
						help={__(
							"Select the environment used to process payments.",
							"pagbank-for-woocommerce",
						)}
						fullWidth={false}
					/>
				</div>

				<div className="pagbank-settings-field">
					<PagBankConnect environment={environment} />
				</div>
			</SettingsCard>

			<SettingsCard title={__("Display settings", "pagbank-for-woocommerce")}>
				<div className="pagbank-settings-field">
					<FormInput
						name="title"
						label={__("Title", "pagbank-for-woocommerce")}
						help={__(
							"Title shown to the customer during checkout.",
							"pagbank-for-woocommerce",
						)}
					/>
				</div>

				<div className="pagbank-settings-field">
					<FormTextarea
						name="description"
						label={__("Description", "pagbank-for-woocommerce")}
						help={__(
							"Description shown to the customer during checkout.",
							"pagbank-for-woocommerce",
						)}
					/>
				</div>
			</SettingsCard>

			{children}

			<SettingsCard title={__("Advanced settings", "pagbank-for-woocommerce")}>
				<div className="pagbank-settings-field">
					<FormToggle
						name="logs_enabled"
						label={__("Enable logging", "pagbank-for-woocommerce")}
						help={__(
							"Records payment gateway events for debugging.",
							"pagbank-for-woocommerce",
						)}
					/>
					<LogsLinks />
				</div>
			</SettingsCard>
		</>
	);
};
