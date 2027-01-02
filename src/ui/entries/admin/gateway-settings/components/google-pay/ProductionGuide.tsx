/**
 * Steps to get Google's approval and the merchant ID.
 *
 * @package PagBank_WooCommerce
 */

import { ExternalLink } from "@wordpress/components";
import { __, sprintf } from "@wordpress/i18n";

const STEPS = [
	__(
		"Create a free account in the Google Pay & Wallet Console and complete the business profile.",
		"pagbank-for-woocommerce",
	),
	__(
		'Here in the plugin, connect your PagBank account and enable Google Pay in sandbox for "Administrators only". You see the button at checkout for the screenshots, and customers do not.',
		"pagbank-for-woocommerce",
	),
	sprintf(
		/* translators: %s: store URL. */
		__(
			'In the console, open Google Pay API, add your website (%s) and choose the "Gateway" integration type.',
			"pagbank-for-woocommerce",
		),
		window.pagbankSettings?.storeUrl ?? "",
	),
	__(
		"Send the five screenshots Google asks for: product page, cart, checkout with the payment methods, checkout with the Google Pay window open, and order confirmation.",
		"pagbank-for-woocommerce",
	),
	__(
		'Once approved, copy the merchant ID from the console to the field below, change the environment to production and release Google Pay to "Everyone".',
		"pagbank-for-woocommerce",
	),
];

export const ProductionGuide = () => (
	<div className="pagbank-settings-field">
		<p>
			{__(
				"Google must approve your store before it accepts real payments. You do this once:",
				"pagbank-for-woocommerce",
			)}
		</p>
		<ol className="pagbank-settings-list">
			{STEPS.map((step) => (
				<li key={step}>{step}</li>
			))}
		</ol>
		<ExternalLink href="https://pay.google.com/business/console/">
			{__("Open the Google Pay & Wallet Console", "pagbank-for-woocommerce")}
		</ExternalLink>
	</div>
);
