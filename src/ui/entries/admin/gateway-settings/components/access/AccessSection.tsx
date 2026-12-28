/**
 * Who can use the payment method: everyone, administrators or people with a link.
 *
 * @package PagBank_WooCommerce
 */

import { Button, Notice } from "@wordpress/components";
import { __ } from "@wordpress/i18n";
import { useState } from "react";
import { useWatch } from "react-hook-form";
import { useFormContext } from "../../context";
import { useAccessLinksQuery } from "../../hooks/useAccessLinks";
import type { GatewayId } from "../../schemas/settings";
import { FormSelect } from "../form";
import { ManageLinksModal } from "./ManageLinksModal";

const OPTIONS = [
	{ label: __("Everyone", "pagbank-for-woocommerce"), value: "everyone" },
	{ label: __("Administrators only (testing)", "pagbank-for-woocommerce"), value: "admins" },
	{ label: __("People with an access link", "pagbank-for-woocommerce"), value: "link" },
];

const HELP: Record<string, string> = {
	everyone: __("Every customer sees this method at checkout.", "pagbank-for-woocommerce"),
	admins: __(
		"Only logged-in store administrators and managers see this method at checkout. In production, their payments are real.",
		"pagbank-for-woocommerce",
	),
	link: __(
		"Only people who open one of your access links, and store administrators, see this method at checkout.",
		"pagbank-for-woocommerce",
	),
};

export const AccessSection = () => {
	const { form } = useFormContext();
	const access = useWatch({ control: form.control, name: "access" }) ?? "everyone";
	const [isModalOpen, setIsModalOpen] = useState(false);
	const isLinkAccess = access === "link";
	const { data: links } = useAccessLinksQuery(isLinkAccess);
	const gatewayId = window.pagbankSettings?.gatewayId as GatewayId;
	const hasActiveLink = links?.some(
		(link) => !link.is_expired && link.gateways.includes(gatewayId),
	);

	return (
		<div className="pagbank-settings-field">
			<FormSelect
				name="access"
				label={__("Who can use it", "pagbank-for-woocommerce")}
				options={OPTIONS}
				help={HELP[access]}
				fullWidth={false}
			/>

			{isLinkAccess && (
				<div className="pagbank-access">
					{links && !hasActiveLink && (
						<Notice status="warning" isDismissible={false}>
							{__(
								"No active link releases this payment method yet. Create one so customers can use it.",
								"pagbank-for-woocommerce",
							)}
						</Notice>
					)}
					<Button variant="secondary" onClick={() => setIsModalOpen(true)}>
						{__("Manage links", "pagbank-for-woocommerce")}
					</Button>
				</div>
			)}

			{isModalOpen && (
				<ManageLinksModal gatewayId={gatewayId} onClose={() => setIsModalOpen(false)} />
			)}
		</div>
	);
};
