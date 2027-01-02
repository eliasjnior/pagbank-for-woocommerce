/**
 * Apple Pay gateway settings component.
 *
 * @package PagBank_WooCommerce
 */

import { BaseGatewaySettings } from "../base";
import { WalletRequirementsNotice } from "../common";
import { ApplePaySetup } from "./ApplePaySetup";

export const ApplePaySettingsForm = () => (
	<>
		<WalletRequirementsNotice />
		<BaseGatewaySettings>
			<ApplePaySetup />
		</BaseGatewaySettings>
	</>
);
