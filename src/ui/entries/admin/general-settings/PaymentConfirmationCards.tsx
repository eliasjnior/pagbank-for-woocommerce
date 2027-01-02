/**
 * How the store learns that an order was paid, with the test of the webhooks and
 * the periodic check of the unpaid orders, and the status the order gets.
 *
 * @package PagBank_WooCommerce
 */

import { useMutation } from "@tanstack/react-query";
import apiFetch from "@wordpress/api-fetch";
import { Button, ExternalLink, Notice, SelectControl, ToggleControl } from "@wordpress/components";
import { __, sprintf } from "@wordpress/i18n";
import { useRef, useState } from "react";
import { SettingsCard } from "../gateway-settings/components/common";
import type { CheckoutSettings, CheckoutSettingsResponse } from "./useCheckoutSettings";

type Result =
	| "ok"
	| "blocked"
	| "cloudflare"
	| "password"
	| "redirect"
	| "not_found"
	| "server_error"
	| "certificate"
	| "unreachable"
	| "unexpected";

interface WebhookTest {
	result: Result;
	/** Zero when there was no answer. */
	http_status: number;
	url: string;
	tested_at: string;
	user_agent: string;
	server: string;
	/** Start of the answer, the address of a redirect or the connection error. */
	detail: string;
}

const RESULTS: Record<
	Result,
	{ status: "success" | "warning" | "error"; title: string; text: string }
> = {
	ok: {
		status: "success",
		title: __("The webhook reached the store.", "pagbank-for-woocommerce"),
		text: __(
			"The test leaves from your own server, so it cannot detect a firewall that only blocks the address of PagBank. If paid orders are still not updated, ask your hosting to check the logs of the firewall.",
			"pagbank-for-woocommerce",
		),
	},
	blocked: {
		status: "error",
		title: __("Your hosting is blocking the webhooks.", "pagbank-for-woocommerce"),
		text: __(
			"The server refused the request before it reached the store. It is usually the ModSecurity firewall or a security plugin. Send the message below to the support of your hosting.",
			"pagbank-for-woocommerce",
		),
	},
	cloudflare: {
		status: "error",
		title: __("Cloudflare is blocking the webhooks.", "pagbank-for-woocommerce"),
		text: __(
			"In the Cloudflare panel, create a security rule that skips the protections for the address below. If your hosting manages Cloudflare, send it the message below.",
			"pagbank-for-woocommerce",
		),
	},
	password: {
		status: "error",
		title: __("The store asks for a password.", "pagbank-for-woocommerce"),
		text: __(
			"The site is protected by a password, common on test sites, and PagBank does not have it. Remove the protection, or ask your hosting to leave the address below out of it.",
			"pagbank-for-woocommerce",
		),
	},
	redirect: {
		status: "error",
		title: __("The webhooks are being redirected.", "pagbank-for-woocommerce"),
		text: __(
			"The store sends the address below to another one, and the webhook is lost on the way. Check the address of the site in Settings > General and the plugins that redirect pages or change the language.",
			"pagbank-for-woocommerce",
		),
	},
	not_found: {
		status: "error",
		title: __("The address of the webhooks was not found.", "pagbank-for-woocommerce"),
		text: __(
			"Open Settings > Permalinks, save without changing anything and test again. If it continues, send the message below to the support of your hosting.",
			"pagbank-for-woocommerce",
		),
	},
	server_error: {
		status: "error",
		title: __("The store answered with an error.", "pagbank-for-woocommerce"),
		text: __(
			"The site may be in maintenance mode, or an error in a plugin or in the server is stopping the webhooks. Test again in a few minutes. If it continues, send the message below to the support of your hosting.",
			"pagbank-for-woocommerce",
		),
	},
	certificate: {
		status: "error",
		title: __(
			"The security certificate of the store has a problem.",
			"pagbank-for-woocommerce",
		),
		text: __(
			"The secure connection to the store failed. Ask your hosting to check the SSL certificate, sending it the message below.",
			"pagbank-for-woocommerce",
		),
	},
	unreachable: {
		status: "warning",
		title: __("The test could not be completed.", "pagbank-for-woocommerce"),
		text: __(
			"Your server could not open a connection to the store. Some hostings do not let a site call itself, so this does not prove that the webhooks are blocked. Send the message below to the support of your hosting to be sure.",
			"pagbank-for-woocommerce",
		),
	},
	unexpected: {
		status: "error",
		title: __("Something else answered in place of the store.", "pagbank-for-woocommerce"),
		text: __(
			"The request was accepted but did not reach the PagBank plugin. A cache, a security check or a coming soon page may have answered. Leave the address below out of them and test again.",
			"pagbank-for-woocommerce",
		),
	},
};

