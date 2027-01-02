/**
 * Step that creates one of the two Apple Pay certificates.
 *
 * @package PagBank_WooCommerce
 */

import { Button, Notice } from "@wordpress/components";
import { __, sprintf } from "@wordpress/i18n";
import {
	type ApplePaySetupStatus,
	type CertificateType,
	useApplePayRequest,
} from "../../hooks/useApplePaySetup";
import type { Environment } from "../../schemas/settings";
import { UploadButton } from "./UploadButton";

interface CertificateStepProps {
	environment: Environment;
	type: CertificateType;
	status: ApplePaySetupStatus;
}

const FILE_ERROR = __(
	"This file is too large. Upload the .cer file downloaded from the Apple Developer portal.",
	"pagbank-for-woocommerce",
);

const download = (contents: string, name: string) => {
	const url = URL.createObjectURL(new Blob([contents], { type: "application/pkcs10" }));
	const link = document.createElement("a");
	link.href = url;
	link.download = name;
	link.click();
	URL.revokeObjectURL(url);
};

export const CertificateStep = ({ environment, type, status }: CertificateStepProps) => {
	const { has_request, expires_at } = status[type];
	const request = useApplePayRequest(environment, type);
	const needsConnection = type === "processing" && !status.is_connected;
	const isExpired = expires_at !== null && new Date(expires_at) <= new Date();

	return (
		<>
			{expires_at && (
				<p
					className={
						isExpired ? "pagbank-apple-pay-step__error" : "pagbank-apple-pay-step__done"
					}
				>
					{sprintf(
						isExpired
							? /* translators: %s: date. */
								__("Certificate expired on %s.", "pagbank-for-woocommerce")
							: /* translators: %s: date. */
								__(
									"Certificate installed, valid until %s.",
									"pagbank-for-woocommerce",
								),
						new Date(expires_at).toLocaleDateString(
							document.documentElement.lang || undefined,
						),
					)}
				</p>
			)}
			<div className="pagbank-apple-pay-step__actions">
				<Button
					__next40pxDefaultSize
					variant="secondary"
					isBusy={request.isPending}
					disabled={needsConnection || request.isPending}
					onClick={() =>
						request.mutate(undefined, {
							onSuccess: ({ csr }) =>
								download(csr, `apple-pay-${type}-${environment}.csr`),
						})
					}
				>
					{expires_at && !has_request
						? __("Renew: download new request file", "pagbank-for-woocommerce")
						: __("Download request file (.csr)", "pagbank-for-woocommerce")}
				</Button>
				<UploadButton
					environment={environment}
					target={`certificate/${type}`}
					label={__("Upload certificate (.cer)", "pagbank-for-woocommerce")}
					tooLargeMessage={FILE_ERROR}
					accept=".cer,.crt,.pem"
					isDisabled={needsConnection || !has_request}
				/>
			</div>
			{needsConnection && (
				<p>
					{__(
						"Connect your PagBank account above to create this certificate.",
						"pagbank-for-woocommerce",
					)}
				</p>
			)}
			{request.error && (
				<Notice status="error" isDismissible={false}>
					{request.error.message}
				</Notice>
			)}
		</>
	);
};
