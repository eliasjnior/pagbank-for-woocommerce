/**
 * Pix payment instructions component.
 *
 * @package PagBank_WooCommerce
 */

import { __ } from "@wordpress/i18n";
import { useOrderStatus } from "../hooks/useOrderStatus";
import type { PixInstructionsProps } from "../types";
import { CopyButton, PaidConfirmation, QRCodeDisplay } from "./shared";

export const PixInstructions = ({
	orderId,
	orderKey,
	isPaid: initialIsPaid,
	restUrl,
	pixQrCode,
	pixText,
	pixExpirationDate,
}: PixInstructionsProps): JSX.Element => {
	const { isPaid } = useOrderStatus({
		orderId,
		orderKey,
		restUrl,
		initialIsPaid,
		expirationDate: pixExpirationDate,
	});

	if (isPaid) {
		return <PaidConfirmation />;
	}

	return (
		<div className="pagbank-pix">
			<h2>{__("Payment instructions for Pix", "pagbank-for-woocommerce")}</h2>

			<h3>{__("Option 1: Scan the Pix QR code", "pagbank-for-woocommerce")}</h3>
			<ol>
				<li>
					{__(
						'Open your bank app and select the "Pay with Pix" option',
						"pagbank-for-woocommerce",
					)}
				</li>
				<li>
					{__(
						"Scan the QR code below and confirm the payment",
						"pagbank-for-woocommerce",
					)}
				</li>
			</ol>
			<QRCodeDisplay src={pixQrCode} alt={__("Pix QR code", "pagbank-for-woocommerce")} />

			<hr />

			<h3>{__("Option 2: Use the Pix code", "pagbank-for-woocommerce")}</h3>
			<p>{__("Copy the code below. Then you will need to:", "pagbank-for-woocommerce")}</p>
			<ol>
				<li>
					{__(
						'Open your bank app or website and choose the "Pay with Pix" option',
						"pagbank-for-woocommerce",
					)}
				</li>
				<li>{__("Paste the code and complete the payment", "pagbank-for-woocommerce")}</li>
			</ol>
			<div className="pix-copy-and-paste">
				<CopyButton value={pixText} />
			</div>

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
