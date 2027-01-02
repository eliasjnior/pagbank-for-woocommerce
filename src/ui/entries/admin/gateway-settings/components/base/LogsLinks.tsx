/**
 * Links to the logs WooCommerce keeps of the payment method, the webhooks and the connection.
 *
 * @package PagBank_WooCommerce
 */

import { ExternalLink } from "@wordpress/components";
import { __ } from "@wordpress/i18n";

export const LogsLinks = () => {
	const { logsUrl, gatewayId } = window.pagbankSettings ?? {};

	if (!logsUrl || !gatewayId) {
		return null;
	}

	return (
		<p className="pagbank-logs-links">
			<ExternalLink href={logsUrl + gatewayId}>
				{__("Logs of this payment method", "pagbank-for-woocommerce")}
			</ExternalLink>
			<ExternalLink href={`${logsUrl}pagbank_webhook`}>
				{__("Webhook logs", "pagbank-for-woocommerce")}
			</ExternalLink>
			<ExternalLink href={`${logsUrl}pagbank_oauth`}>
				{__("PagBank connection logs", "pagbank-for-woocommerce")}
			</ExternalLink>
		</p>
	);
};
