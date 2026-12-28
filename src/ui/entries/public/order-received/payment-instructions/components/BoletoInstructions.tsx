/**
 * Boleto payment instructions component.
 *
 * @package PagBank_WooCommerce
 */

import { __ } from "@wordpress/i18n";
import type { BoletoInstructionsProps } from "../types";
import { BarcodeDisplay, CopyButton, PaidConfirmation } from "./shared";

export const BoletoInstructions = ({
	isPaid,
	boletoBarcode,
	boletoLinkPdf,
}: BoletoInstructionsProps): JSX.Element => {
	if (isPaid) {
		return <PaidConfirmation />;
	}

	return (
		<div className="pagbank-boleto">
			<h3>{__("Option 1: Download the boleto", "pagbank-for-woocommerce")}</h3>
			<ol>
				<li>
					{__(
						'Open your bank app and select the "Pay boleto" option',
						"pagbank-for-woocommerce",
					)}
				</li>
				<li>{__("Scan the barcode", "pagbank-for-woocommerce")}</li>
			</ol>
			<div className="center">
				<a className="button" target="_blank" href={boletoLinkPdf} rel="noreferrer">
					{__("Download boleto", "pagbank-for-woocommerce")}
				</a>
			</div>

			<hr />

			<h3>{__("Option 2: Scan or copy the barcode", "pagbank-for-woocommerce")}</h3>
			<ol>
				<li>
					{__(
						'Open your bank app and select the "Pay boleto" option',
						"pagbank-for-woocommerce",
					)}
				</li>
				<li>{__("Scan the barcode below or copy the code", "pagbank-for-woocommerce")}</li>
			</ol>
			<BarcodeDisplay value={boletoBarcode} />
			<div className="boleto-barcode">
				<CopyButton value={boletoBarcode} />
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
