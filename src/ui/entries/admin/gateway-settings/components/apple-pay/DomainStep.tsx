/**
 * Step that verifies the store domain with Apple.
 *
 * @package PagBank_WooCommerce
 */

import { Button, ExternalLink, Notice } from "@wordpress/components";
import { __ } from "@wordpress/i18n";
import { type ApplePaySetupStatus, useApplePayDomainCheck } from "../../hooks/useApplePaySetup";
import type { Environment } from "../../schemas/settings";
import { UploadButton } from "./UploadButton";

interface DomainStepProps {
	environment: Environment;
	status: ApplePaySetupStatus;
}

export const DomainStep = ({ environment, status }: DomainStepProps) => {
	const check = useApplePayDomainCheck(environment);

	return (
		<>
			{status.domain_file && (
				<p>
					<ExternalLink href={status.domain_file}>{status.domain_file}</ExternalLink>
				</p>
			)}
			<div className="pagbank-apple-pay-step__actions">
				<UploadButton
					environment={environment}
					target="domain-file"
					label={
						status.domain_file
							? __("Replace domain file", "pagbank-for-woocommerce")
							: __("Upload domain file", "pagbank-for-woocommerce")
					}
					tooLargeMessage={__(
						"This file is too large to be the domain association file.",
						"pagbank-for-woocommerce",
					)}
				/>
				{status.domain_file && (
					<Button
						__next40pxDefaultSize
						variant="tertiary"
						isBusy={check.isPending}
						disabled={check.isPending}
						onClick={() => check.mutate()}
					>
						{__("Check address", "pagbank-for-woocommerce")}
					</Button>
				)}
			</div>
			{check.isSuccess && (
				<Notice status="success" isDismissible={false}>
					{__(
						"The file is public. Click Verify in the Apple Developer portal.",
						"pagbank-for-woocommerce",
					)}
				</Notice>
			)}
			{check.error && (
				<Notice status="error" isDismissible={false}>
					{check.error.message}
				</Notice>
			)}
		</>
	);
};