const getHostingMessage = ({
	http_status,
	url,
	tested_at,
	user_agent,
	server,
	detail,
}: WebhookTest): string =>
	[
		__(
			"Hello! My store receives payment notifications (webhooks) from PagBank, and the server is not letting them through. Please check the logs of the firewall (ModSecurity, WAF or similar) and allow these requests:",
			"pagbank-for-woocommerce",
		),
		"",
		`${__("Address:", "pagbank-for-woocommerce")} POST ${url}`,
		"Content-Type: application/json",
		`User-Agent: ${user_agent}`,
		`${__("Time of the test:", "pagbank-for-woocommerce")} ${tested_at}`,
		`${__("Answer:", "pagbank-for-woocommerce")} ${http_status ? `HTTP ${http_status}` : __("none", "pagbank-for-woocommerce")}${server ? ` (${server})` : ""}`,
		...(detail ? [`${__("Detail:", "pagbank-for-woocommerce")} ${detail}`] : []),
	].join("\n");

const HostingMessage = ({ text }: { text: string }) => {
	const ref = useRef<HTMLTextAreaElement>(null);
	const [isCopied, setIsCopied] = useState(false);

	const copy = async () => {
		try {
			await navigator.clipboard.writeText(text);
		} catch {
			// The Clipboard API only exists over HTTPS.
			ref.current?.select();

			if (!document.execCommand("copy")) {
				return;
			}
		}

		setIsCopied(true);
	};

	return (
		<div className="pagbank-webhook-test__message">
			<textarea
				ref={ref}
				readOnly
				rows={text.split("\n").length + 2}
				value={text}
				aria-label={__("Message for the hosting", "pagbank-for-woocommerce")}
			/>
			<Button variant="secondary" onClick={copy}>
				{isCopied
					? __("Copied!", "pagbank-for-woocommerce")
					: __("Copy message", "pagbank-for-woocommerce")}
			</Button>
		</div>
	);
};

export const WebhookTestCard = () => {
	const { mutate, data, error, isPending } = useMutation({
		mutationFn: () =>
			apiFetch<WebhookTest>({ path: "/pagbank/v1/webhook-test", method: "POST" }),
	});
	const result = data && RESULTS[data.result];

	return (
		<SettingsCard
			title={__("Webhook test", "pagbank-for-woocommerce")}
			className="pagbank-field-group pagbank-webhook-test"
		>
			<p className="pagbank-field-group__description">
				{__(
					"PagBank notifies your store when an order is paid. Some hostings block these notifications, called webhooks, and the orders stay unpaid. The test sends one like those of PagBank to your store and tells what to do if it does not arrive.",
					"pagbank-for-woocommerce",
				)}
			</p>

			<Button
				variant="secondary"
				onClick={() => mutate()}
				isBusy={isPending}
				disabled={isPending}
			>
				{isPending
					? __("Testing...", "pagbank-for-woocommerce")
					: __("Test webhook", "pagbank-for-woocommerce")}
			</Button>

			{!isPending && error && (
				<Notice status="error" isDismissible={false}>
					{error.message}
				</Notice>
			)}

			{!isPending && data && result && (
				<Notice status={result.status} isDismissible={false}>
					<p>
						<strong>{result.title}</strong>{" "}
						{data.http_status > 0 &&
							data.result !== "ok" &&
							/* translators: %d: HTTP status code. */
							sprintf(__("(code %d)", "pagbank-for-woocommerce"), data.http_status)}
					</p>
					<p>{result.text}</p>
				</Notice>
			)}

			{!isPending && data && data.result !== "ok" && (
				<HostingMessage key={data.tested_at} text={getHostingMessage(data)} />
			)}
		</SettingsCard>
	);
};

