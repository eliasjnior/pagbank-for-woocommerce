/**
 * Pay with PagBank payment instructions component.
 *
 * @package PagBank_WooCommerce
 */

import { __, sprintf } from "@wordpress/i18n";
import { useIsMobile } from "../hooks/useIsMobile";
import { useOrderStatus } from "../hooks/useOrderStatus";
import type { PayWithPagBankInstructionsProps } from "../types";
import { CopyButton, PaidConfirmation, QRCodeDisplay } from "./shared";

const formatDate = (dateString: string): string => {
	const date = new Date(dateString);
	return date.toLocaleString("pt-BR", {
		day: "2-digit",
		month: "2-digit",
		year: "numeric",
		hour: "2-digit",
		minute: "2-digit",
	});
};

export const PayWithPagBankInstructions = ({
	orderId,
	orderKey,
	isPaid: initialIsPaid,
	restUrl,
	qrCodeImage,
	qrCodeText,
	expirationDate,
	deeplinkUrl,
}: PayWithPagBankInstructionsProps): JSX.Element => {
	const isMobile = useIsMobile();
	const { isPaid } = useOrderStatus({
		orderId,
		orderKey,
		restUrl,
		initialIsPaid,
		expirationDate,
	});

	// If there's a deeplink and user is not on mobile, show warning
	const isDesktopWithDeeplink = Boolean(deeplinkUrl) && !isMobile;

	if (isPaid) {
		return <PaidConfirmation />;
	}

	return (
		<div className="pagbank-pay-with-pagbank">
			<h2>{__("Payment instructions - Pay with PagBank", "pagbank-for-woocommerce")}</h2>

			{deeplinkUrl ? (
				<>
					{isDesktopWithDeeplink && (
						<div className="pagbank-alert pagbank-alert--warning">
							{__(
								"This order was started on a mobile device. To complete the payment, open this page on your phone.",
								"pagbank-for-woocommerce",
							)}
						</div>
					)}

					<h3>{__("Open the PagBank app", "pagbank-for-woocommerce")}</h3>
					<p>
						{__(
							"Click the button below to open the PagBank app and complete the payment:",
							"pagbank-for-woocommerce",
						)}
					</p>
					{isDesktopWithDeeplink ? (
						<span className="pagbank-open-app-button pagbank-open-app-button--disabled">
							{__("Open PagBank app", "pagbank-for-woocommerce")}
						</span>
					) : (
						<a href={deeplinkUrl} className="pagbank-open-app-button">
							{__("Open PagBank app", "pagbank-for-woocommerce")}
						</a>
					)}
				</>
			) : (
				<>
					<h3>
						{__("Scan the QR code with the PagBank app", "pagbank-for-woocommerce")}
					</h3>
					<ol>
						<li>
							{__(
								'Open the PagBank app and select the "Pix/QR Code" option',
								"pagbank-for-woocommerce",
							)}
						</li>
						<li>
							{__(
								'Select "Pay with QR Code" and scan the code below',
								"pagbank-for-woocommerce",
							)}
						</li>
						<li>
							{__(
								"Choose whether to pay with your balance, credit in full or in installments",
								"pagbank-for-woocommerce",
							)}
						</li>
					</ol>
					<QRCodeDisplay
						src={qrCodeImage}
						alt={__("PagBank QR code", "pagbank-for-woocommerce")}
					/>

					<hr />

					<h3>{__("Or copy the QR code", "pagbank-for-woocommerce")}</h3>
					<p>
						{__(
							"Copy the code below and paste it into the PagBank app:",
							"pagbank-for-woocommerce",
						)}
					</p>
					<div className="pagbank-copy-and-paste">
						<CopyButton value={qrCodeText} />
					</div>
				</>
			)}

			{expirationDate && (
				<>
					<hr />
					<p className="pagbank-expiration">
						{sprintf(
							/** translators: %s: expiration date */
							__("Valid until: %s", "pagbank-for-woocommerce"),
							formatDate(expirationDate),
						)}
					</p>
				</>
			)}

			<hr />

			<h3>{__("Once the payment is complete", "pagbank-for-woocommerce")}</h3>
			<p>
				{__(
					"When you finish the transaction, you can return to the home screen.",
					"pagbank-for-woocommerce",
				)}
			</p>
		</div>
	);
};
