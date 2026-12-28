/**
 * Settings of one group of checkout fields.
 *
 * @package PagBank_WooCommerce
 */

import { Notice, SelectControl, TextControl, ToggleControl } from "@wordpress/components";
import { __, sprintf } from "@wordpress/i18n";
import { SettingsCard } from "../gateway-settings/components/common";
import type { CheckoutSettings, FieldGroup, PersonTypes, Provider } from "./useCheckoutSettings";

const PLUGIN_NAMES: Record<Exclude<Provider, "pagbank">, string> = {
	brazilian_market: "Brazilian Market on WooCommerce",
	linknacional: "Campos Checkout Brasileiro (LinkNacional)",
};

const GROUP_TEXTS: Record<string, { title: string; description: string }> = {
	document: {
		title: __("CPF and CNPJ", "pagbank-for-woocommerce"),
		description: __(
			"PagBank refuses a payment without the CPF or CNPJ of the customer, so these fields can be renamed but not turned off.",
			"pagbank-for-woocommerce",
		),
	},
	number: {
		title: __("Address number", "pagbank-for-woocommerce"),
		description: __(
			"PagBank refuses an address without the number, so this field can be renamed but not turned off.",
			"pagbank-for-woocommerce",
		),
	},
	neighborhood: {
		title: __("Address neighborhood", "pagbank-for-woocommerce"),
		description: __(
			"An NF-e cannot be issued without the neighborhood of the customer. When it is empty, PagBank receives “N/A” in its place.",
			"pagbank-for-woocommerce",
		),
	},
	cellphone: {
		title: __("Customer cellphone", "pagbank-for-woocommerce"),
		description: __(
			"For the store to contact the customer. PagBank does not receive it.",
			"pagbank-for-woocommerce",
		),
	},
};

/** The fields of each choice; the selector itself is pointless with only one. */
const UNUSED_LABELS: Record<PersonTypes, string[]> = {
	both: [],
	individual: ["persontype", "cnpj", "company"],
	company: ["persontype", "cpf"],
};

const describeProvider = (provider: Provider, enabled: boolean): string => {
	if (provider !== "pagbank") {
		return sprintf(
			/* translators: %s: name of another plugin. */
			__("provided by %s", "pagbank-for-woocommerce"),
			PLUGIN_NAMES[provider],
		);
	}

	return enabled
		? __("shown by PagBank", "pagbank-for-woocommerce")
		: __("turned off", "pagbank-for-woocommerce");
};

interface FieldGroupCardProps {
	group: FieldGroup;
	settings: CheckoutSettings;
	disabled: boolean;
	onChange: (settings: CheckoutSettings) => void;
}

export const FieldGroupCard = ({ group, settings, disabled, onChange }: FieldGroupCardProps) => {
	const { enabled, required } = settings.groups[group.id];
	const { classic, blocks } = group.providers;
	const isOurs = classic === "pagbank" || blocks === "pagbank";
	const { title, description } = GROUP_TEXTS[group.id] ?? { title: group.id, description: "" };

	const labels = group.labels.filter(
		({ id }) => !UNUSED_LABELS[settings.person_types].includes(id),
	);

	const setGroup = (change: Partial<{ enabled: boolean; required: boolean }>) =>
		onChange({
			...settings,
			groups: { ...settings.groups, [group.id]: { enabled, required, ...change } },
		});

	return (
		<SettingsCard
			title={title}
			className={`pagbank-field-group pagbank-field-group--${group.id}`}
		>
			<p className="pagbank-field-group__description">{description}</p>

			<ul className="pagbank-field-group__providers">
				<li data-checkout="blocks">
					<strong>{__("Blocks checkout:", "pagbank-for-woocommerce")}</strong>{" "}
					{describeProvider(blocks, enabled)}
				</li>
				<li data-checkout="classic">
					<strong>{__("Classic checkout:", "pagbank-for-woocommerce")}</strong>{" "}
					{describeProvider(classic, enabled)}
				</li>
			</ul>

			{!isOurs && (
				<Notice status="info" isDismissible={false}>
					{__(
						"Another plugin already adds this to both checkouts, so PagBank does not add it again. Change it in the settings of that plugin.",
						"pagbank-for-woocommerce",
					)}
				</Notice>
			)}

			{isOurs && !group.locked && (
				<div className="pagbank-field-group__toggles">
					<ToggleControl
						__nextHasNoMarginBottom
						label={__("Show at checkout", "pagbank-for-woocommerce")}
						checked={enabled}
						onChange={(checked) => setGroup({ enabled: checked })}
						disabled={disabled}
					/>
					{enabled && (
						<ToggleControl
							__nextHasNoMarginBottom
							label={__("Required", "pagbank-for-woocommerce")}
							checked={required}
							onChange={(checked) => setGroup({ required: checked })}
							disabled={disabled}
						/>
					)}
				</div>
			)}

			{isOurs && group.id === "document" && (
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={__("Who the store sells to", "pagbank-for-woocommerce")}
					value={settings.person_types}
					options={[
						{
							value: "both",
							label: __(
								"Individuals and companies (CPF or CNPJ)",
								"pagbank-for-woocommerce",
							),
						},
						{
							value: "individual",
							label: __("Only individuals (CPF)", "pagbank-for-woocommerce"),
						},
						{
							value: "company",
							label: __("Only companies (CNPJ)", "pagbank-for-woocommerce"),
						},
					]}
					onChange={(value) =>
						onChange({ ...settings, person_types: value as PersonTypes })
					}
					disabled={disabled}
				/>
			)}

			{isOurs && enabled && (
				<div className="pagbank-field-group__labels">
					{labels.map((label) => (
						<TextControl
							key={label.id}
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={sprintf(
								/* translators: %s: default name of a checkout field. */
								__("Name of the field “%s”", "pagbank-for-woocommerce"),
								label.default,
							)}
							placeholder={label.default}
							maxLength={60}
							value={settings.labels[label.id]}
							onChange={(value) =>
								onChange({
									...settings,
									labels: { ...settings.labels, [label.id]: value },
								})
							}
							disabled={disabled}
						/>
					))}
				</div>
			)}
		</SettingsCard>
	);
};
