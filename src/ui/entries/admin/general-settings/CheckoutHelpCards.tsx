/**
 * Settings of what helps the customer fill in the address: the lookup by postal
 * code and the formatting while typing.
 *
 * @package PagBank_WooCommerce
 */

import { ExternalLink, Notice, ToggleControl } from "@wordpress/components";
import { __, sprintf } from "@wordpress/i18n";
import type { Mask } from "@/shared/masks";
import { SettingsCard } from "../gateway-settings/components/common";
import { PLUGIN_NAMES } from "./FieldGroupCard";
import type {
	CheckoutSettings,
	CheckoutSettingsResponse,
	PersonTypes,
	Provider,
} from "./useCheckoutSettings";

interface CardProps {
	settings: CheckoutSettings;
	disabled: boolean;
	onChange: (settings: CheckoutSettings) => void;
}

/** The name of the plugin that does it instead of PagBank, if any. */
const otherPlugin = (provider: Provider): string =>
	provider === "pagbank" || provider === "unavailable" ? "" : PLUGIN_NAMES[provider];

export const PostcodeLookupCard = ({
	provider,
	settings,
	disabled,
	onChange,
}: CardProps & { provider: Provider }) => {
	const other = otherPlugin(provider);

	return (
		<SettingsCard
			title={__("Address lookup by postal code", "pagbank-for-woocommerce")}
			className="pagbank-field-group pagbank-field-group--postcode-lookup"
		>
			<p className="pagbank-field-group__description">
				{__(
					"When the customer types the CEP, the street, the neighborhood, the city and the state are filled in, and can still be changed. If the lookup fails, the customer types the address as usual.",
					"pagbank-for-woocommerce",
				)}
			</p>

			{other ? (
				<Notice status="info" isDismissible={false}>
					{sprintf(
						/* translators: %s: name of another plugin. */
						__(
							"%s already looks up the address, so PagBank does not do it again. Change it in the settings of that plugin.",
							"pagbank-for-woocommerce",
						),
						other,
					)}
				</Notice>
			) : (
				<ToggleControl
					__nextHasNoMarginBottom
					label={__("Fill in the address from the CEP", "pagbank-for-woocommerce")}
					checked={settings.postcode_lookup}
					onChange={(checked) => onChange({ ...settings, postcode_lookup: checked })}
					disabled={disabled}
				/>
			)}

			{!other && settings.postcode_lookup && (
				<ToggleControl
					__nextHasNoMarginBottom
					label={__("Show the address only after the CEP", "pagbank-for-woocommerce")}
					help={__(
						"The form starts shorter: the street, the number and the other address fields show up when the customer finishes typing the CEP. When off, they are always there, and show that they are loading during the lookup.",
						"pagbank-for-woocommerce",
					)}
					checked={settings.address_after_postcode}
					onChange={(checked) =>
						onChange({ ...settings, address_after_postcode: checked })
					}
					disabled={disabled}
				/>
			)}

			{!other && settings.postcode_lookup && (
				<Notice status="info" isDismissible={false}>
					{__(
						"Your store sends the CEP, and nothing else about the customer, to these free services. The second one is only asked when the first one fails or does not know the CEP.",
						"pagbank-for-woocommerce",
					)}{" "}
					<ExternalLink href="https://viacep.com.br/">ViaCEP</ExternalLink>
					{", "}
					<ExternalLink href="https://brasilapi.com.br/">BrasilAPI</ExternalLink>
				</Notice>
			)}
		</SettingsCard>
	);
};

export const PhoneCountryCard = ({
	providers: { classic, blocks },
	settings,
	disabled,
	onChange,
}: CardProps & { providers: CheckoutSettingsResponse["mask_providers"] }) => {
	const isOurs = [classic.phone, classic.cellphone, blocks.phone, blocks.cellphone].includes(
		"pagbank",
	);

	return (
		<SettingsCard
			title={__("Country of the phone", "pagbank-for-woocommerce")}
			className="pagbank-field-group pagbank-field-group--phone-country"
		>
			<p className="pagbank-field-group__description">
				{__(
					"Shows a flag next to the phone fields, Brazil by default, for the customer to choose another country by its name or code. The order stores the code of a foreign number.",
					"pagbank-for-woocommerce",
				)}
			</p>

			{isOurs ? (
				<ToggleControl
					__nextHasNoMarginBottom
					label={__("Let the customer choose the country", "pagbank-for-woocommerce")}
					checked={settings.phone_country}
					onChange={(checked) => onChange({ ...settings, phone_country: checked })}
					disabled={disabled}
				/>
			) : (
				<Notice status="info" isDismissible={false}>
					{sprintf(
						/* translators: %s: name of another plugin. */
						__("%s takes care of this field.", "pagbank-for-woocommerce"),
						otherPlugin(blocks.phone),
					)}
				</Notice>
			)}
		</SettingsCard>
	);
};

const MASKS: Array<{ id: Mask; label: string; example: string }> = [
	{ id: "cpf", label: __("CPF", "pagbank-for-woocommerce"), example: "000.000.000-00" },
	{ id: "cnpj", label: __("CNPJ", "pagbank-for-woocommerce"), example: "00.000.000/0000-00" },
	{
		id: "cellphone",
		label: __("Cellphone", "pagbank-for-woocommerce"),
		example: "(00) 00000-0000",
	},
	{ id: "postcode", label: __("CEP", "pagbank-for-woocommerce"), example: "00000-000" },
	{
		id: "phone",
		label: __("Phone of WooCommerce", "pagbank-for-woocommerce"),
		example: "(00) 0000-0000",
	},
];

const NOT_ASKED: Record<PersonTypes, Mask[]> = {
	both: [],
	individual: ["cnpj"],
	company: ["cpf"],
};

export const MasksCard = ({
	providers,
	settings,
	disabled,
	onChange,
}: CardProps & { providers: CheckoutSettingsResponse["mask_providers"] }) => (
	<SettingsCard
		title={__("Formatting while typing", "pagbank-for-woocommerce")}
		className="pagbank-field-group pagbank-field-group--masks"
	>
		<p className="pagbank-field-group__description">
			{__(
				"Adds the dots, dashes and parentheses as the customer types, only for addresses in Brazil.",
				"pagbank-for-woocommerce",
			)}
		</p>

		<div className="pagbank-field-group__toggles">
			{MASKS.filter(({ id }) => !NOT_ASKED[settings.person_types].includes(id)).map(
				({ id, label, example }) => {
					const classic = otherPlugin(providers.classic[id]);
					const blocks = otherPlugin(providers.blocks[id]);
					let help = example;

					if (blocks) {
						help = sprintf(
							/* translators: %s: name of another plugin. */
							__("%s takes care of this field.", "pagbank-for-woocommerce"),
							blocks,
						);
					} else if (classic) {
						help = sprintf(
							/* translators: %s: name of another plugin. */
							__(
								"On the classic checkout, %s takes care of this field.",
								"pagbank-for-woocommerce",
							),
							classic,
						);
					}

					return (
						<ToggleControl
							key={id}
							__nextHasNoMarginBottom
							label={label}
							help={help}
							checked={!blocks && settings.masks[id]}
							onChange={(checked) =>
								onChange({
									...settings,
									masks: { ...settings.masks, [id]: checked },
								})
							}
							disabled={disabled || blocks !== ""}
						/>
					);
				},
			)}
		</div>
	</SettingsCard>
);
