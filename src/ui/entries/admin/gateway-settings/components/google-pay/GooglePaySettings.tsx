/**
 * Google Pay gateway settings component.
 *
 * @package PagBank_WooCommerce
 */

import { __ } from "@wordpress/i18n";
import type { GatewaySettings } from "../../schemas/settings";
import { BaseGatewaySettings } from "../base";
import { SettingsCard, WalletRequirementsNotice } from "../common";
import { FormInput, FormToggle } from "../form";
import { ProductionGuide } from "./ProductionGuide";

export const GooglePaySettingsForm = () => (
	<>
		<WalletRequirementsNotice />
		<BaseGatewaySettings>
			<SettingsCard
				title={__("Activate Google Pay in production", "pagbank-for-woocommerce")}
			>
				<ProductionGuide />
				<div className="pagbank-settings-field">
					<FormInput
						name={"merchant_id" as keyof GatewaySettings}
						label={__("Google merchant ID", "pagbank-for-woocommerce")}
						placeholder="BCR2DN..."
						help={__(
							"Shown at the top right of the Google Pay API page in the console. Not needed in sandbox.",
							"pagbank-for-woocommerce",
						)}
					/>
				</div>
			</SettingsCard>
			<SettingsCard title={__("Card authentication", "pagbank-for-woocommerce")}>
				<p>
					{__(
						"Customers can pay with two kinds of card in Google Pay:",
						"pagbank-for-woocommerce",
					)}
				</p>
				<ul className="pagbank-settings-list">
					<li>
						{__(
							"Authenticated by the device: added to Google Wallet on the phone and confirmed by unlocking it. Lower fraud risk.",
							"pagbank-for-woocommerce",
						)}
					</li>
					<li>
						{__(
							"Saved in the Google account: the most common on computers. Charged without authentication, so the store usually bears the loss of a fraud chargeback.",
							"pagbank-for-woocommerce",
						)}
					</li>
				</ul>
				<FormToggle
					name={"device_authenticated_only" as keyof GatewaySettings}
					label={__(
						"Accept only cards authenticated by the device",
						"pagbank-for-woocommerce",
					)}
					helpChecked={__(
						"Safer, but you may lose sales: Google Pay is hidden where the device cannot authenticate the card, which is common on computers.",
						"pagbank-for-woocommerce",
					)}
					helpUnchecked={__(
						"Both kinds are accepted: more customers can pay, and the store takes the risk of the saved cards.",
						"pagbank-for-woocommerce",
					)}
				/>
			</SettingsCard>
		</BaseGatewaySettings>
	</>
);