interface PendingCheckCardProps {
	settings: CheckoutSettings;
	disabled: boolean;
	onChange: (settings: CheckoutSettings) => void;
}

export const PendingCheckCard = ({ settings, disabled, onChange }: PendingCheckCardProps) => (
	<SettingsCard
		title={__("Periodic check of the orders", "pagbank-for-woocommerce")}
		className="pagbank-field-group pagbank-field-group--pending-check"
	>
		<p className="pagbank-field-group__description">
			{__(
				"If a webhook fails, your store finds out by itself: it asks PagBank about the orders that are waiting for the payment and updates them.",
				"pagbank-for-woocommerce",
			)}
		</p>

		<ToggleControl
			__nextHasNoMarginBottom
			label={__("Check the unpaid orders periodically", "pagbank-for-woocommerce")}
			checked={settings.pending_check}
			onChange={(checked) => onChange({ ...settings, pending_check: checked })}
			disabled={disabled}
		/>

		{settings.pending_check && (
			<ul className="pagbank-settings-list">
				<li>
					{__(
						"Pix, Pay with PagBank and Checkout PagBank: every 20 minutes, until the code or the page expires.",
						"pagbank-for-woocommerce",
					)}
				</li>
				<li>
					{__(
						"Boleto: once a day, until 2 business days after the due date.",
						"pagbank-for-woocommerce",
					)}
				</li>
				<li>
					{__(
						"Card under review by PagBank: every hour in the first 2 days, then once a day, for up to 10 days.",
						"pagbank-for-woocommerce",
					)}
				</li>
			</ul>
		)}
	</SettingsCard>
);

export const PaidStatusCard = ({
	statuses,
	settings,
	disabled,
	onChange,
}: PendingCheckCardProps & { statuses: CheckoutSettingsResponse["paid_statuses"] }) => {
	const [standard] = statuses;
	const isCustom = ![standard?.value, "completed"].includes(settings.paid_status);

	return (
		<SettingsCard
			title={__("Status of paid orders", "pagbank-for-woocommerce")}
			className="pagbank-field-group pagbank-field-group--paid-status"
		>
			<p className="pagbank-field-group__description">
				{__(
					"By default, WooCommerce moves a paid order to Processing, which means that it was paid and is waiting to be fulfilled. Orders in which every product is both virtual and downloadable go straight to Completed, whatever you choose here.",
					"pagbank-for-woocommerce",
				)}{" "}
				<ExternalLink href="https://woocommerce.com/document/managing-orders/order-statuses/">
					{__(
						"Order statuses in the WooCommerce documentation",
						"pagbank-for-woocommerce",
					)}
				</ExternalLink>
			</p>

			<SelectControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={__(
					"After the payment is confirmed, move the order to",
					"pagbank-for-woocommerce",
				)}
				value={settings.paid_status}
				options={statuses.map(({ value, label }) => ({
					value,
					label:
						value === standard?.value
							? sprintf(
									/* translators: %s: name of an order status. */
									__("%s (WooCommerce default)", "pagbank-for-woocommerce"),
									label,
								)
							: label,
				}))}
				onChange={(value) => onChange({ ...settings, paid_status: value })}
				disabled={disabled}
			/>

			{settings.paid_status === "completed" && (
				<Notice status="info" isDismissible={false}>
					{__(
						"The customer gets the e-mail of a completed order as soon as the payment is confirmed, even if the order was not sent yet.",
						"pagbank-for-woocommerce",
					)}
				</Notice>
			)}
			{isCustom && (
				<Notice status="warning" isDismissible={false}>
					{__(
						"This status was created by another plugin. WooCommerce only sends its e-mails and releases the downloads of paid orders in Processing and Completed, so check whether that plugin does it.",
						"pagbank-for-woocommerce",
					)}
				</Notice>
			)}
		</SettingsCard>
	);
};
