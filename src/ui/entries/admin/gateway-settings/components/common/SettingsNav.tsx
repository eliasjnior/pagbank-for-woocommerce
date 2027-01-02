/**
 * Links between the settings screens of the plugin.
 *
 * @package PagBank_WooCommerce
 */

import { __ } from "@wordpress/i18n";
import { GATEWAY_TITLES, getRegisteredGateways } from "../../constants/gateways";
import type { GatewayId } from "../../schemas/settings";

interface SettingsNavProps {
	current: GatewayId | "general";
}

export const SettingsNav = ({ current }: SettingsNavProps) => {
	const settingsUrl = window.pagbankSettings?.settingsUrl ?? "";
	const links = [
		{
			id: "general",
			title: __("General settings", "pagbank-for-woocommerce"),
			url: window.pagbankSettings?.generalSettingsUrl ?? "",
		},
		...getRegisteredGateways().map((id) => ({
			id,
			title: GATEWAY_TITLES[id],
			url: `${settingsUrl}${id}`,
		})),
	];

	return (
		<nav className="pagbank-gateway-settings__nav">
			{links.map(({ id, title, url }) =>
				id === current ? (
					<span
						key={id}
						className="pagbank-gateway-settings__nav-link pagbank-gateway-settings__nav-link--current"
					>
						{title}
					</span>
				) : (
					<a key={id} href={url} className="pagbank-gateway-settings__nav-link">
						{title}
					</a>
				),
			)}
		</nav>
	);
};
