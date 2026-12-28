/**
 * Common form field components for gateway settings.
 *
 * @package PagBank_WooCommerce
 */

import { SelectControl, TextareaControl, TextControl, ToggleControl } from "@wordpress/components";
import { __ } from "@wordpress/i18n";
import type { Environment, YesNo } from "../../schemas/settings";

interface EnabledToggleProps {
	value: YesNo;
	onChange: (value: YesNo) => void;
	disabled?: boolean;
}

export const EnabledToggle = ({ value, onChange, disabled = false }: EnabledToggleProps) => {
	return (
		<ToggleControl
			__nextHasNoMarginBottom
			label={__("Enable payment method", "pagbank-for-woocommerce")}
			help={
				value === "yes"
					? __("This payment method is enabled.", "pagbank-for-woocommerce")
					: __("This payment method is disabled.", "pagbank-for-woocommerce")
			}
			checked={value === "yes"}
			onChange={(checked) => onChange(checked ? "yes" : "no")}
			disabled={disabled}
		/>
	);
};

interface EnvironmentSelectProps {
	value: Environment;
	onChange: (value: Environment) => void;
	disabled?: boolean;
}

export const EnvironmentSelect = ({
	value,
	onChange,
	disabled = false,
}: EnvironmentSelectProps) => {
	return (
		<SelectControl
			__nextHasNoMarginBottom
			label={__("Environment", "pagbank-for-woocommerce")}
			value={value}
			options={[
				{ label: __("Sandbox (testing)", "pagbank-for-woocommerce"), value: "sandbox" },
				{ label: __("Production", "pagbank-for-woocommerce"), value: "production" },
			]}
			onChange={(newValue) => onChange(newValue as Environment)}
			help={__("Select the environment used to process payments.", "pagbank-for-woocommerce")}
			disabled={disabled}
		/>
	);
};

interface TitleInputProps {
	value: string;
	onChange: (value: string) => void;
	disabled?: boolean;
}

export const TitleInput = ({ value, onChange, disabled = false }: TitleInputProps) => {
	return (
		<TextControl
			__nextHasNoMarginBottom
			label={__("Title", "pagbank-for-woocommerce")}
			value={value}
			onChange={onChange}
			help={__("Title shown to the customer during checkout.", "pagbank-for-woocommerce")}
			disabled={disabled}
		/>
	);
};

interface DescriptionTextareaProps {
	value: string;
	onChange: (value: string) => void;
	disabled?: boolean;
}

export const DescriptionTextarea = ({
	value,
	onChange,
	disabled = false,
}: DescriptionTextareaProps) => {
	return (
		<TextareaControl
			__nextHasNoMarginBottom
			label={__("Description", "pagbank-for-woocommerce")}
			value={value}
			onChange={onChange}
			help={__(
				"Description shown to the customer during checkout.",
				"pagbank-for-woocommerce",
			)}
			disabled={disabled}
		/>
	);
};

interface LogsToggleProps {
	value: YesNo;
	onChange: (value: YesNo) => void;
	disabled?: boolean;
}

export const LogsToggle = ({ value, onChange, disabled = false }: LogsToggleProps) => {
	return (
		<ToggleControl
			__nextHasNoMarginBottom
			label={__("Enable logging", "pagbank-for-woocommerce")}
			help={__("Records payment gateway events for debugging.", "pagbank-for-woocommerce")}
			checked={value === "yes"}
			onChange={(checked) => onChange(checked ? "yes" : "no")}
			disabled={disabled}
		/>
	);
};
