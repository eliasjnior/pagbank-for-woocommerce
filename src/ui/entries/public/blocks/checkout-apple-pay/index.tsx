/**
 * PagBank Apple Pay - WooCommerce Checkout Blocks Integration.
 *
 * @package PagBank_WooCommerce
 */

import { registerPaymentMethod } from "@woocommerce/blocks-registry";
import { decodeEntities } from "@wordpress/html-entities";
import { Label } from "../shared";
import { isApplePayReady } from "./apple-pay";
import { Content } from "./components/Content";
import { PlaceOrderButton } from "./components/PlaceOrderButton";
import { settings } from "./settings";

registerPaymentMethod({
	name: "pagbank_apple_pay",
	label: <Label title={settings.title} icon={settings.icon} />,
	content: <Content />,
	edit: <Content />,
	canMakePayment: isApplePayReady,
	placeOrderButton: PlaceOrderButton,
	ariaLabel: decodeEntities(settings.title),
	supports: {
		features: settings.supports,
	},
});
