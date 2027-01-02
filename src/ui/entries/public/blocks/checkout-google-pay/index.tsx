/**
 * PagBank Google Pay - WooCommerce Checkout Blocks Integration.
 *
 * @package PagBank_WooCommerce
 */

import { registerPaymentMethod } from "@woocommerce/blocks-registry";
import { decodeEntities } from "@wordpress/html-entities";
import { Label } from "../shared";
import { Content } from "./components/Content";
import { PlaceOrderButton } from "./components/PlaceOrderButton";
import { isGooglePayReady } from "./google-pay";
import { settings } from "./settings";

registerPaymentMethod({
	name: "pagbank_google_pay",
	label: <Label title={settings.title} icon={settings.icon} />,
	content: <Content />,
	edit: <Content />,
	canMakePayment: isGooglePayReady,
	placeOrderButton: PlaceOrderButton,
	ariaLabel: decodeEntities(settings.title),
	supports: {
		features: settings.supports,
	},
});
