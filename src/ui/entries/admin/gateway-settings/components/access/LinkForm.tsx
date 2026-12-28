/**
 * Form that creates or edits an access link.
 *
 * @package PagBank_WooCommerce
 */

import {
	Button,
	CheckboxControl,
	Notice,
	SelectControl,
	TextareaControl,
	TextControl,
} from "@wordpress/components";
import { __ } from "@wordpress/i18n";
import { useState } from "react";
import { GATEWAY_TITLES, getRegisteredGateways } from "../../constants/gateways";
import { useSaveAccessLink } from "../../hooks/useAccessLinks";
import type { AccessLink, GatewayId } from "../../schemas/settings";
import { formatExpiration } from "./format-expiration";

const KEEP_EXPIRATION = "keep";

const VALIDITY_OPTIONS = [
	{ label: __("1 day", "pagbank-for-woocommerce"), value: "1" },
	{ label: __("7 days", "pagbank-for-woocommerce"), value: "7" },
	{ label: __("30 days", "pagbank-for-woocommerce"), value: "30" },
	{ label: __("90 days", "pagbank-for-woocommerce"), value: "90" },
	{ label: __("No expiration", "pagbank-for-woocommerce"), value: "0" },
];

interface LinkFormProps {
	link?: AccessLink;
	defaultGateway: GatewayId;
	onDone: () => void;
}

export const LinkForm = ({ link, defaultGateway, onDone }: LinkFormProps) => {
	const registeredGateways = getRegisteredGateways();
	const [title, setTitle] = useState(link?.title ?? "");
	const [description, setDescription] = useState(link?.description ?? "");
	const [gateways, setGateways] = useState<GatewayId[]>(
		link ? link.gateways.filter((id) => registeredGateways.includes(id)) : [defaultGateway],
	);
	const [validity, setValidity] = useState(link ? KEEP_EXPIRATION : "7");
	const saving = useSaveAccessLink();

	const validityOptions = link
		? [
				{
					label: link.is_expired
						? __("Keep expired", "pagbank-for-woocommerce")
						: formatExpiration(link.expires_at),
					value: KEEP_EXPIRATION,
				},
				...VALIDITY_OPTIONS,
			]
		: VALIDITY_OPTIONS;

	const save = () =>
		saving.mutate(
			{
				id: link?.id,
				title: title.trim(),
				description,
				gateways,
				...(validity !== KEEP_EXPIRATION && { expires_in_days: Number(validity) }),
			},
			{ onSuccess: onDone },
		);

	return (
		<div className="pagbank-access-form">
			{saving.error && (
				<Notice status="error" isDismissible={false}>
					{saving.error.message}
				</Notice>
			)}
			<TextControl
				__nextHasNoMarginBottom
				label={__("Title", "pagbank-for-woocommerce")}
				help={__("Only you see the title and description.", "pagbank-for-woocommerce")}
				value={title}
				onChange={setTitle}
			/>
			<TextareaControl
				__nextHasNoMarginBottom
				label={__("Description", "pagbank-for-woocommerce")}
				rows={2}
				value={description}
				onChange={setDescription}
			/>
			<SelectControl
				__nextHasNoMarginBottom
				label={__("Validity", "pagbank-for-woocommerce")}
				help={
					link &&
					__("A new validity counts from the moment you save.", "pagbank-for-woocommerce")
				}
				options={validityOptions}
				value={validity}
				onChange={setValidity}
			/>
			<fieldset>
				<legend>{__("Payment methods", "pagbank-for-woocommerce")}</legend>
				{registeredGateways.map((id) => (
					<CheckboxControl
						key={id}
						__nextHasNoMarginBottom
						label={GATEWAY_TITLES[id]}
						checked={gateways.includes(id)}
						onChange={(isChecked) =>
							setGateways((current) =>
								isChecked
									? [...current, id]
									: current.filter((other) => other !== id),
							)
						}
					/>
				))}
			</fieldset>
			<div className="pagbank-access-link__actions">
				<Button
					variant="primary"
					isBusy={saving.isPending}
					disabled={saving.isPending || !title.trim() || gateways.length === 0}
					onClick={save}
				>
					{link
						? __("Save link", "pagbank-for-woocommerce")
						: __("Create link", "pagbank-for-woocommerce")}
				</Button>
				<Button variant="tertiary" onClick={onDone}>
					{__("Cancel", "pagbank-for-woocommerce")}
				</Button>
			</div>
		</div>
	);
};
