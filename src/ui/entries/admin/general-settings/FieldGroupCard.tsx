/**
 * Settings of one group of checkout fields.
 *
 * @package PagBank_WooCommerce
 */

import { Notice, SelectControl, TextControl, ToggleControl, Tooltip } from "@wordpress/components";
import { __, sprintf } from "@wordpress/i18n";
import { SettingsCard } from "../gateway-settings/components/common";
import type {
	CheckoutSettings,
	CompanyField,
	FieldGroup,
	PersonTypes,
	Provider,
} from "./useCheckoutSettings";

export const PLUGIN_NAMES: Record<Exclude<Provider, "pagbank" | "unavailable">, string> = {
	brazilian_market: "Brazilian Market on WooCommerce",
	linknacional: "Campos Checkout Brasileiro (LinkNacional)",
};

const GROUP_TEXTS: Record<string, { title: string; description: string }> = {
	document: {
		title: __("CPF and CNPJ", "pagbank-for-woocommerce"),
		description: __(
			"PagBank refuses a payment without the CPF or CNPJ of the customer.",
			"pagbank-for-woocommerce",
		),
	},
	number: {
		title: __("Address number", "pagbank-for-woocommerce"),
		description: __(
			"PagBank refuses an address without the number.",
			"pagbank-for-woocommerce",
		),
	},
	neighborhood: {
		title: __("Address neighborhood", "pagbank-for-woocommerce"),
		description: __(
			"PagBank requires the neighborhood in every address, and so does the NF-e.",
			"pagbank-for-woocommerce",
		),
	},
	cellphone: {
		title: __("Customer cellphone", "pagbank-for-woocommerce"),
		description: __(
			"PagBank requires it to authenticate a card with 3DS, which every debit card payment needs.",
			"pagbank-for-woocommerce",
		),
	},
	ie: {
		title: __("State registration", "pagbank-for-woocommerce"),
		description: __(
			"For companies, when the store issues NF-e. The customer says whether the company is an ICMS taxpayer, and only a taxpayer fills in the number.",
			"pagbank-for-woocommerce",
		),
	},
	im: {
		title: __("Municipal registration", "pagbank-for-woocommerce"),
		description: __(
			"For companies, when the store issues service invoices (NFS-e) and its city asks for it.",
			"pagbank-for-woocommerce",
		),
	},
	rg: {
		title: __("RG", "pagbank-for-woocommerce"),
		description: __(
			"For individuals. No invoice needs it, and the CPF already identifies the customer. It is personal data: under the LGPD, only collect it when the store needs it.",
			"pagbank-for-woocommerce",
		),
	},
	birthdate: {
		title: __("Date of birth", "pagbank-for-woocommerce"),
		description: __(
			"No payment or invoice needs it. It is personal data: under the LGPD, only collect it when the store needs it, such as to sell age-restricted products.",
			"pagbank-for-woocommerce",
		),
	},
	gender: {
		title: __("Gender", "pagbank-for-woocommerce"),
		description: __(
			"No payment or invoice needs it. It is personal data: under the LGPD, only collect it when the store needs it. The customer can always choose not to say.",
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
	if (provider === "unavailable") {
		return __("not available", "pagbank-for-woocommerce");
	}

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
		({ id }) =>
			!UNUSED_LABELS[settings.person_types].includes(id) ||
			(id === "company" && settings.company_field !== "person_type"),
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

			{!isOurs && [classic, blocks].includes("unavailable") && (
				<Notice status="info" isDismissible={false}>
					{__(
						"The plugin that asks for the CPF or CNPJ does not tell PagBank which one the customer has, so PagBank cannot show this only to the right customers. Turn it on in the settings of that plugin.",
						"pagbank-for-woocommerce",
					)}
				</Notice>
			)}

			{!isOurs && ![classic, blocks].includes("unavailable") && (
				<Notice status="info" isDismissible={false}>
					{__(
						"Another plugin already adds this to both checkouts, so PagBank does not add it again. Change it in the settings of that plugin.",
						"pagbank-for-woocommerce",
					)}
				</Notice>
			)}

			{isOurs && group.locked && (
				<Tooltip
					text={__(
						"PagBank needs this field for the integration to work, so it cannot be turned off.",
						"pagbank-for-woocommerce",
					)}
				>
					{/* A disabled switch gets no focus nor pointer events, so the wrapper shows the tooltip. */}
					{/* biome-ignore lint/a11y/noNoninteractiveTabindex: the keyboard reaches the tooltip */}
					<div className="pagbank-field-group__locked" tabIndex={0}>
						<ToggleControl
							__nextHasNoMarginBottom
							label={__("Show at checkout", "pagbank-for-woocommerce")}
							checked
							disabled
							onChange={() => undefined}
						/>
					</div>
				</Tooltip>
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

			{isOurs && group.id === "document" && (
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={__("Who fills in the legal name", "pagbank-for-woocommerce")}
					value={settings.company_field}
					options={[
						{
							value: "person_type",
							label: __("Only companies, required", "pagbank-for-woocommerce"),
						},
						{
							value: "optional",
							label: __("Everyone, optional", "pagbank-for-woocommerce"),
						},
						{
							value: "required",
							label: __("Everyone, required", "pagbank-for-woocommerce"),
						},
					]}
					onChange={(value) =>
						onChange({ ...settings, company_field: value as CompanyField })
					}
					disabled={disabled}
				/>
			)}

			{isOurs && group.id === "number" && (
				<ToggleControl
					__nextHasNoMarginBottom
					label={__("Offer a “No number” checkbox", "pagbank-for-woocommerce")}
					help={__(
						"It fills in the field with “S/N”, for addresses without a number.",
						"pagbank-for-woocommerce",
					)}
					checked={settings.number_shortcut}
					onChange={(checked) => onChange({ ...settings, number_shortcut: checked })}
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
